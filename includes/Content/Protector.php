<?php
/**
 * Masks non-translatable tokens inside a text run so a model cannot alter them.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Content;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces protected tokens (shortcodes, HTML entities and any administrator-
 * supplied patterns) with sentinel placeholders before translation, and
 * restores them afterwards. Placeholders use Unicode private-use characters so
 * they are extremely unlikely to collide with real content or be altered.
 */
class Protector {

	/**
	 * Opening placeholder marker (U+E000, private use area).
	 */
	const OPEN = "\xEE\x80\x80";

	/**
	 * Closing placeholder marker (U+E001, private use area).
	 */
	const CLOSE = "\xEE\x80\x81";

	/**
	 * Original token strings keyed by index.
	 *
	 * @var string[]
	 */
	private $tokens = array();

	/**
	 * The masked text.
	 *
	 * @var string
	 */
	private $masked;

	/**
	 * Constructor.
	 *
	 * @param string   $text     Source text run.
	 * @param string[] $patterns Regular expressions whose matches are protected.
	 */
	public function __construct( $text, array $patterns ) {
		$index  = 0;
		$tokens = array();
		$masked = (string) $text;

		foreach ( $patterns as $pattern ) {
			$masked = preg_replace_callback(
				$pattern,
				function ( $m ) use ( &$tokens, &$index ) {
					$placeholder      = self::OPEN . $index . self::CLOSE;
					$tokens[ $index ] = $m[0];
					++$index;
					return $placeholder;
				},
				$masked
			);
		}

		$this->masked = $masked;
		$this->tokens = $tokens;
	}

	/**
	 * The masked text, safe to send to a provider.
	 *
	 * @return string
	 */
	public function masked() {
		return $this->masked;
	}

	/**
	 * Whether any tokens were protected.
	 *
	 * @return bool
	 */
	public function has_tokens() {
		return ! empty( $this->tokens );
	}

	/**
	 * Whether a translated string still contains every protected placeholder.
	 *
	 * @param string $translated Translated text (placeholders expected intact).
	 * @return bool
	 */
	public function intact( $translated ) {
		$translated = (string) $translated;
		foreach ( array_keys( $this->tokens ) as $index ) {
			if ( false === strpos( $translated, self::OPEN . $index . self::CLOSE ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Restore protected tokens in a translated string.
	 *
	 * @param string $translated Translated text with placeholders.
	 * @return string
	 */
	public function unmask( $translated ) {
		$translated = (string) $translated;
		if ( ! $this->tokens ) {
			return $translated;
		}
		$search  = array();
		$replace = array();
		foreach ( $this->tokens as $index => $original ) {
			$search[]  = self::OPEN . $index . self::CLOSE;
			$replace[] = $original;
		}
		return str_replace( $search, $replace, $translated );
	}
}
