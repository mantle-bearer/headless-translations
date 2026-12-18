<?php
/**
 * Uninstall handler.
 *
 * Nothing is deleted unless the administrator explicitly opted in beforehand
 * (the hlt_delete_data_on_uninstall setting). This protects stored translations
 * and configuration from accidental loss on an uninstall/reinstall.
 *
 * @package HeadlessTranslations
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! get_option( 'hlt_delete_data_on_uninstall' ) ) {
	// Default: keep everything (translations, state, settings).
	return;
}

global $wpdb;

// Plugin options, including provider configuration and secrets.
$options = array(
	'hlt_locales',
	'hlt_api_url',
	'hlt_api_key',
	'hlt_model',
	'hlt_source_locale',
	'hlt_connections',
	'hlt_connection_secrets',
	'hlt_default_connection',
	'hlt_db_version',
	'hlt_jobs_schema',
	'hlt_io_schema',
	'hlt_install_id',
	'hlt_queue_paused',
	'hlt_batch_per_run',
	'hlt_fallbacks',
	'hlt_translate_alt',
	'hlt_show_manual_fields',
	'hlt_auto_enabled',
	'hlt_auto_post_types',
	'hlt_auto_locales',
	'hlt_auto_connection',
	'hlt_auto_retranslate',
	'hlt_auto_protect_manual',
	'hlt_batch_limit',
	'hlt_auto_terms',
	'hlt_acf_fields',
	'hlt_acf_public',
	'hlt_delete_data_on_uninstall',
);
foreach ( $options as $option ) {
	delete_option( $option );
}

// Stored translations and their state.
delete_post_meta_by_key( '_hlt_translations' );
delete_post_meta_by_key( '_hlt_meta' );

// The job queue table.
$table = $wpdb->prefix . 'hlt_jobs';
$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// The export/import operations table.
$io_table = $wpdb->prefix . 'hlt_io_operations';
$wpdb->query( "DROP TABLE IF EXISTS `{$io_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// The private package storage directory (and any abandoned packages in it).
$uploads = wp_upload_dir();
if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
	$packages_dir = trailingslashit( $uploads['basedir'] ) . 'hlt-packages';
	if ( is_dir( $packages_dir ) ) {
		$stack = array( $packages_dir );
		$dirs  = array( $packages_dir );
		while ( $stack ) {
			$current = array_pop( $stack );
			foreach ( (array) glob( $current . '/*' ) as $entry ) {
				if ( is_dir( $entry ) ) {
					$stack[] = $entry;
					$dirs[]  = $entry;
				} else {
					wp_delete_file( $entry );
				}
			}
		}
		foreach ( array_reverse( $dirs ) as $dir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
			@rmdir( $dir ); // Best-effort cleanup during uninstall.
		}
	}
}
