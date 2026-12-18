<?php
/**
 * Repository for named AI connections and their secrets.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes connection records and resolves their credentials.
 *
 * Connection records live in the hlt_connections option. Credentials are stored
 * apart (hlt_connection_secrets) and may be overridden by a constant or
 * environment variable for server-side configuration. Secrets are resolved only
 * on the server and are never placed in a public representation.
 */
class Connections {

	/**
	 * Option holding the non-secret connection records.
	 */
	const OPTION = 'hlt_connections';

	/**
	 * Option holding stored credentials keyed by connection id.
	 */
	const SECRETS = 'hlt_connection_secrets';

	/**
	 * Option holding the default connection id.
	 */
	const DEFAULT_OPTION = 'hlt_default_connection';

	/**
	 * All connections.
	 *
	 * @return Connection[] Keyed by id.
	 */
	public function all() {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( $raw as $id => $data ) {
			if ( ! is_array( $data ) ) {
				continue;
			}
			$data['id']          = (string) $id;
			$out[ (string) $id ] = new Connection( $data );
		}
		return $out;
	}

	/**
	 * Get one connection by id.
	 *
	 * @param string $id Connection id.
	 * @return Connection|null
	 */
	public function get( $id ) {
		$all = $this->all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * The default connection: the configured default, else the first enabled one.
	 *
	 * @return Connection|null
	 */
	public function default_connection() {
		$all = $this->all();
		$id  = (string) get_option( self::DEFAULT_OPTION, '' );
		if ( '' !== $id && isset( $all[ $id ] ) && $all[ $id ]->enabled() ) {
			return $all[ $id ];
		}
		foreach ( $all as $connection ) {
			if ( $connection->enabled() ) {
				return $connection;
			}
		}
		return null;
	}

	/**
	 * Whether a connection can actually run a translation: it exists, is enabled,
	 * has any required model, and has a resolvable API key.
	 *
	 * @param string $id Connection id ('' = the default connection).
	 * @return array{ok:bool,reason:string,message:string}
	 */
	public function readiness( $id ) {
		$connection = '' !== (string) $id ? $this->get( $id ) : $this->default_connection();

		if ( ! $connection ) {
			return array(
				'ok'      => false,
				'reason'  => 'no_connection',
				'message' => __( 'No AI connection is configured. Add and test one under Translations → AI connections before translating.', 'headless-translations' ),
			);
		}

		$name = '' !== $connection->name() ? $connection->name() : $connection->id();

		if ( ! $connection->enabled() ) {
			return array(
				'ok'      => false,
				'reason'  => 'disabled',
				/* translators: %s: connection name */
				'message' => sprintf( __( 'The AI connection "%s" is disabled. Enable it under Translations → AI connections.', 'headless-translations' ), $name ),
			);
		}
		if ( ! $this->has_secret( $connection->id() ) ) {
			return array(
				'ok'      => false,
				'reason'  => 'no_key',
				/* translators: %s: connection name */
				'message' => sprintf( __( 'The AI connection "%s" has no API key. Add and test a key under Translations → AI connections before translating.', 'headless-translations' ), $name ),
			);
		}
		if ( 'azure' !== $connection->type() && '' === $connection->model() ) {
			return array(
				'ok'      => false,
				'reason'  => 'no_model',
				/* translators: %s: connection name */
				'message' => sprintf( __( 'The AI connection "%s" has no model set. Set one under Translations → AI connections.', 'headless-translations' ), $name ),
			);
		}

		return array(
			'ok'      => true,
			'reason'  => '',
			'message' => '',
		);
	}

	/**
	 * Convenience: whether a connection is ready to run a translation.
	 *
	 * @param string $id Connection id ('' = default).
	 * @return bool
	 */
	public function is_ready( $id ) {
		$readiness = $this->readiness( $id );
		return ! empty( $readiness['ok'] );
	}

	/**
	 * Resolve the credential for a connection, server-side only.
	 *
	 * Precedence: a defined constant, then an environment variable, then the
	 * stored secret. Returns an empty string when none is configured.
	 *
	 * @param string $id Connection id.
	 * @return string
	 */
	public function secret_for( $id ) {
		$suffix = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '_', (string) $id ) );

