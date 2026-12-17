<?php
/**
 * Translation storage, versioning and concurrency tests.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Storage\TranslationStore;

/**
 * Verifies state, version guards, deletion isolation and locale preservation.
 */
class StorageTest extends \WP_UnitTestCase {

	/**
	 * Editor saves mark translations manual and bump versions only on change.
	 *
	 * @return void
	 */
	public function test_replace_all_marks_manual_and_versions() {
		$post_id = self::factory()->post->create();
		$row     = array(
			'fr' => array(
				'title'   => 'Bonjour',
				'excerpt' => '',
				'content' => '<p>x</p>',
			),
		);
		TranslationStore::replace_all( $post_id, $row );
		$this->assertSame( 1, TranslationStore::locale_version( $post_id, 'fr' ) );
		$this->assertTrue( TranslationStore::locale_state( $post_id, 'fr' )['manual'] );

		TranslationStore::replace_all( $post_id, $row ); // Identical.
		$this->assertSame( 1, TranslationStore::locale_version( $post_id, 'fr' ), 'Unchanged save should not bump version.' );
	}

	/**
	 * A stale generated result does not overwrite newer work.
	 *
	 * @return void
	 */
	public function test_commit_guard_blocks_stale_results() {
		$post_id = self::factory()->post->create();
		$v1      = TranslationStore::commit_generated(
			$post_id,
			'es',
			array(
				'title'   => 'Hola',
				'excerpt' => '',
				'content' => '',
			),
			0,
			array( 'fingerprint' => 'FP' )
		);
		$this->assertSame( 1, $v1 );

		// Manual edit advances to version 2.
		TranslationStore::merge(
			$post_id,
			array(
				'es' => array(
					'title'   => 'Hola editado',
					'excerpt' => '',
					'content' => '',
				),
			),
			true
		);
		$this->assertSame( 2, TranslationStore::locale_version( $post_id, 'es' ) );

		// A job that began at version 1 must be refused.
		$late = TranslationStore::commit_generated(
			$post_id,
			'es',
			array(
				'title'   => 'STALE',
				'excerpt' => '',
				'content' => '',
			),
			1,
			array()
		);
		$this->assertFalse( $late );
		$saved = TranslationStore::get( $post_id );
		$this->assertSame( 'Hola editado', $saved['es']['title'] );
	}

	/**
	 * Deleting one locale leaves the others intact.
	 *
	 * @return void
	 */
	public function test_delete_locale_isolation() {
		$post_id = self::factory()->post->create();
		TranslationStore::merge(
			$post_id,
			array(
				'fr' => array(
					'title'   => 'A',
					'excerpt' => '',
					'content' => '',
				),
				'es' => array(
					'title'   => 'B',
					'excerpt' => '',
					'content' => '',
				),
			),
			true
		);
		$this->assertTrue( TranslationStore::delete_locale( $post_id, 'fr' ) );
		$saved = TranslationStore::get( $post_id );
		$this->assertArrayNotHasKey( 'fr', $saved );
		$this->assertSame( 'B', $saved['es']['title'] );
		$this->assertFalse( TranslationStore::delete_locale( $post_id, 'zz' ) );
	}

	/**
	 * A source change marks a translation outdated but keeps it available.
	 *
	 * @return void
	 */
	public function test_mark_outdated_keeps_text() {
		$post_id = self::factory()->post->create();
		TranslationStore::commit_generated(
			$post_id,
			'de',
			array(
				'title'   => 'Hallo',
				'excerpt' => '',
				'content' => '',
			),
			0,
			array( 'fingerprint' => 'OLD' )
		);
		TranslationStore::mark_outdated( $post_id, 'NEW' );
		$this->assertTrue( TranslationStore::locale_state( $post_id, 'de' )['outdated'] );
		$this->assertSame( 'Hallo', TranslationStore::get( $post_id )['de']['title'] );
	}

	/**
	 * Disabling a locale in settings does not delete its stored data.
	 *
	 * @return void
	 */
	public function test_disabling_locale_preserves_data() {
		$post_id = self::factory()->post->create();
		TranslationStore::merge(
			$post_id,
			array(
				'fr' => array(
					'title'   => 'A',
					'excerpt' => '',
					'content' => '',
				),
			),
			true
		);
		update_option( 'hlt_locales', 'es' ); // fr no longer configured.
		$saved = TranslationStore::get( $post_id );
		$this->assertArrayHasKey( 'fr', $saved, 'Removing a locale from settings must not delete stored translations.' );
	}
}
