<?php
/**
 * The Import & Export admin screen.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the import/export workflow container. The JS app (import-export.js)
 * resolves a selection and its summary, creates an export, offers the package
 * files for download, uploads a completed package for validation, shows a
 * preview, and starts an import — all through authenticated REST v2.
 */
class ImportExportScreen {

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
		<div class="wrap hlt-wrap" id="hlt-io">
			<h1><?php esc_html_e( 'Import &amp; Export translations', 'headless-translations' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Export content to translate with any external AI tool or a human translator, then import the completed files. This workflow is free and never contacts an AI provider; you choose whether to share the exported files with a third-party tool.', 'headless-translations' ); ?>
			</p>

			<h2 class="nav-tab-wrapper">
				<a href="#export" class="nav-tab nav-tab-active" id="hlt-tab-export"><?php esc_html_e( 'Export', 'headless-translations' ); ?></a>
				<a href="#import" class="nav-tab" id="hlt-tab-import"><?php esc_html_e( 'Import', 'headless-translations' ); ?></a>
			</h2>

			<section id="hlt-io-export" class="hlt-io-panel">
				<div class="hlt-filters">
					<label><?php esc_html_e( 'Content type', 'headless-translations' ); ?>
						<select id="hlt-io-type"></select>
					</label>
					<label><?php esc_html_e( 'Taxonomy', 'headless-translations' ); ?>
						<select id="hlt-io-tax"><option value=""><?php esc_html_e( 'Any', 'headless-translations' ); ?></option></select>
					</label>
					<label><?php esc_html_e( 'Term', 'headless-translations' ); ?>
						<select id="hlt-io-term"><option value=""><?php esc_html_e( 'Any', 'headless-translations' ); ?></option></select>
					</label>
					<label><?php esc_html_e( 'Status', 'headless-translations' ); ?>
						<select id="hlt-io-status">
							<option value="publish"><?php esc_html_e( 'Published', 'headless-translations' ); ?></option>
							<option value="draft"><?php esc_html_e( 'Draft', 'headless-translations' ); ?></option>
							<option value="any"><?php esc_html_e( 'Any', 'headless-translations' ); ?></option>
						</select>
					</label>
					<label><?php esc_html_e( 'Which items', 'headless-translations' ); ?>
						<select id="hlt-io-scope">
							<option value="missing"><?php esc_html_e( 'Missing translations only', 'headless-translations' ); ?></option>
							<option value="all"><?php esc_html_e( 'All selected (including existing)', 'headless-translations' ); ?></option>
						</select>
					</label>
				</div>

				<fieldset class="hlt-targets">
					<legend><?php esc_html_e( 'Target languages', 'headless-translations' ); ?></legend>
					<div id="hlt-io-locales"></div>
				</fieldset>

				<fieldset class="hlt-targets" id="hlt-io-acf-wrap" hidden>
					<legend><?php esc_html_e( 'Custom fields (ACF)', 'headless-translations' ); ?></legend>
					<div id="hlt-io-acf"></div>
				</fieldset>

				<div class="hlt-actions">
					<button type="button" class="button" id="hlt-io-preview"><?php esc_html_e( 'Preview selection', 'headless-translations' ); ?></button>
					<button type="button" class="button button-primary" id="hlt-io-create" disabled><?php esc_html_e( 'Create export', 'headless-translations' ); ?></button>
					<p id="hlt-io-summary" class="hlt-counts" aria-live="polite"></p>
					<div id="hlt-io-export-result" aria-live="polite"></div>
				</div>
			</section>

			<section id="hlt-io-import" class="hlt-io-panel" hidden>
				<p class="description"><?php esc_html_e( 'Upload a completed package for one language: a JSON file, or a ZIP of that language\'s files. Uploading only validates it; nothing is saved until you choose to import.', 'headless-translations' ); ?></p>
				<p>
					<input type="file" id="hlt-io-file" accept=".json,application/json,.zip,application/zip">
					<button type="button" class="button" id="hlt-io-upload"><?php esc_html_e( 'Upload &amp; validate', 'headless-translations' ); ?></button>
				</p>
				<div id="hlt-io-preview" aria-live="polite"></div>
				<div class="hlt-actions" id="hlt-io-import-actions" hidden>
					<label><input type="checkbox" id="hlt-io-replace"> <?php esc_html_e( 'Replace existing translations', 'headless-translations' ); ?></label>
					<label><input type="checkbox" id="hlt-io-respect-manual" checked> <?php esc_html_e( 'Protect manually edited translations', 'headless-translations' ); ?></label>
					<label><input type="checkbox" id="hlt-io-protect"> <?php esc_html_e( 'Mark imported translations as protected', 'headless-translations' ); ?></label>
					<button type="button" class="button button-primary" id="hlt-io-start"><?php esc_html_e( 'Import ready items', 'headless-translations' ); ?></button>
					<div id="hlt-io-import-result" aria-live="polite"></div>
				</div>
			</section>
		</div>
		<?php
	}
}
