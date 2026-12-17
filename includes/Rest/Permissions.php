<?php
/**
 * Capability checks for REST routes.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Centralized permission callbacks.
 *
 * Capabilities are enforced here independently of nonces, so the same checks
 * protect cookie-authenticated admin requests and Application Password clients
 * alike. Object-level checks use the post's own edit capability.
 */
class Permissions {

	/**
	 * Whether the current user may manage plugin settings and connections.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		/**
		 * Filters the capability required to manage settings and connections.
		 *
		 * @param string $cap Capability.
		 */
		$cap = apply_filters( 'hlt_manage_capability', 'manage_options' );
		return current_user_can( $cap );
	}

	/**
	 * Whether the current user may edit a specific post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function can_edit_post( $post_id ) {
		return current_user_can( 'edit_post', (int) $post_id );
	}

	/**
	 * Whether the current user may edit posts at all (coarse gate for listings).
	 *
	 * @return bool
	 */
	public static function can_edit_posts() {
		return current_user_can( 'edit_posts' );
	}
}
