<?php
/**
 * Durable queue tests (dedup, atomic claim, reclaim, cancel, retry).
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Queue\JobsTable;
use HLT\Queue\JobStore;

/**
 * Exercises the hlt_jobs table lifecycle against the real database.
 */
class QueueTest extends \WP_UnitTestCase {

	/**
	 * Job store.
	 *
	 * @var JobStore
	 */
	private $store;

	/**
	 * Ensure the table exists and is empty before each test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		JobsTable::create();
		global $wpdb;
		$table = JobsTable::name();
		$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore
		$this->store = new JobStore();
	}

	/**
	 * Only one active job exists per post+locale.
	 *
	 * @return void
	 */
	public function test_dedup_active_jobs() {
		$a = $this->store->enqueue( 5, 'fr', array( 'payload' => array( 'base_version' => 0 ) ) );
		$b = $this->store->enqueue( 5, 'fr', array( 'payload' => array( 'base_version' => 0 ) ) );
		$this->assertTrue( $a['created'] );
		$this->assertFalse( $b['created'], 'Second enqueue for same pair must not create a duplicate.' );
		$this->assertSame( $a['id'], $b['id'] );
	}

	/**
	 * Claiming is atomic and yields one job at a time.
	 *
	 * @return void
	 */
	public function test_claim_single() {
		$this->store->enqueue( 1, 'fr' );
		$this->store->enqueue( 2, 'fr' );
		$first = $this->store->claim( 300 );
		$this->assertNotNull( $first );
		$this->assertSame( JobStore::STATUS_CLAIMED, $first->status );
		$second = $this->store->claim( 300 );
		$this->assertNotNull( $second );
		$this->assertNotSame( $first->id, $second->id );
		$this->assertNull( $this->store->claim( 300 ), 'No more pending jobs should remain.' );
	}

	/**
	 * Expired leases are reclaimed to pending.
	 *
	 * @return void
	 */
	public function test_reclaim_stalled() {
		$this->store->enqueue( 3, 'fr' );
		$job = $this->store->claim( 300 );
		global $wpdb;
		$table = JobsTable::name();
		$past  = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET lease_expires = %s WHERE id = %d", $past, $job->id ) ); // phpcs:ignore
		$this->assertSame( 1, $this->store->reclaim_stalled( 5 ) );
		$this->assertNotNull( $this->store->claim( 300 ), 'Reclaimed job should be claimable again.' );
	}

	/**
	 * Cancelling clears the dedup key so the pair can be queued again.
	 *
	 * @return void
	 */
	public function test_cancel_then_requeue() {
		$a = $this->store->enqueue( 7, 'fr' );
		$this->assertTrue( $this->store->cancel( $a['id'] ) );
		$b = $this->store->enqueue( 7, 'fr' );
		$this->assertTrue( $b['created'], 'After cancel, the pair can be queued again.' );
	}

	/**
	 * A retryable failure reschedules with a future retry_after; terminal fails.
	 *
	 * @return void
	 */
	public function test_fail_retry_then_terminal() {
		$this->store->enqueue( 9, 'fr' );
		$job = $this->store->claim( 300 );
		$this->store->fail( $job, 'rate', true, 0, 5 );
		$row = $this->store->get( $job->id );
		$this->assertSame( JobStore::STATUS_PENDING, $row->status );
		$this->assertNotNull( $row->retry_after );

		// Exhaust attempts -> terminal failure, dedup cleared.
		$job2 = (object) array(
			'id'       => $job->id,
			'attempts' => 5,
		);
		$this->store->fail( $job2, 'still failing', true, 0, 5 );
		$row = $this->store->get( $job->id );
		$this->assertSame( JobStore::STATUS_FAILED, $row->status );
		$this->assertNull( $row->dedup_key );
	}
}
