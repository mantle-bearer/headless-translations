<?php
/**
 * Persistence of translations and their state.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Storage;

use HLT\Support\Lock;
use HLT\Support\Sanitize;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes stored translations and their state.
 *
 * Usable translations live in HLT_META keyed by locale, each with
 * title/excerpt/content. This shape is preserved for the public REST
 * `translations` field. State (version, fingerprint, provenance, manual-edit
 * flag, outdated flag, custom-field translations) lives separately in
 * HLT_META_STATE so the public shape never changes.
 *
 * All writes are serialized per post with an advisory lock and carry per-locale
 * version numbers, so simultaneous saves and late job results cannot silently
 * clobber newer work.
 */
class TranslationStore {

	/**
	 * Get all stored translations for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,array{title:string,excerpt:string,content:string}>
	 */
	public static function get( $post_id ) {
		$saved = get_post_meta( (int) $post_id, HLT_META, true );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Get all translation state for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,array>
	 */
	public static function get_state( $post_id ) {
		$state = get_post_meta( (int) $post_id, HLT_META_STATE, true );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Get the state for one locale, or null.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $locale  Locale.
	 * @return array|null
	 */
	public static function locale_state( $post_id, $locale ) {
		$state = self::get_state( $post_id );
		return isset( $state[ $locale ] ) ? $state[ $locale ] : null;
	}

	/**
	 * Current version number for a locale (0 when none).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $locale  Locale.
	 * @return int
	 */
	public static function locale_version( $post_id, $locale ) {
		$s = self::locale_state( $post_id, $locale );
		return $s && isset( $s['version'] ) ? (int) $s['version'] : 0;
	}

	/**
	 * Default state row for a locale.
	 *
	 * @return array
	 */
	private static function default_state() {
		return array(
			'version'      => 0,
			'generated_at' => null,
			'fingerprint'  => null,
			'provider'     => null,
			'model'        => null,
			'manual'       => false,
			'outdated'     => false,
			'fields'       => array(),
		);
	}

	/**
	 * Replace the full set of translations for a post (editor save semantics).
	 *
	 * Locales present are treated as manual edits (version bumped, manual flag
	 * set) so background jobs will not overwrite them. Removed locales have their
	 * translation and state dropped. Empty input removes the translations meta.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $clean   Sanitized locale-keyed translations.
	 * @return void
	 */
	public static function replace_all( $post_id, array $clean ) {
		$post_id = (int) $post_id;
		Lock::acquire( 'post_' . $post_id );
		try {
			$state = self::get_state( $post_id );
			$old   = self::get( $post_id );

			foreach ( $clean as $locale => $row ) {
				$prev = isset( $state[ $locale ] ) ? $state[ $locale ] : self::default_state();
				// Only bump version / mark manual when the stored text actually changed.
				if ( ! isset( $old[ $locale ] ) || $old[ $locale ] !== $row ) {
					$prev['version'] = (int) $prev['version'] + 1;
					$prev['manual']  = true;
				}
				$state[ $locale ] = $prev;
			}
			foreach ( array_keys( $state ) as $locale ) {
				if ( ! isset( $clean[ $locale ] ) ) {
					unset( $state[ $locale ] );
				}
			}

			if ( $clean ) {
				update_post_meta( $post_id, HLT_META, $clean );
			} else {
				delete_post_meta( $post_id, HLT_META );
			}
			self::write_state( $post_id, $state );
		} finally {
			Lock::release( 'post_' . $post_id );
		}

		self::notify_changed( $post_id, array_keys( $clean ), 'saved' );
	}

	/**
	 * Merge translations into a post, keeping locales not present (REST write).
	 *
	 * @param int   $post_id Post ID.
	 * @param array $clean   Sanitized locale-keyed translations to merge.
	 * @param bool  $manual  Whether to flag these as manual edits (default true).
	 * @return array Resulting stored translations.
	 */
	public static function merge( $post_id, array $clean, $manual = true ) {
		$post_id = (int) $post_id;
		Lock::acquire( 'post_' . $post_id );
		try {
			$old    = self::get( $post_id );
			$state  = self::get_state( $post_id );
			$merged = array_merge( $old, $clean );

			foreach ( $clean as $locale => $row ) {
				$prev = isset( $state[ $locale ] ) ? $state[ $locale ] : self::default_state();
				if ( ! isset( $old[ $locale ] ) || $old[ $locale ] !== $row ) {
					$prev['version'] = (int) $prev['version'] + 1;
					$prev['manual']  = (bool) $manual;
				}
				$state[ $locale ] = $prev;
			}

			if ( $merged ) {
				update_post_meta( $post_id, HLT_META, $merged );
			}
			self::write_state( $post_id, $state );
		} finally {
			Lock::release( 'post_' . $post_id );
		}

		self::notify_changed( $post_id, array_keys( $clean ), 'saved' );
		return $merged;
	}

	/**
	 * Convenience: sanitize then merge.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $input   Raw locale-keyed input.
	 * @return array
	 */
	public static function merge_clean( $post_id, $input ) {
		return self::merge( $post_id, Sanitize::translations( $input ) );
	}

	/**
	 * Commit a background-generated translation with a concurrency guard.
	 *
	 * The job carries the locale version it started from (base_version). If the
	 * stored version has advanced since (a manual edit or another job completed),
	 * the generated result is considered stale and is NOT written: a failed or
	 * late result never erases newer work.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $locale       Locale.
	 * @param array  $row          Sanitized {title,excerpt,content}.
	 * @param int    $base_version Version the job started from.
	 * @param array  $meta         provider, model, fingerprint, outdated, fields.
	 * @return int|false New version on success, false if superseded.
	 */
	public static function commit_generated( $post_id, $locale, array $row, $base_version, array $meta ) {
		$post_id = (int) $post_id;
		Lock::acquire( 'post_' . $post_id );
		try {
			$current = self::locale_version( $post_id, $locale );
			if ( $current !== (int) $base_version ) {
				return false; // Newer work exists; do not overwrite.
			}

			$translations            = self::get( $post_id );
			$translations[ $locale ] = $row;
			update_post_meta( $post_id, HLT_META, $translations );

			$state       = self::get_state( $post_id );
			$prev        = isset( $state[ $locale ] ) ? $state[ $locale ] : self::default_state();
			$new_version = (int) $base_version + 1;

			$state[ $locale ] = array(
				'version'      => $new_version,
				'generated_at' => time(),
				'fingerprint'  => isset( $meta['fingerprint'] ) ? $meta['fingerprint'] : null,
				'provider'     => isset( $meta['provider'] ) ? $meta['provider'] : null,
				'model'        => isset( $meta['model'] ) ? $meta['model'] : null,
				'manual'       => false,
				'outdated'     => ! empty( $meta['outdated'] ),
				'fields'       => isset( $meta['fields'] ) ? $meta['fields'] : ( isset( $prev['fields'] ) ? $prev['fields'] : array() ),
			);
			self::write_state( $post_id, $state );
		} finally {
			Lock::release( 'post_' . $post_id );
		}

		self::notify_changed( $post_id, array( $locale ), 'updated' );
		return $new_version;
	}

	/**
	 * Commit an imported translation with the same concurrency guard as a
	 * background-generated one, plus truthful import provenance.
	 *
	 * Identical in its safety to commit_generated(): the write is refused if the
	 * stored version advanced past base_version since the import was prepared, so
	 * a concurrent editor save or a late job can never be silently erased. Only
	 * the one locale passed is touched; every other locale is left intact.
	 *
	 * Imported translations are NOT automatically classed as manually authored;
	 * the manual flag is only set when the caller passes one (an explicit
	 * protection choice). Provenance (workflow, package/item ids, timestamp,
	 * user-supplied translator/provider) is recorded for transparency.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $locale       Locale.
	 * @param array  $row          Sanitized {title,excerpt,content}.
	 * @param int    $base_version Version the import was prepared against.
	 * @param array  $meta         fingerprint, fields, manual, provenance (array).
	 * @return int|false New version on success, false if superseded.
	 */
	public static function commit_imported( $post_id, $locale, array $row, $base_version, array $meta ) {
		$post_id = (int) $post_id;
		Lock::acquire( 'post_' . $post_id );
		try {
			$current = self::locale_version( $post_id, $locale );
			if ( $current !== (int) $base_version ) {
				return false; // Newer work exists; do not overwrite.
			}

			$translations            = self::get( $post_id );
			$translations[ $locale ] = $row;
			update_post_meta( $post_id, HLT_META, $translations );

			$state       = self::get_state( $post_id );
			$prev        = isset( $state[ $locale ] ) ? $state[ $locale ] : self::default_state();
			$new_version = (int) $base_version + 1;

			$provenance = isset( $meta['provenance'] ) && is_array( $meta['provenance'] ) ? $meta['provenance'] : array();

			$state[ $locale ] = array(
				'version'      => $new_version,
				'generated_at' => time(),
				'fingerprint'  => isset( $meta['fingerprint'] ) ? $meta['fingerprint'] : null,
				'provider'     => isset( $provenance['provider'] ) ? $provenance['provider'] : null,
				'model'        => isset( $provenance['model'] ) ? $provenance['model'] : null,
				'manual'       => ! empty( $meta['manual'] ),
				'outdated'     => false,
				'fields'       => isset( $meta['fields'] ) ? $meta['fields'] : ( isset( $prev['fields'] ) ? $prev['fields'] : array() ),
				'provenance'   => $provenance,
			);
			self::write_state( $post_id, $state );
		} finally {
			Lock::release( 'post_' . $post_id );
		}

		self::notify_changed( $post_id, array( $locale ), 'updated' );
		return $new_version;
	}

	/**
	 * Delete a single locale's translation and state.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $locale  Locale.
	 * @return bool Whether the locale existed and was removed.
	 */
	public static function delete_locale( $post_id, $locale ) {
		$post_id = (int) $post_id;
		$existed = false;
		Lock::acquire( 'post_' . $post_id );
		try {
			$translations = self::get( $post_id );
			if ( isset( $translations[ $locale ] ) ) {
				$existed = true;
				unset( $translations[ $locale ] );
				if ( $translations ) {
					update_post_meta( $post_id, HLT_META, $translations );
				} else {
					delete_post_meta( $post_id, HLT_META );
				}
			}
			$state = self::get_state( $post_id );
			if ( isset( $state[ $locale ] ) ) {
				$existed = true;
				unset( $state[ $locale ] );
				self::write_state( $post_id, $state );
			}
		} finally {
			Lock::release( 'post_' . $post_id );
		}

		if ( $existed ) {
			self::notify_changed( $post_id, array( $locale ), 'deleted' );
		}
		return $existed;
	}

	/**
	 * Mark locales outdated whose fingerprint differs from the current source.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $fingerprint Current source fingerprint.
	 * @return void
	 */
	public static function mark_outdated( $post_id, $fingerprint ) {
		$post_id = (int) $post_id;
		Lock::acquire( 'post_' . $post_id );
		try {
			$state   = self::get_state( $post_id );
			$changed = false;
			foreach ( $state as $locale => $row ) {
				if ( isset( $row['fingerprint'] ) && null !== $row['fingerprint'] && $row['fingerprint'] !== $fingerprint && empty( $row['outdated'] ) ) {
					$state[ $locale ]['outdated'] = true;
					$changed                      = true;
				}
			}
			if ( $changed ) {
				self::write_state( $post_id, $state );
			}
		} finally {
			Lock::release( 'post_' . $post_id );
		}
	}

	/**
	 * Write the state meta, pruning it when empty.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $state   State array.
	 * @return void
	 */
	private static function write_state( $post_id, array $state ) {
		if ( $state ) {
			update_post_meta( $post_id, HLT_META_STATE, $state );
		} else {
			delete_post_meta( $post_id, HLT_META_STATE );
		}
	}

	/**
	 * Fire change notifications for cache invalidation and integrations.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $locales Affected locales.
	 * @param string   $action  saved|updated|deleted.
	 * @return void
	 */
	private static function notify_changed( $post_id, array $locales, $action ) {
		foreach ( $locales as $locale ) {
			/**
			 * Fires when a translation is saved, updated or deleted.
			 *
			 * @param int    $post_id Post ID.
			 * @param string $locale  Locale.
			 * @param string $action  saved|updated|deleted.
			 */
			do_action( 'hlt_translation_' . $action, $post_id, $locale );
		}
	}
}
