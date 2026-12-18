<?php
/**
 * WP-Cron scheduling for the queue worker.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a recurring worker event scheduled and runs the worker when it fires.
 *
 * WP-Cron only fires on site traffic, so on low-traffic or headless installs a
 * real system cron hitting wp-cron.php, or the bundled WP-CLI command, should
 * drive the queue instead. This is documented for administrators.
 */
class Scheduler {

	/**
	 * Cron hook name (shared with Activation).
	 */
	const HOOK = 'hlt_run_queue';

	/**
	 * Recurring schedule slug.
	 */
	const SCHEDULE = 'hlt_minute';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		// A one-minute heartbeat is intentional for a job queue; WP-Cron still only
		// fires on traffic, and low-traffic sites are told to use system cron/WP-CLI.
		add_filter( 'cron_schedules', array( $this, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Add a one-minute schedule.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public function add_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 60,
				'display'  => __( 'Every minute (Headless Translations)', 'headless-translations' ),
			);
		}
		return $schedules;
	}

	/**
	 * Ensure the recurring event exists.
	 *
	 * @return void
	 */
	public function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Run the translation worker, then advance any export/import operations.
	 *
	 * The export/import operations use their own store and files; running them
	 * on the same heartbeat avoids a second cron schedule while keeping the
	 * translation queue itself untouched.
	 *
	 * @return void
	 */
	public function run() {
		( new Worker() )->run_batch( self::per_run(), 20 );
		if ( class_exists( '\HLT\IO\Worker' ) ) {
			( new \HLT\IO\Worker() )->run( (int) apply_filters( 'hlt_io_ticks_per_run', 20 ) );
			\HLT\IO\Retention::maybe_cleanup();
		}
	}

	/**
	 * Jobs to process per run: the configured value (bounded), still overridable
	 * by the hlt_batch_per_run filter.
	 *
	 * @return int
	 */
	public static function per_run() {
		$per = (int) get_option( 'hlt_batch_per_run', 10 );
		if ( $per < 1 ) {
			$per = 10;
		}
		if ( $per > 200 ) {
			$per = 200;
		}
		return (int) apply_filters( 'hlt_batch_per_run', $per );
	}

	/**
	 * Schedule a near-immediate run (after enqueueing work).
	 *
	 * @return void
	 */
	public static function schedule_soon() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}
	}
}
