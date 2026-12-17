<?php
/**
 * The Settings admin screen.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the settings container. settings.js loads and saves the whitelisted
 * settings (languages, source, automation, ACF allowlists, maintenance) via
 * REST v2.
 */
class SettingsScreen {

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( apply_filters( 'hlt_manage_capability', 'manage_options' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'headless-translations' ) );
		}
		?>
		<div class="wrap hlt-wrap" id="hlt-settings">
			<h1><?php esc_html_e( 'Translation settings', 'headless-translations' ); ?></h1>
			<form id="hlt-settings-form" class="hlt-form" aria-live="polite"></form>
			<p>
				<button type="button" class="button button-primary" id="hlt-settings-save"><?php esc_html_e( 'Save settings', 'headless-translations' ); ?></button>
				<span id="hlt-settings-result" aria-live="assertive"></span>
			</p>
		</div>
		<?php
	}
}
