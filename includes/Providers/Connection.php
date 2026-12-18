<?php
/**
 * A single AI provider connection.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Value object describing one named connection's non-secret configuration.
 *
 * The credential is never stored on this object; it is resolved separately and
 * server-side only (see Connections::secret_for()).
 */
class Connection {

	/**
	 * Raw configuration.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Constructor.
	 *
	 * @param array $data Connection configuration.
	 */
	public function __construct( array $data ) {
		$this->data = wp_parse_args(
			$data,
			array(
				'id'       => '',
				'name'     => '',
				'type'     => 'openai',
				'model'    => '',
				'base_url' => '',
				'region'   => '',
				'timeout'  => 120,
				'enabled'  => true,
				'local'    => false,
			)
		);
	}

	/**
	 * Connection id.
	 *
	 * @return string
	 */
	public function id() {
		return (string) $this->data['id'];
	}

	/**
	 * Display name.
	 *
	 * @return string
	 */
	public function name() {
		return (string) $this->data['name'];
	}

	/**
	 * Provider type slug.
	 *
	 * @return string
	 */
	public function type() {
		return (string) $this->data['type'];
	}

	/**
	 * Model identifier.
	 *
	 * @return string
	 */
	public function model() {
		return (string) $this->data['model'];
	}

	/**
	 * Base URL (where applicable).
	 *
	 * @return string
	 */
	public function base_url() {
		return (string) $this->data['base_url'];
	}

	/**
	 * Azure resource region, when required by the resource.
	 *
	 * @return string
	 */
	public function region() {
		return (string) $this->data['region'];
	}

	/**
	 * Request timeout in seconds.
	 *
	 * @return int
	 */
	public function timeout() {
		return (int) $this->data['timeout'];
	}

	/**
	 * Whether the connection is enabled.
	 *
	 * @return bool
	 */
	public function enabled() {
		return (bool) $this->data['enabled'];
	}

	/**
	 * Whether local/self-hosted endpoints are permitted for this connection.
	 *
	 * @return bool
	 */
	public function allows_local() {
		return (bool) $this->data['local'];
	}

	/**
	 * The non-secret configuration as an array.
	 *
	 * @return array
	 */
	public function to_array() {
		return $this->data;
	}
}
