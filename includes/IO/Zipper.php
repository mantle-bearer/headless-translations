<?php
/**
 * Safe ZIP bundling (for download) and safe ZIP intake (for upload).
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Creates per-language download bundles and extracts uploaded ZIP archives.
 *
 * Intake never writes archive entries to disk: each JSON entry is read into
 * memory (behind a length cap) and handed to the package reader. Even so, entry
 * names are rejected if they are absolute, contain a traversal segment or a
 * backslash/NUL, or mark a symlink, and the archive as a whole is bounded by an
 * entry count, a total uncompressed size, and a per-entry compression ratio so a
 * decompression bomb cannot exhaust memory.
 */
class Zipper {

	/**
	 * Default maximum number of entries accepted in an uploaded archive.
	 */
	const DEFAULT_MAX_ENTRIES = 500;

	/**
	 * Default maximum total uncompressed bytes accepted from an archive.
	 */
	const DEFAULT_MAX_TOTAL_BYTES = 134217728; // 128 MiB.

	/**
	 * Default maximum per-entry uncompressed:compressed ratio before an entry
	 * larger than a megabyte is treated as a decompression bomb.
	 */
	const DEFAULT_MAX_RATIO = 200;

	/**
	 * Maximum entries accepted (filterable workload safeguard).
	 *
	 * @return int
	 */
	public static function max_entries() {
		$max = (int) apply_filters( 'hlt_import_zip_max_entries', self::DEFAULT_MAX_ENTRIES );
		return $max > 0 ? $max : self::DEFAULT_MAX_ENTRIES;
	}

	/**
	 * Maximum total uncompressed bytes accepted (filterable).
	 *
	 * @return int
	 */
	public static function max_total_bytes() {
		$max = (int) apply_filters( 'hlt_import_zip_max_total_bytes', self::DEFAULT_MAX_TOTAL_BYTES );
		return $max > 0 ? $max : self::DEFAULT_MAX_TOTAL_BYTES;
	}

	/**
	 * Maximum per-entry compression ratio accepted (filterable).
	 *
	 * @return int
	 */
	public static function max_ratio() {
		$max = (int) apply_filters( 'hlt_import_zip_max_ratio', self::DEFAULT_MAX_RATIO );
		return $max > 0 ? $max : self::DEFAULT_MAX_RATIO;
	}

	/**
	 * Whether the bytes or file name look like a ZIP archive.
	 *
	 * @param string $raw       Leading bytes of the file.
	 * @param string $file_name File name.
	 * @return bool
	 */
	public static function looks_like_zip( $raw, $file_name ) {
		if ( 0 === strncmp( $raw, "PK\x03\x04", 4 ) || 0 === strncmp( $raw, "PK\x05\x06", 4 ) ) {
			return true;
		}
		return (bool) preg_match( '/\.zip$/i', (string) $file_name );
	}

