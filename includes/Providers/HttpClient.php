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
	 * @param int        $code    HTTP status code.
	 * @param array|null $headers Response headers (for Retry-After).
	 * @return array{retryable:bool,retry_after:int|null,reason:string}
	 */
	public static function classify( $code, $headers = null ) {
		$retry_after = null;
		if ( is_array( $headers ) && isset( $headers['retry-after'] ) ) {
			$retry_after = is_numeric( $headers['retry-after'] ) ? (int) $headers['retry-after'] : null;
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
}
