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
		// Clear the cached lookup whenever the Updates screen loads (including the
		// "Check again" button), so a manual check always re-reads GitHub. This
		// matters on low-traffic/headless sites where WP-Cron rarely refreshes
		// the update list on its own.
		add_action( 'load-update-core.php', array( $this, 'force_refresh' ) );
	}

	/**
	 * Clear the cached release lookup so the next check re-reads GitHub.
	 *
	 * @return void
	 */
	public function force_refresh() {
		delete_transient( self::TRANSIENT );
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
		set_transient( self::TRANSIENT, $data, HOUR_IN_SECONDS );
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
			'name'          => 'WP SI Headless Translations',
			'slug'          => $this->slug,
			'version'       => $data['version'],
			'homepage'      => $data['url'],
			'download_link' => $data['zip'],
			'last_updated'  => $data['date'],
			'sections'      => array(
				'description' => $this->readme_section( 'Description' ),
				'changelog'   => $this->changelog_html( $data['notes'] ),
			),
		);
	}

	/**
	 * Build the "What's new" changelog HTML for the details popup.
	 *
	 * Prefers the release notes, which describe the exact version being offered.
	 * When those are empty — or only an auto-generated "Full Changelog" link —
	 * it falls back to the bundled readme.txt changelog, so the popup always
	 * carries real detail instead of pointing the user out to GitHub.
	 *
	 * @param string $notes Raw release notes (GitHub Markdown).
	 * @return string
	 */
	private function changelog_html( $notes ) {
		$notes = trim( (string) $notes );

		// Is there anything in the notes beyond an auto-generated compare link?
		$substantive = trim( preg_replace( '~^.*full changelog.*$~mi', '', $notes ) );

		if ( '' !== $substantive ) {
			return wp_kses_post( $this->render_markup( $notes ) );
		}

		$readme = $this->readme_section( 'Changelog' );
		if ( '' !== $readme ) {
			return $readme;
		}

		return '' !== $notes ? wp_kses_post( $this->render_markup( $notes ) ) : '';
	}

	/**
	 * Render one `== Section ==` of the bundled readme.txt as HTML.
	 *
	 * @param string $title Section heading (e.g. "Changelog", "Description").
	 * @return string
	 */
	private function readme_section( $title ) {
		$readme = $this->readme();
		if ( '' === $readme ) {
			return '';
		}

		$pattern = '~^==\s*' . preg_quote( $title, '~' ) . '\s*==\s*$(.*?)(?=^==\s|\z)~ms';
		if ( ! preg_match( $pattern, $readme, $m ) ) {
			return '';
		}

		return wp_kses_post( $this->render_markup( trim( $m[1] ) ) );
	}

	/**
	 * Read the bundled readme.txt once per request.
	 *
	 * @return string
	 */
	private function readme() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}

		$path = HLT_DIR . 'readme.txt';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a bundled plugin file from disk, not a remote URL.
		$cache = is_readable( $path ) ? (string) file_get_contents( $path ) : '';
		return $cache;
	}

	/**
	 * Convert the small Markdown/readme subset used in notes to safe HTML.
	 *
	 * Handles `*`/`-` bullet lists, `#` and `= heading =` titles, `**bold**`,
	 * `` `code` ``, Markdown links and bare URLs. Everything is escaped first;
	 * the caller passes the result through wp_kses_post as a second guard.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function render_markup( $text ) {
		$lines   = explode( "\n", str_replace( "\r\n", "\n", (string) $text ) );
		$out     = '';
		$in_list = false;

		foreach ( $lines as $line ) {
			$trimmed = trim( $line );

			if ( '' === $trimmed ) {
				if ( $in_list ) {
					$out    .= '</ul>';
					$in_list = false;
				}
				continue;
			}

			if ( preg_match( '~^[*-]\s+(.*)$~', $trimmed, $m ) ) {
				if ( ! $in_list ) {
					$out    .= '<ul>';
					$in_list = true;
				}
				$out .= '<li>' . $this->inline( $m[1] ) . '</li>';
				continue;
			}

			if ( $in_list ) {
				$out    .= '</ul>';
				$in_list = false;
			}

			if ( preg_match( '~^#{1,6}\s+(.*)$~', $trimmed, $m ) ) {
				$out .= '<h4>' . $this->inline( $m[1] ) . '</h4>';
				continue;
			}

			if ( preg_match( '~^=+\s*(.+?)\s*=+$~', $trimmed, $m ) ) {
				$out .= '<h4>' . $this->inline( $m[1] ) . '</h4>';
				continue;
			}

			$out .= '<p>' . $this->inline( $trimmed ) . '</p>';
		}

		if ( $in_list ) {
			$out .= '</ul>';
		}

		return $out;
	}

	/**
	 * Escape a line of text and apply inline formatting (links, bold, code).
	 *
	 * @param string $text Raw line.
	 * @return string
	 */
	private function inline( $text ) {
		$text = esc_html( $text );

		// Markdown links and bare URLs, in a single pass so URLs are not re-linked.
		$text = preg_replace_callback(
			'~\[([^\]]+)\]\((https?://[^\s)]+)\)|(?<![\w"])(https?://[^\s<]+)~',
			static function ( $m ) {
				if ( isset( $m[2] ) && '' !== $m[2] ) {
					return '<a href="' . esc_url( $m[2] ) . '" rel="nofollow ugc">' . $m[1] . '</a>';
				}
				$url = esc_url( $m[3] );
				return '<a href="' . $url . '" rel="nofollow ugc">' . $url . '</a>';
			},
			$text
		);

		$text = preg_replace( '~\*\*(.+?)\*\*~', '<strong>$1</strong>', $text );
		$text = preg_replace( '~`(.+?)`~', '<code>$1</code>', $text );

		return $text;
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
