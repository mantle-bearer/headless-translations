<?php
/**
 * End-to-end tests for the free export/import translation workflow.
 *
 * These run entirely offline: no AI provider is configured or called. A
 * completed package is produced by wrapping each source segment the way the
 * mock provider would, so the structure-preservation and storage guarantees
 * are exercised deterministically.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\IO\OperationsTable;
use HLT\IO\PackageReader;
use HLT\IO\Paths;
use HLT\Queue\JobsTable;
use HLT\Storage\TranslationStore;

/**
 * Covers export, hand-completed translation, validation, import and REST read.
 */
class ImportExportTest extends \WP_UnitTestCase {

	/**
	 * Admin user id.
	 *
	 * @var int
	 */
	private $admin;

	/**
	 * Subscriber user id.
	 *
	 * @var int
	 */
	private $subscriber;

	/**
	 * Set up tables, users, locales and routes.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		JobsTable::create();
		OperationsTable::create();
		update_option( 'hlt_locales', 'fr,es' );
		update_option( 'hlt_source_locale', 'en_US' );
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		do_action( 'rest_api_init' );
	}

	/**
	 * Dispatch a REST request with optional params and files.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param array  $body   Body params.
	 * @param array  $files  File params.
	 * @return \WP_REST_Response
	 */
	private function dispatch( $method, $route, $body = array(), $files = array() ) {
		$req = new \WP_REST_Request( $method, $route );
		foreach ( $body as $k => $v ) {
			$req->set_param( $k, $v );
		}
		if ( $files ) {
			$req->set_file_params( $files );
		}
		return rest_get_server()->dispatch( $req );
	}

	/**
	 * Create an export and return the ready operation data.
	 *
	 * @param array $body Export body.
	 * @return array
	 */
	private function create_export( array $body ) {
		$res = $this->dispatch( 'POST', '/hlt/v2/io/exports', $body );
		$this->assertContains( $res->get_status(), array( 202, 200 ), 'Export should be created.' );
		$data = $res->get_data();
		// The inline worker drain should have finished a small export.
		$show = $this->dispatch( 'GET', '/hlt/v2/io/exports/' . $data['id'] );
		return $show->get_data();
	}

	/**
	 * Read an exported package file from disk and decode it.
	 *
	 * @param string $package_id Package id.
	 * @param string $file       File name.
	 * @return array
	 */
	private function read_package( $package_id, $file ) {
		$path = Paths::file( $package_id, $file );
		$this->assertIsString( $path );
		$this->assertFileExists( $path );
		return json_decode( file_get_contents( $path ), true );
	}

	/**
	 * Produce a completed package by wrapping each source segment.
	 *
	 * @param array  $package Source package.
	 * @param string $prefix  Prefix to simulate a translation.
	 * @return string Temp file path of the completed package.
	 */
	private function complete_package( array $package, $prefix = '[fr]' ) {
		foreach ( $package['items'] as &$item ) {
			foreach ( $item['segments'] as &$seg ) {
				$seg['translation'] = $prefix . $seg['source'];
			}
			unset( $seg );
		}
		unset( $item );

		$path = wp_tempnam( 'hlt-import' );
		file_put_contents( $path, wp_json_encode( $package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		return $path;
	}

	/**
	 * Upload a completed package file for validation and return the import data.
	 *
	 * @param string $path Completed package path.
	 * @param string $name File name.
	 * @return array
	 */
	private function upload_import( $path, $name = 'fr.json' ) {
		$res = $this->dispatch(
			'POST',
			'/hlt/v2/io/imports',
			array(),
			array(
				'file' => array(
					'tmp_name' => $path,
					'name'     => $name,
					'error'    => 0,
					'size'     => filesize( $path ),
				),
			)
		);
		$this->assertSame( 201, $res->get_status(), 'Upload should validate and create an import.' );
		return $res->get_data();
	}

	/**
	 * Full round-trip: export a block post, translate, import, read over REST.
	 *
	 * @return void
	 */
	public function test_roundtrip_block_post_preserves_structure() {
		wp_set_current_user( $this->admin );

		$content = "<!-- wp:paragraph -->\n<p>Hello <a href=\"https://example.com/x?a=1&amp;b=2\">world</a></p>\n<!-- /wp:paragraph -->\n"
			. "<!-- wp:paragraph -->\n<p>Fish &amp; chips</p>\n<!-- /wp:paragraph -->\n"
			. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.com/a.jpg\" alt=\"A cat\"/></figure>\n<!-- /wp:image -->";
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'My title',
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);

		$export = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
				'translate_alt'  => true,
			)
		);
		$this->assertSame( 'ready', $export['status'], 'Export should be ready after the inline worker run.' );

