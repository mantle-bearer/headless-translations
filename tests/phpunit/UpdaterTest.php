<?php
/**
 * GitHub self-updater injection and cache behaviour.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Updates\GitHubUpdater;

/**
 * Exercises the update transient injection against a primed release cache,
 * without any network access.
 */
class UpdaterTest extends \WP_UnitTestCase {

	/**
	 * Prime the cached release lookup the updater reads.
	 *
	 * @param string $version Version to advertise.
	 * @return void
	 */
	private function prime( $version ) {
		set_transient(
			'hlt_github_release',
			array(
				'version' => $version,
				'zip'     => 'https://example.com/headless-translations.zip',
				'url'     => 'https://example.com/',
				'notes'   => '',
				'date'    => '',
			)
		);
	}

	/**
	 * A newer release is injected as an available update.
	 *
	 * @return void
	 */
	public function test_newer_release_is_offered() {
		$this->prime( '99.9.9' );
		$transient            = new \stdClass();
		$transient->response  = array();
		$transient->no_update = array();

		$out = ( new GitHubUpdater() )->inject( $transient );
		$this->assertNotEmpty( $out->response );
		$item = reset( $out->response );
		$this->assertSame( '99.9.9', $item->new_version );
		$this->assertNotEmpty( $item->package );
	}

	/**
	 * An older/equal release is listed as no-update, not offered.
	 *
	 * @return void
	 */
	public function test_older_release_is_not_offered() {
		$this->prime( '0.0.1' );
		$transient            = new \stdClass();
		$transient->response  = array();
		$transient->no_update = array();

		$out = ( new GitHubUpdater() )->inject( $transient );
		$this->assertEmpty( $out->response );
		$this->assertNotEmpty( $out->no_update );
	}

	/**
	 * Forcing a refresh clears the cached lookup.
	 *
	 * @return void
	 */
	public function test_force_refresh_clears_cache() {
		$this->prime( '1.0.0' );
		$this->assertIsArray( get_transient( 'hlt_github_release' ) );
		( new GitHubUpdater() )->force_refresh();
		$this->assertFalse( get_transient( 'hlt_github_release' ) );
	}
}
