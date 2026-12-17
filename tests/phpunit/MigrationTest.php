<?php
/**
 * Migration and upgrade preservation tests.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Migrations\Migrator;

/**
 * Verifies existing data survives migration and the provider config is moved.
 */
class MigrationTest extends \WP_UnitTestCase {

	/**
	 * Legacy options migrate into a default connection without exposing the key.
	 *
	 * @return void
	 */
	public function test_legacy_options_seed_default_connection() {
		delete_option( 'hlt_db_version' );
		delete_option( 'hlt_connections' );
		delete_option( 'hlt_connection_secrets' );
		update_option( 'hlt_api_url', 'https://api.example.com/v1/' );
		update_option( 'hlt_model', 'legacy-model' );
		update_option( 'hlt_api_key', 'LEGACY-SECRET' );

		( new Migrator() )->maybe_upgrade();

		$connections = get_option( 'hlt_connections' );
		$this->assertArrayHasKey( 'default', $connections );
		$this->assertSame( 'https://api.example.com/v1/', $connections['default']['base_url'] );
		$this->assertSame( 'legacy-model', $connections['default']['model'] );
		$this->assertNotContains( 'LEGACY-SECRET', $connections['default'], 'Connection record must not contain the key.' );

		$secrets = get_option( 'hlt_connection_secrets' );
		$this->assertSame( 'LEGACY-SECRET', $secrets['default'] );

		// Legacy options preserved for rollback.
		$this->assertSame( 'LEGACY-SECRET', get_option( 'hlt_api_key' ) );
		$this->assertSame( (int) Migrator::DB_VERSION, (int) get_option( 'hlt_db_version' ) );
	}

	/**
	 * Pre-existing translations get unknown-freshness state, not discarded.
	 *
	 * @return void
	 */
	public function test_existing_translations_marked_unknown_freshness() {
		$post_id = self::factory()->post->create();
		update_post_meta(
			$post_id,
			HLT_META,
			array(
				'fr' => array(
					'title'   => 'Bonjour',
					'excerpt' => '',
					'content' => '<p>x</p>',
				),
			)
		);

		Migrator::ensure_post_meta( $post_id );

		$state = get_post_meta( $post_id, HLT_META_STATE, true );
		$this->assertArrayHasKey( 'fr', $state );
		$this->assertNull( $state['fr']['fingerprint'] );
		$this->assertNull( $state['fr']['generated_at'] );
		// Translation text itself untouched.
		$saved = get_post_meta( $post_id, HLT_META, true );
		$this->assertSame( 'Bonjour', $saved['fr']['title'] );
	}

	/**
	 * Running the migration twice does not re-seed or change edited connections.
	 *
	 * @return void
	 */
	public function test_migration_is_idempotent() {
		delete_option( 'hlt_db_version' );
		delete_option( 'hlt_connections' );
		update_option( 'hlt_api_url', 'https://api.example.com/v1/' );
		( new Migrator() )->maybe_upgrade();

		$connections                     = get_option( 'hlt_connections' );
		$connections['default']['model'] = 'user-edited';
		update_option( 'hlt_connections', $connections );

		( new Migrator() )->maybe_upgrade();
		$after = get_option( 'hlt_connections' );
		$this->assertSame( 'user-edited', $after['default']['model'] );
	}
}
