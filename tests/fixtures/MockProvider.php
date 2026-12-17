<?php
/**
 * A test provider that translates without any network access.
 *
 * Registered under the `mock` provider type. It wraps each segment in markers,
 * leaving protected placeholders intact, so tests can assert that structure is
 * preserved and translations are applied, deterministically and offline.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Providers\ProviderInterface;
use HLT\Providers\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Deterministic offline provider for tests.
 */
class MockProvider implements ProviderInterface {

	/**
	 * Connection (unused beyond model reporting).
	 *
	 * @var \HLT\Providers\Connection
	 */
	private $connection;

	/**
	 * Constructor.
	 *
	 * @param \HLT\Providers\Connection $connection Connection.
	 * @param string                    $secret     Ignored.
	 */
	public function __construct( $connection, $secret ) {
		$this->connection = $connection;
	}

	/**
	 * Translate by wrapping each segment value.
	 *
	 * @param array  $segments      Segments keyed by id.
	 * @param string $source_locale Source locale.
	 * @param string $target_locale Target locale.
	 * @param array  $context       Context.
	 * @return Result
	 */
	public function translate_segments( array $segments, $source_locale, $target_locale, array $context = array() ) {
		$map = array();
		foreach ( $segments as $id => $text ) {
			$map[ $id ] = '[' . $target_locale . ']' . $text;
		}
		return new Result( $map, 'mock', $this->connection->model() );
	}

	/**
	 * Always healthy.
	 *
	 * @return true
	 */
	public function test() {
		return true;
	}

	/**
	 * Provider type.
	 *
	 * @return string
	 */
	public function type() {
		return 'mock';
	}
}
