<?php
/**
 * The Jobs admin screen.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the queue/jobs dashboard container. jobs.js loads global status
 * counts, a filterable/paginated job list and per-job and bulk actions
 * (process now, retry, retry-all, cancel, clear) via REST v2.
 */
class JobsScreen {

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
		<div class="wrap hlt-wrap hlt-jobs" id="hlt-jobs">
			<h1><?php esc_html_e( 'Translation jobs', 'headless-translations' ); ?></h1>

			<div class="hlt-stats" id="hlt-stats" aria-live="polite"></div>

			<div class="hlt-progress" id="hlt-progress" aria-live="polite"></div>

			<div class="hlt-toolbar">
				<div class="hlt-toolbar-left">
					<button type="button" class="button button-primary" id="hlt-run"><?php esc_html_e( 'Process now', 'headless-translations' ); ?></button>
					<button type="button" class="button" id="hlt-retry-all"><?php esc_html_e( 'Retry all failed', 'headless-translations' ); ?></button>
					<button type="button" class="button" id="hlt-clear"><?php esc_html_e( 'Clear finished', 'headless-translations' ); ?></button>
					<button type="button" class="button" id="hlt-pause"></button>
				</div>
				<div class="hlt-toolbar-right">
					<label class="hlt-auto"><input type="checkbox" id="hlt-auto"> <?php esc_html_e( 'Auto-refresh', 'headless-translations' ); ?></label>
					<button type="button" class="button" id="hlt-refresh"><span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Refresh', 'headless-translations' ); ?></button>
				</div>
			</div>

			<p class="description hlt-cron-note">
				<?php esc_html_e( '"Process now" runs a batch immediately. Otherwise WP-Cron runs on site traffic; on headless sites drive the queue with system cron or "wp hlt run-queue".', 'headless-translations' ); ?>
			</p>

			<div id="hlt-jobs-list" aria-live="polite"></div>
			<div class="hlt-pager" id="hlt-pager"></div>
		</div>
		<?php
	}
}
