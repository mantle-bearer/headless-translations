<?php
/**
 * The AI connections admin screen.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the connections container. connections.js lists connections, allows
 * add/edit (key never shown, only whether one is set), test and delete.
 */
class ConnectionsScreen {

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
		<div class="wrap hlt-wrap" id="hlt-connections">
			<h1><?php esc_html_e( 'AI connections', 'headless-translations' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Configure one or more AI providers. External AI services may impose their own costs and quotas; review each provider\'s terms and pricing. Keys are stored in the database and never shown here again, and can be supplied via a constant or environment variable instead.', 'headless-translations' ); ?>
			</p>

			<div id="hlt-conn-list" aria-live="polite"></div>

			<h2><?php esc_html_e( 'Add or edit a connection', 'headless-translations' ); ?></h2>
			<form id="hlt-conn-form" class="hlt-form">
				<p><label><?php esc_html_e( 'ID (lowercase, no spaces)', 'headless-translations' ); ?><br><input type="text" name="id" required></label></p>
				<p><label><?php esc_html_e( 'Display name', 'headless-translations' ); ?><br><input type="text" name="name"></label></p>
				<p><label><?php esc_html_e( 'Provider type', 'headless-translations' ); ?><br><select name="type" id="hlt-conn-type"></select></label></p>
				<p><label><?php esc_html_e( 'Model identifier', 'headless-translations' ); ?><br><input type="text" name="model"></label></p>
				<p><label><?php esc_html_e( 'Base URL (optional)', 'headless-translations' ); ?><br><input type="url" name="base_url"></label></p>
				<p><label><?php esc_html_e( 'API key (leave blank to keep the existing key)', 'headless-translations' ); ?><br><input type="password" name="key" autocomplete="off"></label></p>
				<p><label><input type="checkbox" name="enabled" checked> <?php esc_html_e( 'Enabled', 'headless-translations' ); ?></label></p>
				<p><label><input type="checkbox" name="local"> <?php esc_html_e( 'Allow a local/self-hosted endpoint (relaxes HTTPS/SSRF checks for this connection only)', 'headless-translations' ); ?></label></p>
				<p><label><input type="checkbox" name="make_default"> <?php esc_html_e( 'Make this the default connection', 'headless-translations' ); ?></label></p>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save connection', 'headless-translations' ); ?></button>
					<span id="hlt-conn-result" aria-live="assertive"></span>
				</p>
			</form>
		</div>
		<?php
	}
}
