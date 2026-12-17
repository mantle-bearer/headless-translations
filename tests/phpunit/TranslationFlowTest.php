<?php
/**
 * End-to-end translation pipeline tests through the real plugin + mock provider.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Tests;

use HLT\Translation\TranslationService;

/**
 * Verifies structure preservation and the same-language guard with real WP.
 */
class TranslationFlowTest extends \WP_UnitTestCase {

	use Helpers;

	/**
	 * Register the mock connection.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->use_mock_connection();
	}

	/**
	 * Links, images and markup survive; visible text is translated.
	 *
	 * @return void
	 */
	public function test_block_content_structure_preserved() {
		$content = "<!-- wp:paragraph -->\n<p>Hello <a href=\"https://example.com/x?a=1&amp;b=2\">world</a></p>\n<!-- /wp:paragraph -->\n"
			. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.com/a.jpg\" alt=\"A cat\"/></figure>\n<!-- /wp:image -->";
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'My title',
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
		update_option( 'hlt_translate_alt', true );

		$result = ( new TranslationService() )->translate( get_post( $post_id ), 'fr' );
		$this->assertIsArray( $result );
		$this->assertStringContainsString( 'href="https://example.com/x?a=1&amp;b=2"', $result['content'], 'Link URL must be preserved.' );
		$this->assertStringContainsString( 'src="https://example.com/a.jpg"', $result['content'], 'Image src must be preserved.' );
		$this->assertStringContainsString( '[fr]world', $result['content'], 'Visible text must be translated.' );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $result['content'], 'Block structure must survive.' );
		$this->assertSame( '[fr]My title', $result['title'] );
	}

	/**
	 * Translating into the source language is refused.
	 *
	 * @return void
	 */
	public function test_same_language_guarded() {
		update_option( 'hlt_source_locale', 'en_US' );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Hi',
				'post_status' => 'publish',
			)
		);
		$result  = ( new TranslationService() )->translate( get_post( $post_id ), 'en' );
		$this->assertWPError( $result );
		$this->assertSame( 'hlt_same_locale', $result->get_error_code() );
	}
}
