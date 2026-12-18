<?php
/**
 * Azure Translator Text API adapter.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Translates the pipeline's text segments with Azure's standard NMT service.
 * The same API and credential shape work with F0 and S1 resources.
 */
class AzureTranslator extends AbstractProvider {

	/** Default global text translation endpoint. */
	const DEFAULT_BASE = 'https://api.cognitive.microsofttranslator.com';

	/** Maximum source characters per request for one target language. */
	const MAX_CHARACTERS = 50000;

	/** Maximum number of input texts per request. */
	const MAX_ELEMENTS = 1000;

	/**
	 * Provider slug.
	 *
	 * @return string
	 */
	public function type() {
		return 'azure';
	}

	/**
	 * Translate text segments and restore their IDs from Azure's ordered reply.
	 *
	 * @param array<string,string> $segments      Segments keyed by ID.
	 * @param string               $source_locale Source locale.
	 * @param string               $target_locale Target locale.
	 * @param array                $context       Optional context (unused).
	 * @return Result|WP_Error
	 */
	public function translate_segments( array $segments, $source_locale, $target_locale, array $context = array() ) {
		unset( $context );
		$secret = $this->require_secret();
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}
		if ( ! $segments ) {
			return new Result( array(), $this->type(), '' );
		}

		$url = $this->endpoint();
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$url     = add_query_arg(
			array(
				'api-version' => '3.0',
				'from'        => self::language( $source_locale ),
				'to'          => self::language( $target_locale ),
			),
			$url
		);
		$headers = array(
			'Ocp-Apim-Subscription-Key' => $secret,
			'Content-Type'              => 'application/json; charset=UTF-8',
		);
		$region  = trim( $this->connection->region() );
		if ( '' !== $region && 'global' !== strtolower( $region ) ) {
			$headers['Ocp-Apim-Subscription-Region'] = $region;
		}

		$map   = array();
		$batch = array();
		$size  = 0;
		foreach ( $segments as $id => $text ) {
			$length = preg_match_all( '/./us', (string) $text );
			if ( false === $length || $length > self::MAX_CHARACTERS ) {
				return new WP_Error( 'hlt_azure_too_long', __( 'A text segment exceeds Azure Translator’s 50,000-character request limit.', 'headless-translations' ), array( 'status' => 400 ) );
			}
			if ( $batch && ( count( $batch ) >= self::MAX_ELEMENTS || $size + $length > self::MAX_CHARACTERS ) ) {
				$translated = $this->translate_batch( $url, $headers, $batch );
				if ( is_wp_error( $translated ) ) {
					return $translated;
				}
				$map   = array_merge( $map, $translated );
				$batch = array();
				$size  = 0;
			}
			$batch[ (string) $id ] = (string) $text;
			$size                 += $length;
		}
		if ( $batch ) {
			$translated = $this->translate_batch( $url, $headers, $batch );
			if ( is_wp_error( $translated ) ) {
				return $translated;
			}
			$map = array_merge( $map, $translated );
		}

		return new Result( $map, $this->type(), '' );
	}

	/**
	 * Send one bounded request and validate its response.
	 *
	 * @param string $url     Translate URL.
	 * @param array  $headers HTTP headers.
	 * @param array  $batch   ID-to-text map.
	 * @return array|WP_Error
	 */
	private function translate_batch( $url, $headers, $batch ) {
		$body = array();
		foreach ( $batch as $text ) {
			$body[] = array( 'Text' => $text );
		}
		$res = HttpClient::post( $url, $headers, wp_json_encode( $body ), $this->connection->timeout() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code    = (int) wp_remote_retrieve_response_code( $res );
		$headers = wp_remote_retrieve_headers( $res );
		$raw     = wp_remote_retrieve_body( $res );
		$decoded = json_decode( $raw, true );
		if ( 200 !== $code ) {
			return $this->http_error( $code, is_array( $headers ) ? $headers : (array) $headers, is_array( $decoded ) ? $decoded : $raw );
		}
		if ( ! is_array( $decoded ) || count( $decoded ) !== count( $batch ) ) {
			return new WP_Error( 'hlt_bad_reply', __( 'Azure Translator returned an incomplete response.', 'headless-translations' ), array( 'status' => 502 ) );
		}
		$map = array();
		foreach ( array_keys( $batch ) as $index => $id ) {
			$item = isset( $decoded[ $index ]['translations'][0]['text'] ) ? $decoded[ $index ]['translations'][0]['text'] : null;
			if ( ! is_string( $item ) ) {
				return new WP_Error( 'hlt_bad_reply', __( 'Azure Translator returned a missing or invalid translation.', 'headless-translations' ), array( 'status' => 502 ) );
			}
			$map[ $id ] = $item;
		}
		return $map;
	}

	/**
	 * Resolve the translate path for global or resource-specific endpoints.
	 *
	 * @return string|WP_Error
	 */
	private function endpoint() {
		$base  = $this->connection->base_url() ? $this->connection->base_url() : self::DEFAULT_BASE;
		$parts = wp_parse_url( $base );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || ( ! preg_match( '/^(api|api-nam|api-apc|api-eur)\.cognitive\.microsofttranslator\.com$/', $host ) && ! preg_match( '/^[a-z0-9-]+\.cognitiveservices\.azure\.com$/', $host ) ) ) {
			return new WP_Error( 'hlt_bad_url', __( 'Enter an official Azure Translator HTTPS endpoint.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		if ( false !== strpos( $host, '.cognitiveservices.azure.com' ) ) {
			if ( '' !== $path && '/translator/text/v3.0' !== $path ) {
				return new WP_Error( 'hlt_bad_url', __( 'Enter the Azure resource endpoint without an operation or query string.', 'headless-translations' ), array( 'status' => 400 ) );
			}
			$path = '/translator/text/v3.0';
		} elseif ( '' !== $path ) {
			return new WP_Error( 'hlt_bad_url', __( 'Enter the Azure Translator endpoint without an operation or query string.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return new WP_Error( 'hlt_bad_url', __( 'Enter the Azure Translator endpoint without credentials, a port, or query parameters.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		return 'https://' . $host . $path . '/translate';
	}

	/**
	 * Convert common WordPress locale spellings to Translator language codes.
	 *
	 * @param string $locale WordPress locale.
	 * @return string
	 */
	private static function language( $locale ) {
		$code = str_replace( '_', '-', (string) $locale );
		$map  = array(
			'en-us' => 'en',
			'en-gb' => 'en',
			'fr-fr' => 'fr',
			'es-es' => 'es',
			'de-de' => 'de',
			'it-it' => 'it',
			'zh-cn' => 'zh-Hans',
			'zh-sg' => 'zh-Hans',
			'zh-tw' => 'zh-Hant',
			'zh-hk' => 'zh-Hant',
			'nb-no' => 'nb',
		);
		$key  = strtolower( $code );
		return isset( $map[ $key ] ) ? $map[ $key ] : $code;
	}

	/**
	 * Verify the credential and endpoint with a minimal translation.
	 *
	 * @return true|WP_Error
	 */
	public function test() {
		$result = $this->translate_segments( array( 's0' => 'Hello' ), 'en', 'fr' );
		return is_wp_error( $result ) ? $result : true;
	}
}
