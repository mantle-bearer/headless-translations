<?php
/**
 * Registers all REST v2 controllers.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the versioned hlt/v2 REST namespace.
 */
class V2 {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register every v2 controller's routes.
	 *
	 * @return void
	 */
	public function routes() {
		( new TranslationsController() )->register();
		( new BatchesController() )->register();
		( new JobsController() )->register();
		( new ConnectionsController() )->register();
		( new SettingsController() )->register();
		( new IoController() )->register();
	}
}
