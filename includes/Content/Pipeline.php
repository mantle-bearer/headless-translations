<?php
/**
 * Structured extraction and reconstruction of translatable content.
 *
 * The pipeline never sends a whole HTML document to a model and trusts it to
 * preserve structure. It extracts stable, identified text segments, protects
 * markup/URLs/placeholders, lets the caller translate the segments, validates
 * the result, and reinserts the translations into the preserved structure.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Content;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates segment extraction and translation reinsertion for a post's
 * title, excerpt and content (block or classic).
 */
class Pipeline {

	/**
	 * Monotonic segment counter.
	 *
	 * @var int
	 */
	private $counter = 0;

	/**
	 * Masked source segments keyed by id.
	 *
	 * @var array<string,string>
	 */
	private $segments = array();

	/**
	 * Protectors keyed by segment id.
	 *
	 * @var array<string,Protector>
	 */
	private $protectors = array();

	/**
	 * Protection patterns.
	 *
	 * @var string[]
	 */
	private $patterns;

	/**
	 * Whether alt attributes are translated.
	 *
	 * @var bool
	 */
	private $translate_alt;

	/**
	 * Whether the content is block-editor content.
	 *
	 * @var bool
	 */
	private $is_block = false;

	/**
	 * Source title.
	 *
	 * @var string
	 */
	private $title = '';

	/**
	 * Source excerpt.
	 *
	 * @var string
	 */
	private $excerpt = '';

	/**
	 * Title segment id, or null when empty.
	 *
	 * @var string|null
	 */
	private $title_id = null;

	/**
	 * Excerpt segment id, or null when empty.
	 *
	 * @var string|null
	 */
	private $excerpt_id = null;

	/**
	 * Classic-content fragment.
	 *
	 * @var HtmlFragment|null
	 */
	private $content_fragment = null;

	/**
	 * Parsed blocks for block content.
	 *
	 * @var array|null
	 */
	private $blocks = null;

	/**
	 * Ordered block slots (one per processed chunk), for deterministic rebuild.
	 *
	 * @var array
	 */
	private $block_slots = array();

	/**
	 * Names of blocks whose text could not be extracted (preserved untouched).
	 *
	 * @var string[]
	 */
	private $unsupported = array();

	/**
	 * Extra custom fields to translate: key => array( type, id|fragment ).
	 *
	 * @var array
	 */
	private $fields = array();

	/**
	 * Constructor.
	 *
	 * @param array $options Optional: translate_alt (bool).
	 */
	public function __construct( array $options = array() ) {
		$this->translate_alt = ! empty( $options['translate_alt'] );

		$patterns = array(
			'/\[\/?[^\[\]]+\]/',                                   // Shortcodes.
			'/&(?:#[0-9]+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);/', // HTML entities.
		);

		/**
		 * Filters the patterns whose matches are protected from translation.
		 *
		 * @param string[] $patterns Regular expressions.
		 */
		$this->patterns = apply_filters( 'hlt_protect_patterns', $patterns );
	}

	/**
	 * Supported block names (containers are included so their children are reached).
	 *
	 * @return string[]
	 */
	public function supported_blocks() {
		$blocks = array(
			'core/paragraph',
			'core/heading',
			'core/list',
			'core/list-item',
			'core/quote',
			'core/pullquote',
			'core/table',
			'core/verse',
			'core/button',
			'core/buttons',
			'core/image',
			'core/media-text',
			'core/cover',
			'core/group',
			'core/columns',
			'core/column',
			'core/row',
			'core/details',
		);

		/**
		 * Filters the set of blocks whose text the pipeline translates.
		 *
		 * @param string[] $blocks Block names.
		 */
		return apply_filters( 'hlt_supported_blocks', $blocks );
	}

	/**
	 * Register a source segment, returning its id (or null when empty).
	 *
	 * @param string $raw Raw text run.
	 * @return string|null
	 */
	public function add_segment( $raw ) {
		$raw = (string) $raw;
		if ( '' === trim( $raw ) ) {
			return null;
		}
		$protector               = new Protector( $raw, $this->patterns );
		$id                      = 's' . $this->counter++;
		$this->segments[ $id ]   = $protector->masked();
		$this->protectors[ $id ] = $protector;
		return $id;
	}

	/**
	 * Current extracted source segments keyed by id.
	 *
	 * Call after extract() and any add_*_field() calls, immediately before the
	 * provider request.
	 *
	 * @return array<string,string>
	 */
	public function segments() {
		return $this->segments;
	}

