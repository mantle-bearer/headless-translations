<?php
/**
 * Versioned, idempotent data migrations.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Migrations;

use HLT\IO\OperationsTable;
use HLT\Queue\JobsTable;

defined( 'ABSPATH' ) || exit;

/**
 * Runs forward migrations exactly once each, tracked by the hlt_db_version option.
 *
 * Migrations never delete or rewrite existing translations in bulk. Existing
 * saved translations remain readable and do not need regenerating. The legacy
 * provider options are copied into a default connection without exposing the
 * key, and the original options are kept so the change is reversible.
 */
class Migrator {

	/**
	 * Target database version.
	 *
	 * 0 = fresh/legacy single-file era (no version recorded).
	 * 1 = component architecture; default connection seeded; queue table ensured.
	 * 2 = queue table gains a `reason` column classifying why a job failed.
	 * 3 = export/import operations table for the free translation package workflow.
	 */
	const DB_VERSION = 3;

	/**
	 * Option that records the applied database version.
	 */
	const OPTION = 'hlt_db_version';

	/**
	 * Run any pending migrations.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		$current = (int) get_option( self::OPTION, 0 );
		if ( $current >= self::DB_VERSION ) {
			return;
		}

		if ( $current < 1 ) {
			$this->to_1();
		}
		if ( $current < 2 ) {
			$this->to_2();
		}
		if ( $current < 3 ) {
			$this->to_3();
		}

		update_option( self::OPTION, self::DB_VERSION, true );
	}

	/**
	 * Migration to version 1.
	 *
	 * @return void
	 */
	private function to_1() {
		// Ensure the queue table exists even if the plugin was updated by copying
		// files rather than through the activation hook.
		if ( ! get_option( 'hlt_jobs_schema' ) ) {
			JobsTable::create();
		}

		$this->seed_default_connection();
	}

	/**
	 * Migration to version 2.
	 *
	 * Adds the `reason` column to the queue table so failures can be shown with
	 * a plain-language category (out of quota, invalid key, rate limited, …).
	 * dbDelta applies the new column in place and leaves existing rows untouched.
	 *
	 * @return void
	 */
	private function to_2() {
		JobsTable::create();
	}

	/**
	 * Migration to version 3.
	 *
	 * Creates the export/import operations table. dbDelta creates it in place and
	 * leaves every other table and all stored translations untouched.
	 *
	 * @return void
	 */
	private function to_3() {
		OperationsTable::create();
	}

	/**
	 * Seed a default connection from the legacy hlt_api_* options.
	 *
	 * Idempotent: does nothing if connections already exist. The API key is
	 * stored in a separate option and never exposed in REST, logs or settings
	 * HTML. The original options are left in place for rollback.
	 *
	 * @return void
	 */
	private function seed_default_connection() {
		$existing = get_option( 'hlt_connections', null );
		if ( is_array( $existing ) && $existing ) {
			return;
		}

		$base  = (string) get_option( 'hlt_api_url', '' );
		$model = (string) get_option( 'hlt_model', '' );
		$key   = (string) get_option( 'hlt_api_key', '' );

		$connection = array(
			'id'       => 'default',
			'name'     => __( 'Default (migrated)', 'headless-translations' ),
			'type'     => 'openai',
			'model'    => $model,
			'base_url' => '' !== $base ? $base : HLT_DEFAULT_URL,
			'timeout'  => 120,
			'enabled'  => true,
			'local'    => false,
		);

		update_option( 'hlt_connections', array( 'default' => $connection ), false );
		update_option( 'hlt_default_connection', 'default', false );

		if ( '' !== $key ) {
			// Secrets live apart from the connection records and are never returned.
			$secrets            = get_option( 'hlt_connection_secrets', array() );
			$secrets            = is_array( $secrets ) ? $secrets : array();
			$secrets['default'] = $key;
			update_option( 'hlt_connection_secrets', $secrets, false );
		}
	}

	/**
	 * Lazily ensure state metadata exists for a post that has legacy translations.
	 *
	 * Translations migrated from v1.1.0 have no revision metadata, so they are
	 * marked as having unknown freshness rather than discarded. Called on demand
	 * (never in bulk) by code that needs translation state.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function ensure_post_meta( $post_id ) {
		$post_id = (int) $post_id;
		$state   = get_post_meta( $post_id, HLT_META_STATE, true );
		if ( is_array( $state ) && $state ) {
			return;
		}

		$translations = get_post_meta( $post_id, HLT_META, true );
		if ( ! is_array( $translations ) || ! $translations ) {
			return;
		}

		$state = array();
		foreach ( $translations as $locale => $row ) {
			$state[ $locale ] = array(
				'version'      => 1,
				'generated_at' => null, // Unknown: pre-existing translation.
				'fingerprint'  => null, // Unknown freshness.
				'provider'     => null,
				'model'        => null,
				'manual'       => false,
				'outdated'     => false,
				'fields'       => array(),
			);
		}
		update_post_meta( $post_id, HLT_META_STATE, $state );
	}
}
