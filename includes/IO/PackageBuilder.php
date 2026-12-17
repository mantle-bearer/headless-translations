<?php
/**
 * Builds export package files from a resolved selection, incrementally.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use HLT\Storage\TranslationStore;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Turns source objects into per-target-language package files and records an
 * authoritative per-item snapshot.
 *
 * Items are appended one per line to a per-locale NDJSON fragment as they are
 * processed, so a large export is produced across several worker ticks without
 * ever holding the whole archive in one request. On finalisation the fragments
 * are streamed into the final package JSON file(s), split by a text-volume
 * budget so no single file is unbounded, with each item's segments kept
 * together (an unusually large single item is split into ordered parts).
 */
class PackageBuilder {

	/**
	 * Default per-file source-character budget before splitting.
	 */
	const DEFAULT_CHAR_BUDGET = 40000;

	/**
	 * The per-file character budget (filterable workload safeguard).
	 *
	 * @return int
	 */
	public static function char_budget() {
		$budget = (int) apply_filters( 'hlt_package_char_budget', self::DEFAULT_CHAR_BUDGET );
		return $budget > 0 ? $budget : self::DEFAULT_CHAR_BUDGET;
	}

	/**
	 * Build the package body for one source object (translations left null).
	 *
	 * @param WP_Post $post    Source post.
	 * @param string  $item_id Item id unique in the package.
	 * @param array   $options translate_alt (bool), acf_keys (string[]|null).
	 * @return array{item:array,snapshot:array}
	 */
	public static function build_item( WP_Post $post, $item_id, array $options = array() ) {
		$ctx      = ExtractionContext::for_post( $post, $options );
		$segments = $ctx->segments();
		$contexts = $ctx->pipeline()->contexts();

		$seg_out = array();
		foreach ( $segments as $id => $source ) {
			$seg_out[ $id ] = array(
				'source'      => (string) $source,
				'context'     => isset( $contexts[ $id ] ) ? (string) $contexts[ $id ] : 'content',
				'translation' => null,
			);
		}

		$item = array(
			'item_id'            => (string) $item_id,
			'object_type'        => (string) $post->post_type,
			'object_id'          => (int) $post->ID,
			'source_fingerprint' => $ctx->fingerprint(),
			'base_version'       => 0, // Filled per target locale by the caller.
			'fields'             => $ctx->fields(),
			'segments'           => $seg_out,
		);

		$snapshot = array(
			'object_type'        => (string) $post->post_type,
			'object_id'          => (int) $post->ID,
			'fingerprint'        => $ctx->fingerprint(),
			'extraction_version' => HLT_EXTRACTION_VERSION,
			'translate_alt'      => isset( $options['translate_alt'] ) ? (bool) $options['translate_alt'] : (bool) get_option( 'hlt_translate_alt', false ),
			'acf_keys'           => array_key_exists( 'acf_keys', $options ) ? $options['acf_keys'] : null,
			'fields'             => $ctx->fields(),
			'segments'           => $segments, // Authoritative masked source, id => masked text.
			'approx_chars'       => $ctx->approx_chars(),
			'unsupported'        => $ctx->unsupported(),
		);

		return array(
			'item'     => $item,
			'snapshot' => $snapshot,
		);
	}

