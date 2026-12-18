<?php
/**
 * Azure Translator adapter integration tests with stubbed HTTP replies.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Providers\Connections;
use HLT\Providers\Factory;

/** Verify Azure request and response handling without an Azure account. */
class AzureTranslatorTest extends \WP_UnitTestCase {

	/**
	 * Register an Azure connection.
	 *
	 * @param array $overrides Connection fields.
	 * @return \HLT\Providers\AzureTranslator
	 */
	private function connection( $overrides = array() ) {
		$connections = new Connections();
		$connections->save(
			array_merge(
				array(
					'id'      => 'azure-test',
					'name'    => 'Azure test',
					'type'    => 'azure',
					'enabled' => true,
				),
				$overrides
			)
		);
		$connections->set_secret( 'azure-test', 'secret-test' );
		$this->assertTrue( $connections->is_ready( 'azure-test' ), 'Azure does not require a model.' );
		return ( new Factory( $connections ) )->for_connection( 'azure-test' );
	}

	/**
	 * Global requests use only the key header and map ordered output to IDs.
	 *
	 * @return void
	 */
	public function test_global_request_and_ordered_result() {
		$provider = $this->connection();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				unset( $pre );
				$this->assertSame( 'https://api.cognitive.microsofttranslator.com/translate?api-version=3.0&from=en&to=fr', $url );
				$this->assertSame( 'secret-test', $args['headers']['Ocp-Apim-Subscription-Key'] );
				$this->assertArrayNotHasKey( 'Ocp-Apim-Subscription-Region', $args['headers'] );
				$this->assertSame( array( array( 'Text' => 'Hello' ), array( 'Text' => 'World' ) ), json_decode( $args['body'], true ) );
				return $this->reply( array( 'Bonjour', 'Monde' ) );
			},
			10,
			3
		);
		$result = $provider->translate_segments(
			array(
				'title' => 'Hello',
				's9'    => 'World',
			),
			'en_US',
			'fr'
		);
		$this->assertSame(
			array(
				'title' => 'Bonjour',
				's9'    => 'Monde',
			),
			$result->map()
		);
	}

	/**
	 * Regional resource endpoints carry the region header.
	 *
	 * @return void
	 */
	public function test_regional_endpoint() {
		$provider = $this->connection(
			array(
				'base_url' => 'https://my-translator.cognitiveservices.azure.com/',
				'region'   => 'eastus',
			)
		);
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				unset( $pre );
				$this->assertSame( 'https://my-translator.cognitiveservices.azure.com/translator/text/v3.0/translate?api-version=3.0&from=en&to=zh-Hans', $url );
				$this->assertSame( 'eastus', $args['headers']['Ocp-Apim-Subscription-Region'] );
				return $this->reply( array( '你好' ) );
			},
			10,
			3
		);
		$result = $provider->translate_segments( array( 's0' => 'Hello' ), 'en', 'zh_CN' );
		$this->assertSame( array( 's0' => '你好' ), $result->map() );
	}

	/**
	 * Incomplete results cannot reach the reconstruction pipeline.
	 *
	 * @return void
	 */
	public function test_incomplete_response_is_rejected() {
		$provider = $this->connection();
		add_filter(
			'pre_http_request',
			function () {
				return $this->reply( array( 'Bonjour' ) );
			}
		);
		$result = $provider->translate_segments(
			array(
				'a' => 'Hello',
				'b' => 'World',
			),
			'en',
			'fr'
		);
		$this->assertWPError( $result );
		$this->assertSame( 'hlt_bad_reply', $result->get_error_code() );
	}

	/**
	 * Construct a WordPress HTTP response from translated strings.
	 *
	 * @param string[] $texts Translated values.
	 * @return array
	 */
	private function reply( $texts ) {
		$body = array();
		foreach ( $texts as $text ) {
			$body[] = array( 'translations' => array( array( 'text' => $text ) ) );
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
		);
	}
}
