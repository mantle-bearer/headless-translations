<?php
/**
 * Processes export and import operations incrementally.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

defined( 'ABSPATH' ) || exit;

/**
 * Claims one operation at a time and advances it by a bounded chunk, persisting
 * a cursor so a large export or import spans several runs, can resume after an
 * interruption, and stops promptly when cancelled.
 *
 * During a tick the worker acts as the user who created the operation, so
 * per-object capability checks at import commit time are evaluated against that
 * user even when the run is driven by WP-Cron (which has no current user).
 */
class Worker {

	/**
	 * Operation store.
	 *
	 * @var OperationStore
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param OperationStore|null $store Store (for test doubles).
	 */
	public function __construct( $store = null ) {
		$this->store = $store ? $store : new OperationStore();
	}

	/**
	 * Source objects processed per export tick (filterable safeguard).
	 *
	 * @return int
	 */
	private function export_chunk() {
		return max( 1, (int) apply_filters( 'hlt_export_chunk', 5 ) );
	}

	/**
	 * Records committed per import tick (filterable safeguard).
	 *
	 * @return int
	 */
	private function import_chunk() {
		return max( 1, (int) apply_filters( 'hlt_import_chunk', 10 ) );
	}

	/**
	 * Lease length in seconds.
	 *
	 * @return int
	 */
	private function lease_ttl() {
		return (int) apply_filters( 'hlt_io_lease_ttl', 300 );
	}

	/**
	 * Run up to $max operation ticks.
	 *
	 * @param int $max Maximum ticks this run.
	 * @return int Ticks processed.
	 */
	public function run( $max = 20 ) {
		$processed = 0;
		for ( $i = 0; $i < (int) $max; $i++ ) {
			$op = $this->store->claim( $this->lease_ttl() );
			if ( ! $op ) {
				break;
			}
			$this->tick( $op );
			++$processed;
		}
		return $processed;
	}

	/**
	 * Process one claimed operation by one chunk.
	 *
	 * @param object $op Claimed operation row.
	 * @return void
	 */
	private function tick( $op ) {
		$id    = (int) $op->id;
		$token = (string) $op->lease_token;

		$previous_user = get_current_user_id();
		if ( (int) $op->user_id > 0 ) {
			wp_set_current_user( (int) $op->user_id );
		}

		try {
			if ( OperationStore::TYPE_EXPORT === $op->type ) {
				$this->tick_export( $op, $id, $token );
			} elseif ( OperationStore::TYPE_IMPORT === $op->type ) {
				$this->tick_import( $op, $id, $token );
			} else {
				$this->store->set_status( $id, OperationStore::STATUS_FAILED, 'unknown operation type' );
			}
		} catch ( \Throwable $e ) {
			$this->store->set_status( $id, OperationStore::STATUS_FAILED, $this->trim( $e->getMessage() ) );
		}

		wp_set_current_user( (int) $previous_user );
	}

	/**
	 * Advance an export operation by one chunk of source objects.
	 *
	 * @param object $op    Operation.
	 * @param int    $id    Operation id.
	 * @param string $token Lease token.
	 * @return void
	 */
	private function tick_export( $op, $id, $token ) {
		$payload  = $this->store->payload( $op );
		$manifest = $this->store->manifest( $op );

		$units   = isset( $payload['units'] ) ? array_values( (array) $payload['units'] ) : array();
		$options = isset( $payload['options'] ) && is_array( $payload['options'] ) ? $payload['options'] : array();
		$cursor  = isset( $payload['cursor'] ) ? (int) $payload['cursor'] : 0;
		$total   = count( $units );

		$end = min( $total, $cursor + $this->export_chunk() );
		for ( ; $cursor < $end; $cursor++ ) {
			if ( ! $this->store->still_owned( $id, $token ) ) {
				return; // Cancelled or lease lost mid-chunk.
			}
			$unit      = is_array( $units[ $cursor ] ) ? $units[ $cursor ] : array();
			$object_id = isset( $unit['object_id'] ) ? (int) $unit['object_id'] : 0;
			$locales   = isset( $unit['locales'] ) ? (array) $unit['locales'] : array();
			$post      = $object_id ? get_post( $object_id ) : null;
			if ( ! $post ) {
				continue;
			}
			$built                  = PackageBuilder::build_item( $post, 'it_' . $object_id, $options );
			$manifest[ $object_id ] = $built['snapshot'];

			foreach ( $locales as $locale ) {
				$item                       = $built['item'];
				$item['base_version']       = PackageBuilder::base_version( $object_id, $locale );
				$item['extraction_version'] = HLT_EXTRACTION_VERSION;
				PackageBuilder::append_item( (string) $op->package_id, (string) $locale, $item );
			}
		}

		$payload['cursor'] = $cursor;
		$this->store->set_payload( $id, $payload );
		$this->store->set_manifest( $id, $manifest );
		$this->store->touch_lease( $id, $token, $this->lease_ttl() );

		if ( $cursor >= $total ) {
			$this->finalize_export( $op, $id, $payload );
		} else {
			$this->store->release( $id, $token ); // Resume on the next run.
		}
	}

