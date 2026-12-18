<?php
/**
 * Optional automatic translation on publication.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Automation;

use HLT\ACF\AcfFields;
use HLT\Queue\Batch;
use HLT\Queue\JobStore;
use HLT\Storage\TranslationStore;
use HLT\Support\Fingerprint;
use HLT\Support\Locales;
use HLT\Support\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules background translation when eligible content is published, and
 * cancels inappropriate queued work when content leaves published status.
 *
 * Disabled by default. Only publish transitions trigger it; draft saves,
 * revisions and autosaves never do. Enabling it does not translate the existing
 * archive — only content published or republished afterwards.
 */
class Publish {

	/**
	 * Guards against re-entrant scheduling.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_remove' ) );
		add_action( 'wp_trash_post', array( $this, 'on_remove' ) );
	}

	/**
	 * Whether automation is enabled.
	 *
	 * @return bool
	 */
	private function enabled() {
		return (bool) get_option( 'hlt_auto_enabled', false );
	}

	/**
	 * Handle a post status transition.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 * @return void
	 */
	public function on_transition( $new_status, $old_status, $post ) {
		if ( self::$running || ! $this->enabled() ) {
			return;
		}
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Leaving published status: cancel inappropriate queued work.
		if ( 'publish' !== $new_status ) {
			if ( 'publish' === $old_status ) {
				( new JobStore() )->cancel_for_post( (int) $post->ID );
			}
			return;
		}

		if ( ! $this->is_eligible( $post ) ) {
			return;
		}

		$first = ( 'publish' !== $old_status );

		if ( $first ) {
			$this->schedule( $post, false, false );
			return;
		}

		// Republish: only act when retranslation of changed source is enabled.
		if ( ! get_option( 'hlt_auto_retranslate', false ) ) {
			return;
		}
		if ( ! $this->source_changed( $post ) ) {
			return; // Nothing changed; do not duplicate completed work.
		}
		TranslationStore::mark_outdated( (int) $post->ID, $this->fingerprint( $post ) );
		$this->schedule( $post, true, (bool) get_option( 'hlt_auto_protect_manual', true ) );
	}

	/**
	 * Cancel queued work when a post is trashed or deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function on_remove( $post_id ) {
		( new JobStore() )->cancel_for_post( (int) $post_id );
	}

	/**
	 * Schedule a batch for a single post.
	 *
	 * @param \WP_Post $post           Post.
	 * @param bool     $replace        Replace existing translations.
	 * @param bool     $protect_manual Protect manually edited translations.
	 * @return void
	 */
	private function schedule( $post, $replace, $protect_manual ) {
		self::$running = true;
		try {
			$locales = $this->target_locales( $post );
			if ( ! $locales ) {
				return;
			}
			$connection_id = (string) get_option( 'hlt_auto_connection', '' );
			if ( ! ( new \HLT\Providers\Connections() )->is_ready( $connection_id ) ) {
				return; // Do not queue work a misconfigured connection cannot run.
			}
			( new Batch() )->create(
				array( (int) $post->ID ),
				$locales,
				array(
					'replace'        => $replace,
					'protect_manual' => $protect_manual,
					'connection'     => $connection_id,
				)
			);
		} finally {
			self::$running = false;
		}
	}

	/**
	 * Target locales for automation (configured subset, or all), minus the source.
	 *
	 * @param \WP_Post $post Post.
	 * @return string[]
	 */
	private function target_locales( $post ) {
		$configured = get_option( 'hlt_auto_locales', array() );
		$configured = is_array( $configured ) && $configured ? $configured : Locales::all();
		$source     = strtolower( str_replace( '-', '_', Locales::source( $post->ID ) ) );

		$out = array();
		foreach ( $configured as $code ) {
			if ( ! Locales::is_valid( $code ) ) {
				continue;
			}
			$base = strtolower( str_replace( '-', '_', $code ) );
			if ( strtok( $base, '_' ) === strtok( $source, '_' ) ) {
				continue; // Never translate into the source language.
			}
			$out[] = $code;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether a post is eligible for automation.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private function is_eligible( $post ) {
		$types = get_option( 'hlt_auto_post_types', array() );
		$types = is_array( $types ) ? $types : array();
		if ( ! in_array( $post->post_type, $types, true ) || ! PostTypes::is_eligible( $post->post_type ) ) {
			return false;
		}
		return $this->passes_term_filter( $post );
	}

	/**
	 * Whether a post passes the optional taxonomy/term filter.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private function passes_term_filter( $post ) {
		$filters = get_option( 'hlt_auto_terms', array() );
		if ( ! is_array( $filters ) || ! $filters ) {
			return true; // No filter configured.
		}
		foreach ( $filters as $taxonomy => $term_ids ) {
			$term_ids = array_map( 'intval', (array) $term_ids );
			if ( $term_ids && has_term( $term_ids, $taxonomy, $post ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Current source fingerprint including selected ACF fields.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private function fingerprint( $post ) {
		$values = array();
		foreach ( AcfFields::collect( $post->ID, $post->post_type ) as $key => $field ) {
			$values[ $key ] = $field['value'];
		}
		return Fingerprint::of( $post, $values );
	}

	/**
	 * Whether the source changed since the newest stored translation.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private function source_changed( $post ) {
		$fingerprint = $this->fingerprint( $post );
		$state       = TranslationStore::get_state( (int) $post->ID );
		if ( ! $state ) {
			return true; // No translations yet; treat as needing work.
		}
		foreach ( $state as $row ) {
			if ( empty( $row['fingerprint'] ) || $row['fingerprint'] !== $fingerprint ) {
				return true;
			}
		}
		return false;
	}
}
