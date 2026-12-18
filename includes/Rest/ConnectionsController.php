<?php
/**
 * Managing AI connections (REST v2, administrators only).
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

use HLT\Providers\Connections;
use HLT\Providers\Factory;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD and connectivity testing for connections. Credentials are never
 * returned; responses only indicate whether a key is configured and its source.
 */
class ConnectionsController {

	const NS = 'hlt/v2';

	/**
	 * Connections repository.
	 *
	 * @var Connections
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @param Connections|null $connections Repository.
	 */
	public function __construct( $connections = null ) {
		$this->connections = $connections ? $connections : new Connections();
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		register_rest_route(
			self::NS,
			'/connections',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( $this, 'can_manage' ),
					'callback'            => array( $this, 'index' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( $this, 'can_manage' ),
					'callback'            => array( $this, 'save' ),
					'args'                => array(
						'id'   => array(
							'type'     => 'string',
							'required' => true,
						),
						'name' => array( 'type' => 'string' ),
						'type' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/connections/(?P<id>[A-Za-z0-9_\-]+)',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => array( $this, 'can_manage' ),
				'callback'            => array( $this, 'delete' ),
			)
		);

		register_rest_route(
			self::NS,
			'/connections/(?P<id>[A-Za-z0-9_\-]+)/test',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_manage' ),
				'callback'            => array( $this, 'test' ),
			)
		);
	}

	/**
	 * Permission callback.
	 *
	 * @return bool|WP_Error
	 */
	public function can_manage() {
		return Permissions::can_manage()
			? true
			: new WP_Error( 'hlt_forbidden', __( 'You cannot manage connections.', 'headless-translations' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * List connections (public representation) and available provider types.
	 *
	 * @return WP_REST_Response
	 */
	public function index() {
		$out = array();
		foreach ( $this->connections->all() as $connection ) {
			$out[] = $this->connections->to_public( $connection );
		}
		return new WP_REST_Response(
			array(
				'connections' => $out,
				'types'       => array_keys( Factory::types() ),
				'default'     => (string) get_option( Connections::DEFAULT_OPTION, '' ),
			),
			200
		);
	}

	/**
	 * Create or update a connection.
	 *
	 * A blank key preserves the existing one; remove_key explicitly clears it.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( $req ) {
		$data = array(
			'id'       => sanitize_key( (string) $req['id'] ),
			'name'     => sanitize_text_field( (string) $req->get_param( 'name' ) ),
			'type'     => sanitize_key( (string) $req->get_param( 'type' ) ),
			'model'    => sanitize_text_field( (string) $req->get_param( 'model' ) ),
			'base_url' => esc_url_raw( (string) $req->get_param( 'base_url' ) ),
			'region'   => sanitize_text_field( (string) $req->get_param( 'region' ) ),
			'timeout'  => (int) $req->get_param( 'timeout' ),
			'enabled'  => (bool) $req->get_param( 'enabled' ),
			'local'    => (bool) $req->get_param( 'local' ),
		);
		if ( $data['timeout'] <= 0 ) {
			$data['timeout'] = 120;
		}

		$connection = $this->connections->save( $data );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		if ( $req->get_param( 'remove_key' ) ) {
			$this->connections->set_secret( $data['id'], null );
		} else {
			// '' keeps the existing key; a non-empty value replaces it.
			$this->connections->set_secret( $data['id'], (string) $req->get_param( 'key' ) );
		}

		if ( $req->get_param( 'make_default' ) ) {
			update_option( Connections::DEFAULT_OPTION, $data['id'], false );
		}

		return new WP_REST_Response( $this->connections->to_public( $this->connections->get( $data['id'] ) ), 200 );
	}

	/**
	 * Delete a connection.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public function delete( $req ) {
		$id = sanitize_key( (string) $req['id'] );
		$this->connections->remove( $id );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * Test a connection's credentials/connectivity.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function test( $req ) {
		$id       = sanitize_key( (string) $req['id'] );
		$provider = ( new Factory( $this->connections ) )->for_connection( $id );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		$result = $provider->test();
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			return new WP_REST_Response(
				array(
					'ok'     => false,
					'error'  => $result->get_error_message(),
					'reason' => ( is_array( $data ) && ! empty( $data['reason'] ) ) ? (string) $data['reason'] : '',
				),
				200
			);
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
