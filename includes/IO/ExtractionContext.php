<?php
/**
 * Shared structured extraction for a source object.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use HLT\ACF\AcfFields;
use HLT\Content\Pipeline;
use HLT\Support\Fingerprint;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and runs the structured extraction pipeline for a single post, so the
 * export, the import and the live provider flow all extract segments the same
 * way. Nothing here contacts a provider or persists anything.
 *
 * The pipeline is kept so the importer can feed a completed segment map back
 * through the very same object's validate()/rebuild()/rebuild_fields(), which
 * reconstructs the translation from the trusted source structure rather than
 * from any uploaded HTML.
 */
class ExtractionContext {

	/**
	 * The underlying pipeline.
	 *
	 * @var Pipeline
	 */
	private $pipeline;

	/**
	 * Extracted source segments keyed by id (masked, placeholders intact).
	 *
	 * @var array<string,string>
	 */
	private $segments;

	/**
	 * Unsupported block names encountered (preserved untouched).
	 *
	 * @var string[]
	 */
	private $unsupported;

	/**
	 * Source fingerprint of the translatable fields that were extracted.
	 *
	 * @var string
	 */
	private $fingerprint;

	/**
	 * Selected custom-field storage keys that produced at least one segment.
	 *
	 * @var string[]
	 */
	private $fields;

	/**
	 * Constructor.
	 *
	 * @param Pipeline             $pipeline    Pipeline after extraction.
	 * @param array<string,string> $segments    Extracted segments.
	 * @param string[]             $unsupported Unsupported block names.
	 * @param string               $fingerprint Source fingerprint.
	 * @param string[]             $fields      Selected field keys with content.
	 */
	private function __construct( Pipeline $pipeline, array $segments, array $unsupported, $fingerprint, array $fields ) {
		$this->pipeline    = $pipeline;
		$this->segments    = $segments;
		$this->unsupported = $unsupported;
		$this->fingerprint = (string) $fingerprint;
		$this->fields      = $fields;
	}

	/**
	 * Build a context for a post, extracting its translatable segments.
	 *
	 * @param WP_Post $post    Source post.
	 * @param array   $options translate_alt (bool), acf_keys (string[]|null).
	 * @return self
	 */
	public static function for_post( WP_Post $post, array $options = array() ) {
		$translate_alt = isset( $options['translate_alt'] )
			? (bool) $options['translate_alt']
			: (bool) get_option( 'hlt_translate_alt', false );

		$pipeline = new Pipeline( array( 'translate_alt' => $translate_alt ) );
		$result   = $pipeline->extract(
			array(
				'title'    => $post->post_title,
				'excerpt'  => $post->post_excerpt,
				'content'  => $post->post_content,
				'is_block' => has_blocks( $post->post_content ),
			)
		);

		$acf_keys     = array_key_exists( 'acf_keys', $options ) ? $options['acf_keys'] : null;
		$fields       = array();
		$field_values = array();
		foreach ( AcfFields::collect( $post->ID, $post->post_type, $acf_keys ) as $key => $field ) {
			if ( 'html' === $field['type'] ) {
				$pipeline->add_html_field( $key, $field['value'] );
			} else {
				$pipeline->add_text_field( $key, $field['value'] );
			}
			$fields[]             = (string) $key;
			$field_values[ $key ] = $field['value'];
		}

		$fingerprint = Fingerprint::of( $post, $field_values );

		return new self( $pipeline, $pipeline->segments(), $result['unsupported'], $fingerprint, $fields );
	}

	/**
	 * The pipeline (for validate/rebuild on import).
	 *
	 * @return Pipeline
	 */
	public function pipeline() {
		return $this->pipeline;
	}

	/**
	 * Extracted source segments keyed by id.
	 *
	 * @return array<string,string>
	 */
	public function segments() {
		return $this->segments;
	}

	/**
	 * Unsupported block names (preserved untouched, reported for transparency).
	 *
	 * @return string[]
	 */
	public function unsupported() {
		return $this->unsupported;
	}

	/**
	 * Source fingerprint of the extracted translatable fields.
	 *
	 * @return string
	 */
	public function fingerprint() {
		return $this->fingerprint;
	}

	/**
	 * Selected field keys that produced at least one segment.
	 *
	 * @return string[]
	 */
	public function fields() {
		return $this->fields;
	}

	/**
	 * Approximate source text volume, in characters, across all segments.
	 *
	 * @return int
	 */
	public function approx_chars() {
		$total = 0;
		foreach ( $this->segments as $text ) {
			$total += function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text ) : strlen( (string) $text );
		}
		return $total;
	}
}
