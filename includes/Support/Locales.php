<?php
/**
 * Target locale configuration and validation.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and labels the configured target locales.
 */
class Locales {

	/**
	 * Regular expression a locale code must match (e.g. fr, pt-BR, zh_Hant).
	 */
	const PATTERN = '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/';

	/**
	 * Configured target locales, validated and de-duplicated.
	 *
	 * @return string[] List of locale codes.
	 */
	public static function all() {
		$codes = array_map( 'trim', explode( ',', (string) get_option( 'hlt_locales', 'fr,es' ) ) );
		$codes = array_filter( $codes, array( __CLASS__, 'is_valid' ) );
		return array_values( array_unique( $codes ) );
	}

	/**
	 * Whether a locale code is syntactically valid.
	 *
	 * @param string $code Locale code.
	 * @return bool
	 */
	public static function is_valid( $code ) {
		return (bool) preg_match( self::PATTERN, (string) $code );
	}

	/**
	 * The site's source language locale (defaults to the WordPress site language).
	 *
	 * An explicit source can be set via the hlt_source_locale option, and a
	 * per-content source can be supplied through the hlt_source_locale filter.
	 *
	 * @param int|null $post_id Optional post context for the per-content filter.
	 * @return string
	 */
	public static function source( $post_id = null ) {
		$configured = (string) get_option( 'hlt_source_locale', '' );
		$source     = self::is_valid( $configured ) ? $configured : get_locale();

		/**
		 * Filters the source language locale, optionally per content item.
		 *
		 * @param string   $source  Source locale code.
		 * @param int|null $post_id Post context, if any.
		 */
		return (string) apply_filters( 'hlt_source_locale', $source, $post_id );
	}

	/**
	 * A human-readable label for a locale code.
	 *
	 * Uses any translation installed for the locale where available, then a
	 * built-in short map, then the code itself. Extendable via hlt_locale_label.
	 *
	 * @param string $code Locale code.
	 * @return string
	 */
	public static function label( $code ) {
		$label = (string) $code;
		$map   = self::label_map();
		$key   = str_replace( '-', '_', (string) $code );
		if ( isset( $map[ $key ] ) ) {
			$label = $map[ $key ];
		} else {
			$base = strtolower( substr( $key, 0, strpos( $key . '_', '_' ) ) );
			if ( isset( $map[ $base ] ) ) {
				$label = $map[ $base ];
			}
		}

		/**
		 * Filters the human-readable label for a locale.
		 *
		 * @param string $label Human-readable label.
		 * @param string $code  Locale code.
		 */
		return (string) apply_filters( 'hlt_locale_label', $label, $code );
	}

	/**
	 * A small base-language label map. Not exhaustive; extend via hlt_locale_label.
	 *
	 * @return array<string,string>
	 */
	private static function label_map() {
		return array(
			'ar'    => 'Arabic',
			'bn'    => 'Bengali',
			'de'    => 'German',
			'el'    => 'Greek',
			'en'    => 'English',
			'es'    => 'Spanish',
			'fa'    => 'Persian',
			'fr'    => 'French',
			'he'    => 'Hebrew',
			'hi'    => 'Hindi',
			'id'    => 'Indonesian',
			'it'    => 'Italian',
			'ja'    => 'Japanese',
			'ko'    => 'Korean',
			'nl'    => 'Dutch',
			'pl'    => 'Polish',
			'pt'    => 'Portuguese',
			'pt_BR' => 'Portuguese (Brazil)',
			'ru'    => 'Russian',
			'sv'    => 'Swedish',
			'th'    => 'Thai',
			'tr'    => 'Turkish',
			'uk'    => 'Ukrainian',
			'vi'    => 'Vietnamese',
			'zh'    => 'Chinese',
			'zh_CN' => 'Chinese (Simplified)',
			'zh_TW' => 'Chinese (Traditional)',
		);
	}
}
