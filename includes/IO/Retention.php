<?php
/**
 * Retention cleanup for export/import operations and their package files.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes operations (and their private package directories) once they are
 * older than a documented, filterable retention period, so abandoned packages
 * and uploads do not linger. Runs at most once a day.
 */
class Retention {

	/**
	 * Default retention period in days.
	 */
	const DEFAULT_DAYS = 7;

	/**
	 * Transient that throttles cleanup to once a day.
	 */
	const THROTTLE = 'hlt_io_retention_ran';

	/**
	 * The retention period in days (filterable).
	 *
	 * @return int
	 */
	public static function days() {
		$days = (int) apply_filters( 'hlt_io_retention_days', self::DEFAULT_DAYS );
		return $days > 0 ? $days : self::DEFAULT_DAYS;
	}

	/**
	 * Run cleanup at most once per day.
	 *
	 * @return void
	 */
	public static function maybe_cleanup() {
		if ( get_transient( self::THROTTLE ) ) {
			return;
		}
		set_transient( self::THROTTLE, 1, DAY_IN_SECONDS );
		self::cleanup();
	}

	/**
	 * Delete expired operations and their files now.
	 *
	 * @return int Number of operations removed.
	 */
	public static function cleanup() {
		$store   = new OperationStore();
		$expired = $store->expired( self::days() );
		$removed = 0;
		foreach ( $expired as $op ) {
			if ( ! empty( $op->package_id ) ) {
				Paths::delete_package( (string) $op->package_id );
			}
			$store->delete( (int) $op->id );
			++$removed;
		}
		return $removed;
	}
}
