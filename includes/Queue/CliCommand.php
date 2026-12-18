<?php
/**
 * WP-CLI commands for the translation queue.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Provides `wp hlt run-queue` and `wp hlt status` for reliable, cron-free
 * queue processing on low-traffic or headless installs.
 */
class CliCommand {

	/**
	 * Register the command if WP-CLI is available.
	 *
	 * @return void
	 */
	public static function register() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'hlt', __CLASS__ );
		}
	}

	/**
	 * Process queued translation jobs.
	 *
	 * ## OPTIONS
	 *
	 * [--max=<n>]
	 * : Maximum number of jobs to process in this run. Default 50.
	 *
	 * [--drain]
	 * : Keep processing runnable jobs for up to five minutes (or --seconds).
	 *
	 * [--seconds=<n>]
	 * : Time budget in seconds with --drain (1–3600; default 300).
	 *
	 * ## EXAMPLES
	 *
	 *     wp hlt run-queue --max=100
	 *     wp hlt run-queue --drain --seconds=300
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 * @return void
	 */
	public function run_queue( $args, $assoc_args ) {
		$drain     = isset( $assoc_args['drain'] );
		$max       = isset( $assoc_args['max'] ) ? max( 1, (int) $assoc_args['max'] ) : ( $drain ? PHP_INT_MAX : 50 );
		$seconds   = $drain ? max( 1, min( 3600, isset( $assoc_args['seconds'] ) ? (int) $assoc_args['seconds'] : 300 ) ) : 0;
		$processed = ( new Worker() )->run_batch( $max, $seconds );
		\WP_CLI::success( sprintf( 'Processed %d job(s).', $processed ) );
	}

	/**
	 * Show queue status counts.
	 *
	 * @return void
	 */
	public function status() {
		$store   = new JobStore();
		$counts  = $store->status_counts();
		$stalled = $store->stalled_count();
		foreach ( $counts as $status => $n ) {
			\WP_CLI::line( sprintf( '%-10s %d', $status, $n ) );
		}
		\WP_CLI::line( sprintf( '%-10s %d', 'stalled', $stalled ) );
	}
}
