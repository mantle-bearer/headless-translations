<?php
/**
 * Backward-compatible REST surface (Stage 1, preserved from v1.1.0).
 *
 * Registers the public `translations` field and the POST /hlt/v1/translate
 * route exactly as before. Richer v2 endpoints are added in a later stage; this
 * surface must keep its shape and behaviour for existing consumers.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

use HLT\ACF\AcfFields;
use HLT\Storage\TranslationStore;
use HLT\Support\Locales;
use HLT\Support\PostTypes;
use HLT\Translation\TranslationService;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the legacy REST field and translate route.
 */
class V1Compat {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register the `translations` field and the translate route.
	 *
	 * @return void
	 */
	public function routes() {
		// GET returns `translations`; POST/PUT merges the locales you send (others are kept).
		register_rest_field(
			PostTypes::all(),
			'translations',
			array(
				'schema'          => array(
					'description' => 'Translated title, excerpt and content keyed by locale.',
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
				),
				'get_callback'    => function ( $post ) {
					$saved = TranslationStore::get( $post['id'] );
					return $saved ? $saved : (object) array();
				},
				// The posts endpoint has already checked edit_post before calling this.
				'update_callback' => function ( $value, $post ) {
					if ( ! is_array( $value ) ) {
						return new WP_Error( 'hlt_invalid', __( 'translations must be an object keyed by locale.', 'headless-translations' ), array( 'status' => 400 ) );
					}
					TranslationStore::merge_clean( $post->ID, $value );
					return true;
				},
			)
		);

		// Public, read-only translated custom fields — only for a deliberately
		// configured allowlist. Selecting a field for translation does not expose
		// it; it is exposed only when its key is in hlt_acf_public for the type.
		register_rest_field(
			PostTypes::all(),
			'translation_fields',
			array(
				'schema'       => array(
					'description' => 'Allowlisted translated custom fields keyed by locale then field path.',
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
				),
				'get_callback' => function ( $post ) {
					return $this->public_fields( (int) $post['id'], (string) $post['type'] );
				},
			)
		);

		// POST /hlt/v1/translate {post_id, locale} -> translation of the saved post (not stored).
		register_rest_route(
			'hlt/v1',
			'/translate',
			array(
				'methods'             => 'POST',
				'permission_callback' => function ( $req ) {
					return current_user_can( 'edit_post', (int) $req['post_id'] );
				},
				'args'                => array(
					'post_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'locale'  => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => Locales::all(),
					),
				),
				'callback'            => function ( $req ) {
					$post = get_post( (int) $req['post_id'] );
					if ( ! $post ) {
						return new WP_Error( 'hlt_not_found', __( 'Post not found.', 'headless-translations' ), array( 'status' => 404 ) );
					}
					$result = ( new TranslationService() )->translate( $post, $req['locale'] );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					// Preserve the historical response shape: title, excerpt, content only.
					return array(
						'title'   => $result['title'],
						'excerpt' => $result['excerpt'],
						'content' => $result['content'],
					);
				},
			)
		);
	}

	/**
	 * Allowlisted translated custom fields for a post, keyed by locale then path.
	 *
	 * Returns an empty object when nothing is allowlisted, so the public shape is
	 * predictable and private fields are never leaked.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type.
	 * @return object|array
	 */
	private function public_fields( $post_id, $post_type ) {
		$allow = AcfFields::public_keys( $post_type );
		if ( ! $allow ) {
			return (object) array();
		}

		$out   = array();
		$state = TranslationStore::get_state( $post_id );
		foreach ( $state as $locale => $row ) {
			if ( empty( $row['fields'] ) || ! is_array( $row['fields'] ) ) {
				continue;
			}
			$fields = array();
			foreach ( $row['fields'] as $path => $value ) {
				$top = strtok( (string) $path, '/' );
				if ( in_array( $top, $allow, true ) ) {
					$fields[ $path ] = $value;
				}
			}
			if ( $fields ) {
				$out[ $locale ] = $fields;
			}
		}

		return $out ? $out : (object) array();
	}
}
