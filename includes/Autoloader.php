<?php
/**
 * Minimal PSR-4 style autoloader for the HLT\ namespace.
 *
 * Keeps the plugin free of any runtime Composer dependency: classes under
 * `HLT\Foo\Bar` load from `includes/Foo/Bar.php`.
 *
 * @package HeadlessTranslations
 */

namespace HLT;

defined( 'ABSPATH' ) || exit;

/**
 * Registers an SPL autoloader mapping the HLT\ namespace to includes/.
 */
class Autoloader {

	/**
	 * Register the autoloader.
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class in the HLT\ namespace.
	 *
	 * @param string $class_name Fully-qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		$prefix = 'HLT\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$path     = HLT_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
