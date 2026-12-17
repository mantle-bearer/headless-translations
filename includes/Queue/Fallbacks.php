<?php
/**
 * Provider fallback chain for the queue.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Queue;

use HLT\Providers\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the ordered list of connections a job may use: its primary first,
 * then any configured, enabled fallbacks. When a job hits a transient provider
 * error (overloaded, rate limited, network), the worker advances to the next
 * connection in this chain instead of only retrying the same one.
 *
 * The chain is derived at run time from the `hlt_fallbacks` option, so changing
 * fallbacks takes effect for in-flight jobs without rewriting their payloads.
 */
class Fallbacks {

	/**
	 * Option holding the ordered fallback connection ids.
	 */
	const OPTION = 'hlt_fallbacks';

	/**
	 * The ordered connection chain for a job's primary connection.
	 *
	 * An empty primary (meaning "the default connection") is kept as the first
	 * slot so its behaviour is unchanged when no fallbacks are configured.
	 *
	 * @param string $primary Primary connection id ('' = default).
	 * @return string[] Connection ids, primary first; at least one element.
	 */
	public static function chain( $primary ) {
		$primary = (string) $primary;
		$ids     = array( $primary );

		$connections = new Connections();
		foreach ( (array) get_option( self::OPTION, array() ) as $fid ) {
			$fid = (string) $fid;
			if ( '' === $fid || in_array( $fid, $ids, true ) ) {
				continue;
			}
			$connection = $connections->get( $fid );
			if ( $connection && $connection->enabled() ) {
				$ids[] = $fid;
			}
		}
		return $ids;
	}

	/**
	 * The active connection id for a chain position.
	 *
	 * @param string $primary Primary connection id.
	 * @param int    $index   Position (wrapped into range).
	 * @return string
	 */
	public static function active( $primary, $index ) {
		$chain = self::chain( $primary );
		$count = count( $chain );
		$pos   = ( ( (int) $index % $count ) + $count ) % $count;
		return $chain[ $pos ];
	}
}
