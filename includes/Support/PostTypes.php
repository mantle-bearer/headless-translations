<?php
/**
 * Discovery of translatable post types.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Determines which post types are eligible for translation.
 *
 * Post types are discovered dynamically; nothing site-specific is hard-coded.
 */
class PostTypes {

	/**
	 * Eligible post types: every public REST-enabled type except attachments.
	 *
	 * @return string[]
	 */
	public static function all() {
		$types = get_post_types(
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		$types = array_diff( $types, array( 'attachment' ) );

		/**
		 * Filters the post types that receive translations.
		 *
		 * @param string[] $types Post type slugs.
		 */
		return array_values( apply_filters( 'hlt_post_types', $types ) );
	}

	/**
	 * Whether a post type is eligible for translation.
	 *
	 * @param string $type Post type slug.
	 * @return bool
	 */
	public static function is_eligible( $type ) {
		return in_array( $type, self::all(), true );
	}
}
