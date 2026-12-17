<?php
/**
 * Commits validated translations from an uploaded package.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

use HLT\Storage\TranslationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Commits one ready item-language record at a time, atomically.
 *
 * Every record is re-validated immediately before it is written, so permission,
 * source fingerprint and stored version are all re-checked at commit time. The
 * write goes through TranslationStore::commit_imported(), whose version guard
 * refuses to overwrite work that advanced since the preview — a late job or a
 * stale editor save can never silently erase an imported translation, and one
 * failed record never blocks the others.
 */
class Importer {

	/**
	 * Commit one record, re-validating it first.
	 *
	 * @param array  $item          Package item.
	 * @param string $target_locale Target locale.
	 * @param array  $snapshot      Authoritative per-object snapshot (keyed by id).
	 * @param array  $options       replace, respect_manual, protect, provenance.
	 * @return array{status:string,item_id:string,object_id:int,target_locale:string,version:?int,message:string}
	 */
	public static function commit_record( array $item, $target_locale, array $snapshot, array $options = array() ) {
		$object_id = isset( $item['object_id'] ) ? (int) $item['object_id'] : 0;
		$snap      = isset( $snapshot[ $object_id ] ) ? $snapshot[ $object_id ] : null;

		$eval = Validator::evaluate_item( $item, $target_locale, $snap, $options );

		$outcome = array(
			'status'        => $eval['status'],
			'item_id'       => $eval['item_id'],
			'object_id'     => $eval['object_id'],
			'target_locale' => $eval['target_locale'],
			'version'       => null,
			'message'       => $eval['message'],
		);

		if ( Validator::READY !== $eval['status'] ) {
			return $outcome; // Not committable; report the status as-is.
		}

		$provenance = isset( $options['provenance'] ) && is_array( $options['provenance'] ) ? $options['provenance'] : array();
		$provenance = array_merge(
			array(
				'workflow'           => 'import',
				'imported_at'        => time(),
				'item_id'            => $eval['item_id'],
				'source_fingerprint' => isset( $eval['fingerprint'] ) ? $eval['fingerprint'] : null,
			),
			$provenance
		);

		$version = TranslationStore::commit_imported(
			$object_id,
			(string) $target_locale,
			$eval['row'],
			(int) $eval['stored_version'],
			array(
				'fingerprint' => isset( $eval['fingerprint'] ) ? $eval['fingerprint'] : null,
				'fields'      => isset( $eval['fields'] ) ? $eval['fields'] : array(),
				'manual'      => ! empty( $options['protect'] ),
				'provenance'  => $provenance,
			)
		);

		if ( false === $version ) {
			// The stored translation advanced between preview and commit.
			$outcome['status']  = Validator::TRANSLATION_CHANGED;
			$outcome['message'] = __( 'The stored translation changed during import; this record was skipped to avoid overwriting newer work.', 'headless-translations' );
			return $outcome;
		}

		$outcome['status']  = 'imported';
		$outcome['version'] = (int) $version;
		$outcome['message'] = '';
		return $outcome;
	}
}