	/**
	 * A best-effort, informational context label per segment id.
	 *
	 * Used by the export so a translator can see roughly where each segment
	 * comes from (title, excerpt, a custom field, or body content). It never
	 * affects extraction, validation or reconstruction.
	 *
	 * @return array<string,string>
	 */
	public function contexts() {
		$map = array();
		foreach ( array_keys( $this->segments ) as $id ) {
			$map[ $id ] = 'content';
		}
		if ( null !== $this->title_id ) {
			$map[ $this->title_id ] = 'title';
		}
		if ( null !== $this->excerpt_id ) {
			$map[ $this->excerpt_id ] = 'excerpt';
		}
		foreach ( $this->fields as $key => $field ) {
			if ( 'text' === $field['type'] && isset( $field['id'] ) && isset( $map[ $field['id'] ] ) ) {
				$map[ $field['id'] ] = 'field:' . $key;
			}
		}
		return $map;
	}

	/**
	 * Register a plain-text custom field for translation.
	 *
	 * @param string $key   Field storage key.
	 * @param string $value Field value.
	 * @return void
	 */
	public function add_text_field( $key, $value ) {
		$id = $this->add_segment( (string) $value );
		if ( null !== $id ) {
			$this->fields[ $key ] = array(
				'type' => 'text',
				'id'   => $id,
			);
		}
	}

	/**
	 * Register an HTML (e.g. WYSIWYG) custom field for translation.
	 *
	 * @param string $key   Field storage key.
	 * @param string $value Field HTML.
	 * @return void
	 */
	public function add_html_field( $key, $value ) {
		if ( '' === trim( (string) $value ) ) {
			return;
		}
		$fragment = new HtmlFragment( (string) $value, $this->translate_alt );
		$fragment->register( $this );
		$this->fields[ $key ] = array(
			'type'     => 'html',
			'fragment' => $fragment,
		);
	}

	/**
	 * Rebuild translated custom fields.
	 *
	 * @param array $map Translations keyed by segment id.
	 * @return array<string,string>
	 */
	public function rebuild_fields( array $map ) {
		$out = array();
		foreach ( $this->fields as $key => $field ) {
			if ( 'html' === $field['type'] ) {
				$out[ $key ] = $field['fragment']->render( $map, $this );
			} else {
				$out[ $key ] = $this->plain( $field['id'], $map );
			}
		}
		return $out;
	}

	/**
	 * Restore protected tokens for a segment.
	 *
	 * @param string $id   Segment id.
	 * @param string $text Translated (escaped) text.
	 * @return string
	 */
	public function unmask( $id, $text ) {
		return isset( $this->protectors[ $id ] ) ? $this->protectors[ $id ]->unmask( $text ) : $text;
	}

	/**
	 * Extract translatable segments from a source.
	 *
	 * @param array $source title, excerpt, content, is_block.
	 * @return array{segments:array<string,string>,unsupported:string[]}
	 */
	public function extract( array $source ) {
		$this->is_block = ! empty( $source['is_block'] );
		$this->title    = isset( $source['title'] ) ? (string) $source['title'] : '';
		$this->excerpt  = isset( $source['excerpt'] ) ? (string) $source['excerpt'] : '';
		$content        = isset( $source['content'] ) ? (string) $source['content'] : '';

		$this->title_id   = $this->add_segment( $this->title );
		$this->excerpt_id = $this->add_segment( $this->excerpt );

		if ( $this->is_block ) {
			$this->blocks = parse_blocks( $content );
			$ptr          = 0;
			$this->walk_blocks( $this->blocks, false, $ptr, array() );
		} else {
			$this->content_fragment = new HtmlFragment( $content, $this->translate_alt );
			$this->content_fragment->register( $this );
		}

		return array(
			'segments'    => $this->segments,
			'unsupported' => array_values( array_unique( $this->unsupported ) ),
		);
	}

