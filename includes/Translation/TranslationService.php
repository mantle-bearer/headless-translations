<?php
/**
 * Coordinates extraction, provider translation and reconstruction.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Translation;

use HLT\ACF\AcfFields;
use HLT\Content\Pipeline;
use HLT\Providers\Connections;
use HLT\Providers\Factory;
use HLT\Support\Locales;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Translates a post's saved fields into a target locale using a connection.
 *
 * Uses the raw stored content (never the_content filters, which would pull in
 * third-party and dynamic markup), the structured pipeline, and a provider
 * adapter. Nothing is persisted here; the caller stores the validated result.
 */
class TranslationService {

	/**
	 * Connections repository.
	 *
	 * @var Connections
	 */
	private $connections;

	/**
	 * Provider factory.
	 *
	 * @var Factory
	 */
	private $factory;

	/**
	 * Constructor.
	 *
	 * @param Connections|null $connections Optional repository.
	 * @param Factory|null     $factory     Optional factory (for test doubles).
	 */
	public function __construct( $connections = null, $factory = null ) {
		$this->connections = $connections ? $connections : new Connections();
		$this->factory     = $factory ? $factory : new Factory( $this->connections );
	}

	/**
	 * Translate a post into a target locale.
	 *
	 * @param WP_Post $post          The post to translate.
	 * @param string  $locale        Target locale.
	 * @param string  $connection_id Optional connection id; defaults to the default.
	 * @param array   $options       Optional: translate_alt (bool).
	 * @return array{title:string,excerpt:string,content:string,provider:string,model:string}|WP_Error
	 */
	public function translate( WP_Post $post, $locale, $connection_id = '', array $options = array() ) {
		$source_locale = Locales::source( $post->ID );
		if ( $this->same_language( $source_locale, $locale ) ) {
			return new WP_Error( 'hlt_same_locale', __( 'The target language is the same as the source language.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$connection = '' !== $connection_id ? $this->connections->get( $connection_id ) : $this->connections->default_connection();
		if ( ! $connection ) {
			return new WP_Error( 'hlt_not_configured', __( 'No AI connection is configured. Add one in Settings.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$provider = $this->factory->build( $connection );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		$pipeline = new Pipeline( array( 'translate_alt' => ! empty( $options['translate_alt'] ) ) );
		$pipeline->extract(
			array(
				'title'    => $post->post_title,
				'excerpt'  => $post->post_excerpt,
				'content'  => $post->post_content,
				'is_block' => has_blocks( $post->post_content ),
			)
		);

		// Selected ACF fields (no-op when ACF is inactive or none are selected).
		foreach ( AcfFields::collect( $post->ID, $post->post_type ) as $key => $field ) {
			if ( 'html' === $field['type'] ) {
				$pipeline->add_html_field( $key, $field['value'] );
			} else {
				$pipeline->add_text_field( $key, $field['value'] );
			}
		}

		$segments = $pipeline->segments();
		$map      = array();
		if ( $segments ) {
			$result = $provider->translate_segments( $segments, $source_locale, $locale );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$map = $result->map();
		}

		$valid = $pipeline->validate( $map );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$rebuilt             = $pipeline->rebuild( $map );
		$rebuilt['fields']   = $pipeline->rebuild_fields( $map );
		$rebuilt['provider'] = isset( $result ) ? $result->provider() : $connection->type();
		$rebuilt['model']    = isset( $result ) ? $result->model() : $connection->model();
		return $rebuilt;
	}

	/**
	 * Whether two locales share the same base language (e.g. en and en_US).
	 *
	 * @param string $a First locale.
	 * @param string $b Second locale.
	 * @return bool
	 */
	private function same_language( $a, $b ) {
		return $this->base( $a ) === $this->base( $b );
	}

	/**
	 * The lowercase base language of a locale code.
	 *
	 * @param string $locale Locale code.
	 * @return string
	 */
	private function base( $locale ) {
		$locale = str_replace( '-', '_', strtolower( (string) $locale ) );
		$parts  = explode( '_', $locale );
		return $parts[0];
	}
}
