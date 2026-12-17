<?php
/**
 * Throughput controls, provider fallback and progress visibility.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Admin\PostsColumn;
use HLT\Providers\Connections;
use HLT\Queue\Fallbacks;
use HLT\Queue\JobsTable;
use HLT\Queue\JobStore;
use HLT\Queue\Scheduler;
use HLT\Queue\Worker;
use HLT\Storage\TranslationStore;

/**
 * Covers the v2.1 features: configurable jobs-per-run and the "Process now"
 * endpoint, the provider fallback chain, and the per-post progress column.
 */
class FeaturesTest extends \WP_UnitTestCase {

	use Helpers;

	/**
	 * Admin user id.
	 *
	 * @var int
	 */
	private $admin;

	/**
	 * Reset state before each test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		JobsTable::create();
		global $wpdb;
		$table = JobsTable::name();
		$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		do_action( 'rest_api_init' );
	}

	/**
	 * Jobs-per-run is read from the option and clamped to a sane range.
	 *
	 * @return void
	 */
	public function test_per_run_clamped() {
		update_option( 'hlt_batch_per_run', 999 );
		$this->assertSame( 200, Scheduler::per_run() );
		update_option( 'hlt_batch_per_run', 0 );
		$this->assertSame( 10, Scheduler::per_run() );
		update_option( 'hlt_batch_per_run', 25 );
		$this->assertSame( 25, Scheduler::per_run() );
	}

	/**
	 * The fallback chain is primary-first, excludes missing/disabled/duplicates,
	 * and the active position wraps.
	 *
	 * @return void
	 */
	public function test_fallback_chain() {
		$this->make_openai( 'p' );
		$this->make_openai( 'f' );
		$this->make_openai( 'd', true ); // disabled.
		update_option( 'hlt_fallbacks', array( 'f', 'missing', 'd', 'p' ) );

		$this->assertSame( array( 'p', 'f' ), Fallbacks::chain( 'p' ) );
		$this->assertSame( 'f', Fallbacks::active( 'p', 1 ) );
		$this->assertSame( 'p', Fallbacks::active( 'p', 2 ) );
	}

	/**
	 * A transient provider failure advances the job to the next connection.
	 *
	 * @return void
	 */
	public function test_worker_fails_over_on_transient_error() {
		$this->make_openai( 'p' );
		$this->make_openai( 'f' );
		update_option( 'hlt_fallbacks', array( 'f' ) );
		$this->queue_http(
			array(
				array(
					'code' => 503,
					'body' => '{}',
				),
			)
		);

		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Hello world',
				'post_content' => 'A paragraph.',
			)
		);

		$store = new JobStore();
		$job   = $store->enqueue(
			$post_id,
			'fr',
			array(
				'connection' => 'p',
				'payload'    => array( 'base_version' => 0 ),
			)
		);

		( new Worker( $store ) )->run_batch( 1 );

		$row     = $store->get( $job['id'] );
		$payload = $store->payload( $row );
		$this->assertSame( JobStore::STATUS_PENDING, $row->status, 'A transient error should reschedule, not fail.' );
		$this->assertSame( 'server', $row->reason );
		$this->assertSame( 1, (int) $payload['conn_index'], 'The job should advance to the next connection.' );
		$this->assertSame( 'f', Fallbacks::active( (string) $row->connection, (int) $payload['conn_index'] ) );
	}

	/**
	 * The "Process now" endpoint drains pending jobs synchronously.
	 *
	 * @return void
	 */
	public function test_process_now_endpoint() {
		$this->use_mock_connection();
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Hello world',
				'post_content' => 'A paragraph.',
			)
		);

		$store = new JobStore();
		$job   = $store->enqueue(
			$post_id,
			'fr',
			array(
				'connection' => 'mock',
				'payload'    => array( 'base_version' => 0 ),
			)
		);

		wp_set_current_user( $this->admin );
		$req = new \WP_REST_Request( 'POST', '/hlt/v2/jobs/run' );
		$req->set_param( 'max', 10 );
		$res = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 1, (int) $data['processed'] );
		$this->assertSame( JobStore::STATUS_DONE, $store->get( $job['id'] )->status );
		$this->assertArrayHasKey( 'fr', TranslationStore::get( $post_id ) );
	}

	/**
	 * The post-list column reports available vs target languages.
	 *
	 * @return void
	 */
	public function test_progress_column_counts() {
		update_option( 'hlt_locales', 'fr,es' );
		$post_id = self::factory()->post->create();
		TranslationStore::merge(
			$post_id,
			array(
				'fr' => array(
					'title'   => 'Bonjour',
					'excerpt' => '',
					'content' => '<p>Salut</p>',
				),
			),
			false
		);

		ob_start();
		( new PostsColumn() )->cell( PostsColumn::COLUMN, $post_id );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '1 / 2', $html );
	}

	/**
	 * Register an OpenAI-compatible connection with a stored key.
	 *
	 * @param string $id       Connection id.
	 * @param bool   $disabled Whether the connection is disabled.
	 * @return void
	 */
	private function make_openai( $id, $disabled = false ) {
		$connections = new Connections();
		$connections->save(
			array(
				'id'      => $id,
				'name'    => strtoupper( $id ),
				'type'    => 'openai',
				'model'   => 'gpt-' . $id,
				'enabled' => ! $disabled,
			)
		);
		$connections->set_secret( $id, 'sk-' . $id );
	}
}