		$constant = 'HLT_CONNECTION_KEY_' . $suffix;
		if ( defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return (string) constant( $constant );
		}

		$env = getenv( 'HLT_CONNECTION_KEY_' . $suffix );
		if ( false !== $env && '' !== $env ) {
			return (string) $env;
		}

		$secrets = get_option( self::SECRETS, array() );
		$secrets = is_array( $secrets ) ? $secrets : array();
		return isset( $secrets[ $id ] ) ? (string) $secrets[ $id ] : '';
	}

	/**
	 * Whether a credential is configured for a connection (without revealing it).
	 *
	 * @param string $id Connection id.
	 * @return bool
	 */
	public function has_secret( $id ) {
		return '' !== $this->secret_for( $id );
	}

	/**
	 * A representation safe to return in REST/admin: never includes the secret.
	 *
	 * @param Connection $connection Connection.
	 * @return array
	 */
	public function to_public( Connection $connection ) {
		$data             = $connection->to_array();
		$data['has_key']  = $this->has_secret( $connection->id() );
		$data['key_from'] = $this->secret_source( $connection->id() );
		return $data;
	}

	/**
	 * Where the credential comes from, for display only.
	 *
	 * @param string $id Connection id.
	 * @return string One of constant|env|stored|none.
	 */
	public function secret_source( $id ) {
		$suffix   = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '_', (string) $id ) );
		$constant = 'HLT_CONNECTION_KEY_' . $suffix;
		if ( defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return 'constant';
		}
		$env = getenv( 'HLT_CONNECTION_KEY_' . $suffix );
		if ( false !== $env && '' !== $env ) {
			return 'env';
		}
		$secrets = get_option( self::SECRETS, array() );
		$secrets = is_array( $secrets ) ? $secrets : array();
		return ( isset( $secrets[ $id ] ) && '' !== (string) $secrets[ $id ] ) ? 'stored' : 'none';
	}

	/**
	 * Create or update a connection record (non-secret fields).
	 *
	 * @param array $data Connection data (must include a non-empty id).
	 * @return Connection|\WP_Error
	 */
	public function save( array $data ) {
		$id = isset( $data['id'] ) ? sanitize_key( $data['id'] ) : '';
		if ( '' === $id ) {
			return new \WP_Error( 'hlt_bad_connection', __( 'A connection id is required.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		$data['id'] = $id;

		$raw        = get_option( self::OPTION, array() );
		$raw        = is_array( $raw ) ? $raw : array();
		$connection = new Connection( $data );
		$raw[ $id ] = $connection->to_array();
		update_option( self::OPTION, $raw, false );
		return $connection;
	}

	/**
	 * Store (or clear) a connection's credential.
	 *
	 * An empty string leaves any existing stored secret untouched; pass null to
	 * explicitly remove it.
	 *
	 * @param string      $id     Connection id.
	 * @param string|null $secret New secret, '' to keep, null to remove.
	 * @return void
	 */
	public function set_secret( $id, $secret ) {
		$secrets = get_option( self::SECRETS, array() );
		$secrets = is_array( $secrets ) ? $secrets : array();

		if ( null === $secret ) {
			unset( $secrets[ $id ] );
		} elseif ( '' !== (string) $secret ) {
			$secrets[ $id ] = (string) $secret;
		}
		// '' means "keep existing": no change.

		update_option( self::SECRETS, $secrets, false );
	}

	/**
	 * Remove a connection and its stored secret.
	 *
	 * @param string $id Connection id.
	 * @return void
	 */
	public function remove( $id ) {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		unset( $raw[ $id ] );
		update_option( self::OPTION, $raw, false );
		$this->set_secret( $id, null );
	}
}
