<?php
/**
 * Tag-aware extraction and reconstruction of one HTML fragment.
 *
 * A string scanner is used rather than a DOM parser because WordPress block
 * content is stored as partial, sometimes unbalanced HTML chunks (an opening
 * `<div>` in one chunk, its `</div>` in another). A DOM parser would silently
 * balance these and corrupt the markup; a scanner preserves every tag, URL,
 * attribute and structural identifier exactly, changing only translatable text.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Content;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts translatable text runs (and optional alt attributes) from an HTML
 * fragment, then rebuilds the fragment with translations reinserted in place.
 */
class HtmlFragment {

	/**
	 * Elements whose text content must never be translated.
	 */
	const PROTECTED_TAGS = array( 'script', 'style', 'pre', 'code', 'kbd', 'samp', 'textarea', 'svg', 'math' );

	/**
	 * Void elements that never change nesting depth.
	 */
	const VOID_TAGS = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	/**
	 * Ordered tokens: each is array( 'tag' => bool, 'raw' => string ).
	 *
	 * @var array
	 */
	private $tokens = array();

	/**
	 * Text-run segments: token index => array( id, lead, trail ).
	 *
	 * @var array
	 */
	private $text_segments = array();

	/**
	 * Attribute segments: list of array( index, id, match, attr ).
	 *
	 * @var array
	 */
	private $attr_segments = array();

	/**
	 * Whether to translate alt attributes.
	 *
	 * @var bool
	 */
	private $translate_alt;

	/**
	 * Constructor. Tokenizes the fragment.
	 *
	 * @param string $html          HTML fragment (possibly unbalanced).
	 * @param bool   $translate_alt Whether to translate alt attributes.
	 */
	public function __construct( $html, $translate_alt = false ) {
		$this->translate_alt = (bool) $translate_alt;

		$parts = preg_split( '/(<!--.*?-->|<[^>]*>)/s', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		foreach ( (array) $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$this->tokens[] = array(
				'tag' => ( '<' === $part[0] && '>' === substr( $part, -1 ) ),
				'raw' => $part,
			);
		}
	}

	/**
	 * Register translatable segments with the pipeline.
	 *
	 * @param Pipeline $pipeline Owning pipeline (assigns ids, stores protectors).
	 * @return void
	 */
	public function register( Pipeline $pipeline ) {
		$depth = 0;

		foreach ( $this->tokens as $i => $token ) {
			if ( $token['tag'] ) {
				if ( 0 === strpos( $token['raw'], '<!--' ) ) {
					continue; // Comment: leave untouched.
				}
				$name    = $this->tag_name( $token['raw'] );
				$closing = ( 0 === strpos( $token['raw'], '</' ) );

				if ( in_array( $name, self::PROTECTED_TAGS, true ) && ! $this->is_void( $name ) ) {
					if ( $closing ) {
						$depth = max( 0, $depth - 1 );
					} else {
						++$depth;
					}
					continue;
				}

				if ( 0 === $depth && ! $closing && $this->translate_alt ) {
					$this->register_alt( $i, $token['raw'], $pipeline );
				}
				continue;
			}

			if ( $depth > 0 ) {
				continue; // Inside a protected element.
			}

			$raw  = $token['raw'];
			$core = trim( $raw );
			if ( '' === $core ) {
				continue;
			}

			// Preserve surrounding whitespace exactly.
			$lead  = substr( $raw, 0, strpos( $raw, $core[0] ) );
			$trail = substr( $raw, strlen( $lead ) + strlen( $core ) );

			$id = $pipeline->add_segment( $core );
			if ( null === $id ) {
				continue;
			}
			$this->text_segments[ $i ] = array(
				'id'    => $id,
				'lead'  => $lead,
				'trail' => $trail,
			);
		}
	}

	/**
	 * Register an alt attribute within a tag token.
	 *
	 * @param int      $index    Token index.
	 * @param string   $raw      Raw tag string.
	 * @param Pipeline $pipeline Pipeline.
	 * @return void
	 */
	private function register_alt( $index, $raw, Pipeline $pipeline ) {
		if ( ! preg_match( '/\salt\s*=\s*("[^"]*"|\'[^\']*\')/i', $raw, $m ) ) {
			return;
		}
		$value = substr( $m[1], 1, -1 );
		if ( '' === trim( $value ) ) {
			return;
		}
		$id = $pipeline->add_segment( $value );
		if ( null === $id ) {
			return;
		}
		$this->attr_segments[] = array(
			'index' => $index,
			'id'    => $id,
			'match' => $m[0],
			'quote' => $m[1][0],
		);
	}

	/**
	 * Rebuild the fragment with translations reinserted.
	 *
	 * @param array    $map      Translations keyed by segment id.
	 * @param Pipeline $pipeline Pipeline (for unmasking).
	 * @return string
	 */
	public function render( array $map, Pipeline $pipeline ) {
		$out = '';
		foreach ( $this->tokens as $i => $token ) {
			$raw = $token['raw'];

			if ( isset( $this->text_segments[ $i ] ) ) {
				$seg        = $this->text_segments[ $i ];
				$translated = isset( $map[ $seg['id'] ] ) ? (string) $map[ $seg['id'] ] : '';
				$escaped    = htmlspecialchars( $translated, ENT_NOQUOTES, 'UTF-8' );
				$raw        = $seg['lead'] . $pipeline->unmask( $seg['id'], $escaped ) . $seg['trail'];
			}

			// Apply any alt-attribute translations that live in this token.
			foreach ( $this->attr_segments as $attr ) {
				if ( $attr['index'] !== $i ) {
					continue;
				}
				$translated  = isset( $map[ $attr['id'] ] ) ? (string) $map[ $attr['id'] ] : '';
				$escaped     = htmlspecialchars( $translated, ENT_QUOTES, 'UTF-8' );
				$value       = $pipeline->unmask( $attr['id'], $escaped );
				$replacement = ' alt=' . $attr['quote'] . $value . $attr['quote'];
				$raw         = str_replace( $attr['match'], $replacement, $raw );
			}

			$out .= $raw;
		}
		return $out;
	}

	/**
	 * Extract the lowercase tag name from a tag token.
	 *
	 * @param string $raw Raw tag string.
	 * @return string
	 */
	private function tag_name( $raw ) {
		if ( preg_match( '/^<\/?\s*([a-zA-Z0-9:-]+)/', $raw, $m ) ) {
			return strtolower( $m[1] );
		}
		return '';
	}

	/**
	 * Whether a tag name is a void element.
	 *
	 * @param string $name Tag name.
	 * @return bool
	 */
	private function is_void( $name ) {
		return in_array( $name, self::VOID_TAGS, true );
	}
}
