<?php
/**
 * Plugin Name:       Headless Translations
 * Description:       Store a translated title, excerpt and content on each post and expose them in the REST API as `translations`. Free, no Pro tier.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       headless-translations
 */

defined( 'ABSPATH' ) || exit;

const HLT_META = '_hlt_translations';

/** Locale codes from Settings > General, e.g. "fr,es,pt-BR". */
function hlt_locales() {
	$codes = array_map( 'trim', explode( ',', (string) get_option( 'hlt_locales', 'fr,es' ) ) );
	$codes = array_filter( $codes, fn( $c ) => preg_match( '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $c ) );
	return array_values( array_unique( $codes ) );
}

/** Post types that get translations: every public REST-enabled type except media. */
function hlt_post_types() {
	$types = get_post_types( array( 'public' => true, 'show_in_rest' => true ) );
	return array_values( apply_filters( 'hlt_post_types', array_diff( $types, array( 'attachment' ) ) ) );
}

/** Keep only configured locales and sanitize every field. Empty locales are dropped. */
function hlt_clean( $input ) {
	$out = array();
	foreach ( hlt_locales() as $code ) {
		$row   = isset( $input[ $code ] ) && is_array( $input[ $code ] ) ? $input[ $code ] : array();
		$clean = array(
			'title'   => sanitize_text_field( $row['title'] ?? '' ),
			'excerpt' => sanitize_textarea_field( $row['excerpt'] ?? '' ),
			'content' => wp_kses_post( $row['content'] ?? '' ),
		);
		if ( array_filter( $clean ) ) {
			$out[ $code ] = $clean;
		}
	}
	return $out;
}

// Settings > General: which locales to offer.
add_action( 'admin_init', function () {
	register_setting( 'general', 'hlt_locales', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'fr,es' ) );
	add_settings_field( 'hlt_locales', __( 'Translation locales', 'headless-translations' ), function () {
		printf(
			'<input name="hlt_locales" class="regular-text" value="%s"><p class="description">%s</p>',
			esc_attr( get_option( 'hlt_locales', 'fr,es' ) ),
			esc_html__( 'Comma-separated, e.g. fr,es,pt-BR. Posts are written in your site language; these are the extra languages.', 'headless-translations' )
		);
	}, 'general' );
} );

// Editor UI: one collapsible group per locale.
add_action( 'add_meta_boxes', function () {
	foreach ( hlt_post_types() as $type ) {
		add_meta_box( 'hlt', __( 'Translations', 'headless-translations' ), 'hlt_render_box', $type, 'normal' );
	}
} );

function hlt_render_box( $post ) {
	wp_nonce_field( 'hlt_save', 'hlt_nonce' );
	$saved = get_post_meta( $post->ID, HLT_META, true );
	$saved = is_array( $saved ) ? $saved : array();
	foreach ( hlt_locales() as $code ) {
		$row  = $saved[ $code ] ?? array();
		$name = 'hlt[' . $code . ']';
		echo '<details style="margin:0 0 8px"><summary><strong>' . esc_html( $code ) . '</strong></summary>';
		printf( '<p><label>%s<br><input type="text" class="widefat" name="%s[title]" value="%s"></label></p>', esc_html__( 'Title', 'headless-translations' ), esc_attr( $name ), esc_attr( $row['title'] ?? '' ) );
		printf( '<p><label>%s<br><textarea class="widefat" rows="3" name="%s[excerpt]">%s</textarea></label></p>', esc_html__( 'Excerpt', 'headless-translations' ), esc_attr( $name ), esc_textarea( $row['excerpt'] ?? '' ) );
		printf( '<p><label>%s (HTML)<br><textarea class="widefat" rows="14" name="%s[content]">%s</textarea></label></p>', esc_html__( 'Content', 'headless-translations' ), esc_attr( $name ), esc_textarea( $row['content'] ?? '' ) );
		echo '</details>';
	}
}

add_action( 'save_post', function ( $post_id ) {
	if ( ! isset( $_POST['hlt_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['hlt_nonce'] ) ), 'hlt_save' ) ) {
		return;
	}
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	// hlt_clean() sanitizes every field.
	$clean = hlt_clean( isset( $_POST['hlt'] ) && is_array( $_POST['hlt'] ) ? wp_unslash( $_POST['hlt'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( $clean ) {
		update_post_meta( $post_id, HLT_META, $clean );
	} else {
		delete_post_meta( $post_id, HLT_META );
	}
} );

// REST: GET returns `translations`; POST/PUT merges the locales you send (others are kept).
add_action( 'rest_api_init', function () {
	register_rest_field( hlt_post_types(), 'translations', array(
		'schema'          => array(
			'description' => 'Translated title, excerpt and content keyed by locale.',
			'type'        => 'object',
			'context'     => array( 'view', 'edit' ),
		),
		'get_callback'    => function ( $post ) {
			$saved = get_post_meta( $post['id'], HLT_META, true );
			return is_array( $saved ) && $saved ? $saved : (object) array();
		},
		// The posts endpoint has already checked edit_post before calling this.
		'update_callback' => function ( $value, $post ) {
			if ( ! is_array( $value ) ) {
				return new WP_Error( 'hlt_invalid', __( 'translations must be an object keyed by locale.', 'headless-translations' ), array( 'status' => 400 ) );
			}
			$old = get_post_meta( $post->ID, HLT_META, true );
			update_post_meta( $post->ID, HLT_META, array_merge( is_array( $old ) ? $old : array(), hlt_clean( $value ) ) );
			return true;
		},
	) );
} );
