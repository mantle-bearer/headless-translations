<?php
/**
 * The Jobs admin screen.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the queue/jobs container. jobs.js loads status counts and recent jobs
 * and offers pause/resume, retry and cancel via REST v2.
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
		<div class="wrap hlt-wrap" id="hlt-jobs">
			<h1><?php esc_html_e( 'Translation jobs', 'headless-translations' ); ?></h1>

			<div class="hlt-health" id="hlt-health" aria-live="polite"></div>

			<div class="hlt-progress" id="hlt-progress" aria-live="polite"></div>

			<p class="hlt-queue-controls">
				<button type="button" class="button button-primary" id="hlt-run"><?php esc_html_e( 'Process now', 'headless-translations' ); ?></button>
				<button type="button" class="button" id="hlt-refresh"><?php esc_html_e( 'Refresh', 'headless-translations' ); ?></button>
				<button type="button" class="button" id="hlt-pause"></button>
				<span class="description"><?php esc_html_e( '"Process now" runs a batch immediately. Otherwise WP-Cron runs on site traffic; on headless sites drive the queue with system cron or "wp hlt run-queue".', 'headless-translations' ); ?></span>
			</p>

			<div id="hlt-jobs-list" aria-live="polite"></div>
		</div>
		<?php
	}
}
