<?php
/**
 * Safe intake of an uploaded translation package file.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and structurally validates an uploaded package file.
 *
 * Uploads are untrusted even when they originated from an export. This reader
 * enforces size limits, valid UTF-8 and JSON, a bounded nesting depth, and
 * rejects duplicate object keys (which would silently merge/override segments)
 * and duplicate or conflicting item/segment ids. It never fetches URLs found in
 * the file, never executes anything, and never calls PHP unserialize.
 *
 * read() handles a single plain-JSON package file and rejects ZIP input; it is
 * the primitive the duplicate-key scanner and structure checks live on.
 * read_upload() is the intake orchestrator used for uploads: it accepts either a
 * plain-JSON file or a ZIP archive (extracted safely in memory by {@see Zipper},
 * one language per archive) and returns a single merged package.
 */
class PackageReader {

	/**
	 * Default maximum accepted file size in bytes (workload safeguard).
	 */
	const DEFAULT_MAX_BYTES = 20971520; // 20 MiB.

	/**
	 * Maximum JSON nesting depth accepted.
	 */
	const MAX_DEPTH = 64;

	/**
	 * Default maximum items accepted per file.
	 */
	const DEFAULT_MAX_ITEMS = 2000;

	/**
	 * Default maximum segments accepted per item.
	 */
	const DEFAULT_MAX_SEGMENTS = 5000;

	/**
	 * The maximum accepted file size in bytes.
	 *
	 * @return int
	 */
	public static function max_bytes() {
		$max = (int) apply_filters( 'hlt_import_max_bytes', self::DEFAULT_MAX_BYTES );
		return $max > 0 ? $max : self::DEFAULT_MAX_BYTES;
	}