	/**
	 * Finalise an export: assemble package files and mark it ready.
	 *
	 * @param object $op      Operation.
	 * @param int    $id      Operation id.
	 * @param array  $payload Current payload.
	 * @return void
	 */
	private function finalize_export( $op, $id, array $payload ) {
		$targets = isset( $payload['target_locales'] ) ? array_values( (array) $payload['target_locales'] ) : array();
		$files   = array();

		$envelope_base = array(
			'format_version'     => HLT_PACKAGE_FORMAT,
			'package_id'         => (string) $op->package_id,
			'origin'             => (string) $op->origin,
			'exported_at'        => gmdate( 'c' ),
			'source_locale'      => isset( $payload['source_locale'] ) ? (string) $payload['source_locale'] : '',
			'extraction_version' => HLT_EXTRACTION_VERSION,
		);

		foreach ( $targets as $locale ) {
			$envelope                  = $envelope_base;
			$envelope['target_locale'] = (string) $locale;
			$written                   = PackageBuilder::finalize_locale( (string) $op->package_id, (string) $locale, $envelope );
			if ( is_wp_error( $written ) ) {
				$this->store->set_status( $id, OperationStore::STATUS_FAILED, $written->get_error_message() );
				return;
			}
			$files[ $locale ] = $written;
		}

		PackageBuilder::write_support_files(
			(string) $op->package_id,
			isset( $payload['source_locale'] ) ? (string) $payload['source_locale'] : '',
			$targets,
			$files
		);

		$payload['files'] = $files;
		$this->store->set_payload( $id, $payload );
		$this->store->set_status( $id, OperationStore::STATUS_READY );
	}

	/**
	 * Advance an import operation by one chunk of records.
	 *
	 * @param object $op    Operation.
	 * @param int    $id    Operation id.
	 * @param string $token Lease token.
	 * @return void
	 */
	private function tick_import( $op, $id, $token ) {
		$payload = $this->store->payload( $op );
		$options = isset( $payload['options'] ) && is_array( $payload['options'] ) ? $payload['options'] : array();
		$cursor  = isset( $payload['cursor'] ) ? (int) $payload['cursor'] : 0;

		$package = $this->read_package_file( (string) $op->package_id, isset( $payload['package_file'] ) ? (string) $payload['package_file'] : '' );
		if ( is_wp_error( $package ) ) {
			$this->store->set_status( $id, OperationStore::STATUS_FAILED, $package->get_error_message() );
			return;
		}

		$items    = isset( $package['items'] ) ? array_values( (array) $package['items'] ) : array();
		$target   = isset( $package['target_locale'] ) ? (string) $package['target_locale'] : '';
		$snapshot = $this->store->export_manifest( (string) $op->package_id );
		$results  = isset( $payload['committed'] ) && is_array( $payload['committed'] ) ? $payload['committed'] : array();
		$total    = count( $items );

		$end = min( $total, $cursor + $this->import_chunk() );
		for ( ; $cursor < $end; $cursor++ ) {
			if ( ! $this->store->still_owned( $id, $token ) ) {
				return; // Cancelled or lease lost: stop committing.
			}
			$results[] = Importer::commit_record( $items[ $cursor ], $target, $snapshot, $options );
		}

		$payload['cursor']    = $cursor;
		$payload['committed'] = $results;
		$this->store->set_payload( $id, $payload );
		$this->store->touch_lease( $id, $token, $this->lease_ttl() );

		if ( $cursor >= $total ) {
			$this->store->set_status( $id, OperationStore::STATUS_COMPLETE );
		} else {
			$this->store->release( $id, $token );
		}
	}

	/**
	 * Read and decode the stored, already-structurally-validated package file.
	 *
	 * @param string $package_id Package id.
	 * @param string $file_name  Stored file name.
	 * @return array|\WP_Error
	 */
	private function read_package_file( $package_id, $file_name ) {
		if ( '' === $file_name ) {
			return new \WP_Error( 'hlt_io_nofile', __( 'The import file is missing.', 'headless-translations' ) );
		}
		$path = Paths::file( $package_id, $file_name );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		if ( ! is_readable( $path ) ) {
			return new \WP_Error( 'hlt_io_nofile', __( 'The import file is missing.', 'headless-translations' ) );
		}
		$raw  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = json_decode( (string) $raw, true, PackageReader::MAX_DEPTH );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'hlt_io_badfile', __( 'The stored import file is not valid.', 'headless-translations' ) );
		}
		return $data;
	}

	/**
	 * Bound an error string.
	 *
	 * @param string $error Error text.
	 * @return string
	 */
	private function trim( $error ) {
		$error = (string) $error;
		return strlen( $error ) > 500 ? substr( $error, 0, 500 ) : $error;
	}
}
