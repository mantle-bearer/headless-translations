<?php
/**
 * Custom table definition for the translation job queue.
 *
 * The table is created in Stage 1 (schema only); the queue logic that uses it
 * arrives in a later stage. A custom table is used deliberately: it gives
 * durable, lockable rows that an object cache cannot provide.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and names the hlt_jobs table.
 */
class JobsTable {

	/**
	 * Schema version of the jobs table. Bumped when columns change.
	 */
	const SCHEMA = 2;

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public static function name() {
		global $wpdb;
		return $wpdb->prefix . 'hlt_jobs';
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

		// dbDelta requires this specific formatting (two spaces after PRIMARY KEY, etc.).
		$sql = "CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL,
			locale varchar(20) NOT NULL,
			source_revision bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'pending',
			connection varchar(64) NOT NULL DEFAULT '',
			batch varchar(64) NOT NULL DEFAULT '',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			lease_token varchar(64) DEFAULT NULL,
			lease_expires datetime DEFAULT NULL,
			retry_after datetime DEFAULT NULL,
			dedup_key varchar(191) DEFAULT NULL,
			payload longtext NULL,
			error text NULL,
			reason varchar(32) DEFAULT NULL,
			created datetime NOT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY post_locale (post_id,locale),
			KEY batch (batch),
			UNIQUE KEY dedup_key (dedup_key)
		) $collate;";

		dbDelta( $sql );
		update_option( 'hlt_jobs_schema', self::SCHEMA, false );
	}
}
