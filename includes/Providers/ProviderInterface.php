<?php
/**
 * Contract for AI provider adapters.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * A provider adapter translates a set of text segments into a target language.
 *
 * Each adapter encapsulates one provider's request/response format. Nothing
 * provider-specific leaks outside the adapter.
 */
interface ProviderInterface {

	/**
	 * Translate segments into the target locale.
	 *
	 * @param array<string,string> $segments      Source segments keyed by id.
	 * @param string               $source_locale Source locale code.
	 * @param string               $target_locale Target locale code.
	 * @param array                $context       Optional context (e.g. 'title' for coherence).
	 * @return Result|\WP_Error Result on success, WP_Error on failure.
	 */
	public function translate_segments( array $segments, $source_locale, $target_locale, array $context = array() );

	/**
	 * Perform a lightweight connectivity/credential test.
	 *
	 * @return true|\WP_Error True on success, WP_Error with a useful message otherwise.
	 */
	public function test();

	/**
	 * The provider type slug (e.g. openai, gemini, anthropic).
	 *
	 * @return string
	 */
	public function type();
}
