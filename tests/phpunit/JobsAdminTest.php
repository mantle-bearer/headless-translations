<?php
/**
 * Connection-readiness guard and job-management endpoints.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Providers\Connections;
use HLT\Queue\JobsTable;
use HLT\Queue\JobStore;

/**
 * Covers refusing batches without a usable connection and the Jobs dashboard
 * data (counts/total/post title) and bulk actions (retry-all, clear).
 */
class JobsAdminTest extends \WP_UnitTestCase {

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
	 * Readiness reflects enabled/key/model configuration.
	 *
	 * @return void
	 */
	public function test_readiness_states() {
		$connections = new Connections();
		$connections->save(
			array(
				'id'      => 'x',
				'name'    => 'X',
				'type'    => 'openai',
				'model'   => 'gpt-x',
				'enabled' => true,
			)
		);

		$this->assertSame( 'no_key', $connections->readiness( 'x' )['reason'] );

		$connections->set_secret( 'x', 'sk-x' );
		$this->assertTrue( $connections->is_ready( 'x' ) );

		$connections->save(
			array(
				'id'      => 'x',
				'type'    => 'openai',
				'model'   => '',
				'enabled' => true,
			)
		);
		$this->assertSame( 'no_model', $connections->readiness( 'x' )['reason'] );
	}

	/**
	 * A batch is refused against an unconfigured connection, then accepted once
	 * the connection is usable.
	 *
	 * @return void
	 */
	public function test_batch_refused_until_connection_ready() {
		$connections = new Connections();
		$connections->save(
			array(
				'id'      => 'x',
				'name'    => 'X',
				'type'    => 'openai',
				'model'   => 'gpt-x',
				'enabled' => true,
			)
		);
		update_option( Connections::DEFAULT_OPTION, 'x' );

		$post_id = self::factory()->post->create();
		wp_set_current_user( $this->admin );

		$req = new \WP_REST_Request( 'POST', '/hlt/v2/batches' );
		$req->set_param( 'posts', array( $post_id ) );
		$req->set_param( 'locales', array( 'fr' ) );
		$req->set_param( 'connection', 'x' );
		$res = rest_get_server()->dispatch( $req );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'hlt_connection_not_ready', $res->as_error()->get_error_code() );

		$connections->set_secret( 'x', 'sk-x' );
		$res = rest_get_server()->dispatch( $req );
		$this->assertSame( 202, $res->get_status() );
		$this->assertGreaterThan( 0, $res->get_data()['created'] );
	}

	/**
	 * The jobs index returns global counts, a total and the post title.
	 *
	 * @return void
	 */
	public function test_jobs_index_shape() {
		$post_id = self::factory()->post->create( array( 'post_title' => 'My Post' ) );
		( new JobStore() )->enqueue( $post_id, 'fr', array( 'payload' => array( 'base_version' => 0 ) ) );

		wp_set_current_user( $this->admin );
		$res  = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/hlt/v2/jobs' ) );
		$data = $res->get_data();

		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayHasKey( 'counts', $data );
		$this->assertSame( 1, (int) $data['total'] );
		$this->assertSame( 'My Post', $data['jobs'][0]['post_title'] );
	}

	/**
	 * Retry-all requeues failed jobs; clear removes finished ones.
	 *
	 * @return void
	 */
	public function test_retry_all_and_clear() {
		$store = new JobStore();

		// One failed job.
		$store->enqueue( 10, 'fr' );
		$failed           = $store->claim( 300 );
		$failed->attempts = 5;
		$store->fail( $failed, 'boom', false, 0, 5, 'server' );

		// One done job.
		$store->enqueue( 11, 'fr' );
		$done = $store->claim( 300 );
		$store->complete( (int) $done->id );

		$this->assertSame( 1, $store->count( array( 'status' => 'failed' ) ) );

		$this->assertSame( 1, $store->retry_all_failed() );
		$this->assertSame( 0, $store->count( array( 'status' => 'failed' ) ) );
		$this->assertSame( 1, $store->count( array( 'status' => 'pending' ) ) );

		$this->assertSame( 1, $store->clear( array( 'done' ) ) );
		$this->assertSame( 0, $store->count( array( 'status' => 'done' ) ) );
	}
}