	/**
	 * Validate a provider's translated segment map against the extracted source.
	 *
	 * Rejects missing/truncated segments and lost protected tokens, and requires
	 * a non-empty title when the source had one. On any failure the caller must
	 * not overwrite an existing translation.
	 *
	 * @param array $map Translated segments keyed by id.
	 * @return true|WP_Error
	 */
	public function validate( array $map ) {
		foreach ( $this->segments as $id => $masked ) {
			if ( ! array_key_exists( $id, $map ) ) {
				return new WP_Error( 'hlt_incomplete', __( 'The translation was incomplete: one or more text segments were missing (the response may have been truncated).', 'headless-translations' ), array( 'status' => 502 ) );
			}
			if ( ! $this->protectors[ $id ]->intact( $map[ $id ] ) ) {
				return new WP_Error( 'hlt_protected_lost', __( 'The translation dropped a protected value (a shortcode, entity or placeholder). It was rejected to avoid corrupting the content.', 'headless-translations' ), array( 'status' => 502 ) );
			}
		}

		if ( null !== $this->title_id && '' === trim( $this->unmask( $this->title_id, (string) $map[ $this->title_id ] ) ) ) {
			return new WP_Error( 'hlt_empty_title', __( 'The translated title was empty.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		return true;
	}

	/**
	 * Rebuild the translated title, excerpt and content.
	 *
	 * @param array $map Translated segments keyed by id.
	 * @return array{title:string,excerpt:string,content:string}
	 */
	public function rebuild( array $map ) {
		$title   = null !== $this->title_id ? $this->plain( $this->title_id, $map ) : $this->title;
		$excerpt = null !== $this->excerpt_id ? $this->plain( $this->excerpt_id, $map ) : $this->excerpt;

		if ( $this->is_block ) {
			$ptr     = 0;
			$content = $this->walk_blocks( $this->blocks, true, $ptr, $map );
		} else {
			$content = $this->content_fragment ? $this->content_fragment->render( $map, $this ) : '';
		}

		return array(
			'title'   => $title,
			'excerpt' => $excerpt,
			'content' => $content,
		);
	}

	/**
	 * Resolve a plain-text (non-HTML) segment: unmask without HTML escaping.
	 *
	 * @param string $id  Segment id.
	 * @param array  $map Translations.
	 * @return string
	 */
	private function plain( $id, array $map ) {
		$text = isset( $map[ $id ] ) ? (string) $map[ $id ] : '';
		return $this->unmask( $id, $text );
	}

	/**
	 * Whether a block name is supported for text extraction.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	private function is_supported( $name ) {
		return in_array( $name, $this->supported_blocks(), true );
	}

	/**
	 * Walk a list of blocks in collect (extract) or emit (rebuild) mode.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param bool  $emit   Whether to emit serialized HTML.
	 * @param int   $ptr    Slot pointer (by reference), used in emit mode.
	 * @param array $map    Translations (emit mode).
	 * @return string Serialized HTML in emit mode; empty string otherwise.
	 */
	private function walk_blocks( array $blocks, $emit, &$ptr, array $map ) {
		$out = '';
		foreach ( $blocks as $block ) {
			$out .= $this->walk_block( $block, $emit, $ptr, $map );
		}
		return $out;
	}

	/**
	 * Walk a single block.
	 *
	 * @param array $block Parsed block.
	 * @param bool  $emit  Emit mode flag.
	 * @param int   $ptr   Slot pointer (by reference).
	 * @param array $map   Translations.
	 * @return string
	 */
	private function walk_block( $block, $emit, &$ptr, array $map ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : null;

		// Freeform / classic HTML inside the block editor.
		if ( null === $name ) {
			$html = isset( $block['innerHTML'] ) ? $block['innerHTML'] : '';
			if ( '' === trim( $html ) ) {
				return $emit ? $html : '';
			}
			if ( ! $emit ) {
				$fragment = new HtmlFragment( $html, $this->translate_alt );
				$fragment->register( $this );
				$this->block_slots[] = array( 'frag' => $fragment );
				return '';
			}
			$slot = $this->block_slots[ $ptr++ ];
			return $slot['frag']->render( $map, $this );
		}

		// Unsupported blocks: preserve exactly, report for extension.
		if ( ! $this->is_supported( $name ) ) {
			if ( ! $emit ) {
				$this->unsupported[] = $name;
				return '';
			}
			return serialize_block( $block );
		}

		$attrs  = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$inner  = '';
		$child  = 0;
		$chunks = isset( $block['innerContent'] ) ? $block['innerContent'] : array();

		foreach ( $chunks as $chunk ) {
			if ( null === $chunk ) {
				$inner .= $this->walk_block( $block['innerBlocks'][ $child++ ], $emit, $ptr, $map );
				continue;
			}
			if ( '' === trim( $chunk ) ) {
				$inner .= $emit ? $chunk : '';
				continue;
			}
			if ( ! $emit ) {
				$fragment = new HtmlFragment( $chunk, $this->translate_alt );
				$fragment->register( $this );
				$this->block_slots[] = array( 'frag' => $fragment );
			} else {
				$slot   = $this->block_slots[ $ptr++ ];
				$inner .= $slot['frag']->render( $map, $this );
			}
		}

		return $emit ? get_comment_delimited_block_content( $name, $attrs, $inner ) : '';
	}
}
