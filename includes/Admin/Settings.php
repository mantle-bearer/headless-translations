<?php
/**
 * Settings > General fields (Stage 1, preserved from v1.1.0).
 *
 * The connection-based configuration UI arrives in a later stage; these fields
 * remain so existing installs keep working and the migrator can seed a default
 * connection from them.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the plugin's settings on the General screen.
 */
class Settings {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'fields' ) );
	}

	/**
	 * Register settings and fields.
	 *
	 * @return void
	 */
	public function fields() {
		$fields = array(
			'hlt_locales' => array(
				__( 'Translation locales', 'headless-translations' ),
				'fr,es',
				'text',
				__( 'Comma-separated, e.g. fr,es,pt-BR. Posts are written in your site language; these are the extra languages.', 'headless-translations' ),
				'sanitize_text_field',
			),
			'hlt_api_url' => array(
				__( 'Translation API URL', 'headless-translations' ),
				HLT_DEFAULT_URL,
				'url',
				__( 'Any OpenAI-compatible chat API. The default is Google Gemini.', 'headless-translations' ),
				'esc_url_raw',
			),
			'hlt_api_key' => array(
				__( 'Translation API key', 'headless-translations' ),
				'',
				'password',
				__( 'Stored in the database. Get a free Gemini key at aistudio.google.com.', 'headless-translations' ),
				'sanitize_text_field',
			),
			'hlt_model'   => array(
				__( 'Translation model', 'headless-translations' ),
				'',
				'text',
				__( 'Model id from your provider, e.g. a Gemini Flash-Lite model that is free of charge.', 'headless-translations' ),
				'sanitize_text_field',
			),
		);

		foreach ( $fields as $name => $f ) {
			register_setting(
				'general',
				$name,
				array(
					'type'              => 'string',
					'sanitize_callback' => $f[4],
					'default'           => $f[1],
				)
			);
			add_settings_field(
				$name,
				$f[0],
				function () use ( $name, $f ) {
					printf(
						'<input type="%s" name="%s" class="regular-text" autocomplete="off" value="%s"><p class="description">%s</p>',
						esc_attr( $f[2] ),
						esc_attr( $name ),
						esc_attr( get_option( $name, $f[1] ) ),
						esc_html( $f[3] )
					);
				},
				'general'
			);
		}
	}
}
