<?php
/**
 * REST API behaviour and permission tests.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Queue\JobsTable;
use HLT\Storage\TranslationStore;

/**
 * Covers public read shape, provider-free GETs, leakage, and v2 permissions.
 */
class RestTest extends \WP_UnitTestCase {

	use Helpers;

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
	 * Set up users, routes and the queue table.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		JobsTable::create();
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		do_action( 'rest_api_init' );
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param array  $body   Body params.
	 * @return \WP_REST_Response
	 */
	private function dispatch( $method, $route, $body = array() ) {
		$req = new \WP_REST_Request( $method, $route );
		foreach ( $body as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return rest_get_server()->dispatch( $req );
	}

	/**
	 * The public translations field keeps its locale => {title,excerpt,content} shape.
	 *
	 * @return void
	 */
	public function test_public_translations_shape_unchanged() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		TranslationStore::merge(
			$post_id,
			array(
				'fr' => array(
					'title'   => 'Bonjour',
					'excerpt' => 'R',
					'content' => '<p>S</p>',
				),
			),
			false
		);

		wp_set_current_user( 0 );
		$res  = $this->dispatch( 'GET', '/wp/v2/posts/' . $post_id );
		$data = $res->get_data();
		$this->assertArrayHasKey( 'translations', $data );
		$this->assertSame(
			array(
				'title'   => 'Bonjour',
				'excerpt' => 'R',
				'content' => '<p>S</p>',
			),
			$data['translations']['fr']
		);
	}

	/**
	 * A public GET never triggers a provider HTTP request.
	 *
	 * @return void
	 */
	public function test_public_get_does_not_call_provider() {
		$called = false;
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( &$called ) {
				$called = true;
				return $pre;
			}
		);
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		TranslationStore::merge(
			$post_id,
			array(
				'fr' => array(
					'title'   => 'B',
					'excerpt' => '',
					'content' => '',
				),
			),
			false
		);
		wp_set_current_user( 0 );
		$this->dispatch( 'GET', '/wp/v2/posts/' . $post_id );
		$this->assertFalse( $called, 'Serving a saved translation must not call a provider.' );
	}

	/**
	 * A private post is not exposed to anonymous readers.
	 *
	 * @return void
	 */
	public function test_private_post_not_leaked() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'private' ) );
		TranslationStore::merge(
			$post_id,
			array(
				'fr' => array(
					'title'   => 'Secret',
					'excerpt' => '',
					'content' => '',
				),
			),
			false
		);
		wp_set_current_user( 0 );
		$res = $this->dispatch( 'GET', '/wp/v2/posts/' . $post_id );
		$this->assertContains( $res->get_status(), array( 401, 403, 404 ), 'Private post must not be publicly readable.' );
	}

	/**
	 * Unauthorized users cannot start batches.
	 *
	 * @return void
	 */
	public function test_batch_requires_permission() {
		wp_set_current_user( $this->subscriber );
		$res = $this->dispatch(
			'POST',
			'/hlt/v2/batches',
			array(
				'posts'   => array( 1 ),
				'locales' => array( 'fr' ),
			)
		);
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
	}

	/**
	 * The batch item limit is enforced.
	 *
	 * @return void
	 */
	public function test_batch_item_limit() {
		$this->use_mock_connection();
		wp_set_current_user( $this->admin );
		$posts = self::factory()->post->create_many( 11, array( 'post_status' => 'publish' ) );

		$over = $this->dispatch(
			'POST',
			'/hlt/v2/batches',
			array(
				'posts'   => $posts,
				'locales' => array( 'fr' ),
			)
		);
		$this->assertSame( 400, $over->get_status() );
		$this->assertSame( 'hlt_too_many', $over->get_data()['code'] );

		$ok = $this->dispatch(
			'POST',
			'/hlt/v2/batches',
			array(
				'posts'      => array_slice( $posts, 0, 10 ),
				'locales'    => array( 'fr' ),
				'connection' => 'mock',
			)
		);
		$this->assertSame( 202, $ok->get_status() );
		$this->assertSame( 10, $ok->get_data()['created'] );

		update_option( 'hlt_batch_limit', 20 );
		$raised = $this->dispatch(
			'POST',
			'/hlt/v2/batches',
			array(
				'posts'      => $posts,
				'locales'    => array( 'de' ),
				'connection' => 'mock',
			)
		);
		$this->assertSame( 202, $raised->get_status() );
		$this->assertSame( 11, $raised->get_data()['created'] );
		$progress = $this->dispatch( 'GET', '/hlt/v2/jobs', array( 'batch' => $raised->get_data()['batch'] ) );
		$this->assertSame( 11, $progress->get_data()['counts']['pending'] );
	}

	/**
	 * Connection responses never include the stored key.
	 *
	 * @return void
	 */
	public function test_connections_never_expose_key() {
		$this->use_mock_connection( 'c1' );
		wp_set_current_user( $this->admin );
		$res  = $this->dispatch( 'GET', '/hlt/v2/connections' );
		$json = wp_json_encode( $res->get_data() );
		$this->assertStringNotContainsString( 'test-key', $json );

		$found = null;
		foreach ( $res->get_data()['connections'] as $connection ) {
			if ( 'c1' === $connection['id'] ) {
				$found = $connection;
			}
		}
		$this->assertNotNull( $found, 'The saved connection should be listed.' );
		$this->assertTrue( $found['has_key'], 'has_key should reflect the stored secret.' );
		$this->assertArrayNotHasKey( 'key', $found, 'The key itself must never be returned.' );
	}

	/**
	 * Deleting one locale over REST leaves the others intact.
	 *
	 * @return void
	 */
	public function test_rest_delete_locale_isolation() {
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
			false
		);
		wp_set_current_user( $this->admin );
		$res = $this->dispatch( 'DELETE', '/hlt/v2/posts/' . $post_id . '/translations/fr' );
		$this->assertSame( 200, $res->get_status() );
		$saved = TranslationStore::get( $post_id );
		$this->assertArrayNotHasKey( 'fr', $saved );
		$this->assertArrayHasKey( 'es', $saved );
	}
}
