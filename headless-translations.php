<?php
/**
 * Plugin Name:       WP SI Headless Translations
 * Description:       Translate posts with administrator-configured providers (Azure Translator, Gemini, Anthropic, or any OpenAI-compatible API), with a structured content pipeline, a durable background queue, optional automation and ACF support, and a first-class REST API. Free, no Pro tier.
 * Version:           2.3.4
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       headless-translations
 * Update URI:        false
 *
 * @package HeadlessTranslations
 */

defined( 'ABSPATH' ) || exit;

/** Absolute plugin version. Bumped as feature stages land. */
define( 'HLT_VERSION', '2.3.4' );

/** Main plugin file. */
define( 'HLT_FILE', __FILE__ );

/** Plugin directory with trailing slash. */
define( 'HLT_DIR', plugin_dir_path( __FILE__ ) );

/** Post meta key for stored translations. Kept stable for backward compatibility. */
const HLT_META = '_hlt_translations';

/** Post meta key for translation state/provenance and custom-field translations (new). */
const HLT_META_STATE = '_hlt_meta';

/**
 * Extraction/pipeline version. Bump whenever the structured extraction in
 * HLT\Content\Pipeline or HLT\Content\Protector changes in a way that alters
 * segment identifiers or masked source text. Exported packages record it per
 * item so an import can refuse to remap segments produced by a different version.
 */
const HLT_EXTRACTION_VERSION = 1;

/** Package format version for the export/import translation package JSON. */
const HLT_PACKAGE_FORMAT = 1;

/** Default provider base URL (Google Gemini's OpenAI-compatible endpoint). */
const HLT_DEFAULT_URL = 'https://generativelanguage.googleapis.com/v1beta/openai/';

require_once HLT_DIR . 'includes/Autoloader.php';
\HLT\Autoloader::register();

register_activation_hook( __FILE__, array( '\HLT\Activation', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\HLT\Activation', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\HLT\Plugin', 'boot' ) );
