<?php
/**
 * Google Gemini native API adapter.
 *
 * Uses the generativeLanguage generateContent endpoint with a JSON response
 * mime type. The API key is sent via the x-goog-api-key header rather than in
 * the URL, so it does not leak into logs that record request URLs.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adapter for Gemini's native generateContent API.
 */
class Gemini extends AbstractProvider {

	/**
	 * Default base URL for the native Gemini API.
	 */
	const DEFAULT_BASE = 'https://generativelanguage.googleapis.com/v1beta/';

	/**
	 * The provider type slug.
	 *
	 * @return string
	 */
	public function type() {
		return 'gemini';
	}

	/**
	 * Translate segments into the target locale.
	 *
	 * @param array<string,string> $segments      Source segments keyed by id.
	 * @param string               $source_locale Source locale code.
	 * @param string               $target_locale Target locale code.
	 * @param array                $context       Optional per-call context.
	 * @return Result|\WP_Error
	 */
	public function translate_segments( array $segments, $source_locale, $target_locale, array $context = array() ) {
		$secret = $this->require_secret();
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}
		if ( ! $segments ) {
			return new Result( array(), $this->type(), $this->connection->model() );
		}

		$base  = $this->connection->base_url() ? $this->connection->base_url() : self::DEFAULT_BASE;
		$model = rawurlencode( $this->connection->model() );
		$url   = trailingslashit( $base ) . 'models/' . $model . ':generateContent';

		$body = wp_json_encode(
			array(
				'systemInstruction' => array(
					'parts' => array(
						array( 'text' => $this->instruction( $source_locale, $target_locale ) ),
					),
				),
				'contents'          => array(
					array(
						'role'  => 'user',
						'parts' => array(
							array( 'text' => wp_json_encode( $segments ) ),
						),
					),
				),
				'generationConfig'  => array(
					'temperature'      => 0,
					'responseMimeType' => 'application/json',
				),
			)
		);

		$res = HttpClient::post(
			$url,
			array(
				'x-goog-api-key' => $secret,
				'Content-Type'   => 'application/json',
			),
			$body,
			$this->connection->timeout(),
			$this->connection->allows_local()
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code    = (int) wp_remote_retrieve_response_code( $res );
		$headers = wp_remote_retrieve_headers( $res );
		$decoded = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( 200 !== $code ) {
			$message = isset( $decoded['error']['message'] ) ? $decoded['error']['message'] : '';
			return $this->http_error( $code, is_array( $headers ) ? $headers : (array) $headers, (string) $message );
		}

		$candidate = isset( $decoded['candidates'][0] ) ? $decoded['candidates'][0] : null;
		if ( ! $candidate ) {
			$reason = isset( $decoded['promptFeedback']['blockReason'] ) ? $decoded['promptFeedback']['blockReason'] : '';
			if ( '' !== $reason ) {
				/* translators: %s: provider block reason */
				return new WP_Error( 'hlt_refused', sprintf( __( 'The provider refused the request: %s', 'headless-translations' ), $reason ), array( 'status' => 502 ) );
			}
			return new WP_Error( 'hlt_bad_reply', __( 'The provider returned no candidates.', 'headless-translations' ), array( 'status' => 502 ) );
		}
		if ( isset( $candidate['finishReason'] ) && 'MAX_TOKENS' === $candidate['finishReason'] ) {
			return new WP_Error( 'hlt_truncated', __( 'The response was cut off (token limit). Reduce the content or raise the model limit.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		$text = '';
		if ( isset( $candidate['content']['parts'] ) && is_array( $candidate['content']['parts'] ) ) {
			foreach ( $candidate['content']['parts'] as $part ) {
				if ( isset( $part['text'] ) ) {
					$text .= $part['text'];
				}
			}
		}

		$map = $this->parse_map( $text );
		if ( is_wp_error( $map ) ) {
			return $map;
		}
		return new Result( $map, $this->type(), $this->connection->model() );
	}

	/**
	 * Perform a lightweight connectivity/credential test.
	 *
	 * @return true|\WP_Error
	 */
	public function test() {
		$result = $this->translate_segments( array( 's0' => 'Hello' ), 'en', 'fr' );
		return is_wp_error( $result ) ? $result : true;
	}
}
