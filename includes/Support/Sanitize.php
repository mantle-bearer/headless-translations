<?php
/**
 * Sanitization of translation data.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Sanitizes translation input from any source (manual, REST or AI output).
 *
 * All provider output is treated as untrusted and passes through the same
 * sanitizer as manually entered data.
 */
class Sanitize {

	/**
	 * Clean a locale-keyed translations array.
	 *
	 * Only configured locales are kept. Each field is sanitized by meaning:
	 * title as plain text, excerpt as a text area, content with wp_kses_post.
	 * Locales whose fields are all empty are dropped.
	 *
	 * @param mixed         $input   Raw input, expected to be locale-keyed arrays.
	 * @param string[]|null $locales Allowed locales; defaults to configured locales.
	 * @return array<string,array{title:string,excerpt:string,content:string}>
	 */
	public static function translations( $input, $locales = null ) {
		$input   = is_array( $input ) ? $input : array();
		$locales = null === $locales ? Locales::all() : $locales;
		$out     = array();

		foreach ( $locales as $code ) {
			$row   = isset( $input[ $code ] ) && is_array( $input[ $code ] ) ? $input[ $code ] : array();
			$clean = self::row( $row );
			if ( array_filter( $clean ) ) {
				$out[ $code ] = $clean;
			}
		}

		return $out;
	}

	/**
	 * Sanitize a single translation row.
	 *
	 * @param array $row Raw row with optional title/excerpt/content.
	 * @return array{title:string,excerpt:string,content:string}
	 */
	public static function row( $row ) {
		return array(
			'title'   => sanitize_text_field( isset( $row['title'] ) ? $row['title'] : '' ),
			'excerpt' => sanitize_textarea_field( isset( $row['excerpt'] ) ? $row['excerpt'] : '' ),
			'content' => wp_kses_post( isset( $row['content'] ) ? $row['content'] : '' ),
		);
	}
}
