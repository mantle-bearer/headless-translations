<?php
/**
 * Resolves an export selection into work units and a preview summary.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use HLT\Rest\Permissions;
use HLT\Storage\TranslationStore;
use HLT\Support\Locales;
use HLT\Support\PostTypes;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the admin export filters into a concrete list of (object, locales) work
 * units, enforcing per-object edit permission for every item (draft and private
 * content included), and computes the figures shown before an export starts.
 */
class Selection {

	/**
	 * Default maximum source objects per export operation (workload safeguard,
	 * not a content cap: run several exports to cover everything).
	 */
	const DEFAULT_LIMIT = 500;

	/**
	 * The per-operation object limit.
	 *
	 * @return int
	 */
	public static function limit() {
		$limit = (int) apply_filters( 'hlt_export_limit', self::DEFAULT_LIMIT );
		return $limit > 0 ? $limit : self::DEFAULT_LIMIT;
	}

	/**
	 * Resolve a selection.
	 *
	 * @param array $args post_type, statuses[], taxonomy, term_id, include_ids[],
	 *                    all_matching(bool), target_locales[], scope(missing|all),
	 *                    acf_keys[].
	 * @return array|\WP_Error
	 */
	public static function resolve( array $args ) {
		$post_type = isset( $args['post_type'] ) ? (string) $args['post_type'] : '';
		if ( ! PostTypes::is_eligible( $post_type ) ) {
			return new \WP_Error( 'hlt_io_type', __( 'That content type is not eligible for translation.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$targets = array();
		foreach ( (array) ( isset( $args['target_locales'] ) ? $args['target_locales'] : array() ) as $code ) {
			$code = (string) $code;
			if ( Locales::is_valid( $code ) && in_array( $code, Locales::all(), true ) ) {
				$targets[] = $code;
			}
		}
		$targets = array_values( array_unique( $targets ) );
		if ( ! $targets ) {
			return new \WP_Error( 'hlt_io_locales', __( 'Select at least one configured target language.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$scope = ( isset( $args['scope'] ) && 'missing' === $args['scope'] ) ? 'missing' : 'all';
		$ids   = self::collect_ids( $post_type, $args );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		$over_limit = false;
		$limit      = self::limit();
		if ( count( $ids ) > $limit ) {
			$ids        = array_slice( $ids, 0, $limit );
			$over_limit = true;
		}

		$units               = array();
		$included_draft      = false;
		$excluded_permission = 0;
		$items_count         = 0;
		$combos_count        = 0;
		$approx_chars        = 0;

		foreach ( $ids as $object_id ) {
			$post = get_post( $object_id );
			if ( ! $post || $post->post_type !== $post_type ) {
				continue;
			}
			if ( ! Permissions::can_edit_post( $object_id ) ) {
				++$excluded_permission;
				continue;
			}

			$locales = array();
			foreach ( $targets as $locale ) {
				if ( 'missing' === $scope && null !== TranslationStore::locale_state( $object_id, $locale ) ) {
					continue;
				}
				$locales[] = $locale;
			}
			if ( ! $locales ) {
				continue;
			}

			if ( in_array( $post->post_status, array( 'draft', 'pending', 'future', 'private' ), true ) ) {
				$included_draft = true;
			}

			$units[] = array(
				'object_id' => (int) $object_id,
				'locales'   => $locales,
			);
			++$items_count;
			$combos_count += count( $locales );
			$approx_chars += self::approx_chars( $post );
		}

		return array(
			'units'                  => $units,
			'target_locales'         => $targets,
			'scope'                  => $scope,
			'over_limit'             => $over_limit,
			'limit'                  => $limit,
			'counts'                 => array(
				'items'        => $items_count,
				'combos'       => $combos_count,
				'approx_chars' => $approx_chars,
			),
			'included_draft_private' => $included_draft,
			'excluded_no_permission' => $excluded_permission,
		);
	}

	/**
	 * Collect candidate object ids from explicit ids or a filtered query.
	 *
	 * @param string $post_type Post type.
	 * @param array  $args      Selection args.
	 * @return int[]|\WP_Error
	 */
	private static function collect_ids( $post_type, array $args ) {
		$statuses = array();
		foreach ( (array) ( isset( $args['statuses'] ) ? $args['statuses'] : array( 'publish' ) ) as $status ) {
			$status = sanitize_key( (string) $status );
			if ( '' !== $status ) {
				$statuses[] = $status;
			}
		}
		if ( ! $statuses ) {
			$statuses = array( 'publish' );
		}

		if ( ! empty( $args['include_ids'] ) ) {
			return array_values( array_unique( array_map( 'intval', (array) $args['include_ids'] ) ) );
		}

		$query_args = array(
			'post_type'        => $post_type,
			'post_status'      => $statuses,
			'posts_per_page'   => self::limit() + 1,
			'fields'           => 'ids',
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		);

		if ( ! empty( $args['taxonomy'] ) && ! empty( $args['term_id'] ) ) {
			// Admin-initiated, bounded export selection; a term filter is expected here.
			$query_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => (string) $args['taxonomy'],
					'field'    => 'term_id',
					'terms'    => (int) $args['term_id'],
				),
			);
		}

		$query = new WP_Query( $query_args );
		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * A cheap approximate source text volume for a post (characters).
	 *
	 * @param \WP_Post $post Post.
	 * @return int
	 */
	private static function approx_chars( $post ) {
		$text = (string) $post->post_title . ' ' . (string) $post->post_excerpt . ' ' . wp_strip_all_tags( (string) $post->post_content );
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}
}
