<?php
/**
 * Private, non-public storage for export/import package files.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Manages a private directory under uploads for package files.
 *
 * The directory is protected from direct web access (a deny-all .htaccess and
 * an empty index.php), and file names are not guessable. Package files are only
 * ever served through the authenticated REST download endpoint, never by URL.
 */
class Paths {

	/**
	 * Base directory name under the uploads folder.
	 */
	const DIR = 'hlt-packages';

	/**
	 * The absolute base directory, creating and protecting it on first use.
	 *
	 * @return string|WP_Error Absolute path with trailing slash, or an error.
	 */
	public static function base_dir() {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'hlt_io_uploads', (string) $uploads['error'] );
		}
		$base = trailingslashit( $uploads['basedir'] ) . self::DIR;

		if ( ! wp_mkdir_p( $base ) ) {
			return new WP_Error( 'hlt_io_mkdir', __( 'Could not create the package storage directory.', 'headless-translations' ) );
		}

		self::protect( $base );
		return trailingslashit( $base );
	}

	/**
	 * The absolute directory for one package, creating it if needed.
	 *
	 * @param string $package_id Package identifier (used as a subfolder).
	 * @return string|WP_Error Absolute path with trailing slash, or an error.
	 */
	public static function package_dir( $package_id ) {
		$base = self::base_dir();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$slug = self::safe_slug( $package_id );
		if ( '' === $slug ) {
			return new WP_Error( 'hlt_io_badid', __( 'Invalid package identifier.', 'headless-translations' ) );
		}
		$dir = $base . $slug;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'hlt_io_mkdir', __( 'Could not create the package directory.', 'headless-translations' ) );
		}
		return trailingslashit( $dir );
	}

	/**
	 * Resolve a file inside a package directory, refusing traversal.
	 *
	 * @param string $package_id Package identifier.
	 * @param string $name       File name (no directory separators).
	 * @return string|WP_Error Absolute path, or an error.
	 */
	public static function file( $package_id, $name ) {
		$dir = self::package_dir( $package_id );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$base = basename( (string) $name );
		if ( '' === $base || $base !== (string) $name || false !== strpos( (string) $name, '..' ) ) {
			return new WP_Error( 'hlt_io_badname', __( 'Invalid file name.', 'headless-translations' ) );
		}
		return $dir . $base;
	}

	/**
	 * Recursively delete a package directory and its contents.
	 *
	 * @param string $package_id Package identifier.
	 * @return void
	 */
	public static function delete_package( $package_id ) {
		$dir = self::package_dir( $package_id );
		if ( is_wp_error( $dir ) ) {
			return;
		}
		self::rmdir_recursive( untrailingslashit( $dir ) );
	}

	/**
	 * A filesystem-safe slug derived from an identifier.
	 *
	 * @param string $id Identifier.
	 * @return string
	 */
	private static function safe_slug( $id ) {
		$id = (string) $id;
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $id );
	}

	/**
	 * Write the deny-all guards into a directory (idempotent).
	 *
	 * @param string $dir Absolute directory.
	 * @return void
	 */
	private static function protect( $dir ) {
		$dir = trailingslashit( $dir );

		$htaccess = $dir . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "# Deny all direct web access to translation packages.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";
			self::put( $htaccess, $rules );
		}

		$index = $dir . 'index.php';
		if ( ! file_exists( $index ) ) {
			self::put( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Write a file via the filesystem API, falling back to file_put_contents.
	 *
	 * @param string $path     Absolute path.
	 * @param string $contents File contents.
	 * @return void
	 */
	private static function put( $path, $contents ) {
		global $wp_filesystem;
		if ( function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( WP_Filesystem() && $wp_filesystem ) {
				$wp_filesystem->put_contents( $path, $contents, FS_CHMOD_FILE );
				return;
			}
		}
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Recursively remove a directory tree.
	 *
	 * @param string $dir Absolute directory.
	 * @return void
	 */
	private static function rmdir_recursive( $dir ) {
		if ( ! is_dir( $dir ) ) {
			if ( is_file( $dir ) ) {
				wp_delete_file( $dir );
			}
			return;
		}
		$entries = scandir( $dir );
		foreach ( (array) $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				self::rmdir_recursive( $path );
			} else {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
		@rmdir( $dir ); // Best-effort: fails harmlessly if the directory is not empty.
	}
}
