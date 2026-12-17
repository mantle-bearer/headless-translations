<?php
/**
 * Provider translation result.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object describing the outcome of a provider call.
 *
 * Providers return segment translations as an id => text map. This object also
 * carries provenance (provider/model) for authorized administrative display.
 */
class Result {

	/**
	 * Translations keyed by segment id.
	 *
	 * @var array<string,string>
	 */
	private $map;

	/**
	 * Provider type that produced the result.
	 *
	 * @var string
	 */
	private $provider;

	/**
	 * Model identifier that produced the result.
	 *
	 * @var string
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * @param array<string,string> $map      Segment translations.
	 * @param string               $provider Provider type.
	 * @param string               $model    Model id.
	 */
	public function __construct( array $map, $provider, $model ) {
		$this->map      = $map;
		$this->provider = (string) $provider;
		$this->model    = (string) $model;
	}

	/**
	 * Segment translations keyed by id.
	 *
	 * @return array<string,string>
	 */
	public function map() {
		return $this->map;
	}

	/**
	 * Provider type.
	 *
	 * @return string
	 */
	public function provider() {
		return $this->provider;
	}

	/**
	 * Model id.
	 *
	 * @return string
	 */
	public function model() {
		return $this->model;
	}
}
