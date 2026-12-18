<?php
/**
 * Processes claimed translation jobs.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Queue;

use HLT\ACF\AcfFields;
use HLT\Storage\TranslationStore;
use HLT\Support\Fingerprint;
use HLT\Support\Sanitize;
use HLT\Translation\TranslationService;

defined( 'ABSPATH' ) || exit;

/**
 * Claims jobs and runs them through the translation service, committing results
 * with a concurrency guard so late or failed results never erase newer work.
 */
class Worker {

	/**
	 * Error codes that must not be retried (invalid input/credentials/output).
	 */
	const TERMINAL_CODES = array( 'hlt_no_key', 'hlt_not_configured', 'hlt_same_locale', 'hlt_truncated', 'hlt_bad_reply', 'hlt_protected_lost', 'hlt_incomplete', 'hlt_empty_title', 'hlt_refused', 'hlt_disabled_connection', 'hlt_unknown_provider', 'hlt_no_connection', 'hlt_bad_url', 'hlt_insecure_url', 'hlt_blocked_url', 'hlt_empty', 'hlt_azure_too_long' );

	/**
	 * Job store.
	 *
	 * @var JobStore
	 */
	private $store;

	/**
	 * Translation service.
	 *
	 * @var TranslationService
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param JobStore|null           $store   Job store.
	 * @param TranslationService|null $service Service (for test doubles).
	 */
	public function __construct( $store = null, $service = null ) {
		$this->store   = $store ? $store : new JobStore();
		$this->service = $service ? $service : new TranslationService();
	}

	/**
	 * Maximum attempts before a retryable job is failed.
	 *
	 * @return int
	 */
	private function max_attempts() {
		return (int) apply_filters( 'hlt_max_attempts', 5 );
	}

	/**
	 * Run up to $max jobs, respecting pause and a single-flight lock.
	 *
	 * @param int $max Maximum jobs to process this run.
	 * @param int $seconds Maximum elapsed seconds before claiming another job (0 = unbounded).
	 * @return int Number of jobs processed.
	 */
	public function run_batch( $max = 10, $seconds = 0 ) {
		if ( $this->is_paused() ) {
			return 0;
		}

		$this->store->reclaim_stalled( $this->max_attempts() );

		$processed = 0;
		$deadline  = $seconds > 0 ? microtime( true ) + $seconds : 0;
		for ( $i = 0; $i < (int) $max; $i++ ) {
			if ( $deadline && microtime( true ) >= $deadline ) {
				break;
			}
			$job = $this->store->claim( (int) apply_filters( 'hlt_lease_ttl', 300 ) );
			if ( ! $job ) {
				break;
			}
			$this->process( $job );
			++$processed;
		}
		return $processed;
	}

