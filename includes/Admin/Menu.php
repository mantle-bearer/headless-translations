<?php
/**
 * Admin menu and screen registration.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Admin;

use HLT\Providers\Connections;
use HLT\Rest\BatchesController;
use HLT\Rest\Permissions;
use HLT\Support\Locales;
use HLT\Support\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Translations admin menu, its four screens, and their assets.
 *
 * Screens are thin: they render a container and enqueue a small vanilla-JS app
 * (bundled locally, no remote code) that drives the authenticated REST v2 API.
 */
class Menu {

	/**
	 * Top-level menu slug.
	 */
	const SLUG = 'hlt-translations';

	/**
	 * Screen hook suffixes keyed by screen id.
	 *
	 * @var array<string,string>
	 */
	private $hooks = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Register the menu and submenus.
	 *
	 * @return void
	 */
	public function menu() {
		$manage = apply_filters( 'hlt_manage_capability', 'manage_options' );

		$this->hooks['translations'] = add_menu_page(
			__( 'Translations', 'headless-translations' ),
			__( 'Translations', 'headless-translations' ),
			'edit_posts',
			self::SLUG,
			array( new TranslationsScreen(), 'render' ),
			'dashicons-translation',
			58
		);

		add_submenu_page(
			self::SLUG,
			__( 'Translate content', 'headless-translations' ),
			__( 'Translate', 'headless-translations' ),
			'edit_posts',
			self::SLUG,
			array( new TranslationsScreen(), 'render' )
		);

		$this->hooks['import-export'] = add_submenu_page(
			self::SLUG,
			__( 'Import &amp; Export translations', 'headless-translations' ),
			__( 'Import / Export', 'headless-translations' ),
			'edit_posts',
			self::SLUG . '-import-export',
			array( new ImportExportScreen(), 'render' )
		);

		$this->hooks['jobs'] = add_submenu_page(
			self::SLUG,
			__( 'Translation jobs', 'headless-translations' ),
			__( 'Jobs', 'headless-translations' ),
			'edit_posts',
			self::SLUG . '-jobs',
			array( new JobsScreen(), 'render' )
		);

		$this->hooks['connections'] = add_submenu_page(
			self::SLUG,
			__( 'AI connections', 'headless-translations' ),
			__( 'AI connections', 'headless-translations' ),
			$manage,
			self::SLUG . '-connections',
			array( new ConnectionsScreen(), 'render' )
		);

		$this->hooks['settings'] = add_submenu_page(
			self::SLUG,
			__( 'Translation settings', 'headless-translations' ),
			__( 'Settings', 'headless-translations' ),
			$manage,
			self::SLUG . '-settings',
			array( new SettingsScreen(), 'render' )
		);
	}

	/**
	 * Enqueue assets only on this plugin's screens.
	 *
	 * @param string $hook Current admin screen hook.
	 * @return void
	 */
	public function assets( $hook ) {
		$screen = array_search( $hook, $this->hooks, true );
		if ( false === $screen ) {
			return;
		}

		wp_enqueue_style( 'hlt-admin', plugins_url( 'assets/admin/admin.css', HLT_FILE ), array(), HLT_VERSION );
		wp_enqueue_script( 'hlt-admin-' . $screen, plugins_url( 'assets/admin/' . $screen . '.js', HLT_FILE ), array( 'wp-api-fetch' ), HLT_VERSION, true );
		wp_localize_script( 'hlt-admin-' . $screen, 'HLT', $this->config() );
	}

	/**
	 * The JS configuration object (no secrets).
	 *
	 * @return array
	 */
	private function config() {
		$connections = new Connections();
		$conn_list   = array();
		foreach ( $connections->all() as $connection ) {
			$pub         = $connections->to_public( $connection );
			$conn_list[] = array(
				'id'      => $pub['id'],
				'name'    => '' !== $pub['name'] ? $pub['name'] : $pub['id'],
				'enabled' => ! empty( $pub['enabled'] ),
				'has_key' => ! empty( $pub['has_key'] ),
			);
		}

		$locales = array();
		foreach ( Locales::all() as $code ) {
			$locales[] = array(
				'code'  => $code,
				'label' => Locales::label( $code ),
			);
		}

		$types = array();
		foreach ( PostTypes::all() as $slug ) {
			$obj = get_post_type_object( $slug );
			if ( ! $obj ) {
				continue;
			}
			$taxes = array();
			foreach ( get_object_taxonomies( $slug, 'objects' ) as $tax ) {
				if ( ! empty( $tax->show_in_rest ) ) {
					$taxes[] = array(
						'slug'      => $tax->name,
						'label'     => $tax->labels->singular_name,
						'rest_base' => $tax->rest_base ? $tax->rest_base : $tax->name,
					);
				}
			}
			$types[] = array(
				'slug'       => $slug,
				'label'      => $obj->labels->name,
				'rest_base'  => $obj->rest_base ? $obj->rest_base : $slug,
				'taxonomies' => $taxes,
			);
		}

		return array(
			'root'          => esc_url_raw( rest_url() ),
			'nonce'         => wp_create_nonce( 'wp_rest' ),
			'batchLimit'    => BatchesController::item_limit(),
			'canManage'     => Permissions::can_manage(),
			'connections'   => $conn_list,
			'locales'       => $locales,
			'postTypes'     => $types,
			'providerTypes' => array_keys( \HLT\Providers\Factory::types() ),
		);
	}
}