	/**
	 * Append one item to a target locale's NDJSON fragment.
	 *
	 * @param string $package_id Package id.
	 * @param string $locale     Target locale.
	 * @param array  $item       Item body (with its per-locale base_version set).
	 * @return true|\WP_Error
	 */
	public static function append_item( $package_id, $locale, array $item ) {
		$path = Paths::file( $package_id, self::fragment_name( $locale ) );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$line = wp_json_encode( $item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		// Append-only write; crash-safe and trivially resumable.
		$ok = file_put_contents( $path, $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $ok ) {
			return new \WP_Error( 'hlt_io_write', __( 'Could not write the package fragment.', 'headless-translations' ) );
		}
		return true;
	}

	/**
	 * Finalise one target locale: stream its fragment into final package file(s).
	 *
	 * @param string $package_id Package id.
	 * @param string $locale     Target locale.
	 * @param array  $envelope   format_version, package_id, origin, exported_at,
	 *                           source_locale, target_locale, extraction_version.
	 * @return array|\WP_Error List of written file names, or an error.
	 */
	public static function finalize_locale( $package_id, $locale, array $envelope ) {
		$fragment = Paths::file( $package_id, self::fragment_name( $locale ) );
		if ( is_wp_error( $fragment ) ) {
			return $fragment;
		}
		if ( ! file_exists( $fragment ) ) {
			return array();
		}

		$budget = self::char_budget();
		$handle = fopen( $fragment, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return new \WP_Error( 'hlt_io_read', __( 'Could not read the package fragment.', 'headless-translations' ) );
		}

		$files = array();
		$part  = array();
		$chars = 0;

		$flush = function ( $items, $idx, $parts ) use ( $package_id, $locale, $envelope, &$files ) {
			$body          = $envelope;
			$body['items'] = array_values( $items );
			if ( $parts > 1 ) {
				$body['part']  = $idx;
				$body['parts'] = $parts;
			}
			$name   = self::locale_file_name( $locale, $idx, $parts );
			$target = Paths::file( $package_id, $name );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			$json = wp_json_encode( $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$ok   = file_put_contents( $target, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === $ok ) {
				return new \WP_Error( 'hlt_io_write', __( 'Could not write the package file.', 'headless-translations' ) );
			}
			$files[] = $name;
			return true;
		};

		// Collect parts, splitting by budget while keeping each item whole.
		$parts_buffer = array();
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$item = json_decode( $line, true );
			if ( ! is_array( $item ) ) {
				continue;
			}
			$size = self::item_chars( $item );
			if ( $part && ( $chars + $size ) > $budget ) {
				$parts_buffer[] = $part;
				$part           = array();
				$chars          = 0;
			}
			$part[] = $item;
			$chars += $size;
		}
		if ( $part ) {
			$parts_buffer[] = $part;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$parts_count = count( $parts_buffer );
		$parts_count = $parts_count < 1 ? 1 : $parts_count;

		foreach ( $parts_buffer as $i => $items ) {
			$result = $flush( $items, $i + 1, $parts_count );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		// The fragment is no longer needed once final files exist.
		wp_delete_file( $fragment );

		return $files;
	}

	/**
	 * Write the shared instructions and schema files for a package.
	 *
	 * @param string   $package_id    Package id.
	 * @param string   $source_locale Source locale.
	 * @param string[] $target_locales Target locales.
	 * @param array    $files_by_locale locale => [file names].
	 * @return void
	 */
	public static function write_support_files( $package_id, $source_locale, array $target_locales, array $files_by_locale ) {
		$schema = Paths::file( $package_id, Instructions::schema_file_name() );
		if ( ! is_wp_error( $schema ) ) {
			file_put_contents( $schema, Instructions::schema_json() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		foreach ( $target_locales as $locale ) {
			$names = isset( $files_by_locale[ $locale ] ) ? $files_by_locale[ $locale ] : array();
			$first = $names ? $names[0] : self::locale_file_name( $locale, 1, 1 );
			$doc   = Paths::file( $package_id, 'INSTRUCTIONS-' . self::safe( $locale ) . '.md' );
			if ( ! is_wp_error( $doc ) ) {
				file_put_contents( $doc, Instructions::build( $source_locale, $locale, $first ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * The per-locale NDJSON fragment file name.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	public static function fragment_name( $locale ) {
		return '_fragment-' . self::safe( $locale ) . '.ndjson';
	}

	/**
	 * The final package file name for a locale/part.
	 *
	 * @param string $locale Locale.
	 * @param int    $part   1-based part index.
	 * @param int    $parts  Total parts.
	 * @return string
	 */
	public static function locale_file_name( $locale, $part = 1, $parts = 1 ) {
		$slug = self::safe( $locale );
		if ( $parts > 1 ) {
			return $slug . '.part' . (int) $part . '.json';
		}
		return $slug . '.json';
	}

	/**
	 * Resolve the per-locale base version for an object at export time.
	 *
	 * @param int    $post_id Post id.
	 * @param string $locale  Target locale.
	 * @return int
	 */
	public static function base_version( $post_id, $locale ) {
		return (int) TranslationStore::locale_version( (int) $post_id, (string) $locale );
	}

	/**
	 * Approximate character size of one item's source text.
	 *
	 * @param array $item Item body.
	 * @return int
	 */
	private static function item_chars( array $item ) {
		$total = 0;
		if ( isset( $item['segments'] ) && is_array( $item['segments'] ) ) {
			foreach ( $item['segments'] as $seg ) {
				$source = isset( $seg['source'] ) ? (string) $seg['source'] : '';
				$total += function_exists( 'mb_strlen' ) ? mb_strlen( $source ) : strlen( $source );
			}
		}
		return $total;
	}

	/**
	 * A filesystem-safe slug for a locale code.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	private static function safe( $locale ) {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $locale );
	}
}
