<?php
/**
 * Translation-progress column in post list tables.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

use HLT\Storage\TranslationStore;
use HLT\Support\Locales;
use HLT\Support\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Translations" column to each eligible post type's list table showing
 * how many target languages are available (e.g. 3 / 5), with outdated ones
 * flagged, so editors can see coverage at a glance without opening each post.
 */
class PostsColumn {

	/**
	 * Column id.
	 */
	const COLUMN = 'hlt_translations';

	/**
	 * Register hooks for every eligible post type.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'hook_columns' ) );
	}

	/**
	 * Attach column filters once post types are known.
	 *
	 * @return void
	 */
	public function hook_columns() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		foreach ( PostTypes::all() as $type ) {
			$cols = ( 'page' === $type ) ? 'manage_pages_columns' : "manage_{$type}_posts_columns";
			$cell = ( 'page' === $type ) ? 'manage_pages_custom_column' : "manage_{$type}_posts_custom_column";
			add_filter( $cols, array( $this, 'columns' ) );
			add_action( $cell, array( $this, 'cell' ), 10, 2 );
		}
	}

	/**
	 * Add the column header.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function columns( $columns ) {
		$columns[ self::COLUMN ] = __( 'Translations', 'headless-translations' );
		return $columns;
	}

	/**
	 * Render the column cell for a post.
	 *
	 * @param string $column  Column id.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function cell( $column, $post_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$targets = Locales::all();
		$total   = count( $targets );
		if ( 0 === $total ) {
			echo '<span class="hlt-muted">—</span>';
			return;
		}

		$have     = TranslationStore::get( (int) $post_id );
		$state    = TranslationStore::get_state( (int) $post_id );
		$done     = 0;
		$outdated = 0;
		foreach ( $targets as $code ) {
			if ( ! isset( $have[ $code ] ) ) {
				continue;
			}
			$row  = $have[ $code ];
			$text = (string) ( isset( $row['title'] ) ? $row['title'] : '' ) . (string) ( isset( $row['content'] ) ? $row['content'] : '' );
			if ( '' === trim( $text ) ) {
				continue;
			}
			++$done;
			if ( ! empty( $state[ $code ]['outdated'] ) ) {
				++$outdated;
			}
		}

		$class = $done >= $total ? 'ok' : 'missing';
		printf(
			'<span class="hlt-badge %1$s" title="%2$s">%3$d / %4$d</span>',
			esc_attr( $class ),
			/* translators: list of configured target languages */
			esc_attr( sprintf( __( 'Target languages: %s', 'headless-translations' ), implode( ', ', $targets ) ) ),
			(int) $done,
			(int) $total
		);
		if ( $outdated > 0 ) {
			printf(
				' <span class="hlt-badge outdated" title="%1$s">%2$s</span>',
				esc_attr__( 'Source changed since these were translated', 'headless-translations' ),
				/* translators: %d: number of outdated translations */
				esc_html( sprintf( _n( '%d outdated', '%d outdated', $outdated, 'headless-translations' ), $outdated ) )
			);
		}
	}
}
