<?php
/**
 * Provider adapter factory.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a provider adapter for a connection, resolving its credential.
 */
class Factory {

	/**
	 * Connections repository.
	 *
	 * @var Connections
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @param Connections|null $connections Optional repository (for testing).
	 */
	public function __construct( $connections = null ) {
		$this->connections = $connections ? $connections : new Connections();
	}

	/**
	 * The built-in provider types mapped to their adapter classes.
	 *
	 * @return array<string,string>
	 */
	public static function types() {
		/**
		 * Filters the available provider adapters.
		 *
		 * Allows third parties to register additional provider types.
		 *
		 * @param array<string,string> $types Provider slug => adapter class name.
		 */
		return apply_filters(
			'hlt_provider_types',
			array(
				'openai'    => OpenAICompatible::class,
				'gemini'    => Gemini::class,
				'anthropic' => Anthropic::class,
				'groq'      => Groq::class,
				'azure'     => AzureTranslator::class,
			)
		);
	}

	/**
	 * Build the adapter for a connection id.
	 *
	 * @param string $connection_id Connection id.
	 * @return ProviderInterface|WP_Error
	 */
	public function for_connection( $connection_id ) {
		$connection = $this->connections->get( $connection_id );
		if ( ! $connection ) {
			return new WP_Error( 'hlt_no_connection', __( 'The selected connection does not exist.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		return $this->build( $connection );
	}

	/**
	 * Build the adapter for a connection object.
	 *
	 * @param Connection $connection Connection.
	 * @return ProviderInterface|WP_Error
	 */
	public function build( Connection $connection ) {
		if ( ! $connection->enabled() ) {
			return new WP_Error( 'hlt_disabled_connection', __( 'The selected connection is disabled.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$types = self::types();
		$type  = $connection->type();
		if ( ! isset( $types[ $type ] ) || ! class_exists( $types[ $type ] ) ) {
			/* translators: %s: provider type slug */
			return new WP_Error( 'hlt_unknown_provider', sprintf( __( 'Unknown provider type: %s', 'headless-translations' ), $type ), array( 'status' => 400 ) );
		}

		$class  = $types[ $type ];
		$secret = $this->connections->secret_for( $connection->id() );
		return new $class( $connection, $secret );
	}
}
