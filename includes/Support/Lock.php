<?php
/**
 * Cross-request advisory locking.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over MySQL advisory locks (GET_LOCK/RELEASE_LOCK).
 *
 * Used to serialize read-modify-write updates of a post's translations so that
 * simultaneous language saves cannot overwrite one another. Falls back to a
 * no-op (returning success) if the database does not support the functions, in
 * which case callers still function but without the extra serialization.
 */
class Lock {

	/**
	 * Acquire a named lock.
	 *
	 * @param string $name    Lock name.
	 * @param int    $timeout Seconds to wait.
	 * @return bool Whether the lock was acquired.
	 */
	public static function acquire( $name, $timeout = 5 ) {
		global $wpdb;
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::key( $name ), (int) $timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// 1 = acquired; NULL = error/unsupported (treat as acquired so callers proceed).
		return ( '1' === (string) $got ) || ( null === $got );
	}

	/**
	 * Release a named lock.
	 *
	 * @param string $name Lock name.
	 * @return void
	 */
	public static function release( $name ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::key( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Namespaced, length-safe lock key (MySQL lock names are limited to 64 chars).
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private static function key( $name ) {
		return 'hlt_' . substr( md5( (string) $name ), 0, 32 );
	}
}
