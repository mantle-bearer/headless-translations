<?php
/**
 * One-click plugin updates from GitHub Releases.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Lets WordPress discover and install new versions from this plugin's GitHub
 * Releases, so updates appear in the dashboard like any other plugin without
 * the plugin being on the WordPress.org directory.
 *
 * It reads the repository's latest release, compares the tag (minus a leading
 * "v") with the installed version, and points the updater at the release's
 * `headless-translations.zip` asset — whose top folder matches the plugin slug,
 * so WordPress installs it in place. No third-party library is bundled.
 *
 * The repository defaults to this plugin's home and can be overridden with the
 * HLT_UPDATE_REPO constant ("owner/repo") or the `hlt_update_repo` filter. A
 * private repository is not supported (the GitHub API is called unauthenticated).
 */
class GitHubUpdater {

	/**
	 * Default "owner/repo" when neither the constant nor the filter sets one.
	 */
	const DEFAULT_REPO = 'mantle-bearer/headless-translations';

	/**
	 * Transient caching the latest-release lookup.
	 */
	const TRANSIENT = 'hlt_github_release';

	/**
	 * Plugin basename (folder/file.php).
	 *
	 * @var string
	 */
	private $basename;

	/**
	 * Plugin slug (folder name).
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Target "owner/repo", or '' when unresolved/invalid.
	 *
	 * @var string
	 */
	private $repo;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->basename = plugin_basename( HLT_FILE );
		$this->slug     = dirname( $this->basename );
		$this->repo     = $this->resolve_repo();
	}

	/**
	 * Register the update hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( '' === $this->repo ) {
			return;
		}
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject' ) );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'flush' ), 10, 2 );
	}

	/**
	 * Resolve and validate the target repository.
	 *
	 * @return string
	 */
	private function resolve_repo() {
		$repo = defined( 'HLT_UPDATE_REPO' ) ? (string) HLT_UPDATE_REPO : self::DEFAULT_REPO;
		$repo = (string) apply_filters( 'hlt_update_repo', $repo );
		return preg_match( '~^[\w.-]+/[\w.-]+$~', $repo ) ? $repo : '';
	}

	/**
	 * Fetch (and cache) the latest release metadata.
	 *
	 * @return array{version:string,zip:string,url:string,notes:string,date:string}
	 */
	private function latest() {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$res = wp_remote_get(
			'https://api.github.com/repos/' . $this->repo . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WordPress-HLT-Updater',
				),
			)
		);

		$empty = array(
			'version' => '',
			'zip'     => '',
			'url'     => '',
			'notes'   => '',
			'date'    => '',
		);

		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			// Cache the miss briefly so a down/rate-limited API is not hammered.
			set_transient( self::TRANSIENT, $empty, HOUR_IN_SECONDS );
			return $empty;
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
			set_transient( self::TRANSIENT, $empty, HOUR_IN_SECONDS );
			return $empty;
		}

		$data = array(
			'version' => ltrim( (string) $body['tag_name'], 'v' ),
			'zip'     => $this->asset_url( $body ),
			'url'     => isset( $body['html_url'] ) ? (string) $body['html_url'] : '',
			'notes'   => isset( $body['body'] ) ? (string) $body['body'] : '',
			'date'    => isset( $body['published_at'] ) ? (string) $body['published_at'] : '',
		);
		set_transient( self::TRANSIENT, $data, 6 * HOUR_IN_SECONDS );
		return $data;
	}

	/**
	 * The download URL for the correctly-named release asset.
	 *
	 * @param array $body Decoded release payload.
	 * @return string
	 */
	private function asset_url( $body ) {
		if ( ! empty( $body['assets'] ) && is_array( $body['assets'] ) ) {
			foreach ( $body['assets'] as $asset ) {
				if ( isset( $asset['name'], $asset['browser_download_url'] ) && $this->slug . '.zip' === $asset['name'] ) {
					return (string) $asset['browser_download_url'];
				}
			}
		}
		return 'https://github.com/' . $this->repo . '/releases/latest/download/' . $this->slug . '.zip';
	}

	/**
	 * Inject the update (or a no-update marker) into the plugins transient.
	 *
	 * @param mixed $transient Update transient.
	 * @return mixed
	 */
	public function inject( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$data = $this->latest();
		if ( '' === $data['version'] || '' === $data['zip'] ) {
			return $transient;
		}

		$item = (object) array(
			'slug'        => $this->slug,
			'plugin'      => $this->basename,
			'new_version' => $data['version'],
			'url'         => $data['url'],
			'package'     => $data['zip'],
		);

		if ( version_compare( $data['version'], HLT_VERSION, '>' ) ) {
			$transient->response[ $this->basename ] = $item;
		} else {
			// Listed as up to date so it appears in the auto-update UI.
			$transient->no_update[ $this->basename ] = $item;
		}
		return $transient;
	}

	/**
	 * Provide the "View details" information popup.
	 *
	 * @param mixed  $result Default result.
	 * @param string $action Requested action.
	 * @param object $args   Request arguments.
	 * @return mixed
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || $args->slug !== $this->slug ) {
			return $result;
		}

		$data = $this->latest();
		if ( '' === $data['version'] ) {
			return $result;
		}

		return (object) array(
			'name'          => 'WP SI Headless translations',
			'slug'          => $this->slug,
			'version'       => $data['version'],
			'homepage'      => $data['url'],
			'download_link' => $data['zip'],
			'last_updated'  => $data['date'],
			'sections'      => array(
				'changelog' => '' !== $data['notes'] ? wpautop( wp_kses_post( $data['notes'] ) ) : '',
			),
		);
	}

	/**
	 * Clear the cached lookup after a plugin update completes.
	 *
	 * @param \WP_Upgrader $upgrader Upgrader instance.
	 * @param array        $options  Upgrade context.
	 * @return void
	 */
	public function flush( $upgrader, $options ) {
		unset( $upgrader );
		if ( isset( $options['action'], $options['type'] ) && 'update' === $options['action'] && 'plugin' === $options['type'] ) {
			delete_transient( self::TRANSIENT );
		}
	}
}
