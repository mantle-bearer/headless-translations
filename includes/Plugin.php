<?php
/**
 * Plugin bootstrap and hook wiring.
 *
 * @package HeadlessTranslations
 */

namespace HLT;

use HLT\Admin\Menu;
use HLT\Admin\MetaBox;
use HLT\Admin\PostsColumn;
use HLT\Admin\Settings;
use HLT\Automation\Publish;
use HLT\Migrations\Migrator;
use HLT\Queue\CliCommand;
use HLT\Queue\Scheduler;
use HLT\Rest\V1Compat;
use HLT\Rest\V2;
use HLT\Updates\GitHubUpdater;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin's components to WordPress hooks.
 *
 * Stage 1 keeps the externally observable behaviour of v1.1.0 identical while
 * moving the code behind a component architecture.
 */
class Plugin {

	/**
	 * Boot the plugin. Called once on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot() {
		// Run idempotent, versioned data migrations before anything reads data.
		( new Migrator() )->maybe_upgrade();

		( new Settings() )->register();
		( new Menu() )->register();
		( new MetaBox() )->register();
		( new PostsColumn() )->register();
		( new V1Compat() )->register();
		( new V2() )->register();
		( new Scheduler() )->register();
		( new Publish() )->register();
		( new GitHubUpdater() )->register();
		CliCommand::register();

		/**
		 * Fires after the plugin has wired its components.
		 *
		 * Lets integrations register their own hooks once HLT is ready.
		 */
		do_action( 'hlt_loaded' );
	}
}
