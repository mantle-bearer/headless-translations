<?php
/**
 * OpenAI-compatible chat-completions adapter.
 *
 * Works with any service exposing an OpenAI-style /chat/completions endpoint
 * (OpenAI, Gemini's OpenAI-compatible endpoint, Groq, Mistral, a local Ollama
 * server, and others). The base URL is configurable per connection.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adapter for OpenAI-compatible chat APIs.
 */
class OpenAICompatible extends AbstractProvider {

	/**
	 * The provider type slug.
	 *
	 * @return string
	 */
	public function type() {
		return 'openai';
	}

	/**
	 * The effective base URL: the connection's, or this provider's default.
	 *
	 * @return string
	 */
	protected function base_url() {
		$base = $this->connection->base_url();
		return '' !== $base ? $base : $this->default_base();
	}

	/**
	 * The default base URL when the connection does not set one.
	 *
	 * @return string
	 */
	protected function default_base() {
		return HLT_DEFAULT_URL;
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

		$url  = trailingslashit( $this->base_url() ) . 'chat/completions';
		$body = wp_json_encode(
			array(
				'model'           => $this->connection->model(),
				'temperature'     => 0,
				'response_format' => array( 'type' => 'json_object' ),
				'messages'        => array(
					array(
						'role'    => 'system',
						'content' => $this->instruction( $source_locale, $target_locale ),
					),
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
				'Authorization' => 'Bearer ' . $secret,
				'Content-Type'  => 'application/json',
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

		$choice = isset( $decoded['choices'][0] ) ? $decoded['choices'][0] : null;
		if ( ! $choice ) {
			return new WP_Error( 'hlt_bad_reply', __( 'The provider returned no choices.', 'headless-translations' ), array( 'status' => 502 ) );
		}
		if ( isset( $choice['finish_reason'] ) && 'length' === $choice['finish_reason'] ) {
			return new WP_Error( 'hlt_truncated', __( 'The response was cut off (token limit). Reduce the content or raise the model limit.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		$content = isset( $choice['message']['content'] ) ? (string) $choice['message']['content'] : '';
		$map     = $this->parse_map( $content );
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
