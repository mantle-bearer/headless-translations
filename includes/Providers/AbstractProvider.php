<?php
/**
 * Shared behaviour for provider adapters.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

use HLT\Support\Locales;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Base class: prompt construction, JSON parsing and error helpers common to
 * every adapter. Provider-specific request/response handling stays in subclasses.
 */
abstract class AbstractProvider implements ProviderInterface {

	/**
	 * Connection configuration.
	 *
	 * @var Connection
	 */
	protected $connection;

	/**
	 * Resolved credential (server-side only).
	 *
	 * @var string
	 */
	protected $secret;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection Connection.
	 * @param string     $secret     Resolved credential.
	 */
	public function __construct( Connection $connection, $secret ) {
		$this->connection = $connection;
		$this->secret     = (string) $secret;
	}

	/**
	 * The instruction/system prompt for the translation task.
	 *
	 * @param string $source_locale Source locale.
	 * @param string $target_locale Target locale.
	 * @return string
	 */
	protected function instruction( $source_locale, $target_locale ) {
		$source = Locales::label( $source_locale ) . ' (' . $source_locale . ')';
		$target = Locales::label( $target_locale ) . ' (' . $target_locale . ')';

		return 'You are a professional translator. You receive a JSON object whose values are text segments from a single article, in ' . $source . '. '
			. 'Translate every value into ' . $target . '. '
			. 'Rules: (1) Keep every object key exactly as given. (2) Do not add, remove, split or merge keys. '
			. '(3) Any placeholder token (a run of characters between the Unicode markers U+E000 and U+E001) must be copied verbatim, unchanged and in place. '
			. '(4) Translate only natural-language text; keep numbers, code, URLs and markup as they are. '
			. '(5) Return ONLY a JSON object mapping each original key to its translated string. No commentary, no code fences.';
	}

	/**
	 * Lenient extraction of a JSON id => string map from a model reply.
	 *
	 * @param string $text Raw reply text.
	 * @return array<string,string>|WP_Error
	 */
	protected function parse_map( $text ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return new WP_Error( 'hlt_empty', __( 'The model returned an empty response.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		// Strip code fences if present.
		$text = preg_replace( '/^```[a-zA-Z]*\s*|\s*```$/', '', $text );

		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( false === $start || false === $end || $end <= $start ) {
			return new WP_Error( 'hlt_bad_reply', __( 'The model did not return a JSON object. Try again or use a different model.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		$json    = substr( $text, $start, $end - $start + 1 );
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'hlt_bad_reply', __( 'The model reply was not valid JSON.', 'headless-translations' ), array( 'status' => 502 ) );
		}

		$map = array();
		foreach ( $decoded as $key => $value ) {
			if ( is_scalar( $value ) || null === $value ) {
				$map[ (string) $key ] = (string) $value;
			} else {
				return new WP_Error( 'hlt_bad_reply', __( 'The model returned a non-text value for a segment.', 'headless-translations' ), array( 'status' => 502 ) );
			}
		}
		return $map;
	}

	/**
	 * Build a WP_Error for a non-2xx HTTP response, carrying retry metadata.
	 *
	 * The decoded response body is classified so the stored/displayed message
	 * leads with a plain-language category (out of quota, rate limited, bad key,
	 * …) followed by the provider's own explanation. The category is also exposed
	 * in the error data as `reason`, for the queue and admin UI.
	 *
	 * @param int               $code    HTTP status code.
	 * @param array             $headers Response headers.
	 * @param array|string|null $body    Decoded provider error body, or a string.
	 * @return WP_Error
	 */
	protected function http_error( $code, $headers, $body ) {
		$message = '';
		if ( is_array( $body ) && isset( $body['error']['message'] ) && is_scalar( $body['error']['message'] ) ) {
			$message = (string) $body['error']['message'];
		} elseif ( is_array( $body ) && isset( $body['message'] ) && is_scalar( $body['message'] ) ) {
			$message = (string) $body['message'];
		} elseif ( is_string( $body ) ) {
			$message = $body;
		}

		$class  = HttpClient::classify( $code, $headers, $body );
		$lead   = $this->reason_lead( $class['reason'] );
		$detail = '' !== $message ? $message : 'HTTP ' . $code;

		return new WP_Error(
			'hlt_provider',
			'' !== $lead ? $lead . ' ' . $detail : $detail,
			array(
				'status'      => 502,
				'http_status' => $code,
				'retryable'   => $class['retryable'],
				'retry_after' => $class['retry_after'],
				'reason'      => $class['reason'],
			)
		);
	}

	/**
	 * A short, translatable lead sentence for an error category.
	 *
	 * @param string $reason Classification reason.
	 * @return string
	 */
	protected function reason_lead( $reason ) {
		switch ( $reason ) {
			case 'quota':
				return __( 'Out of quota or credit — the provider rejected the request for billing/quota reasons. Check your account balance or plan limits.', 'headless-translations' );
			case 'rate_limited':
				return __( 'Rate limited by the provider — this will be retried automatically.', 'headless-translations' );
			case 'auth':
				return __( 'Authentication failed — check the API key for this connection.', 'headless-translations' );
			case 'server':
				return __( 'The provider reported a server error — this will be retried automatically.', 'headless-translations' );
			case 'request':
				return __( 'The provider rejected the request.', 'headless-translations' );
			default:
				return __( 'Translation provider error:', 'headless-translations' );
		}
	}

	/**
	 * The resolved credential, or a WP_Error when none is configured.
	 *
	 * @return string|WP_Error
	 */
	protected function require_secret() {
		if ( '' === $this->secret ) {
			return new WP_Error( 'hlt_no_key', __( 'This connection has no API key configured.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		return $this->secret;
	}
}
