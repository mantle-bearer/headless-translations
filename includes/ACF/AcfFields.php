<?php
/**
 * Advanced Custom Fields discovery and value extraction.
 *
 * Entirely optional: every method degrades to a no-op when ACF is not active,
 * so the plugin never fatals if ACF is absent or removed.
 *
 * @package HeadlessTranslations
 */

namespace HLT\ACF;

defined( 'ABSPATH' ) || exit;

/**
 * Discovers translatable ACF text fields for a post type and extracts their
 * values, descending into groups, repeaters and flexible-content layouts.
 *
 * Only text, textarea and WYSIWYG leaves are eligible. Field keys, row order
 * and layout identity are preserved by encoding them into each value's storage
 * path; non-text leaves (numbers, selects, relationships, URLs, images) are
 * never collected. Translated values are stored separately from the originals
 * (never written back over the source field).
 */
class AcfFields {

	/**
	 * Leaf field types that may be translated.
	 */
	const TEXT_TYPES = array( 'text', 'textarea' );

	/**
	 * Whether ACF is active.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return function_exists( 'acf_get_field_groups' ) && function_exists( 'get_field' ) && function_exists( 'acf_get_fields' );
	}

	/**
	 * Top-level ACF fields attached to a post type.
	 *
	 * @param string $post_type Post type.
	 * @return array[] ACF field definitions.
	 */
	public static function top_fields( $post_type ) {
		if ( ! self::is_available() ) {
			return array();
		}
		$fields = array();
		$groups = acf_get_field_groups( array( 'post_type' => $post_type ) );
		foreach ( (array) $groups as $group ) {
			foreach ( (array) acf_get_fields( $group['key'] ) as $field ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}

	/**
	 * A flat list of translatable leaf fields for a post type, for admin display.
	 *
	 * @param string $post_type Post type.
	 * @return array[] Each: key (top-level), name, label, path_label, type.
	 */
	public static function available_fields( $post_type ) {
		$out = array();
		foreach ( self::top_fields( $post_type ) as $field ) {
			self::walk_definition( $field, isset( $field['label'] ) ? $field['label'] : $field['name'], $field['key'], $out );
		}
		return $out;
	}

	/**
	 * Recursively collect leaf definitions under a field.
	 *
	 * @param array  $field      ACF field definition.
	 * @param string $label_path Human-readable path.
	 * @param string $top_key    Top-level field key this leaf belongs to.
	 * @param array  $out        Accumulator (by reference).
	 * @return void
	 */
	private static function walk_definition( $field, $label_path, $top_key, array &$out ) {
		$type = isset( $field['type'] ) ? $field['type'] : '';

		if ( in_array( $type, self::TEXT_TYPES, true ) || 'wysiwyg' === $type ) {
			$out[] = array(
				'key'        => $top_key,
				'name'       => $field['name'],
				'label'      => isset( $field['label'] ) ? $field['label'] : $field['name'],
				'path_label' => $label_path,
				'type'       => ( 'wysiwyg' === $type ) ? 'html' : 'text',
			);
			return;
		}

		if ( 'group' === $type && ! empty( $field['sub_fields'] ) ) {
			foreach ( $field['sub_fields'] as $sub ) {
				self::walk_definition( $sub, $label_path . ' › ' . ( isset( $sub['label'] ) ? $sub['label'] : $sub['name'] ), $top_key, $out );
			}
			return;
		}

		if ( 'repeater' === $type && ! empty( $field['sub_fields'] ) ) {
			foreach ( $field['sub_fields'] as $sub ) {
				self::walk_definition( $sub, $label_path . ' › ' . ( isset( $sub['label'] ) ? $sub['label'] : $sub['name'] ), $top_key, $out );
			}
			return;
		}

		if ( 'flexible_content' === $type && ! empty( $field['layouts'] ) ) {
			foreach ( $field['layouts'] as $layout ) {
				foreach ( ( isset( $layout['sub_fields'] ) ? $layout['sub_fields'] : array() ) as $sub ) {
					self::walk_definition( $sub, $label_path . ' › ' . $layout['name'] . ' › ' . ( isset( $sub['label'] ) ? $sub['label'] : $sub['name'] ), $top_key, $out );
				}
			}
		}
		// Any other type (number, select, image, relationship, url, ...) is skipped.
	}

	/**
	 * The field keys selected for translation for a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string[]
	 */
	public static function selected_keys( $post_type ) {
		$all = get_option( 'hlt_acf_fields', array() );
		$all = is_array( $all ) ? $all : array();
		return isset( $all[ $post_type ] ) && is_array( $all[ $post_type ] ) ? array_map( 'strval', $all[ $post_type ] ) : array();
	}

	/**
	 * The field keys whose translations may be exposed publicly over REST.
	 *
	 * Selecting a field for translation does NOT expose it; public exposure
	 * requires this deliberate, separate allowlist.
	 *
	 * @param string $post_type Post type.
	 * @return string[]
	 */
	public static function public_keys( $post_type ) {
		$all = get_option( 'hlt_acf_public', array() );
		$all = is_array( $all ) ? $all : array();
		return isset( $all[ $post_type ] ) && is_array( $all[ $post_type ] ) ? array_map( 'strval', $all[ $post_type ] ) : array();
	}

	/**
	 * Collect translatable values for a post, keyed by a stable storage path.
	 *
	 * Paths encode row indices and layout names so translations map back to the
	 * exact field and row; changed or removed rows simply produce different
	 * paths, so stale translations are never applied to unrelated rows.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type.
	 * @param array  $keys      Selected top-level field keys (defaults to configured).
	 * @return array<string,array{type:string,value:string}>
	 */
	public static function collect( $post_id, $post_type, $keys = null ) {
		if ( ! self::is_available() ) {
			return array();
		}
		$keys = null === $keys ? self::selected_keys( $post_type ) : $keys;
		if ( ! $keys ) {
			return array();
		}

		$out = array();
		foreach ( self::top_fields( $post_type ) as $field ) {
			if ( ! in_array( $field['key'], $keys, true ) ) {
				continue;
			}
			$value = get_field( $field['name'], $post_id, false );
			self::walk_value( $field, $value, $field['key'], $out );
		}
		return $out;
	}

	/**
	 * Recursively collect leaf values.
	 *
	 * @param array  $field ACF field definition.
	 * @param mixed  $value Raw (unformatted) value.
	 * @param string $path  Storage path so far.
	 * @param array  $out   Accumulator (by reference).
	 * @return void
	 */
	private static function walk_value( $field, $value, $path, array &$out ) {
		$type = isset( $field['type'] ) ? $field['type'] : '';

		if ( in_array( $type, self::TEXT_TYPES, true ) ) {
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$out[ $path ] = array(
					'type'  => 'text',
					'value' => $value,
				);
			}
			return;
		}
		if ( 'wysiwyg' === $type ) {
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$out[ $path ] = array(
					'type'  => 'html',
					'value' => $value,
				);
			}
			return;
		}
		if ( 'group' === $type && ! empty( $field['sub_fields'] ) && is_array( $value ) ) {
			foreach ( $field['sub_fields'] as $sub ) {
				$sub_value = isset( $value[ $sub['name'] ] ) ? $value[ $sub['name'] ] : null;
				self::walk_value( $sub, $sub_value, $path . '/' . $sub['name'], $out );
			}
			return;
		}
		if ( 'repeater' === $type && ! empty( $field['sub_fields'] ) && is_array( $value ) ) {
			foreach ( $value as $i => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				foreach ( $field['sub_fields'] as $sub ) {
					$sub_value = isset( $row[ $sub['name'] ] ) ? $row[ $sub['name'] ] : null;
					self::walk_value( $sub, $sub_value, $path . '/' . (int) $i . '/' . $sub['name'], $out );
				}
			}
			return;
		}
		if ( 'flexible_content' === $type && ! empty( $field['layouts'] ) && is_array( $value ) ) {
			$layouts = array();
			foreach ( $field['layouts'] as $layout ) {
				$layouts[ $layout['name'] ] = isset( $layout['sub_fields'] ) ? $layout['sub_fields'] : array();
			}
			foreach ( $value as $i => $row ) {
				if ( ! is_array( $row ) || empty( $row['acf_fc_layout'] ) ) {
					continue;
				}
				$name = $row['acf_fc_layout'];
				if ( ! isset( $layouts[ $name ] ) ) {
					continue;
				}
				foreach ( $layouts[ $name ] as $sub ) {
					$sub_value = isset( $row[ $sub['name'] ] ) ? $row[ $sub['name'] ] : null;
					self::walk_value( $sub, $sub_value, $path . '/' . (int) $i . '/' . $name . '/' . $sub['name'], $out );
				}
			}
		}
	}
}
