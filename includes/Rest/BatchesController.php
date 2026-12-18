<?php
/**
 * Starting translation batches (REST v2).
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

use HLT\Providers\Connections;
use HLT\Queue\Batch;
use HLT\Support\Locales;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Starts bounded batches of background translation jobs.
 */
class BatchesController {

	const NS = 'hlt/v2';

	/**
	 * The default per-batch item cap.
	 *
	 * This is a documented workload safeguard, not a commercial quota, and is
	 * adjustable in Translation settings or via the hlt_batch_limit filter. It does not limit how many
	 * translations may be stored overall.
	 *
	 * @return int
	 */
	public static function item_limit() {
		$limit = (int) get_option( 'hlt_batch_limit', 10 );
		$limit = max( 1, min( 200, $limit ) );
		return (int) apply_filters( 'hlt_batch_limit', $limit );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		register_rest_route(
			self::NS,
			'/batches',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_start' ),
				'callback'            => array( $this, 'create' ),
				'args'                => array(
					'posts'          => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'integer' ),
					),
					'locales'        => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'string' ),
					),
					'connection'     => array( 'type' => 'string' ),
					'replace'        => array( 'type' => 'boolean' ),
					'protect_manual' => array( 'type' => 'boolean' ),
				),
			)
		);
	}

	/**
	 * Permission: the user must be able to edit posts in general.
	 *
	 * Per-post edit rights are enforced again in create().
	 *
	 * @return bool
	 */
	public function can_start() {
		return Permissions::can_edit_posts();
	}

	/**
	 * Create a batch.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( $req ) {
		$posts   = array_values( array_unique( array_map( 'intval', (array) $req['posts'] ) ) );
		$locales = array_values( array_filter( array_map( 'strval', (array) $req['locales'] ), array( Locales::class, 'is_valid' ) ) );

		if ( ! $posts ) {
			return new WP_Error( 'hlt_no_posts', __( 'Select at least one item.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		if ( ! $locales ) {
			return new WP_Error( 'hlt_no_locales', __( 'Select at least one target language.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$limit = self::item_limit();
		if ( count( $posts ) > $limit ) {
			return new WP_Error(
				'hlt_too_many',
				/* translators: %d: maximum items per batch */
				sprintf( __( 'Select at most %d items per batch.', 'headless-translations' ), $limit ),
				array( 'status' => 400 )
			);
		}

		// Enforce per-object edit rights; drop posts the user cannot edit.
		$editable = array();
		foreach ( $posts as $post_id ) {
			if ( get_post( $post_id ) && Permissions::can_edit_post( $post_id ) ) {
				$editable[] = $post_id;
			}
		}
		if ( ! $editable ) {
			return new WP_Error( 'hlt_forbidden', __( 'You cannot translate any of the selected items.', 'headless-translations' ), array( 'status' => rest_authorization_required_code() ) );
		}

		// Refuse to queue work against a connection that cannot run it, so jobs are
		// not created only to fail immediately with "no API key".
		$connection_id = isset( $req['connection'] ) ? (string) $req['connection'] : '';
		$readiness     = ( new Connections() )->readiness( $connection_id );
		if ( empty( $readiness['ok'] ) ) {
			return new WP_Error(
				'hlt_connection_not_ready',
				$readiness['message'],
				array(
					'status' => 400,
					'reason' => $readiness['reason'],
				)
			);
		}

		$result = ( new Batch() )->create(
			$editable,
			$locales,
			array(
				'replace'        => ! empty( $req['replace'] ),
				'protect_manual' => isset( $req['protect_manual'] ) ? (bool) $req['protect_manual'] : true,
				'connection'     => isset( $req['connection'] ) ? (string) $req['connection'] : '',
			)
		);

		return new WP_REST_Response( $result, 202 );
	}
}
