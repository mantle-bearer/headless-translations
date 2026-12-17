<?php
/**
 * Custom table for export/import operations.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and names the hlt_io_operations table.
 *
 * A separate table from the translation job queue (hlt_jobs): export/import
 * operations have their own lifecycle and must never collide with the
 * per-(post,locale) de-duplication the translation queue relies on.
 */
class OperationsTable {

	/**
	 * Schema version of the operations table. Bumped when columns change.
	 */
	const SCHEMA = 1;

	/**
	 * Option that records the applied operations-table schema version.
	 */
	const OPTION = 'hlt_io_schema';

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public static function name() {
		global $wpdb;
		return $wpdb->prefix . 'hlt_io_operations';
	}

	/**
	 * Create or upgrade the table via dbDelta.
	 *
	 * @return void
	 */
	public static function create() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::name();
		$collate = $wpdb->get_charset_collate();

		// dbDelta requires this specific formatting (two spaces after PRIMARY KEY).
		$sql = "CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(10) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			package_id varchar(64) NOT NULL DEFAULT '',
			origin varchar(64) NOT NULL DEFAULT '',
			lease_token varchar(64) DEFAULT NULL,
			lease_expires datetime DEFAULT NULL,
			payload longtext NULL,
			manifest longtext NULL,
			error text NULL,
			created datetime NOT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY type_status (type,status),
			KEY package_id (package_id),
			KEY user_id (user_id)
		) $collate;";

		dbDelta( $sql );
		update_option( self::OPTION, self::SCHEMA, false );
	}
}
