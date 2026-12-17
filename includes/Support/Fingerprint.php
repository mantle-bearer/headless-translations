<?php
/**
 * Source-content fingerprinting.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Support;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Computes a stable fingerprint of the translation-relevant source fields.
 *
 * Only fields that actually affect a translation are hashed (title, excerpt,
 * content, and any selected custom fields passed in), so changing unrelated
 * metadata never marks a translation outdated or triggers retranslation.
 */
class Fingerprint {

	/**
	 * Fingerprint a post's translatable source.
	 *
	 * @param WP_Post $post   Source post.
	 * @param array   $fields Optional extra field values (e.g. selected ACF text).
	 * @return string
	 */
	public static function of( WP_Post $post, array $fields = array() ) {
		$parts = array(
			'title'   => (string) $post->post_title,
			'excerpt' => (string) $post->post_excerpt,
			'content' => (string) $post->post_content,
			'fields'  => $fields,
		);

		/**
		 * Filters the data used to fingerprint a post's translatable source.
		 *
		 * @param array   $parts Fingerprint input.
		 * @param WP_Post $post  Source post.
		 */
		$parts = apply_filters( 'hlt_fingerprint_parts', $parts, $post );

		return md5( (string) wp_json_encode( $parts ) );
	}
}