		$package = $this->read_package( $export['package_id'], 'fr.json' );
		$this->assertSame( 1, count( $package['items'] ) );
		$item = $package['items'][0];
		$this->assertSame( $post_id, $item['object_id'] );
		$this->assertArrayHasKey( 'segments', $item );
		$sources = array();
		foreach ( $item['segments'] as $seg ) {
			$this->assertNull( $seg['translation'], 'Exported translations start null.' );
			$sources[] = $seg['source'];
		}
		$this->assertContains( 'My title', $sources, 'The title should be an exported segment.' );

		$completed = $this->complete_package( $package, '[fr]' );
		$import    = $this->upload_import( $completed, 'fr.json' );
		$this->assertSame( 'ready', $import['results'][0]['status'], 'The completed item should validate as ready.' );

		$start = $this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );
		$this->assertSame( 202, $start->get_status() );
		$done = $this->dispatch( 'GET', '/hlt/v2/io/imports/' . $import['id'] )->get_data();
		$this->assertSame( 'complete', $done['status'], 'Import should complete inline.' );

		$saved = TranslationStore::get( $post_id );
		$this->assertArrayHasKey( 'fr', $saved );
		$this->assertSame( '[fr]My title', $saved['fr']['title'] );
		$this->assertStringContainsString( 'href="https://example.com/x?a=1&amp;b=2"', $saved['fr']['content'], 'Link URL preserved.' );
		$this->assertStringContainsString( 'src="https://example.com/a.jpg"', $saved['fr']['content'], 'Image src preserved.' );
		$this->assertStringContainsString( '[fr]world', $saved['fr']['content'], 'Visible text translated.' );
		$this->assertStringContainsString( 'Fish &amp; chips', $saved['fr']['content'], 'Protected entity preserved.' );
		$this->assertStringContainsString( '[fr]', $saved['fr']['content'] );

		// Readable through the public REST field, and unrelated locales untouched.
		wp_set_current_user( 0 );
		$public = $this->dispatch( 'GET', '/wp/v2/posts/' . $post_id )->get_data();
		$this->assertArrayHasKey( 'fr', $public['translations'] );
		$this->assertArrayNotHasKey( 'es', $public['translations'] );

		wp_delete_file( $completed );
	}

	/**
	 * Importing one language never disturbs an unrelated existing language.
	 *
	 * @return void
	 */
	public function test_unrelated_language_preserved() {
		wp_set_current_user( $this->admin );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Keep me',
				'post_status' => 'publish',
			)
		);
		TranslationStore::merge(
			$post_id,
			array(
				'es' => array(
					'title'   => 'Consérvame',
					'excerpt' => '',
					'content' => '',
				),
			),
			false
		);

		$export    = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$package   = $this->read_package( $export['package_id'], 'fr.json' );
		$completed = $this->complete_package( $package, '[fr]' );
		$import    = $this->upload_import( $completed, 'fr.json' );
		$this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );

		$saved = TranslationStore::get( $post_id );
		$this->assertSame( 'Consérvame', $saved['es']['title'], 'Spanish must be untouched by a French import.' );
		$this->assertSame( '[fr]Keep me', $saved['fr']['title'] );
		wp_delete_file( $completed );
	}

	/**
	 * Missing-only scope excludes locales that already have a translation.
	 *
	 * @return void
	 */
	public function test_missing_only_scope() {
		wp_set_current_user( $this->admin );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Partly done',
				'post_status' => 'publish',
			)
		);
		TranslationStore::merge(
			$post_id,
			array(
				'fr' => array(
					'title'   => 'Déjà',
					'excerpt' => '',
					'content' => '',
				),
			),
			false
		);

		$export = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr', 'es' ),
				'scope'          => 'missing',
			)
		);

		// fr already exists, so only es should have a file with the item.
		$es = $this->read_package( $export['package_id'], 'es.json' );
		$this->assertSame( 1, count( $es['items'] ) );
		$fr_path = Paths::file( $export['package_id'], 'fr.json' );
		$this->assertFileDoesNotExist( $fr_path, 'No French file should be produced when French already exists.' );
	}

	/**
	 * A source change after export is detected and the item is not imported.
	 *
	 * @return void
	 */
	public function test_source_changed_detected() {
		wp_set_current_user( $this->admin );
		$post_id   = self::factory()->post->create(
			array(
				'post_title'  => 'Original',
				'post_status' => 'publish',
			)
		);
		$export    = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$package   = $this->read_package( $export['package_id'], 'fr.json' );
		$completed = $this->complete_package( $package, '[fr]' );

		// Change the source after exporting.
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Changed after export',
			)
		);

		$import = $this->upload_import( $completed, 'fr.json' );
		$this->assertSame( 'source_changed', $import['results'][0]['status'] );
		$this->assertArrayNotHasKey( 'fr', TranslationStore::get( $post_id ) );
		wp_delete_file( $completed );
	}

	/**
	 * Re-importing an identical completed package does not bump the version.
	 *
	 * @return void
	 */
	public function test_repeated_import_is_idempotent() {
		wp_set_current_user( $this->admin );
		$post_id   = self::factory()->post->create(
			array(
				'post_title'  => 'Once',
				'post_status' => 'publish',
			)
		);
		$export    = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$package   = $this->read_package( $export['package_id'], 'fr.json' );
		$completed = $this->complete_package( $package, '[fr]' );

		$import = $this->upload_import( $completed, 'fr.json' );
		$this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );
		$version_after_first = TranslationStore::locale_version( $post_id, 'fr' );
		$this->assertSame( 1, $version_after_first );

		// Upload and import the same file again.
		$import2 = $this->upload_import( $completed, 'fr.json' );
		$this->assertSame( 'already_imported', $import2['results'][0]['status'] );
		$this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import2['id'] . '/start', array( 'replace' => true ) );
		$this->assertSame( $version_after_first, TranslationStore::locale_version( $post_id, 'fr' ), 'An identical re-import must not bump the version.' );

		wp_delete_file( $completed );
	}

	/**
	 * A page and a dynamically registered custom post type both round-trip.
	 *
	 * @return void
	 */
	public function test_page_and_cpt_roundtrip() {
		register_post_type(
			'hlt_book',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'label'        => 'Books',
			)
		);
		wp_set_current_user( $this->admin );

		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'About',
				'post_status' => 'publish',
			)
		);
		$book_id = self::factory()->post->create(
			array(
				'post_type'   => 'hlt_book',
				'post_title'  => 'A Book',
				'post_status' => 'publish',
			)
		);

		foreach ( array(
			'page'     => $page_id,
			'hlt_book' => $book_id,
		) as $type => $id ) {
			$export = $this->create_export(
				array(
					'post_type'      => $type,
					'include_ids'    => array( $id ),
					'target_locales' => array( 'fr' ),
					'scope'          => 'all',
				)
			);
			$this->assertSame( 'ready', $export['status'], $type . ' export should be ready.' );
			$package   = $this->read_package( $export['package_id'], 'fr.json' );
			$completed = $this->complete_package( $package, '[fr]' );
			$import    = $this->upload_import( $completed, 'fr.json' );
			$this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );
			$saved = TranslationStore::get( $id );
			$this->assertArrayHasKey( 'fr', $saved, $type . ' should have a French translation.' );
			wp_delete_file( $completed );
		}

		unregister_post_type( 'hlt_book' );
	}

	/**
	 * Export selection enforces per-object edit permission.
	 *
	 * @return void
	 */
	public function test_export_requires_permission() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_current_user( $this->subscriber );
		$res = $this->dispatch(
			'POST',
			'/hlt/v2/io/exports',
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$this->assertContains( $res->get_status(), array( 400, 401, 403 ), 'A subscriber must not be able to export.' );
	}

	/**
	 * Malformed, duplicate-key and ZIP uploads are rejected by the reader.
	 *
	 * @return void
	 */
	public function test_reader_rejects_bad_files() {
		$bad = wp_tempnam( 'hlt-bad' );

		file_put_contents( $bad, '{ not json' );
		$this->assertWPError( PackageReader::read( $bad, 'x.json' ) );

		file_put_contents( $bad, '{"format_version":1,"package_id":"p","origin":"o","source_locale":"en","target_locale":"fr","items":[],"items":[]}' );
		$dup = PackageReader::read( $bad, 'x.json' );
		$this->assertWPError( $dup );
		$this->assertSame( 'hlt_import_dup_key', $dup->get_error_code() );

		file_put_contents( $bad, "PK\x03\x04 rest of a zip" );
		$zip = PackageReader::read( $bad, 'x.zip' );
		$this->assertWPError( $zip );
		$this->assertSame( 'hlt_import_zip', $zip->get_error_code() );

		wp_delete_file( $bad );
	}

	/**
	 * A package whose origin is not this installation is refused on upload.
	 *
	 * @return void
	 */
	public function test_foreign_origin_refused() {
		wp_set_current_user( $this->admin );
		$package = array(
			'format_version'     => 1,
			'package_id'         => 'pkg_foreign',
			'origin'             => 'hlt_some_other_site_xxxxx',
			'source_locale'      => 'en_US',
			'target_locale'      => 'fr',
			'extraction_version' => 1,
			'items'              => array(
				array(
					'item_id'            => 'it_1',
					'object_type'        => 'post',
					'object_id'          => 1,
					'source_fingerprint' => 'x',
					'base_version'       => 0,
					'fields'             => array(),
					'segments'           => array(
						's0' => array(
							'source'      => 'Hi',
							'context'     => 'title',
							'translation' => 'Salut',
						),
					),
				),
			),
		);
		$path    = wp_tempnam( 'hlt-foreign' );
		file_put_contents( $path, wp_json_encode( $package ) );

		$res = $this->dispatch(
			'POST',
			'/hlt/v2/io/imports',
			array(),
			array(
				'file' => array(
					'tmp_name' => $path,
					'name'     => 'fr.json',
					'error'    => 0,
					'size'     => filesize( $path ),
				),
			)
		);
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'hlt_io_origin', $res->get_data()['code'] );
		wp_delete_file( $path );
	}

	/**
	 * Return a completed package as a JSON string (translations filled in).
	 *
	 * @param array  $package Source package.
	 * @param string $prefix  Translation prefix.
	 * @return string
	 */
	private function completed_json( array $package, $prefix = '[fr]' ) {
		foreach ( $package['items'] as &$item ) {
			foreach ( $item['segments'] as &$seg ) {
				$seg['translation'] = $prefix . $seg['source'];
			}
			unset( $seg );
		}
		unset( $item );
		return (string) wp_json_encode( $package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Write a ZIP archive with the given name => raw-content entries.
	 *
	 * @param array  $entries name => raw content.
	 * @param string $prefix  Temp prefix.
	 * @return string Archive path.
	 */
	private function make_zip( array $entries, $prefix = 'hlt-ziptest' ) {
		$path = wp_tempnam( $prefix ) . '.zip';
		$zip  = new \ZipArchive();
		$zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		foreach ( $entries as $name => $raw ) {
			$zip->addFromString( $name, $raw );
		}
		$zip->close();
		return $path;
	}

	/**
	 * Upload an archive to the import endpoint and return the raw response.
	 *
	 * @param string $zip_path Archive path.
	 * @param string $name     File name.
	 * @return \WP_REST_Response
	 */
	private function upload_zip( $zip_path, $name = 'bundle.zip' ) {
		return $this->dispatch(
			'POST',
			'/hlt/v2/io/imports',
			array(),
			array(
				'file' => array(
					'tmp_name' => $zip_path,
					'name'     => $name,
					'error'    => 0,
					'size'     => filesize( $zip_path ),
				),
			)
		);
	}

	/**
	 * A ZIP upload of one language round-trips, and a per-language bundle is
	 * advertised on the export.
	 *
	 * @return void
	 */
	public function test_zip_upload_roundtrip() {
		wp_set_current_user( $this->admin );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Zip me',
				'post_status' => 'publish',
			)
		);

		$export = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$this->assertNotEmpty( $export['bundles'], 'A ready export advertises per-language bundles.' );
		$this->assertSame( 'fr', $export['bundles'][0]['locale'] );
		$this->assertSame( 'fr.zip', $export['bundles'][0]['name'] );

		$package = $this->read_package( $export['package_id'], 'fr.json' );
		$json    = $this->completed_json( $package, '[fr]' );
		$zip     = $this->make_zip( array( 'fr.json' => $json ) );

		$res = $this->upload_zip( $zip );
		$this->assertSame( 201, $res->get_status(), 'A one-language ZIP validates.' );
		$import = $res->get_data();
		$this->assertSame( 'ready', $import['results'][0]['status'] );

		$this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );
		$done = $this->dispatch( 'GET', '/hlt/v2/io/imports/' . $import['id'] )->get_data();
		$this->assertSame( 'complete', $done['status'] );

		$saved = TranslationStore::get( $post_id );
		$this->assertSame( '[fr]Zip me', $saved['fr']['title'] );
		wp_delete_file( $zip );
	}

	/**
	 * A ZIP whose language is split across ordered part files is reassembled and
	 * every item imports.
	 *
	 * @return void
	 */
	public function test_zip_parts_reassembled() {
		wp_set_current_user( $this->admin );
		// Force each item into its own part on export.
		add_filter( 'hlt_package_char_budget', array( $this, 'budget_one' ) );

		$a = self::factory()->post->create(
			array(
				'post_title'  => 'Alpha one',
				'post_status' => 'publish',
			)
		);
		$b = self::factory()->post->create(
			array(
				'post_title'  => 'Beta two',
				'post_status' => 'publish',
			)
		);

		$export = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $a, $b ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		remove_filter( 'hlt_package_char_budget', array( $this, 'budget_one' ) );

		$part_names = array();
		foreach ( $export['files'] as $f ) {
			if ( 'fr' === $f['locale'] && preg_match( '/\.part\d+\.json$/', $f['file'] ) ) {
				$part_names[] = $f['file'];
			}
		}
		$this->assertGreaterThanOrEqual( 2, count( $part_names ), 'The export should have split into parts.' );

		$entries = array();
		foreach ( $part_names as $name ) {
			$pkg              = $this->read_package( $export['package_id'], $name );
			$entries[ $name ] = $this->completed_json( $pkg, '[fr]' );
		}
		$zip = $this->make_zip( $entries );

		$res = $this->upload_zip( $zip );
		$this->assertSame( 201, $res->get_status() );
		$import = $res->get_data();
		$this->assertCount( 2, $import['results'], 'Both items are present after reassembly.' );

		$this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );
		$done = $this->dispatch( 'GET', '/hlt/v2/io/imports/' . $import['id'] )->get_data();
		$this->assertSame( 'complete', $done['status'] );

		$this->assertSame( '[fr]Alpha one', TranslationStore::get( $a )['fr']['title'] );
		$this->assertSame( '[fr]Beta two', TranslationStore::get( $b )['fr']['title'] );
		wp_delete_file( $zip );
	}

	/**
	 * Char budget filter helper (forces maximal part splitting).
	 *
	 * @return int
	 */
	public function budget_one() {
		return 1;
	}

	/**
	 * A ZIP that mixes target languages is refused with a clear code.
	 *
	 * @return void
	 */
	public function test_zip_rejects_multilang() {
		wp_set_current_user( $this->admin );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Multi',
				'post_status' => 'publish',
			)
		);

		$efr = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$jfr = $this->completed_json( $this->read_package( $efr['package_id'], 'fr.json' ), '[fr]' );
		$ees = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'es' ),
				'scope'          => 'all',
			)
		);
		$jes = $this->completed_json( $this->read_package( $ees['package_id'], 'es.json' ), '[es]' );

		$zip = $this->make_zip(
			array(
				'fr.json' => $jfr,
				'es.json' => $jes,
			)
		);
		$res = $this->upload_zip( $zip );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'hlt_import_zip_multilang', $res->get_data()['code'] );
		wp_delete_file( $zip );
	}

	/**
	 * The archive entry-count safeguard is enforced before any entry is read.
	 *
	 * @return void
	 */
	public function test_zip_entry_limit_enforced() {
		wp_set_current_user( $this->admin );
		add_filter( 'hlt_import_zip_max_entries', array( $this, 'limit_one' ) );
		$zip = $this->make_zip(
			array(
				'a.json' => '{}',
				'b.json' => '{}',
			)
		);
		$res = $this->upload_zip( $zip );
		remove_filter( 'hlt_import_zip_max_entries', array( $this, 'limit_one' ) );

		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'hlt_import_zip_entries', $res->get_data()['code'] );
		wp_delete_file( $zip );
	}

	/**
	 * Entry-count limit helper.
	 *
	 * @return int
	 */
	public function limit_one() {
		return 1;
	}

	/**
	 * An archive with a path-traversal entry name is rejected.
	 *
	 * @return void
	 */
	public function test_zip_rejects_traversal() {
		wp_set_current_user( $this->admin );
		$zip = $this->make_zip( array( '../evil.json' => '{"format_version":1,"items":[]}' ) );
		$res = $this->upload_zip( $zip );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'hlt_import_zip_entry', $res->get_data()['code'] );
		wp_delete_file( $zip );
	}

	/**
	 * A package with an un-translated segment is flagged incomplete and never
	 * saved as a (partial) translation.
	 *
	 * @return void
	 */
	public function test_incomplete_not_imported() {
		wp_set_current_user( $this->admin );
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Head',
				'post_content' => "<!-- wp:paragraph -->\n<p>Body text</p>\n<!-- /wp:paragraph -->",
				'post_status'  => 'publish',
			)
		);

		$export  = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$package = $this->read_package( $export['package_id'], 'fr.json' );
		$this->assertGreaterThanOrEqual( 2, count( $package['items'][0]['segments'] ), 'Need more than one segment.' );

		// Translate every segment, then blank the first one back to null.
		foreach ( $package['items'][0]['segments'] as $id => $seg ) {
			$package['items'][0]['segments'][ $id ]['translation'] = '[fr]' . $seg['source'];
		}
		$ids = array_keys( $package['items'][0]['segments'] );
		$package['items'][0]['segments'][ $ids[0] ]['translation'] = null;

		$path = wp_tempnam( 'hlt-incomplete' );
		file_put_contents( $path, wp_json_encode( $package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$import = $this->upload_import( $path, 'fr.json' );
		$this->assertSame( 'incomplete', $import['results'][0]['status'] );

		// Starting the import commits nothing, and no French translation appears.
		$start = $this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );
		$this->assertContains( $start->get_status(), array( 200, 202 ) );
		$saved = TranslationStore::get( $post_id );
		$this->assertArrayNotHasKey( 'fr', $saved, 'A half-translated item must not be stored.' );
		wp_delete_file( $path );
	}

	/**
	 * A package for a language that is no longer configured validates as
	 * unsupported rather than importing.
	 *
	 * @return void
	 */
	public function test_disabled_target_locale_rejected() {
		wp_set_current_user( $this->admin );
		$post_id   = self::factory()->post->create(
			array(
				'post_title'  => 'Lang gone',
				'post_status' => 'publish',
			)
		);
		$export    = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$package   = $this->read_package( $export['package_id'], 'fr.json' );
		$completed = $this->complete_package( $package, '[fr]' );

		// Disable French after exporting.
		update_option( 'hlt_locales', 'es' );

		$import = $this->upload_import( $completed, 'fr.json' );
		$this->assertSame( 'unsupported', $import['results'][0]['status'] );

		update_option( 'hlt_locales', 'fr,es' );
		wp_delete_file( $completed );
	}

	/**
	 * Committing an imported translation fires the shared cache-invalidation
	 * hook (hlt_translation_updated) for exactly that post and locale.
	 *
	 * @return void
	 */
	public function test_import_fires_cache_hook() {
		wp_set_current_user( $this->admin );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Notify me',
				'post_status' => 'publish',
			)
		);

		$fired = array();
		$cb    = function ( $id, $locale ) use ( &$fired ) {
			$fired[] = array( (int) $id, (string) $locale );
		};
		add_action( 'hlt_translation_updated', $cb, 10, 2 );

		$export    = $this->create_export(
			array(
				'post_type'      => 'post',
				'include_ids'    => array( $post_id ),
				'target_locales' => array( 'fr' ),
				'scope'          => 'all',
			)
		);
		$package   = $this->read_package( $export['package_id'], 'fr.json' );
		$completed = $this->complete_package( $package, '[fr]' );
		$import    = $this->upload_import( $completed, 'fr.json' );
		$this->dispatch( 'POST', '/hlt/v2/io/imports/' . $import['id'] . '/start', array( 'replace' => true ) );

		remove_action( 'hlt_translation_updated', $cb, 10 );

		$this->assertContains( array( $post_id, 'fr' ), $fired, 'The cache-invalidation hook should fire for this post and locale.' );
		foreach ( $fired as $pair ) {
			$this->assertNotSame( 'es', $pair[1], 'No unrelated locale should be notified.' );
		}
		wp_delete_file( $completed );
	}
}
