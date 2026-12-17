<?php
/**
 * Activation and deactivation handlers.
 *
 * @package HeadlessTranslations
 */

namespace HLT;

use HLT\IO\OperationsTable;
use HLT\Migrations\Migrator;
use HLT\Queue\JobsTable;

defined( 'ABSPATH' ) || exit;

/**
 * Lifecycle hooks.
 *
 * Activation prepares storage; deactivation stops scheduled work but never
 * deletes translations or settings. Data removal happens only on uninstall and
 * only when the administrator has explicitly opted in.
 */
class Activation {

	/**
	 * Cron hook name for the queue worker.
	 */
	const CRON_HOOK = 'hlt_run_queue';

	/**
	 * On activation: create the queue table and run migrations.
	 *
	 * @return void
	 */
	public static function activate() {
		JobsTable::create();
		OperationsTable::create();
		( new Migrator() )->maybe_upgrade();
	}

	/**
	 * On deactivation: clear scheduled queue runs. No data is deleted.
	 *
	 * @return void
	 */
	public static function deactivate() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		while ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
			$timestamp = wp_next_scheduled( self::CRON_HOOK );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
