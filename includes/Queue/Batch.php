<?php
/**
 * Builds batches of translation jobs.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Queue;

use HLT\ACF\AcfFields;
use HLT\Storage\TranslationStore;
use HLT\Support\Fingerprint;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a selection of posts and target locales into queued jobs, honoring
 * missing-only vs replace and manual-edit protection, and de-duplicating active
 * work. Returns a batch reference and counts so callers can report progress.
 */
class Batch {

	/**
	 * Job store.
	 *
	 * @var JobStore
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param JobStore|null $store Job store.
	 */
	public function __construct( $store = null ) {
		$this->store = $store ? $store : new JobStore();
	}

	/**
	 * Create a batch of jobs.
	 *
	 * @param int[]    $post_ids Selected post IDs.
	 * @param string[] $locales  Target locales.
	 * @param array    $opts     replace(bool), protect_manual(bool), connection(string), options(array).
	 * @return array{batch:string,created:int,skipped:int,duplicate:int,jobs:int[]}
	 */
	public function create( array $post_ids, array $locales, array $opts = array() ) {
		$batch      = 'b_' . wp_generate_password( 16, false );
		$replace    = ! empty( $opts['replace'] );
		$protect    = isset( $opts['protect_manual'] ) ? (bool) $opts['protect_manual'] : true;
		$connection = isset( $opts['connection'] ) ? (string) $opts['connection'] : '';
		$options    = isset( $opts['options'] ) && is_array( $opts['options'] ) ? $opts['options'] : array();
		$created    = 0;
		$skipped    = 0;
		$duplicate  = 0;
		$job_ids    = array();

		foreach ( $post_ids as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post ) {
				++$skipped;
				continue;
			}
			$field_values = array();
			foreach ( AcfFields::collect( $post->ID, $post->post_type ) as $key => $field ) {
				$field_values[ $key ] = $field['value'];
			}
			$fingerprint = Fingerprint::of( $post, $field_values );
			$revision    = (int) strtotime( (string) $post->post_modified_gmt );
			$states      = TranslationStore::get_state( $post_id );

			foreach ( $locales as $locale ) {
				$state  = isset( $states[ $locale ] ) ? $states[ $locale ] : null;
				$exists = null !== $state;

				if ( ! $replace && $exists ) {
					++$skipped;
					continue; // Missing-only: a translation already exists.
				}
				if ( $replace && $protect && $exists && ! empty( $state['manual'] ) ) {
					++$skipped;
					continue; // Protect manual edits unless explicitly allowed.
				}

				$result = $this->store->enqueue(
					(int) $post_id,
					(string) $locale,
					array(
						'source_revision' => $revision,
						'connection'      => $connection,
						'batch'           => $batch,
						'payload'         => array(
							'base_version' => isset( $state['version'] ) ? (int) $state['version'] : 0,
							'fingerprint'  => $fingerprint,
							'options'      => $options,
						),
					)
				);

				$job_ids[] = (int) $result['id'];
				if ( $result['created'] ) {
					++$created;
				} else {
					++$duplicate;
				}
			}
		}

		if ( $created > 0 ) {
			Scheduler::schedule_soon();
		}

		return array(
			'batch'     => $batch,
			'created'   => $created,
			'skipped'   => $skipped,
			'duplicate' => $duplicate,
			'jobs'      => $job_ids,
		);
	}
}
