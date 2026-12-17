<?php
/**
 * Automatic translation on publish tests.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Queue\JobsTable;
use HLT\Queue\JobStore;
use HLT\Queue\Worker;
use HLT\Storage\TranslationStore;

/**
 * Verifies draft vs publish triggering, cancellation and end-to-end commit.
 */
class AutomationTest extends \WP_UnitTestCase {

	use Helpers;

	/**
	 * Configure automation and the mock connection.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		JobsTable::create();
		$this->use_mock_connection();
		update_option( 'hlt_locales', 'fr,es' );
		update_option( 'hlt_auto_enabled', true );
		update_option( 'hlt_auto_post_types', array( 'post' ) );
		update_option( 'hlt_auto_locales', array( 'fr' ) );
		update_option( 'hlt_auto_connection', 'mock' );
	}

	/**
	 * Saving a draft does not enqueue any job.
	 *
	 * @return void
	 */
	public function test_draft_does_not_trigger() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Hello',
			)
		);
		$this->assertSame( 0, ( new JobStore() )->active_job_id( $post_id, 'fr' ) );
	}

	/**
	 * Publishing enqueues a job for the configured locale.
	 *
	 * @return void
	 */
	public function test_publish_triggers() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Hello',
			)
		);
		$this->assertNotSame( 0, ( new JobStore() )->active_job_id( $post_id, 'fr' ) );
	}

	/**
	 * A scheduled post triggers when it actually becomes published.
	 *
	 * @return void
	 */
	public function test_scheduled_publish_triggers() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_title'  => 'Later',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			)
		);
		$this->assertSame( 0, ( new JobStore() )->active_job_id( $post_id, 'fr' ), 'Future (scheduled) posts should not trigger yet.' );
		wp_publish_post( $post_id );
		$this->assertNotSame( 0, ( new JobStore() )->active_job_id( $post_id, 'fr' ) );
	}

	/**
	 * Unpublishing cancels queued work.
	 *
	 * @return void
	 */
	public function test_unpublish_cancels() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Hello',
			)
		);
		$this->assertNotSame( 0, ( new JobStore() )->active_job_id( $post_id, 'fr' ) );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 0, ( new JobStore() )->active_job_id( $post_id, 'fr' ), 'Queued jobs should be cancelled on unpublish.' );
	}

	/**
	 * The worker commits the mock translation end to end.
	 *
	 * @return void
	 */
	public function test_worker_commits_translation() {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Hello world',
			)
		);
		( new Worker() )->run_batch( 10 );
		$saved = TranslationStore::get( $post_id );
		$this->assertArrayHasKey( 'fr', $saved );
		$this->assertStringContainsString( '[fr]', $saved['fr']['title'] );
		$this->assertFalse( TranslationStore::locale_state( $post_id, 'fr' )['manual'] );
	}
}
