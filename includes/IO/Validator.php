<?php
/**
 * Validates an uploaded package against the live site and the export snapshot.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use HLT\Rest\Permissions;
use HLT\Storage\TranslationStore;
use HLT\Support\Locales;
use HLT\Support\PostTypes;
use HLT\Support\Sanitize;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an uploaded package into per-item-language results, and prepares the
 * committable translation for records that are ready.
 *
 * Reconstruction is always done from a fresh extraction of the *live* source
 * object, never from any HTML in the upload. The only thing trusted from the
 * file is the per-segment translated value; it is placed back into the trusted
 * live structure. The authoritative export snapshot (when available) lets a
 * genuine source change be told apart from a tampered mapping. None of this
 * certifies linguistic accuracy; it is technical validation only.
 */
class Validator {

	const READY               = 'ready';
	const ALREADY             = 'already_imported';
	const WOULD_REPLACE       = 'would_replace';
	const SOURCE_CHANGED      = 'source_changed';
	const TRANSLATION_CHANGED = 'translation_changed';
	const INCOMPLETE          = 'incomplete';
	const UNSUPPORTED         = 'unsupported';
	const PERMISSION_DENIED   = 'permission_denied';
	const INVALID             = 'invalid';

	/**
	 * Evaluate every item in a package for one target language.
	 *
	 * @param array $package  Decoded package (already structurally validated).
	 * @param array $snapshot Authoritative per-object snapshot keyed by object_id.
	 * @param array $options  replace(bool), respect_manual(bool).
	 * @return array[] One rich result per item.
	 */
	public static function evaluate( array $package, array $snapshot, array $options = array() ) {
		$target = (string) $package['target_locale'];
		$out    = array();
		foreach ( $package['items'] as $item ) {
			$object_id = isset( $item['object_id'] ) ? (int) $item['object_id'] : 0;
			$snap      = isset( $snapshot[ $object_id ] ) ? $snapshot[ $object_id ] : null;
			$out[]     = self::evaluate_item( $item, $target, $snap, $options );
		}
		return $out;
	}