	/**
	 * Process a single claimed job.
	 *
	 * @param object $job Claimed job row.
	 * @return void
	 */
	public function process( $job ) {
		$payload      = $this->store->payload( $job );
		$base_version = isset( $payload['base_version'] ) ? (int) $payload['base_version'] : 0;
		$options      = isset( $payload['options'] ) && is_array( $payload['options'] ) ? $payload['options'] : array();

		$post = get_post( (int) $job->post_id );
		if ( ! $post ) {
			$this->store->complete( (int) $job->id ); // Source gone; nothing to do.
			return;
		}

		$conn_index = isset( $payload['conn_index'] ) ? (int) $payload['conn_index'] : 0;
		$active     = Fallbacks::active( (string) $job->connection, $conn_index );

		$result = $this->service->translate( $post, (string) $job->locale, $active, $options );

		// If the job was cancelled (or its lease stolen) while running, do not commit.
		if ( ! $this->store->still_owned( (int) $job->id, (string) $job->lease_token ) ) {
			return;
		}

		if ( is_wp_error( $result ) ) {
			$data        = $result->get_error_data();
			$retryable   = $this->is_retryable( $result );
			$retry_after = ( is_array( $data ) && ! empty( $data['retry_after'] ) ) ? (int) $data['retry_after'] : 0;

			// On a transient failure, advance to the next connection in the chain
			// so the retry tries a different provider instead of the same one.
			if ( $retryable ) {
				$chain = Fallbacks::chain( (string) $job->connection );
				if ( count( $chain ) > 1 ) {
					$this->store->set_conn_index( (int) $job->id, $conn_index + 1 );
				}
			}

			$this->store->fail( $job, $result->get_error_code() . ': ' . $result->get_error_message(), $retryable, $retry_after, $this->max_attempts(), $this->reason_for( $result ) );
			return;
		}

		$row = Sanitize::row(
			array(
				'title'   => $result['title'],
				'excerpt' => $result['excerpt'],
				'content' => $result['content'],
			)
		);

		$current_fp = Fingerprint::of( $post, $this->field_values( $post ) );
		$job_fp     = isset( $payload['fingerprint'] ) ? (string) $payload['fingerprint'] : $current_fp;

		$committed = TranslationStore::commit_generated(
			(int) $job->post_id,
			(string) $job->locale,
			$row,
			$base_version,
			array(
				'provider'    => $result['provider'],
				'model'       => $result['model'],
				'fingerprint' => $current_fp,
				'outdated'    => ( $current_fp !== $job_fp ),
				'fields'      => isset( $result['fields'] ) ? $result['fields'] : array(),
			)
		);

		// Whether written or superseded by newer work, the job is finished.
		$this->store->complete( (int) $job->id );
		unset( $committed );
	}

	/**
	 * Codes mapped to a failure category for display when the provider layer
	 * did not already classify the error.
	 */
	const REASON_BY_CODE = array(
		'hlt_no_key'              => 'config',
		'hlt_not_configured'      => 'config',
		'hlt_no_connection'       => 'config',
		'hlt_disabled_connection' => 'config',
		'hlt_unknown_provider'    => 'config',
		'hlt_same_locale'         => 'config',
		'hlt_bad_url'             => 'config',
		'hlt_insecure_url'        => 'config',
		'hlt_blocked_url'         => 'config',
		'hlt_azure_too_long'      => 'content',
		'hlt_truncated'           => 'content',
		'hlt_bad_reply'           => 'content',
		'hlt_empty'               => 'content',
		'hlt_refused'             => 'content',
		'hlt_incomplete'          => 'content',
		'hlt_protected_lost'      => 'content',
		'hlt_empty_title'         => 'content',
	);

	/**
	 * The failure category for an error: the provider-supplied reason when
	 * present, otherwise one mapped from the error code (falling back to a
	 * transient network category for unknown/transport failures).
	 *
	 * @param \WP_Error $error Error.
	 * @return string
	 */
	private function reason_for( $error ) {
		$data = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['reason'] ) ) {
			return (string) $data['reason'];
		}
		$code = $error->get_error_code();
		return isset( self::REASON_BY_CODE[ $code ] ) ? self::REASON_BY_CODE[ $code ] : 'network';
	}

	/**
	 * Decide whether a translation error is transient.
	 *
	 * @param \WP_Error $error Error.
	 * @return bool
	 */
	private function is_retryable( $error ) {
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['retryable'] ) ) {
			return (bool) $data['retryable'];
		}
		// Known terminal codes are never retried; anything else (e.g. transport) is.
		return ! in_array( $error->get_error_code(), self::TERMINAL_CODES, true );
	}

	/**
	 * Whether the queue is paused.
	 *
	 * @return bool
	 */
	public function is_paused() {
		return (bool) get_option( 'hlt_queue_paused', false );
	}

	/**
	 * Selected ACF field values for fingerprinting (empty without ACF).
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string,string>
	 */
	private function field_values( $post ) {
		$values = array();
		foreach ( AcfFields::collect( $post->ID, $post->post_type ) as $key => $field ) {
			$values[ $key ] = $field['value'];
		}
		return $values;
	}
}
