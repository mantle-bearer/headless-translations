<?php
/**
 * Plugin Name:       Headless Translations
 * Description:       Translate posts with any OpenAI-compatible AI API (Gemini free tier works), store the result on the post and expose it in the REST API as `translations`. Free, no Pro tier.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       headless-translations
 */

defined( 'ABSPATH' ) || exit;

const HLT_META        = '_hlt_translations';
const HLT_DEFAULT_URL = 'https://generativelanguage.googleapis.com/v1beta/openai/';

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

/**
 * Translate a post's saved title, excerpt and content with an OpenAI-compatible chat API.
 * Returns array( title, excerpt, content ) or WP_Error. Nothing is saved here.
 */
function hlt_translate( $post, $locale ) {
	$key   = (string) get_option( 'hlt_api_key' );
	$model = (string) get_option( 'hlt_model' );
	if ( '' === $key || '' === $model ) {
		return new WP_Error( 'hlt_not_configured', __( 'Set the translation API key and model in Settings > General.', 'headless-translations' ), array( 'status' => 400 ) );
	}
	$url    = trailingslashit( get_option( 'hlt_api_url' ) ?: HLT_DEFAULT_URL ) . 'chat/completions';
	$system = 'You are a professional translator. Translate the article the user sends into the language with locale code "' . $locale . '". '
		. 'Translate only visible text; keep every HTML tag, attribute, URL and entity exactly as it is. Add no notes or explanations. '
		. "Reply in exactly this format and nothing else:\n###TITLE###\n<title>\n###EXCERPT###\n<excerpt>\n###CONTENT###\n<content>";
	$source = "###TITLE###\n" . $post->post_title . "\n###EXCERPT###\n" . $post->post_excerpt . "\n###CONTENT###\n" . apply_filters( 'the_content', $post->post_content );

	$res = wp_remote_post( $url, array(
		'timeout' => 120,
		'headers' => array( 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' ),
		'body'    => wp_json_encode( array(
			'model'    => $model,
			'messages' => array(
				array( 'role' => 'system', 'content' => $system ),
				array( 'role' => 'user', 'content' => $source ),
			),
		) ),
	) );
	if ( is_wp_error( $res ) ) {
		$res->add_data( array( 'status' => 502 ) );
		return $res;
	}
	$code   = wp_remote_retrieve_response_code( $res );
	$body   = json_decode( wp_remote_retrieve_body( $res ), true );
	$choice = $body['choices'][0] ?? null;
	if ( 200 !== $code || ! $choice ) {
		$msg = $body['error']['message'] ?? $body[0]['error']['message'] ?? 'HTTP ' . $code;
		/* translators: %s: error message from the translation provider */
		return new WP_Error( 'hlt_provider', sprintf( __( 'Translation provider error: %s', 'headless-translations' ), $msg ), array( 'status' => 502 ) );
	}
	if ( 'length' === ( $choice['finish_reason'] ?? '' ) ) {
		return new WP_Error( 'hlt_too_long', __( 'The article is too long for this model to translate in one go.', 'headless-translations' ), array( 'status' => 502 ) );
	}
	if ( ! preg_match( '/###TITLE###\s*(.*?)\s*###EXCERPT###\s*(.*?)\s*###CONTENT###\s*(.*)$/s', (string) ( $choice['message']['content'] ?? '' ), $m ) ) {
		return new WP_Error( 'hlt_bad_reply', __( 'The model did not answer in the expected format. Try again or use a different model.', 'headless-translations' ), array( 'status' => 502 ) );
	}
	// The model output is untrusted: it goes through the same sanitizer as manual input.
	$out = hlt_clean( array( $locale => array( 'title' => $m[1], 'excerpt' => $m[2], 'content' => preg_replace( '/\s*```\s*$/', '', $m[3] ) ) ) );
	return $out[ $locale ] ?? new WP_Error( 'hlt_empty', __( 'The model returned an empty translation.', 'headless-translations' ), array( 'status' => 502 ) );
}

// Settings > General.
add_action( 'admin_init', function () {
	$fields = array(
		'hlt_locales' => array( __( 'Translation locales', 'headless-translations' ), 'fr,es', 'text', __( 'Comma-separated, e.g. fr,es,pt-BR. Posts are written in your site language; these are the extra languages.', 'headless-translations' ), 'sanitize_text_field' ),
		'hlt_api_url' => array( __( 'Translation API URL', 'headless-translations' ), HLT_DEFAULT_URL, 'url', __( 'Any OpenAI-compatible chat API. The default is Google Gemini.', 'headless-translations' ), 'esc_url_raw' ),
		'hlt_api_key' => array( __( 'Translation API key', 'headless-translations' ), '', 'password', __( 'Stored in the database. Get a free Gemini key at aistudio.google.com.', 'headless-translations' ), 'sanitize_text_field' ),
		'hlt_model'   => array( __( 'Translation model', 'headless-translations' ), '', 'text', __( 'Model id from your provider, e.g. a Gemini Flash-Lite model that is free of charge.', 'headless-translations' ), 'sanitize_text_field' ),
	);
	foreach ( $fields as $name => $f ) {
		register_setting( 'general', $name, array( 'type' => 'string', 'sanitize_callback' => $f[4], 'default' => $f[1] ) );
		add_settings_field( $name, $f[0], function () use ( $name, $f ) {
			printf(
				'<input type="%s" name="%s" class="regular-text" autocomplete="off" value="%s"><p class="description">%s</p>',
				esc_attr( $f[2] ),
				esc_attr( $name ),
				esc_attr( get_option( $name, $f[1] ) ),
				esc_html( $f[3] )
			);
		}, 'general' );
	}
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
		printf( '<p><button type="button" class="button" data-hlt-translate="%s">%s</button> <span></span></p>', esc_attr( $code ), esc_html__( 'Translate from saved post', 'headless-translations' ) );
		printf( '<p><label>%s<br><input type="text" class="widefat" name="%s[title]" value="%s"></label></p>', esc_html__( 'Title', 'headless-translations' ), esc_attr( $name ), esc_attr( $row['title'] ?? '' ) );
		printf( '<p><label>%s<br><textarea class="widefat" rows="3" name="%s[excerpt]">%s</textarea></label></p>', esc_html__( 'Excerpt', 'headless-translations' ), esc_attr( $name ), esc_textarea( $row['excerpt'] ?? '' ) );
		printf( '<p><label>%s (HTML)<br><textarea class="widefat" rows="14" name="%s[content]">%s</textarea></label></p>', esc_html__( 'Content', 'headless-translations' ), esc_attr( $name ), esc_textarea( $row['content'] ?? '' ) );
		echo '</details>';
	}
	$cfg = array( 'url' => rest_url( 'hlt/v1/translate' ), 'nonce' => wp_create_nonce( 'wp_rest' ), 'post' => $post->ID, 'busy' => __( 'Translating...', 'headless-translations' ), 'done' => __( 'Done. Review it, then click Update to save.', 'headless-translations' ) );
	?>
	<script>
	(function (cfg) {
		document.querySelectorAll('[data-hlt-translate]').forEach(function (btn) {
			btn.addEventListener('click', async function () {
				var code = btn.dataset.hltTranslate, note = btn.nextElementSibling;
				btn.disabled = true; note.textContent = cfg.busy;
				try {
					var res = await fetch(cfg.url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce }, body: JSON.stringify({ post_id: cfg.post, locale: code }) });
					var data = await res.json();
					if (!res.ok) { throw new Error(data.message || res.status); }
					['title', 'excerpt', 'content'].forEach(function (f) { document.querySelector('[name="hlt[' + code + '][' + f + ']"]').value = data[f]; });
					note.textContent = cfg.done;
				} catch (e) { note.textContent = e.message; }
				btn.disabled = false;
			});
		});
	})(<?php echo wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP ); ?>);
	</script>
	<?php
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

add_action( 'rest_api_init', function () {
	// GET returns `translations`; POST/PUT merges the locales you send (others are kept).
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

	// POST /hlt/v1/translate {post_id, locale} -> translation of the saved post (not stored).
	register_rest_route( 'hlt/v1', '/translate', array(
		'methods'             => 'POST',
		'permission_callback' => fn( $req ) => current_user_can( 'edit_post', (int) $req['post_id'] ),
		'args'                => array(
			'post_id' => array( 'type' => 'integer', 'required' => true ),
			'locale'  => array( 'type' => 'string', 'required' => true, 'enum' => hlt_locales() ),
		),
		'callback'            => function ( $req ) {
			$post = get_post( (int) $req['post_id'] );
			return $post ? hlt_translate( $post, $req['locale'] ) : new WP_Error( 'hlt_not_found', __( 'Post not found.', 'headless-translations' ), array( 'status' => 404 ) );
		},
	) );
} );