	/**
	 * Extract the JSON package entries from an uploaded archive, in memory.
	 *
	 * Support files (INSTRUCTIONS*.md and the schema) are ignored; only *.json
	 * package files are returned. The caller parses and validates each.
	 *
	 * @param string $zip_path Absolute path to the uploaded archive.
	 * @return array|WP_Error List of array{name:string,raw:string}, or an error.
	 */
	public static function extract_json_entries( $zip_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'hlt_import_zip_unsupported', __( 'ZIP archives are not supported on this server. Upload the JSON language files instead.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$zip = new ZipArchive();
		$res = $zip->open( $zip_path, ZipArchive::CHECKCONS );
		if ( true !== $res ) {
			// Fall back to a lenient open; some valid archives fail CHECKCONS.
			$res = $zip->open( $zip_path );
		}
		if ( true !== $res ) {
			return new WP_Error( 'hlt_import_zip_invalid', __( 'The uploaded archive is not a valid ZIP file.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$count = $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive core property.
		if ( $count > self::max_entries() ) {
			$zip->close();
			return new WP_Error(
				'hlt_import_zip_entries',
				/* translators: %d: entry limit */
				sprintf( __( 'The archive has more than the allowed %d entries.', 'headless-translations' ), self::max_entries() ),
				array( 'status' => 400 )
			);
		}

		$schema_name = Instructions::schema_file_name();
		$entry_cap   = PackageReader::max_bytes();
		$total       = 0;
		$out         = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat ) {
				continue;
			}
			$name = isset( $stat['name'] ) ? (string) $stat['name'] : '';

			if ( self::unsafe_name( $name ) ) {
				$zip->close();
				return new WP_Error(
					'hlt_import_zip_entry',
					/* translators: %s: offending entry name */
					sprintf( __( 'The archive contains an unsafe entry name (%s) and was rejected.', 'headless-translations' ), $name ),
					array( 'status' => 400 )
				);
			}
			if ( self::is_symlink( $zip, $i ) ) {
				$zip->close();
				return new WP_Error(
					'hlt_import_zip_symlink',
					/* translators: %s: offending entry name */
					sprintf( __( 'The archive contains a symbolic link (%s) and was rejected.', 'headless-translations' ), $name ),
					array( 'status' => 400 )
				);
			}

			// Directories and non-JSON support files are skipped, not errors.
			if ( '/' === substr( $name, -1 ) ) {
				continue;
			}
			$base = basename( $name );
			if ( $base === $schema_name || preg_match( '/^INSTRUCTIONS.*\.md$/i', $base ) || preg_match( '/\.schema\.json$/i', $base ) ) {
				continue;
			}
			if ( ! preg_match( '/\.json$/i', $base ) ) {
				continue;
			}

			$usize = isset( $stat['size'] ) ? (int) $stat['size'] : 0;
			$csize = isset( $stat['comp_size'] ) ? (int) $stat['comp_size'] : 0;

			$total += $usize;
			if ( $total > self::max_total_bytes() ) {
				$zip->close();
				return new WP_Error(
					'hlt_import_zip_bomb',
					/* translators: %s: human-readable size limit */
					sprintf( __( 'The archive expands to more than the %s limit.', 'headless-translations' ), size_format( self::max_total_bytes() ) ),
					array( 'status' => 400 )
				);
			}
			if ( $usize > $entry_cap ) {
				$zip->close();
				return new WP_Error(
					'hlt_import_zip_entry_large',
					/* translators: 1: entry name, 2: human-readable size limit */
					sprintf( __( 'Archive entry %1$s is larger than the %2$s limit.', 'headless-translations' ), $base, size_format( $entry_cap ) ),
					array( 'status' => 400 )
				);
			}
			if ( $csize > 0 && $usize > 1048576 && ( $usize / $csize ) > self::max_ratio() ) {
				$zip->close();
				return new WP_Error(
					'hlt_import_zip_bomb',
					__( 'An archive entry has an abnormal compression ratio and was rejected.', 'headless-translations' ),
					array( 'status' => 400 )
				);
			}

			$raw = $zip->getFromIndex( $i, $entry_cap + 1 );
			if ( false === $raw ) {
				$zip->close();
				return new WP_Error(
					'hlt_import_zip_read',
					/* translators: %s: entry name */
					sprintf( __( 'Could not read archive entry %s.', 'headless-translations' ), $base ),
					array( 'status' => 400 )
				);
			}
			if ( strlen( $raw ) > $entry_cap ) {
				$zip->close();
				return new WP_Error(
					'hlt_import_zip_entry_large',
					/* translators: 1: entry name, 2: human-readable size limit */
					sprintf( __( 'Archive entry %1$s is larger than the %2$s limit.', 'headless-translations' ), $base, size_format( $entry_cap ) ),
					array( 'status' => 400 )
				);
			}

			$out[] = array(
				'name' => $base,
				'raw'  => $raw,
			);
		}

		$zip->close();

		if ( ! $out ) {
			return new WP_Error( 'hlt_import_zip_empty', __( 'The archive contains no JSON language files.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		return $out;
	}

	/**
	 * Build a download bundle (ZIP) from named files in a package directory.
	 *
	 * @param string   $package_id Package id.
	 * @param string[] $file_names File names within the package dir to include.
	 * @param string   $prefix     Temp file name prefix.
	 * @return string|WP_Error Absolute path to a temporary ZIP, or an error.
	 */
	public static function create_bundle( $package_id, array $file_names, $prefix = 'hlt-bundle' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'hlt_io_zip_unsupported', __( 'ZIP archives are not supported on this server.', 'headless-translations' ), array( 'status' => 501 ) );
		}

		$tmp = wp_tempnam( $prefix );
		if ( ! $tmp ) {
			return new WP_Error( 'hlt_io_zip_temp', __( 'Could not create a temporary archive.', 'headless-translations' ), array( 'status' => 500 ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'hlt_io_zip_open', __( 'Could not create the archive.', 'headless-translations' ), array( 'status' => 500 ) );
		}

		$added = 0;
		foreach ( array_unique( $file_names ) as $name ) {
			$path = Paths::file( $package_id, (string) $name );
			if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
				continue;
			}
			if ( $zip->addFile( $path, basename( (string) $name ) ) ) {
				++$added;
			}
		}

		$zip->close();

		if ( ! $added ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'hlt_io_zip_empty', __( 'No files were available to bundle.', 'headless-translations' ), array( 'status' => 404 ) );
		}

		return $tmp;
	}

	/**
	 * Whether an archive entry name is unsafe (absolute, traversal, NUL/backslash).
	 *
	 * @param string $name Entry name.
	 * @return bool
	 */
	private static function unsafe_name( $name ) {
		if ( '' === $name ) {
			return true;
		}
		if ( false !== strpos( $name, "\0" ) || false !== strpos( $name, '\\' ) ) {
			return true;
		}
		if ( '/' === substr( $name, 0, 1 ) ) {
			return true;
		}
		if ( preg_match( '/^[A-Za-z]:/', $name ) ) {
			return true;
		}
		foreach ( explode( '/', $name ) as $segment ) {
			if ( '..' === $segment ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an archive entry is a Unix symbolic link.
	 *
	 * @param ZipArchive $zip   Open archive.
	 * @param int        $index Entry index.
	 * @return bool
	 */
	private static function is_symlink( ZipArchive $zip, $index ) {
		$opsys = 0;
		$attr  = 0;
		if ( ! $zip->getExternalAttributesIndex( $index, $opsys, $attr ) ) {
			return false;
		}
		if ( ZipArchive::OPSYS_UNIX !== $opsys ) {
			return false;
		}
		$mode = ( $attr >> 16 ) & 0xF000;
		return 0xA000 === $mode; // S_IFLNK.
	}
}
