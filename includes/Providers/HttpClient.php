<?php
/**
 * HTTP client for provider requests, with SSRF protection.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the WordPress HTTP API for provider calls.
 *
 * Validates destinations against SSRF, refuses to follow cross-host redirects
 * (so credentials are never forwarded to an unexpected host), and classifies
 * transport/HTTP errors into a retryable/terminal taxonomy.
 */
class HttpClient {

	/**
	 * Validate a destination URL.
	 *
	 * For normal connections the URL must be HTTPS and pass WordPress's own SSRF
	 * validation (which rejects loopback, private ranges and unusual ports).
	 * Local/self-hosted endpoints are allowed only when the connection has
	 * deliberately opted in, which relaxes the check for that connection alone
	 * rather than weakening validation globally.
	 *
	 * @param string $url         Destination URL.
	 * @param bool   $allow_local Whether this connection permits local endpoints.
	 * @return string|WP_Error The URL if valid, WP_Error otherwise.
	 */
	public static function validate_url( $url, $allow_local = false ) {
		$url   = (string) $url;
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'hlt_bad_url', __( 'The connection URL is not a valid absolute URL.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( $allow_local ) {
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return new WP_Error( 'hlt_bad_url', __( 'The connection URL must use http or https.', 'headless-translations' ), array( 'status' => 400 ) );
			}
			return $url;
		}

		if ( 'https' !== $scheme ) {
			return new WP_Error( 'hlt_insecure_url', __( 'The connection URL must use HTTPS. Enable the local-endpoint option only for a deliberately configured self-hosted provider.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		if ( false === wp_http_validate_url( $url ) ) {
			return new WP_Error( 'hlt_blocked_url', __( 'The connection URL was blocked as unsafe (private, loopback or an unusual port).', 'headless-translations' ), array( 'status' => 400 ) );
		}
		return $url;
	}

	/**
	 * Perform a POST request to a validated provider endpoint.
	 *
	 * @param string $url         Destination URL (will be validated).
	 * @param array  $headers     Request headers.
	 * @param string $body        JSON (or other) request body.
	 * @param int    $timeout     Timeout in seconds.
	 * @param bool   $allow_local Whether local endpoints are permitted.
	 * @return array|WP_Error Raw wp_remote_* response array, or WP_Error.
	 */
	public static function post( $url, array $headers, $body, $timeout, $allow_local = false ) {
		$valid = self::validate_url( $url, $allow_local );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$res = wp_remote_post(
			$valid,
			array(
				'timeout'     => max( 1, (int) $timeout ),
				'redirection' => 0, // Never follow redirects: credentials stay on the validated host.
				'sslverify'   => true,
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		if ( is_wp_error( $res ) ) {
			// Transport failure (DNS, TLS, timeout): treat as retryable.
			$res->add_data( array( 'status' => 502 ) );
			return $res;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 300 && $code < 400 ) {
			return new WP_Error( 'hlt_redirect', __( 'The provider attempted a redirect, which is refused for safety.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		return $res;
	}

	/**
	 * Classify an HTTP status into retry behaviour.
	 *
	 * The optional decoded error body lets us tell a transient rate limit (worth
	 * retrying) apart from an exhausted quota or empty balance (not worth
	 * retrying, because only the account owner can fix it). Several providers
	 * report both with the same status code — OpenAI/Groq use HTTP 429 for each,
	 * Gemini uses 429 RESOURCE_EXHAUSTED, Anthropic reports an empty balance as a
	 * 400 — so the distinction lives in the body, not the status line.
	 *
	 * @param int               $code    HTTP status code.
	 * @param array|null        $headers Response headers (for Retry-After).
	 * @param array|string|null $body    Decoded error body (array) or raw string.
	 * @return array{retryable:bool,retry_after:int|null,reason:string}
	 */
	public static function classify( $code, $headers = null, $body = null ) {
		$retry_after = null;
		if ( is_array( $headers ) && isset( $headers['retry-after'] ) ) {
			$retry_after = is_numeric( $headers['retry-after'] ) ? (int) $headers['retry-after'] : null;
		}

		if ( self::looks_like_quota( $code, $body ) ) {
			return array(
				'retryable'   => false,
				'retry_after' => null,
				'reason'      => 'quota',
			);
		}
		if ( 429 === $code ) {
			return array(
				'retryable'   => true,
				'retry_after' => $retry_after,
				'reason'      => 'rate_limited',
			);
		}
		if ( 401 === $code || 403 === $code ) {
			return array(
				'retryable'   => false,
				'retry_after' => null,
				'reason'      => 'auth',
			);
		}
		if ( $code >= 500 ) {
			return array(
				'retryable'   => true,
				'retry_after' => $retry_after,
				'reason'      => 'server',
			);
		}
		if ( $code >= 400 ) {
			return array(
				'retryable'   => false,
				'retry_after' => null,
				'reason'      => 'request',
			);
		}
		return array(
			'retryable'   => false,
			'retry_after' => null,
			'reason'      => 'ok',
		);
	}

	/**
	 * Whether an error response indicates an exhausted quota, empty balance or
	 * a billing problem rather than a transient condition.
	 *
	 * A plain HTTP 402 (Payment Required) always qualifies. For 400/403/429 the
	 * body is inspected for provider markers (OpenAI insufficient_quota, Gemini
	 * RESOURCE_EXHAUSTED, Anthropic "credit balance is too low", and similar) so
	 * that an ordinary rate limit or bad request is not mistaken for one.
	 *
	 * @param int               $code HTTP status code.
	 * @param array|string|null $body Decoded error body (array) or raw string.
	 * @return bool
	 */
	private static function looks_like_quota( $code, $body ) {
		$code = (int) $code;
		if ( 402 === $code ) {
			return true;
		}
		if ( ! in_array( $code, array( 400, 403, 429 ), true ) ) {
			return false;
		}
		if ( 403 === $code && is_array( $body ) && isset( $body['error']['code'] ) && 403001 === (int) $body['error']['code'] ) {
			return true;
		}

		$hay = '';
		if ( is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ) {
			foreach ( array( 'type', 'code', 'status', 'message' ) as $key ) {
				if ( isset( $body['error'][ $key ] ) && is_scalar( $body['error'][ $key ] ) ) {
					$hay .= ' ' . strtolower( (string) $body['error'][ $key ] );
				}
			}
		} elseif ( is_string( $body ) ) {
			$hay = strtolower( $body );
		}
		if ( '' === $hay ) {
			return false;
		}

		$needles = array(
			'insufficient_quota',
			'insufficient quota',
			'exceeded your current quota',
			'quota',
			'resource_exhausted',
			'billing',
			'credit balance',
			'credit_balance',
			'out of credit',
			'balance is too low',
			'payment required',
		);
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $hay, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}