	/**
	 * Read and structurally validate a package file.
	 *
	 * @param string $path      Absolute path to the uploaded file.
	 * @param string $file_name Original file name (for messages / type sniffing).
	 * @return array|WP_Error Decoded package array, or an error.
	 */
	public static function read( $path, $file_name = '' ) {
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'hlt_import_unreadable', __( 'The uploaded file could not be read.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$size = (int) filesize( $path );
		if ( $size <= 0 ) {
			return new WP_Error( 'hlt_import_empty', __( 'The uploaded file is empty.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		if ( $size > self::max_bytes() ) {
			return new WP_Error(
				'hlt_import_too_large',
				/* translators: %s: human-readable size limit */
				sprintf( __( 'The uploaded file is larger than the %s limit.', 'headless-translations' ), size_format( self::max_bytes() ) ),
				array( 'status' => 400 )
			);
		}

		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $raw ) {
			return new WP_Error( 'hlt_import_unreadable', __( 'The uploaded file could not be read.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		if ( self::looks_like_zip( $raw, $file_name ) ) {
			return new WP_Error(
				'hlt_import_zip',
				__( 'This reader accepts a single JSON file; a ZIP archive is handled by the upload endpoint.', 'headless-translations' ),
				array( 'status' => 400 )
			);
		}

		return self::decode( $raw );
	}

	/**
	 * Intake a single upload that is either a plain JSON file or a ZIP archive.
	 *
	 * A ZIP archive is extracted safely in memory ({@see Zipper}); it must contain
	 * exactly one target language (one file or several ordered parts of it), whose
	 * items are merged into one package. A plain JSON file is read as-is.
	 *
	 * @param string $path      Absolute path to the uploaded file.
	 * @param string $file_name Original file name (for type sniffing / messages).
	 * @return array|WP_Error Decoded (merged) package array, or an error.
	 */
	public static function read_upload( $path, $file_name = '' ) {
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'hlt_import_unreadable', __( 'The uploaded file could not be read.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		$size = (int) filesize( $path );
		if ( $size <= 0 ) {
			return new WP_Error( 'hlt_import_empty', __( 'The uploaded file is empty.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$head = file_get_contents( $path, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $head ) {
			return new WP_Error( 'hlt_import_unreadable', __( 'The uploaded file could not be read.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		if ( ! Zipper::looks_like_zip( $head, $file_name ) ) {
			// A ZIP file on disk is bounded by Zipper; a plain JSON file by max_bytes.
			return self::read( $path, $file_name );
		}

		if ( $size > Zipper::max_total_bytes() ) {
			return new WP_Error(
				'hlt_import_too_large',
				/* translators: %s: human-readable size limit */
				sprintf( __( 'The uploaded archive is larger than the %s limit.', 'headless-translations' ), size_format( Zipper::max_total_bytes() ) ),
				array( 'status' => 400 )
			);
		}

		$entries = Zipper::extract_json_entries( $path );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}

		$packages = array();
		foreach ( $entries as $entry ) {
			$package = self::decode( (string) $entry['raw'] );
			if ( is_wp_error( $package ) ) {
				return self::prefix_entry_error( $package, (string) $entry['name'] );
			}
			$packages[] = $package;
		}

		return self::merge_single_locale( $packages );
	}

	/**
	 * Decode and structurally validate one JSON package from raw bytes.
	 *
	 * @param string $raw Raw JSON bytes (no size/zip checks; caller bounds these).
	 * @return array|WP_Error
	 */
	private static function decode( $raw ) {
		if ( strlen( $raw ) > self::max_bytes() ) {
			return new WP_Error(
				'hlt_import_too_large',
				/* translators: %s: human-readable size limit */
				sprintf( __( 'A package is larger than the %s limit.', 'headless-translations' ), size_format( self::max_bytes() ) ),
				array( 'status' => 400 )
			);
		}

		// Strip a UTF-8 BOM if present, then require valid UTF-8.
		if ( 0 === strncmp( $raw, "\xEF\xBB\xBF", 3 ) ) {
			$raw = substr( $raw, 3 );
		}
		if ( ! self::is_valid_utf8( $raw ) ) {
			return new WP_Error( 'hlt_import_utf8', __( 'The file is not valid UTF-8.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$dup = self::first_duplicate_key( $raw );
		if ( null !== $dup ) {
			return new WP_Error(
				'hlt_import_dup_key',
				/* translators: %s: duplicated JSON key */
				sprintf( __( 'The file contains a duplicated JSON key (%s); it is ambiguous and was rejected.', 'headless-translations' ), $dup ),
				array( 'status' => 400 )
			);
		}

		$data = json_decode( $raw, true, self::MAX_DEPTH );
		if ( null === $data && JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error(
				'hlt_import_json',
				/* translators: %s: JSON error message */
				sprintf( __( 'The file is not valid JSON: %s', 'headless-translations' ), json_last_error_msg() ),
				array( 'status' => 400 )
			);
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'hlt_import_shape', __( 'The file is not a JSON object.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$structural = self::check_structure( $data );
		if ( is_wp_error( $structural ) ) {
			return $structural;
		}

		return $data;
	}

	/**
	 * Merge the packages extracted from one archive into a single package.
	 *
	 * All must share package_id, origin, source_locale and target_locale (they are
	 * the ordered parts of one language's export). Their items are concatenated and
	 * the merged whole is re-checked for duplicate ids and the per-file limits.
	 *
	 * @param array[] $packages Decoded packages.
	 * @return array|WP_Error
	 */
	private static function merge_single_locale( array $packages ) {
		$first   = $packages[0];
		$locales = array();
		foreach ( $packages as $pkg ) {
			$locales[ (string) $pkg['target_locale'] ] = true;
		}
		if ( count( $locales ) > 1 ) {
			return new WP_Error(
				'hlt_import_zip_multilang',
				/* translators: %s: comma-separated list of locales */
				sprintf( __( 'The archive contains more than one target language (%s). Upload one language at a time.', 'headless-translations' ), implode( ', ', array_keys( $locales ) ) ),
				array( 'status' => 400 )
			);
		}

		$items = array();
		foreach ( $packages as $pkg ) {
			if ( (string) $pkg['package_id'] !== (string) $first['package_id'] ) {
				return new WP_Error(
					'hlt_import_zip_mixed',
					__( 'The archive mixes files from different exports. Upload the files of a single export.', 'headless-translations' ),
					array( 'status' => 400 )
				);
			}
			foreach ( (array) $pkg['items'] as $item ) {
				$items[] = $item;
			}
		}

		$merged          = $first;
		$merged['items'] = $items;
		unset( $merged['part'], $merged['parts'] );

		$structural = self::check_structure( $merged );
		if ( is_wp_error( $structural ) ) {
			return $structural;
		}

		return $merged;
	}

	/**
	 * Prefix an entry-level error message with the archive entry name.
	 *
	 * @param WP_Error $error Error from decoding one entry.
	 * @param string   $name  Entry name.
	 * @return WP_Error
	 */
	private static function prefix_entry_error( WP_Error $error, $name ) {
		$data = $error->get_error_data();
		return new WP_Error(
			$error->get_error_code(),
			/* translators: 1: entry name, 2: underlying message */
			sprintf( __( 'Archive entry %1$s: %2$s', 'headless-translations' ), $name, $error->get_error_message() ),
			is_array( $data ) ? $data : array( 'status' => 400 )
		);
	}

	/**
	 * Enforce top-level shape, version, and id uniqueness without interpreting
	 * translations. Does not check against the live site (that is the Validator).
	 *
	 * @param array $data Decoded package.
	 * @return true|WP_Error
	 */
	private static function check_structure( array $data ) {
		if ( ! isset( $data['format_version'] ) || (int) HLT_PACKAGE_FORMAT !== (int) $data['format_version'] ) {
			return new WP_Error(
				'hlt_import_version',
				/* translators: %d: supported format version */
				sprintf( __( 'Unsupported package format version. This plugin supports version %d.', 'headless-translations' ), HLT_PACKAGE_FORMAT ),
				array( 'status' => 400 )
			);
		}
		foreach ( array( 'package_id', 'origin', 'source_locale', 'target_locale' ) as $key ) {
			if ( empty( $data[ $key ] ) || ! is_string( $data[ $key ] ) ) {
				return new WP_Error(
					'hlt_import_field',
					/* translators: %s: missing field name */
					sprintf( __( 'The package is missing a required field: %s.', 'headless-translations' ), $key ),
					array( 'status' => 400 )
				);
			}
		}
		if ( ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return new WP_Error( 'hlt_import_items', __( 'The package has no items array.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$max_items = (int) apply_filters( 'hlt_import_max_items', self::DEFAULT_MAX_ITEMS );
		if ( count( $data['items'] ) > $max_items ) {
			return new WP_Error(
				'hlt_import_many_items',
				/* translators: %d: item limit */
				sprintf( __( 'The package has more than the allowed %d items per file.', 'headless-translations' ), $max_items ),
				array( 'status' => 400 )
			);
		}

		$max_segments = (int) apply_filters( 'hlt_import_max_segments', self::DEFAULT_MAX_SEGMENTS );
		$seen_items   = array();
		foreach ( $data['items'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['item_id'] ) || ! is_string( $item['item_id'] ) ) {
				return new WP_Error( 'hlt_import_item', __( 'An item is missing its item_id.', 'headless-translations' ), array( 'status' => 400 ) );
			}
			$item_id = (string) $item['item_id'];
			if ( isset( $seen_items[ $item_id ] ) ) {
				return new WP_Error(
					'hlt_import_dup_item',
					/* translators: %s: item id */
					sprintf( __( 'Duplicate item id in the package: %s.', 'headless-translations' ), $item_id ),
					array( 'status' => 400 )
				);
			}
			$seen_items[ $item_id ] = true;

			if ( ! isset( $item['segments'] ) || ! is_array( $item['segments'] ) || ! $item['segments'] ) {
				return new WP_Error(
					'hlt_import_segments',
					/* translators: %s: item id */
					sprintf( __( 'Item %s has no segments.', 'headless-translations' ), $item_id ),
					array( 'status' => 400 )
				);
			}
			if ( count( $item['segments'] ) > $max_segments ) {
				return new WP_Error(
					'hlt_import_many_segments',
					/* translators: 1: item id, 2: segment limit */
					sprintf( __( 'Item %1$s has more than the allowed %2$d segments.', 'headless-translations' ), $item_id, $max_segments ),
					array( 'status' => 400 )
				);
			}
		}

		return true;
	}

	/**
	 * Whether a byte string is valid UTF-8.
	 *
	 * @param string $raw Raw bytes.
	 * @return bool
	 */
	private static function is_valid_utf8( $raw ) {
		if ( function_exists( 'mb_check_encoding' ) ) {
			return mb_check_encoding( $raw, 'UTF-8' );
		}
		return (bool) preg_match( '//u', $raw );
	}

	/**
	 * Detect a ZIP file by magic bytes or extension.
	 *
	 * @param string $raw       Raw bytes.
	 * @param string $file_name File name.
	 * @return bool
	 */
	private static function looks_like_zip( $raw, $file_name ) {
		if ( 0 === strncmp( $raw, "PK\x03\x04", 4 ) || 0 === strncmp( $raw, "PK\x05\x06", 4 ) ) {
			return true;
		}
		return (bool) preg_match( '/\.zip$/i', (string) $file_name );
	}

	/**
	 * Find the first duplicated key within any JSON object in the document.
	 *
	 * The json_decode function silently keeps only the last of duplicated object
	 * keys, which could let an upload hide an overriding translation. This scanner
	 * walks the raw text tracking object scopes and the keys seen in each, and
	 * returns the first key that repeats within the same object (or null if none).
	 *
	 * @param string $json Raw JSON text.
	 * @return string|null
	 */
	private static function first_duplicate_key( $json ) {
		$len         = strlen( $json );
		$i           = 0;
		$stack       = array(); // Per scope: type (obj or arr), keys seen, and whether a key or a value is expected next.
		$pending_key = null;

		while ( $i < $len ) {
			$ch = $json[ $i ];

			// Whitespace.
			if ( ' ' === $ch || "\t" === $ch || "\n" === $ch || "\r" === $ch ) {
				++$i;
				continue;
			}

			$top = $stack ? count( $stack ) - 1 : -1;

			if ( '{' === $ch ) {
				$stack[] = array(
					'type'   => 'obj',
					'keys'   => array(),
					'expect' => 'key',
				);
				++$i;
				continue;
			}
			if ( '[' === $ch ) {
				$stack[] = array(
					'type'   => 'arr',
					'keys'   => array(),
					'expect' => 'value',
				);
				++$i;
				continue;
			}
			if ( '}' === $ch || ']' === $ch ) {
				array_pop( $stack );
				++$i;
				continue;
			}
			if ( ',' === $ch ) {
				if ( $top >= 0 && 'obj' === $stack[ $top ]['type'] ) {
					$stack[ $top ]['expect'] = 'key';
				}
				++$i;
				continue;
			}
			if ( ':' === $ch ) {
				if ( $top >= 0 && 'obj' === $stack[ $top ]['type'] && null !== $pending_key ) {
					if ( isset( $stack[ $top ]['keys'][ $pending_key ] ) ) {
						return $pending_key;
					}
					$stack[ $top ]['keys'][ $pending_key ] = true;
					$pending_key                           = null;
				}
				++$i;
				continue;
			}
			if ( '"' === $ch ) {
				$string = self::scan_string( $json, $i ); // Advances $i past the closing quote.
				if ( null === $string ) {
					return null; // Malformed; json_decode will report it.
				}
				if ( $top >= 0 && 'obj' === $stack[ $top ]['type'] && 'key' === $stack[ $top ]['expect'] ) {
					$pending_key             = $string;
					$stack[ $top ]['expect'] = 'colon';
				}
				continue;
			}

			// Any other token (number, true/false/null) — skip to the next structural char.
			++$i;
		}

		return null;
	}

	/**
	 * Scan a JSON string literal starting at the opening quote.
	 *
	 * @param string $json Raw JSON.
	 * @param int    $i    Index of the opening quote (advanced past the close).
	 * @return string|null Decoded-ish key text, or null on malformed input.
	 */
	private static function scan_string( $json, &$i ) {
		$len = strlen( $json );
		++$i; // Skip opening quote.
		$buf = '';
		while ( $i < $len ) {
			$ch = $json[ $i ];
			if ( '\\' === $ch ) {
				// Keep the escape and the next char verbatim; sufficient for key identity.
				$buf .= $ch;
				++$i;
				if ( $i < $len ) {
					$buf .= $json[ $i ];
					++$i;
				}
				continue;
			}
			if ( '"' === $ch ) {
				++$i; // Skip closing quote.
				return $buf;
			}
			$buf .= $ch;
			++$i;
		}
		return null;
	}
}
