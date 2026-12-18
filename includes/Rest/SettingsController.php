<?php
/**
 * Reading and updating plugin settings (REST v2, administrators only).
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

use HLT\Support\Locales;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes a whitelisted, sanitized subset of plugin settings.
 */
class SettingsController {

	const NS = 'hlt/v2';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( $this, 'can_manage' ),
					'callback'            => array( $this, 'show' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( $this, 'can_manage' ),
					'callback'            => array( $this, 'update' ),
				),
			)
		);
	}

	/**
	 * Permission callback.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_manage() {
		return Permissions::can_manage()
			? true
			: new \WP_Error( 'hlt_forbidden', __( 'You cannot manage settings.', 'headless-translations' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Current settings.
	 *
	 * @return WP_REST_Response
	 */
	public function show() {
		return new WP_REST_Response(
			array(
				'locales'                  => Locales::all(),
				'source_locale'            => Locales::source(),
				'queue_paused'             => (bool) get_option( 'hlt_queue_paused', false ),
				'batch_per_run'            => \HLT\Queue\Scheduler::per_run(),
				'fallbacks'                => array_values( (array) get_option( 'hlt_fallbacks', array() ) ),
				'translate_alt'            => (bool) get_option( 'hlt_translate_alt', false ),
				'delete_data_on_uninstall' => (bool) get_option( 'hlt_delete_data_on_uninstall', false ),
				'batch_limit'              => BatchesController::item_limit(),
				'automation'               => array(
					'enabled'        => (bool) get_option( 'hlt_auto_enabled', false ),
					'post_types'     => (array) get_option( 'hlt_auto_post_types', array() ),
					'locales'        => (array) get_option( 'hlt_auto_locales', array() ),
					'connection'     => (string) get_option( 'hlt_auto_connection', '' ),
					'retranslate'    => (bool) get_option( 'hlt_auto_retranslate', false ),
					'protect_manual' => (bool) get_option( 'hlt_auto_protect_manual', true ),
				),
				'acf_fields'               => (array) get_option( 'hlt_acf_fields', array() ),
				'acf_public'               => (array) get_option( 'hlt_acf_public', array() ),
			),
			200
		);
	}

	/**
	 * Update settings.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public function update( $req ) {
		if ( null !== $req->get_param( 'locales' ) ) {
			$codes = array_filter( array_map( 'trim', (array) $req->get_param( 'locales' ) ), array( Locales::class, 'is_valid' ) );
			update_option( 'hlt_locales', implode( ',', array_values( array_unique( $codes ) ) ) );
		}
		if ( null !== $req->get_param( 'source_locale' ) ) {
			$src = (string) $req->get_param( 'source_locale' );
			update_option( 'hlt_source_locale', Locales::is_valid( $src ) ? $src : '' );
		}
		if ( null !== $req->get_param( 'queue_paused' ) ) {
			update_option( 'hlt_queue_paused', (bool) $req->get_param( 'queue_paused' ) );
		}
		if ( null !== $req->get_param( 'batch_per_run' ) ) {
			$per = (int) $req->get_param( 'batch_per_run' );
			$per = max( 1, min( 200, $per ) );
			update_option( 'hlt_batch_per_run', $per );
		}
		if ( null !== $req->get_param( 'batch_limit' ) ) {
			$limit = max( 1, min( 200, (int) $req->get_param( 'batch_limit' ) ) );
			update_option( 'hlt_batch_limit', $limit );
		}
		if ( null !== $req->get_param( 'fallbacks' ) ) {
			$ids = array_values( array_filter( array_map( 'sanitize_key', (array) $req->get_param( 'fallbacks' ) ) ) );
			update_option( 'hlt_fallbacks', array_values( array_unique( $ids ) ) );
		}
		if ( null !== $req->get_param( 'translate_alt' ) ) {
			update_option( 'hlt_translate_alt', (bool) $req->get_param( 'translate_alt' ) );
		}
		if ( null !== $req->get_param( 'delete_data_on_uninstall' ) ) {
			update_option( 'hlt_delete_data_on_uninstall', (bool) $req->get_param( 'delete_data_on_uninstall' ) );
		}

		$automation = $req->get_param( 'automation' );
		if ( is_array( $automation ) ) {
			if ( isset( $automation['enabled'] ) ) {
				update_option( 'hlt_auto_enabled', (bool) $automation['enabled'] );
			}
			if ( isset( $automation['post_types'] ) ) {
				update_option( 'hlt_auto_post_types', array_values( array_map( 'sanitize_key', (array) $automation['post_types'] ) ) );
			}
			if ( isset( $automation['locales'] ) ) {
				$codes = array_filter( array_map( 'trim', (array) $automation['locales'] ), array( Locales::class, 'is_valid' ) );
				update_option( 'hlt_auto_locales', array_values( array_unique( $codes ) ) );
			}
			if ( isset( $automation['connection'] ) ) {
				update_option( 'hlt_auto_connection', sanitize_key( (string) $automation['connection'] ) );
			}
			if ( isset( $automation['retranslate'] ) ) {
				update_option( 'hlt_auto_retranslate', (bool) $automation['retranslate'] );
			}
			if ( isset( $automation['protect_manual'] ) ) {
				update_option( 'hlt_auto_protect_manual', (bool) $automation['protect_manual'] );
			}
		}

		if ( null !== $req->get_param( 'acf_fields' ) ) {
			update_option( 'hlt_acf_fields', $this->sanitize_field_map( $req->get_param( 'acf_fields' ) ) );
		}
		if ( null !== $req->get_param( 'acf_public' ) ) {
			update_option( 'hlt_acf_public', $this->sanitize_field_map( $req->get_param( 'acf_public' ) ) );
		}

		return $this->show();
	}

	/**
	 * Sanitize a post_type => [field keys] map.
	 *
	 * @param mixed $map Raw input.
	 * @return array<string,string[]>
	 */
	private function sanitize_field_map( $map ) {
		$out = array();
		if ( ! is_array( $map ) ) {
			return $out;
		}
		foreach ( $map as $post_type => $keys ) {
			$pt = sanitize_key( (string) $post_type );
			if ( '' === $pt ) {
				continue;
			}
			$out[ $pt ] = array_values( array_map( 'sanitize_key', (array) $keys ) );
		}
		return $out;
	}
}
