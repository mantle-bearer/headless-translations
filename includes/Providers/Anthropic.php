<?php
/**
 * Anthropic native Messages API adapter.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adapter for Anthropic's Messages API.
 */
class Anthropic extends AbstractProvider {

	/**
	 * Default base URL for the Anthropic API.
	 */
	const DEFAULT_BASE = 'https://api.anthropic.com/v1/';

	/**
	 * Anthropic API version header value.
	 */
	const API_VERSION = '2023-06-01';

	/**
	 * Default maximum output tokens when none is configured.
	 */
	const DEFAULT_MAX_TOKENS = 8192;

	/**
	 * The provider type slug.
	 *
	 * @return string
	 */
	public function type() {
		return 'anthropic';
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

		$base       = $this->connection->base_url() ? $this->connection->base_url() : self::DEFAULT_BASE;
		$url        = trailingslashit( $base ) . 'messages';
		$max_tokens = isset( $context['max_tokens'] ) ? (int) $context['max_tokens'] : self::DEFAULT_MAX_TOKENS;

		$body = wp_json_encode(
			array(
				'model'       => $this->connection->model(),
				'max_tokens'  => $max_tokens,
				'temperature' => 0,
				'system'      => $this->instruction( $source_locale, $target_locale ),
				'messages'    => array(
					array(
						'role'    => 'user',
						'content' => wp_json_encode( $segments ),
					),
				),
			)
		);

		$res = HttpClient::post(
			$url,
			array(
				'x-api-key'         => $secret,
				'anthropic-version' => self::API_VERSION,
				'Content-Type'      => 'application/json',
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

		if ( isset( $decoded['stop_reason'] ) && 'max_tokens' === $decoded['stop_reason'] ) {
			return new WP_Error( 'hlt_truncated', __( 'The response was cut off (token limit). Reduce the content or raise the model limit.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		$text = '';
		if ( isset( $decoded['content'] ) && is_array( $decoded['content'] ) ) {
			foreach ( $decoded['content'] as $block ) {
				if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
					$text .= $block['text'];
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
