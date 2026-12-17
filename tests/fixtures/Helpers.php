<?php
/**
 * Shared helpers for the integration tests.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Providers\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Convenience methods for registering the mock provider and faking HTTP.
 */
trait Helpers {

	/**
	 * Register the mock provider type and a default connection using it.
	 *
	 * @param string $id    Connection id.
	 * @param string $model Model id.
	 * @return string The connection id.
	 */
	protected function use_mock_connection( $id = 'mock', $model = 'mock-1' ) {
		add_filter(
			'hlt_provider_types',
			function ( $types ) {
				$types['mock'] = MockProvider::class;
				return $types;
			}
		);
		$connections = new Connections();
		$connections->save(
			array(
				'id'      => $id,
				'name'    => 'Mock',
				'type'    => 'mock',
				'model'   => $model,
				'enabled' => true,
			)
		);
		$connections->set_secret( $id, 'test-key' );
		update_option( Connections::DEFAULT_OPTION, $id );
		return $id;
	}

	/**
	 * Queue canned HTTP responses for the next requests (FIFO).
	 *
	 * @param array[] $responses Each: array( code, headers, body ) or a WP_Error.
	 * @return void
	 */
	protected function queue_http( array $responses ) {
		$queue = $responses;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$queue ) {
				unset( $pre, $args, $url );
				if ( ! $queue ) {
					return new \WP_Error( 'no_fixture', 'No HTTP fixture queued.' );
				}
				$next = array_shift( $queue );
				if ( $next instanceof \WP_Error ) {
					return $next;
				}
				return array(
					'headers'  => isset( $next['headers'] ) ? $next['headers'] : array(),
					'body'     => isset( $next['body'] ) ? $next['body'] : '',
					'response' => array(
						'code'    => isset( $next['code'] ) ? $next['code'] : 200,
						'message' => '',
					),
				);
			},
			10,
			3
		);
	}
}