	/**
	 * Evaluate one item for one target language.
	 *
	 * The returned array always has: item_id, object_id, object_type,
	 * target_locale, status, message, segments_total, segments_filled. For a
	 * record that could be committed it also carries the computed row, fields,
	 * fingerprint, base_version and stored_version (used at commit; never sent
	 * to the browser verbatim).
	 *
	 * @param array      $item          Package item.
	 * @param string     $target_locale Target locale.
	 * @param array|null $snap          Authoritative snapshot for the object.
	 * @param array      $options       replace(bool), respect_manual(bool).
	 * @return array
	 */
	public static function evaluate_item( array $item, $target_locale, $snap, array $options = array() ) {
		$replace        = ! empty( $options['replace'] );
		$respect_manual = isset( $options['respect_manual'] ) ? (bool) $options['respect_manual'] : true;

		$segments        = isset( $item['segments'] ) && is_array( $item['segments'] ) ? $item['segments'] : array();
		$segments_total  = count( $segments );
		$segments_filled = 0;
		foreach ( $segments as $seg ) {
			if ( isset( $seg['translation'] ) && null !== $seg['translation'] && '' !== (string) $seg['translation'] ) {
				++$segments_filled;
			}
		}

		$result = array(
			'item_id'         => isset( $item['item_id'] ) ? (string) $item['item_id'] : '',
			'object_id'       => isset( $item['object_id'] ) ? (int) $item['object_id'] : 0,
			'object_type'     => isset( $item['object_type'] ) ? (string) $item['object_type'] : '',
			'target_locale'   => (string) $target_locale,
			'segments_total'  => $segments_total,
			'segments_filled' => $segments_filled,
			'status'          => self::INVALID,
			'message'         => '',
		);

		$fail = function ( $status, $message ) use ( $result ) {
			$result['status']  = $status;
			$result['message'] = $message;
			return $result;
		};

		$object_id = $result['object_id'];
		$post      = $object_id ? get_post( $object_id ) : null;

		if ( ! $post ) {
			return $fail( self::UNSUPPORTED, __( 'The source object no longer exists.', 'headless-translations' ) );
		}
		if ( $post->post_type !== $result['object_type'] ) {
			return $fail( self::INVALID, __( 'The source object is a different type than the package expects.', 'headless-translations' ) );
		}
		if ( ! PostTypes::is_eligible( $post->post_type ) ) {
			return $fail( self::UNSUPPORTED, __( 'This content type is not eligible for translation.', 'headless-translations' ) );
		}
		if ( ! Locales::is_valid( $target_locale ) || ! in_array( $target_locale, Locales::all(), true ) ) {
			return $fail( self::UNSUPPORTED, __( 'The target language is not configured on this site.', 'headless-translations' ) );
		}
		if ( ! Permissions::can_edit_post( $object_id ) ) {
			return $fail( self::PERMISSION_DENIED, __( 'You do not have permission to edit this item.', 'headless-translations' ) );
		}

		// Extraction/pipeline version must match what produced the package.
		$item_version = isset( $item['extraction_version'] ) ? (int) $item['extraction_version'] : null;
		if ( $snap && isset( $snap['extraction_version'] ) && (int) HLT_EXTRACTION_VERSION !== (int) $snap['extraction_version'] ) {
			return $fail( self::UNSUPPORTED, __( 'This package was produced by a different extraction version; re-export before importing.', 'headless-translations' ) );
		}
		if ( ! $snap && null !== $item_version && (int) HLT_EXTRACTION_VERSION !== $item_version ) {
			return $fail( self::UNSUPPORTED, __( 'This package was produced by a different extraction version; re-export before importing.', 'headless-translations' ) );
		}

		// Re-extract the live source with the options recorded at export time.
		$ext_options = array(
			'translate_alt' => $snap && isset( $snap['translate_alt'] ) ? (bool) $snap['translate_alt'] : (bool) get_option( 'hlt_translate_alt', false ),
			'acf_keys'      => $snap && array_key_exists( 'acf_keys', $snap ) ? $snap['acf_keys'] : null,
		);
		$ctx         = ExtractionContext::for_post( $post, $ext_options );
		$live        = $ctx->segments();
		$live_ids    = array_keys( $live );

		// Source changed since export: live extraction differs from the snapshot.
		if ( $snap && isset( $snap['segments'] ) && is_array( $snap['segments'] ) ) {
			if ( ! self::same_segments( $snap['segments'], $live ) ) {
				return $fail( self::SOURCE_CHANGED, __( 'The source content changed since this package was exported. Re-export this item.', 'headless-translations' ) );
			}
		}

		// The package's source segments must match the live structure exactly.
		$uploaded_sources = array();
		foreach ( $segments as $id => $seg ) {
			$uploaded_sources[ (string) $id ] = isset( $seg['source'] ) ? (string) $seg['source'] : '';
		}
		if ( ! self::same_segments( $uploaded_sources, $live ) ) {
			$status = $snap ? self::INVALID : self::SOURCE_CHANGED;
			return $fail(
				$status,
				$snap
					? __( 'The package no longer matches the source (its segments or source text were altered).', 'headless-translations' )
					: __( 'The package does not match the current source content. Re-export this item.', 'headless-translations' )
			);
		}

		// Completeness: every live segment needs a non-null translation.
		$map = array();
		foreach ( $live_ids as $id ) {
			$seg = isset( $segments[ $id ] ) ? $segments[ $id ] : null;
			if ( ! is_array( $seg ) || ! array_key_exists( 'translation', $seg ) || null === $seg['translation'] ) {
				return $fail( self::INCOMPLETE, __( 'This item is not fully translated yet.', 'headless-translations' ) );
			}
			if ( ! is_string( $seg['translation'] ) ) {
				return $fail( self::INVALID, __( 'A translation value is not a string.', 'headless-translations' ) );
			}
			$map[ $id ] = (string) $seg['translation'];
		}

		// Placeholders and completeness enforced by the pipeline validator.
		$valid = $ctx->pipeline()->validate( $map );
		if ( is_wp_error( $valid ) ) {
			return $fail( self::INVALID, $valid->get_error_message() );
		}

		// Reconstruct from the trusted live structure, then sanitize.
		$rebuilt = $ctx->pipeline()->rebuild( $map );
		$fields  = $ctx->pipeline()->rebuild_fields( $map );
		$row     = Sanitize::row(
			array(
				'title'   => $rebuilt['title'],
				'excerpt' => $rebuilt['excerpt'],
				'content' => $rebuilt['content'],
			)
		);

		// Translation changed since export: the stored version advanced past base.
		$stored_version = TranslationStore::locale_version( $object_id, $target_locale );
		$base_version   = isset( $item['base_version'] ) ? (int) $item['base_version'] : 0;
		$state          = TranslationStore::locale_state( $object_id, $target_locale );
		$existing       = TranslationStore::get( $object_id );
		$has_existing   = isset( $existing[ $target_locale ] );

		$result['row']            = $row;
		$result['fields']         = $fields;
		$result['fingerprint']    = $ctx->fingerprint();
		$result['base_version']   = $base_version;
		$result['stored_version'] = $stored_version;
		$result['translate_alt']  = $ext_options['translate_alt'];
		$result['acf_keys']       = $ext_options['acf_keys'];

		// Identical to what is already stored: importing would be a no-op.
		if ( $has_existing && $existing[ $target_locale ] === $row ) {
			$result['status']  = self::ALREADY;
			$result['message'] = __( 'This translation is already stored unchanged.', 'headless-translations' );
			return $result;
		}

		if ( $stored_version !== $base_version && $has_existing ) {
			$result['status']  = self::TRANSLATION_CHANGED;
			$result['message'] = __( 'The stored translation changed since this package was exported.', 'headless-translations' );
			return $result;
		}

		if ( $has_existing ) {
			$manual_protected = $respect_manual && $state && ! empty( $state['manual'] );
			if ( ! $replace || $manual_protected ) {
				$result['status']  = self::WOULD_REPLACE;
				$result['message'] = $manual_protected
					? __( 'A manually edited translation exists; choose to replace it to overwrite.', 'headless-translations' )
					: __( 'A translation already exists; choose to replace it to overwrite.', 'headless-translations' );
				return $result;
			}
		}

		$result['status']  = self::READY;
		$result['message'] = '';
		return $result;
	}

	/**
	 * Whether two id => masked-text maps are identical (same ids, same text).
	 *
	 * @param array $a First map.
	 * @param array $b Second map.
	 * @return bool
	 */
	private static function same_segments( array $a, array $b ) {
		if ( count( $a ) !== count( $b ) ) {
			return false;
		}
		foreach ( $a as $id => $text ) {
			if ( ! array_key_exists( $id, $b ) || (string) $b[ $id ] !== (string) $text ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Statuses that are committable now (ready), or when the user allows replace.
	 *
	 * @return string[]
	 */
	public static function committable_statuses() {
		return array( self::READY );
	}
}
