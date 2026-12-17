<?php
/**
 * Authenticated per-post translation management (REST v2).
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

use HLT\Storage\TranslationStore;
use HLT\Support\Locales;
use HLT\Support\Sanitize;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, edits and deletes stored translations for a post, with full state.
 *
 * Unlike the public `translations` field, these routes require edit access to
 * the post and expose provenance/state for authorized administrative use.
 */
class TranslationsController {

	/**
	 * Namespace.
	 */
	const NS = 'hlt/v2';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/translations',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( $this, 'can_edit' ),
					'callback'            => array( $this, 'index' ),
					'args'                => array(
						'id'     => array( 'type' => 'integer' ),
						'locale' => array( 'type' => 'string' ),
					),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( $this, 'can_edit' ),
					'callback'            => array( $this, 'upsert' ),
					'args'                => array(
						'id'           => array( 'type' => 'integer' ),
						'translations' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/posts/(?P<id>\d+)/translations/(?P<locale>[A-Za-z0-9_-]+)',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => array( $this, 'can_edit' ),
				'callback'            => array( $this, 'delete' ),
				'args'                => array(
					'id'     => array( 'type' => 'integer' ),
					'locale' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Permission callback: the post must exist and be editable.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return bool|WP_Error
	 */
	public function can_edit( $req ) {
		$id = (int) $req['id'];
		if ( ! get_post( $id ) ) {
			return new WP_Error( 'hlt_not_found', __( 'Post not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		return Permissions::can_edit_post( $id )
			? true
			: new WP_Error( 'hlt_forbidden', __( 'You cannot edit this post.', 'headless-translations' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * List translations (with state) for a post, optionally one locale.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public function index( $req ) {
		$id           = (int) $req['id'];
		$only         = isset( $req['locale'] ) ? (string) $req['locale'] : '';
		$translations = TranslationStore::get( $id );
		$state        = TranslationStore::get_state( $id );

		$out = array();
		foreach ( $translations as $locale => $row ) {
			if ( '' !== $only && $locale !== $only ) {
				continue;
			}
			$s              = isset( $state[ $locale ] ) ? $state[ $locale ] : array();
			$out[ $locale ] = array(
				'title'        => isset( $row['title'] ) ? $row['title'] : '',
				'excerpt'      => isset( $row['excerpt'] ) ? $row['excerpt'] : '',
				'content'      => isset( $row['content'] ) ? $row['content'] : '',
				'label'        => Locales::label( $locale ),
				'version'      => isset( $s['version'] ) ? (int) $s['version'] : 0,
				'generated_at' => isset( $s['generated_at'] ) ? $s['generated_at'] : null,
				'provider'     => isset( $s['provider'] ) ? $s['provider'] : null,
				'model'        => isset( $s['model'] ) ? $s['model'] : null,
				'manual'       => ! empty( $s['manual'] ),
				'outdated'     => ! empty( $s['outdated'] ),
			);
		}

		return new WP_REST_Response( array( 'translations' => $out ), 200 );
	}

	/**
	 * Upsert (merge) one or more locale translations. Omitted locales are kept.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upsert( $req ) {
		$id    = (int) $req['id'];
		$input = $req['translations'];
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'hlt_invalid', __( 'translations must be an object keyed by locale.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		$clean = Sanitize::translations( $input );
		if ( ! $clean ) {
			return new WP_Error( 'hlt_invalid', __( 'No valid locales were provided.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		TranslationStore::merge( $id, $clean, true );
		return $this->index( $req );
	}

	/**
	 * Delete one locale's translation.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete( $req ) {
		$id      = (int) $req['id'];
		$locale  = (string) $req['locale'];
		$removed = TranslationStore::delete_locale( $id, $locale );
		if ( ! $removed ) {
			return new WP_Error( 'hlt_not_found', __( 'No translation exists for that locale.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'locale'  => $locale,
			),
			200
		);
	}
}
