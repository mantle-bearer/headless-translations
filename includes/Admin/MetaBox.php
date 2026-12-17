<?php
/**
 * Editor meta box with per-locale translation fields.
 *
 * Works in both the block and classic editors. Manual fields can be hidden
 * globally or by capability; when hidden, the box renders no editable fields
 * and the save handler is skipped entirely, so hiding never deletes data and
 * never disables automation.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

use HLT\Storage\TranslationStore;
use HLT\Support\Locales;
use HLT\Support\PostTypes;
use HLT\Support\Sanitize;

defined( 'ABSPATH' ) || exit;

/**
 * Renders and saves the Translations meta box and enqueues its script.
 */
class MetaBox {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
		add_action( 'save_post', array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Whether the manual translation fields should be shown to the current user.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function should_show( $post_id ) {
		$show = (bool) get_option( 'hlt_show_manual_fields', true );
		$cap  = apply_filters( 'hlt_manual_fields_capability', 'edit_post' );
		$can  = current_user_can( $cap, $post_id );

		/**
		 * Filters whether the manual translation fields are shown.
		 *
		 * @param bool $show    Whether to show the fields.
		 * @param int  $post_id Post ID.
		 */
		return (bool) apply_filters( 'hlt_show_manual_fields', $show && $can, $post_id );
	}

	/**
	 * Add the meta box to eligible post types.
	 *
	 * @return void
	 */
	public function add() {
		foreach ( PostTypes::all() as $type ) {
			add_meta_box( 'hlt', __( 'Translations', 'headless-translations' ), array( $this, 'render' ), $type, 'normal' );
		}
	}

	/**
	 * Enqueue the editor script on post-edit screens for eligible types.
	 *
	 * @param string $hook Admin screen hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! PostTypes::is_eligible( $screen->post_type ) ) {
			return;
		}

		wp_enqueue_style( 'hlt-admin', plugins_url( 'assets/admin/admin.css', HLT_FILE ), array(), HLT_VERSION );
		wp_enqueue_script( 'hlt-editor', plugins_url( 'assets/admin/editor.js', HLT_FILE ), array( 'wp-api-fetch' ), HLT_VERSION, true );

		$locales = array();
		foreach ( Locales::all() as $code ) {
			$locales[] = array(
				'code'  => $code,
				'label' => Locales::label( $code ),
			);
		}
		wp_localize_script(
			'hlt-editor',
			'HLT_EDITOR',
			array(
				'path'    => 'hlt/v1/translate',
				'locales' => $locales,
				'strings' => array(
					'busy' => __( 'Translating…', 'headless-translations' ),
					'done' => __( 'Done. Review it, then update the post to save.', 'headless-translations' ),
					'all'  => __( 'Translating all languages…', 'headless-translations' ),
				),
			)
		);
	}

	/**
	 * Render the meta box.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( $post ) {
		if ( ! $this->should_show( $post->ID ) ) {
			echo '<p class="description">' . esc_html__( 'The translation fields are hidden. Stored translations and automatic translation are unaffected.', 'headless-translations' ) . '</p>';
			return;
		}

		wp_nonce_field( 'hlt_save', 'hlt_nonce' );
		// Marker: proves the fields were rendered, so an absent set never deletes data.
		echo '<input type="hidden" name="hlt_fields_present" value="1">';
		echo '<p><button type="button" class="button button-primary" data-hlt-translate-all>' . esc_html__( 'Translate all languages', 'headless-translations' ) . '</button> <span data-hlt-all-status></span></p>';
		echo '<p class="description">' . esc_html__( 'Translation uses the last saved version of this post. Save your changes first.', 'headless-translations' ) . '</p>';

		$saved = TranslationStore::get( $post->ID );
		$state = TranslationStore::get_state( $post->ID );

		foreach ( Locales::all() as $code ) {
			$row   = isset( $saved[ $code ] ) ? $saved[ $code ] : array();
			$meta  = isset( $state[ $code ] ) ? $state[ $code ] : array();
			$name  = 'hlt[' . $code . ']';
			$flags = '';
			if ( ! empty( $meta['manual'] ) ) {
				$flags .= ' <span class="hlt-badge manual">' . esc_html__( 'manual', 'headless-translations' ) . '</span>';
			}
			if ( ! empty( $meta['outdated'] ) ) {
				$flags .= ' <span class="hlt-badge outdated">' . esc_html__( 'outdated', 'headless-translations' ) . '</span>';
			}

			echo '<details class="hlt-locale" style="margin:0 0 8px"><summary><strong>' . esc_html( Locales::label( $code ) ) . ' (' . esc_html( $code ) . ')</strong>' . wp_kses_post( $flags ) . '</summary>';
			printf(
				'<p><button type="button" class="button" data-hlt-translate="%s">%s</button> <span data-hlt-status="%s"></span></p>',
				esc_attr( $code ),
				esc_html__( 'Translate from saved post', 'headless-translations' ),
				esc_attr( $code )
			);
			printf(
				'<p><label>%s<br><input type="text" class="widefat" name="%s[title]" value="%s"></label></p>',
				esc_html__( 'Title', 'headless-translations' ),
				esc_attr( $name ),
				esc_attr( isset( $row['title'] ) ? $row['title'] : '' )
			);
			printf(
				'<p><label>%s<br><textarea class="widefat" rows="3" name="%s[excerpt]">%s</textarea></label></p>',
				esc_html__( 'Excerpt', 'headless-translations' ),
				esc_attr( $name ),
				esc_textarea( isset( $row['excerpt'] ) ? $row['excerpt'] : '' )
			);
			printf(
				'<p><label>%s (HTML)<br><textarea class="widefat" rows="14" name="%s[content]">%s</textarea></label></p>',
				esc_html__( 'Content', 'headless-translations' ),
				esc_attr( $name ),
				esc_textarea( isset( $row['content'] ) ? $row['content'] : '' )
			);
			echo '</details>';
		}
	}

	/**
	 * Save the meta box fields.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function save( $post_id ) {
		// Only act when the fields were actually rendered and submitted.
		if ( ! isset( $_POST['hlt_fields_present'] ) ) {
			return;
		}
		if ( ! isset( $_POST['hlt_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['hlt_nonce'] ) ), 'hlt_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// Sanitize::translations() sanitizes every field by meaning.
		$raw   = isset( $_POST['hlt'] ) && is_array( $_POST['hlt'] ) ? wp_unslash( $_POST['hlt'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$clean = Sanitize::translations( $raw );
		TranslationStore::replace_all( $post_id, $clean );
	}
}
