<?php
/**
 * Groq adapter.
 *
 * Groq exposes an OpenAI-compatible chat-completions API, so this adapter
 * reuses the OpenAI-compatible request/response handling and only supplies
 * Groq's default base URL and provider type. A connection may still override
 * the base URL.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Adapter for Groq's OpenAI-compatible API.
 */
class Groq extends OpenAICompatible {

	/**
	 * Default base URL for Groq's OpenAI-compatible endpoint.
	 */
	const DEFAULT_BASE = 'https://api.groq.com/openai/v1/';

	/**
	 * Provider type slug.
	 *
	 * @return string
	 */
	public function type() {
		return 'groq';
	}

	/**
	 * Groq's default base URL.
	 *
	 * @return string
	 */
	protected function default_base() {
		return self::DEFAULT_BASE;
	}
}
