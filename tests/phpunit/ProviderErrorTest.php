<?php
/**
 * Provider error classification and failure surfacing.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Providers\Connections;
use HLT\Providers\HttpClient;
use HLT\Queue\JobsTable;
use HLT\Queue\JobStore;
use HLT\Queue\Worker;

/**
 * Verifies that quota/credit, rate-limit, auth and server errors are told
 * apart, that only transient ones are retried, and that the failure category
 * reaches the job row for display.
 */
class ProviderErrorTest extends \WP_UnitTestCase {

	use Helpers;

	/**
	 * Reset the queue table before each test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		JobsTable::create();
		global $wpdb;
		$table = JobsTable::name();
		$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore
	}

	/**
	 * An exhausted quota is terminal, not a retryable rate limit.
	 *
	 * @return void
	 */
	public function test_classify_insufficient_quota_is_terminal() {
		$class = HttpClient::classify(
			429,
			array(),
			array(
				'error' => array(
					'type'    => 'insufficient_quota',
					'message' => 'You exceeded your current quota',
				),
			)
		);
		$this->assertSame( 'quota', $class['reason'] );
		$this->assertFalse( $class['retryable'] );
	}

	/**
	 * A plain 429 (no quota marker) is a retryable rate limit.
	 *
	 * @return void
	 */
	public function test_classify_plain_rate_limit_is_retryable() {
		$class = HttpClient::classify(
			429,
			array( 'retry-after' => '12' ),
			array( 'error' => array( 'message' => 'Rate limit reached for requests' ) )
		);
		$this->assertSame( 'rate_limited', $class['reason'] );
		$this->assertTrue( $class['retryable'] );
		$this->assertSame( 12, $class['retry_after'] );
	}

	/**
	 * Gemini RESOURCE_EXHAUSTED and a 402 are treated as quota.
	 *
	 * @return void
	 */
	public function test_classify_resource_exhausted_and_payment_required() {
		$gemini = HttpClient::classify(
			429,
			array(),
			array(
				'error' => array(
					'status'  => 'RESOURCE_EXHAUSTED',
					'message' => 'Resource has been exhausted',
				),
			)
		);
		$this->assertSame( 'quota', $gemini['reason'] );
		$this->assertSame( 'quota', HttpClient::classify( 402 )['reason'] );
	}

	/**
	 * Azure's F0 quota code is terminal rather than a retryable request.
	 *
	 * @return void
	 */
	public function test_classify_azure_free_quota() {
		$class = HttpClient::classify(
			403,
			array(),
			array(
				'error' => array(
					'code'    => 403001,
					'message' => 'Free quota exceeded.',
				),
			)
		);
		$this->assertSame( 'quota', $class['reason'] );
		$this->assertFalse( $class['retryable'] );
	}

	/**
	 * Anthropic reports an empty balance as a 400; it must read as quota.
	 *
	 * @return void
	 */
	public function test_classify_anthropic_credit_balance_is_quota() {
		$class = HttpClient::classify(
			400,
			array(),
			array(
				'error' => array(
					'type'    => 'invalid_request_error',
					'message' => 'Your credit balance is too low to access the Anthropic API',
				),
			)
		);
		$this->assertSame( 'quota', $class['reason'] );
		$this->assertFalse( $class['retryable'] );
	}

	/**
	 * An ordinary bad request is not mistaken for a quota problem.
	 *
	 * @return void
	 */
	public function test_classify_ordinary_bad_request() {
		$class = HttpClient::classify(
			400,
			array(),
			array( 'error' => array( 'message' => 'messages: at least one message is required' ) )
		);
		$this->assertSame( 'request', $class['reason'] );
	}

	/**
	 * Auth failures and server errors keep their categories.
	 *
	 * @return void
	 */
	public function test_classify_auth_and_server() {
		$this->assertSame( 'auth', HttpClient::classify( 401 )['reason'] );
		$this->assertFalse( HttpClient::classify( 401 )['retryable'] );
		$this->assertSame( 'server', HttpClient::classify( 503 )['reason'] );
		$this->assertTrue( HttpClient::classify( 503 )['retryable'] );
	}

	/**
	 * End to end: a quota response fails the job once with reason=quota and
	 * never burns the retry budget.
	 *
	 * @return void
	 */
	public function test_quota_job_fails_without_retrying() {
		$this->make_openai_connection();
		$this->queue_http(
			array(
				array(
					'code' => 429,
					'body' => wp_json_encode(
						array(
							'error' => array(
								'type'    => 'insufficient_quota',
								'message' => 'You exceeded your current quota',
							),
						)
					),
				),
			)
		);

		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Hello world',
				'post_content' => 'A simple paragraph.',
			)
		);

		$store = new JobStore();
		$job   = $store->enqueue(
			$post_id,
			'fr',
			array(
				'connection' => 'oa',
				'payload'    => array( 'base_version' => 0 ),
			)
		);

		( new Worker( $store ) )->run_batch( 1 );

		$row = $store->get( $job['id'] );
		$this->assertSame( JobStore::STATUS_FAILED, $row->status );
		$this->assertSame( 'quota', $row->reason );
		$this->assertSame( 1, (int) $row->attempts, 'A quota failure must not be retried.' );
		$this->assertStringContainsString( 'quota', strtolower( (string) $row->error ) );
	}

	/**
	 * Register an OpenAI-compatible connection with a stored key.
	 *
	 * @return void
	 */
	private function make_openai_connection() {
		$connections = new Connections();
		$connections->save(
			array(
				'id'      => 'oa',
				'name'    => 'OpenAI',
				'type'    => 'openai',
				'model'   => 'gpt-test',
				'enabled' => true,
			)
		);
		$connections->set_secret( 'oa', 'sk-test' );
		update_option( Connections::DEFAULT_OPTION, 'oa' );
	}
}
