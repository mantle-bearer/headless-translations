<?php
/**
 * PHPUnit bootstrap for the WordPress integration test suite.
 *
 * Requires the WordPress PHPUnit test library. Point WP_TESTS_DIR at it (the
 * install-wp-tests.sh script sets this up), then run `composer test`.
 *
 * @package HeadlessTranslations
 */

$hlt_polyfills = dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
if ( is_readable( $hlt_polyfills ) ) {
	require_once $hlt_polyfills;
}

$hlt_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $hlt_tests_dir ) {
	$hlt_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! is_readable( $hlt_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "Could not find the WordPress test library at {$hlt_tests_dir}.\n" );
	fwrite( STDERR, "Set WP_TESTS_DIR or run bin/install-wp-tests.sh first.\n" );
	exit( 1 );
}

require_once $hlt_tests_dir . '/includes/functions.php';

/**
 * Load the plugin and a mock provider into the test WordPress instance.
 */
tests_add_filter(
	'muplugins_loaded',
	function () {
		require dirname( __DIR__ ) . '/headless-translations.php';
		require __DIR__ . '/fixtures/MockProvider.php';
		require __DIR__ . '/fixtures/Helpers.php';
	}
);

require $hlt_tests_dir . '/includes/bootstrap.php';
