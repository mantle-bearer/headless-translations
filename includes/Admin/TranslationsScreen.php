<?php
/**
 * The Translate (batch) admin screen.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the batch translation workflow container. The JS app (translations.js)
 * loads eligible content via core REST, lets the user select up to the batch
 * limit, choose languages/connection, and starts a batch via REST v2.
 */
class TranslationsScreen {

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'headless-translations' ) );
		}
		?>
		<div class="wrap hlt-wrap" id="hlt-translations">
			<h1><?php esc_html_e( 'Translate content', 'headless-translations' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Select content, choose target languages and a connection, then start a background batch. Nothing is sent to an AI provider until you start a batch.', 'headless-translations' ); ?></p>

			<div class="hlt-filters">
				<label><?php esc_html_e( 'Content type', 'headless-translations' ); ?>
					<select id="hlt-type"></select>
				</label>
				<label><?php esc_html_e( 'Taxonomy', 'headless-translations' ); ?>
					<select id="hlt-tax"><option value=""><?php esc_html_e( 'Any', 'headless-translations' ); ?></option></select>
				</label>
				<label><?php esc_html_e( 'Term', 'headless-translations' ); ?>
					<select id="hlt-term"><option value=""><?php esc_html_e( 'Any', 'headless-translations' ); ?></option></select>
				</label>
				<label><?php esc_html_e( 'Status', 'headless-translations' ); ?>
					<select id="hlt-status">
						<option value="publish"><?php esc_html_e( 'Published', 'headless-translations' ); ?></option>
						<option value="draft"><?php esc_html_e( 'Draft', 'headless-translations' ); ?></option>
						<option value="any"><?php esc_html_e( 'Any', 'headless-translations' ); ?></option>
					</select>
				</label>
				<label><?php esc_html_e( 'Search', 'headless-translations' ); ?>
					<input type="search" id="hlt-search">
				</label>
				<button type="button" class="button" id="hlt-load"><?php esc_html_e( 'Load content', 'headless-translations' ); ?></button>
			</div>

			<div id="hlt-list" class="hlt-list" aria-live="polite"></div>
			<div id="hlt-pager" class="hlt-pager"></div>

			<fieldset class="hlt-targets">
				<legend><?php esc_html_e( 'Target languages', 'headless-translations' ); ?></legend>
				<div id="hlt-locales"></div>
			</fieldset>

			<div class="hlt-actions">
				<label><?php esc_html_e( 'Connection', 'headless-translations' ); ?>
					<select id="hlt-connection"></select>
				</label>
				<label><input type="checkbox" id="hlt-replace"> <?php esc_html_e( 'Replace existing translations', 'headless-translations' ); ?></label>
				<label><input type="checkbox" id="hlt-protect" checked> <?php esc_html_e( 'Protect manually edited translations', 'headless-translations' ); ?></label>
				<p id="hlt-counts" class="hlt-counts" aria-live="polite"></p>
				<button type="button" class="button button-primary" id="hlt-start" disabled><?php esc_html_e( 'Start translation', 'headless-translations' ); ?></button>
				<span id="hlt-result" aria-live="assertive"></span>
			</div>
		</div>
		<?php
	}
}
