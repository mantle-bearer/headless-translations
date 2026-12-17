<?php
/**
 * Export/import REST endpoints (REST v2).
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

use HLT\IO\InstallId;
use HLT\IO\OperationStore;
use HLT\IO\PackageReader;
use HLT\IO\Paths;
use HLT\IO\Selection;
use HLT\IO\Validator;
use HLT\IO\Worker;
use HLT\Queue\Scheduler;
use HLT\Support\Locales;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Drives the free export/import translation workflow over REST.
 *
 * Reading a stored translation keeps using the existing public fields; these
 * routes create exports, serve package files to authorized users, validate
 * uploads, preview results and commit imports. No route mutates data or calls a
 * provider through GET, and no private content is leaked through status,
 * validation results, download URLs or reports.
 */
class IoController {

	const NS = 'hlt/v2';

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
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		register_rest_route(
			self::NS,
			'/io/exports',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_edit_posts' ),
				'callback'            => array( $this, 'create_export' ),
				'args'                => $this->export_args(),
			)
		);

		register_rest_route(
			self::NS,
			'/io/exports/preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_edit_posts' ),
				'callback'            => array( $this, 'preview_export' ),
				'args'                => $this->export_args(),
			)
		);

		register_rest_route(
			self::NS,
			'/io/exports/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'can_access_op' ),
				'callback'            => array( $this, 'show_export' ),
				'args'                => array( 'id' => array( 'type' => 'integer' ) ),
			)
		);

		register_rest_route(
			self::NS,
			'/io/exports/(?P<id>\d+)/download',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'can_access_op' ),
				'callback'            => array( $this, 'download' ),
				'args'                => array(
					'id'     => array( 'type' => 'integer' ),
					'file'   => array( 'type' => 'string' ),
					'bundle' => array( 'type' => 'string' ),
				),
			)
		);

		foreach ( array( 'exports', 'imports' ) as $kind ) {
			register_rest_route(
				self::NS,
				'/io/' . $kind . '/(?P<id>\d+)/cancel',
				array(
					'methods'             => 'POST',
					'permission_callback' => array( $this, 'can_access_op' ),
					'callback'            => array( $this, 'cancel' ),
					'args'                => array( 'id' => array( 'type' => 'integer' ) ),
				)
			);
		}

		register_rest_route(
			self::NS,
			'/io/imports',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_edit_posts' ),
				'callback'            => array( $this, 'create_import' ),
			)
		);

		register_rest_route(
			self::NS,
			'/io/imports/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'can_access_op' ),
				'callback'            => array( $this, 'show_import' ),
				'args'                => array( 'id' => array( 'type' => 'integer' ) ),
			)
		);

		register_rest_route(
			self::NS,
			'/io/imports/(?P<id>\d+)/start',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_access_op' ),
				'callback'            => array( $this, 'start_import' ),
				'args'                => array(
					'id'             => array( 'type' => 'integer' ),
					'replace'        => array( 'type' => 'boolean' ),
					'protect'        => array( 'type' => 'boolean' ),
					'respect_manual' => array( 'type' => 'boolean' ),
					'provider'       => array( 'type' => 'string' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/io/imports/(?P<id>\d+)/report',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'can_access_op' ),
				'callback'            => array( $this, 'report' ),
				'args'                => array( 'id' => array( 'type' => 'integer' ) ),
			)
		);
	}

	/**
	 * The shared argument schema for export creation and preview.
	 *
	 * @return array
	 */
	private function export_args() {
		return array(
			'post_type'      => array(
				'type'     => 'string',
				'required' => true,
			),
			'statuses'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'taxonomy'       => array( 'type' => 'string' ),
			'term_id'        => array( 'type' => 'integer' ),
			'include_ids'    => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
			'all_matching'   => array( 'type' => 'boolean' ),
			'target_locales' => array(
				'type'     => 'array',
				'required' => true,
				'items'    => array( 'type' => 'string' ),
			),
			'scope'          => array(
				'type' => 'string',
				'enum' => array( 'missing', 'all' ),
			),
			'acf_keys'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'translate_alt'  => array( 'type' => 'boolean' ),
			'source_locale'  => array( 'type' => 'string' ),
		);
	}

	/**
	 * Coarse permission: the user must be able to edit posts.
	 *
	 * @return bool
	 */
	public function can_edit_posts() {
		return Permissions::can_edit_posts();
	}

	/**
	 * Permission for a specific operation: editor rights, and either the creator
	 * or a manager. Never lets one editor read another's package or results.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return bool|WP_Error
	 */
	public function can_access_op( $req ) {
		if ( ! Permissions::can_edit_posts() ) {
			return new WP_Error( 'hlt_forbidden', __( 'You cannot access this.', 'headless-translations' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$op = $this->store->get( (int) $req['id'] );
		if ( ! $op ) {
			return new WP_Error( 'hlt_not_found', __( 'Not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		if ( get_current_user_id() === (int) $op->user_id || Permissions::can_manage() ) {
			return true;
		}
		return new WP_Error( 'hlt_forbidden', __( 'You cannot access this operation.', 'headless-translations' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Resolve a selection from the request (shared by preview and create).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return array|WP_Error
	 */
	private function resolve( $req ) {
		return Selection::resolve(
			array(
				'post_type'      => (string) $req['post_type'],
				'statuses'       => (array) $req->get_param( 'statuses' ),
				'taxonomy'       => (string) $req->get_param( 'taxonomy' ),
				'term_id'        => (int) $req->get_param( 'term_id' ),
				'include_ids'    => (array) $req->get_param( 'include_ids' ),
				'all_matching'   => (bool) $req->get_param( 'all_matching' ),
				'target_locales' => (array) $req->get_param( 'target_locales' ),
				'scope'          => (string) $req->get_param( 'scope' ),
			)
		);
	}

	/**
	 * Preview an export selection without creating anything.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview_export( $req ) {
		$resolved = $this->resolve( $req );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		return new WP_REST_Response( $this->selection_summary( $resolved ), 200 );
	}

	/**
	 * Create and start an export operation.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_export( $req ) {
		$resolved = $this->resolve( $req );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		if ( ! $resolved['units'] ) {
			return new WP_Error( 'hlt_io_empty', __( 'Nothing to export for the current selection.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$source_locale = (string) $req->get_param( 'source_locale' );
		if ( '' === $source_locale || ! Locales::is_valid( $source_locale ) ) {
			$source_locale = Locales::source();
		}

		$package_id = 'pkg_' . wp_generate_password( 20, false );
		$acf_keys   = array_values( array_filter( array_map( 'sanitize_text_field', (array) $req->get_param( 'acf_keys' ) ) ) );
		if ( ! $acf_keys ) {
			// Default to the fields already configured for this type (top-level keys).
			$acf_keys = \HLT\ACF\AcfFields::selected_keys( (string) $req['post_type'] );
		}

		$payload = array(
			'source_locale'          => $source_locale,
			'target_locales'         => $resolved['target_locales'],
			'units'                  => $resolved['units'],
			'options'                => array(
				'translate_alt' => null !== $req->get_param( 'translate_alt' ) ? (bool) $req->get_param( 'translate_alt' ) : (bool) get_option( 'hlt_translate_alt', false ),
				'acf_keys'      => $acf_keys ? array_values( $acf_keys ) : null,
			),
			'scope'                  => $resolved['scope'],
			'cursor'                 => 0,
			'files'                  => array(),
			'counts'                 => $resolved['counts'],
			'included_draft_private' => $resolved['included_draft_private'],
			'excluded_no_permission' => $resolved['excluded_no_permission'],
		);

		// Make sure the package directory exists before the worker writes to it.
		$dir = Paths::package_dir( $package_id );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$id = $this->store->create(
			array(
				'type'       => OperationStore::TYPE_EXPORT,
				'status'     => OperationStore::STATUS_PENDING,
				'user_id'    => get_current_user_id(),
				'package_id' => $package_id,
				'origin'     => InstallId::get(),
				'payload'    => $payload,
				'manifest'   => array(),
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'hlt_io_create', __( 'Could not create the export.', 'headless-translations' ), array( 'status' => 500 ) );
		}

		$this->drain();
		return new WP_REST_Response( $this->present_export( $this->store->get( $id ) ), 202 );
	}

	/**
	 * Show an export operation's progress and files.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show_export( $req ) {
		$op = $this->store->get( (int) $req['id'] );
		if ( ! $op || OperationStore::TYPE_EXPORT !== $op->type ) {
			return new WP_Error( 'hlt_not_found', __( 'Export not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $this->present_export( $op ), 200 );
	}

	/**
	 * Stream a package file to an authorized user.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_Error|void
	 */
	public function download( $req ) {
		$op = $this->store->get( (int) $req['id'] );
		if ( ! $op || OperationStore::TYPE_EXPORT !== $op->type ) {
			return new WP_Error( 'hlt_not_found', __( 'Export not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}

		$bundle = (string) $req->get_param( 'bundle' );
		if ( '' !== $bundle ) {
			return $this->download_bundle( $op, $bundle );
		}

		$name = (string) $req->get_param( 'file' );
		if ( '' === $name ) {
			return new WP_Error( 'hlt_io_file', __( 'No file was requested.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		$path = Paths::file( (string) $op->package_id, $name );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'hlt_not_found', __( 'File not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}

		$type = preg_match( '/\.md$/', $name ) ? 'text/markdown; charset=utf-8' : 'application/json; charset=utf-8';

		if ( apply_filters( 'hlt_io_download_stream', true, $op ) ) {
			nocache_headers();
			header( 'Content-Type: ' . $type );
			header( 'Content-Disposition: attachment; filename="' . basename( $name ) . '"' );
			header( 'Content-Length: ' . (int) filesize( $path ) );
			header( 'X-Content-Type-Options: nosniff' );
			readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			exit;
		}
	}

	/**
	 * Build and stream a per-language ZIP bundle (its JSON part files + that
	 * language's instructions + the schema), so a translator can download one
	 * language in a single archive that uploads back cleanly.
	 *
	 * @param object $op     Export operation.
	 * @param string $locale Target locale.
	 * @return WP_Error|void
	 */
	private function download_bundle( $op, $locale ) {
		$payload = $this->store->payload( $op );
		$locales = isset( $payload['target_locales'] ) ? (array) $payload['target_locales'] : array();
		if ( ! in_array( $locale, $locales, true ) ) {
			return new WP_Error( 'hlt_not_found', __( 'Unknown language for this export.', 'headless-translations' ), array( 'status' => 404 ) );
		}

		$safe  = preg_replace( '/[^A-Za-z0-9_-]/', '', $locale );
		$names = array();
		$all   = isset( $payload['files'] ) ? (array) $payload['files'] : array();
		foreach ( isset( $all[ $locale ] ) ? (array) $all[ $locale ] : array() as $name ) {
			$names[] = (string) $name;
		}
		$names[] = 'INSTRUCTIONS-' . $safe . '.md';
		$names[] = \HLT\IO\Instructions::schema_file_name();

		$zip = \HLT\IO\Zipper::create_bundle( (string) $op->package_id, $names, 'hlt-bundle-' . $safe );
		if ( is_wp_error( $zip ) ) {
			return $zip;
		}

		if ( apply_filters( 'hlt_io_download_stream', true, $op ) ) {
			nocache_headers();
			header( 'Content-Type: application/zip' );
			header( 'Content-Disposition: attachment; filename="' . $safe . '.zip"' );
			header( 'Content-Length: ' . (int) filesize( $zip ) );
			header( 'X-Content-Type-Options: nosniff' );
			readfile( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			wp_delete_file( $zip );
			exit;
		}

		wp_delete_file( $zip );
	}

	/**
	 * Create an import operation from an uploaded package file and validate it.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_import( $req ) {
		$files = $req->get_file_params();
		if ( empty( $files['file'] ) || ! is_array( $files['file'] ) ) {
			return new WP_Error( 'hlt_io_nofile', __( 'No file was uploaded.', 'headless-translations' ), array( 'status' => 400 ) );
		}
		$file = $files['file'];
		if ( ! empty( $file['error'] ) ) {
			return new WP_Error( 'hlt_io_upload', __( 'The upload failed.', 'headless-translations' ), array( 'status' => 400 ) );
		}

		$package = PackageReader::read_upload( (string) $file['tmp_name'], (string) ( isset( $file['name'] ) ? $file['name'] : '' ) );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		if ( ! InstallId::matches( isset( $package['origin'] ) ? $package['origin'] : '' ) ) {
			return new WP_Error(
				'hlt_io_origin',
				__( 'This package was created by a different installation. Importing across installations is not supported yet.', 'headless-translations' ),
				array( 'status' => 400 )
			);
		}

		$package_id = (string) $package['package_id'];
		$target     = (string) $package['target_locale'];

		$dir = Paths::package_dir( $package_id );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$stored_name = 'import-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $target ) . '-' . wp_generate_password( 8, false ) . '.json';
		$stored_path = Paths::file( $package_id, $stored_name );
		if ( is_wp_error( $stored_path ) ) {
			return $stored_path;
		}
		file_put_contents( $stored_path, (string) wp_json_encode( $package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$snapshot = $this->store->export_manifest( $package_id );
		$results  = Validator::evaluate(
			$package,
			$snapshot,
			array(
				'replace'        => false,
				'respect_manual' => true,
			)
		);

		$payload = array(
			'source_locale' => isset( $package['source_locale'] ) ? (string) $package['source_locale'] : '',
			'target_locale' => $target,
			'package_file'  => $stored_name,
			'options'       => array(
				'replace'        => false,
				'protect'        => false,
				'respect_manual' => true,
			),
			'results'       => array_map( array( $this, 'public_result' ), $results ),
			'summary'       => $this->summarize_results( $results ),
			'cursor'        => 0,
			'committed'     => array(),
		);

		$id = $this->store->create(
			array(
				'type'       => OperationStore::TYPE_IMPORT,
				'status'     => OperationStore::STATUS_READY,
				'user_id'    => get_current_user_id(),
				'package_id' => $package_id,
				'origin'     => (string) $package['origin'],
				'payload'    => $payload,
				'manifest'   => array(),
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'hlt_io_create', __( 'Could not create the import.', 'headless-translations' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( $this->present_import( $this->store->get( $id ) ), 201 );
	}

	/**
	 * Show an import operation's validation results and progress.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show_import( $req ) {
		$op = $this->store->get( (int) $req['id'] );
		if ( ! $op || OperationStore::TYPE_IMPORT !== $op->type ) {
			return new WP_Error( 'hlt_not_found', __( 'Import not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $this->present_import( $op ), 200 );
	}

	/**
	 * Start committing a validated import.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_import( $req ) {
		$op = $this->store->get( (int) $req['id'] );
		if ( ! $op || OperationStore::TYPE_IMPORT !== $op->type ) {
			return new WP_Error( 'hlt_not_found', __( 'Import not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $op->status, array( OperationStore::STATUS_READY, OperationStore::STATUS_FAILED ), true ) ) {
			return new WP_Error( 'hlt_io_state', __( 'This import cannot be started in its current state.', 'headless-translations' ), array( 'status' => 409 ) );
		}

		$payload              = $this->store->payload( $op );
		$payload['options']   = array(
			'replace'        => (bool) $req->get_param( 'replace' ),
			'protect'        => (bool) $req->get_param( 'protect' ),
			'respect_manual' => null !== $req->get_param( 'respect_manual' ) ? (bool) $req->get_param( 'respect_manual' ) : true,
			'provenance'     => array(
				'provider' => $req->get_param( 'provider' ) ? sanitize_text_field( (string) $req->get_param( 'provider' ) ) : null,
			),
		);
		$payload['cursor']    = 0;
		$payload['committed'] = array();
		$this->store->set_payload( (int) $op->id, $payload );
		$this->store->set_status( (int) $op->id, OperationStore::STATUS_PENDING );

		$this->drain();
		return new WP_REST_Response( $this->present_import( $this->store->get( (int) $op->id ) ), 202 );
	}

	/**
	 * Cancel an export or import operation.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel( $req ) {
		if ( ! $this->store->cancel( (int) $req['id'] ) ) {
			return new WP_Error( 'hlt_io_cancel', __( 'This operation cannot be cancelled.', 'headless-translations' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( array( 'cancelled' => true ), 200 );
	}

	/**
	 * A downloadable JSON report of an import's outcomes (no secrets).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function report( $req ) {
		$op = $this->store->get( (int) $req['id'] );
		if ( ! $op || OperationStore::TYPE_IMPORT !== $op->type ) {
			return new WP_Error( 'hlt_not_found', __( 'Import not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		$payload = $this->store->payload( $op );
		return new WP_REST_Response(
			array(
				'package_id' => (string) $op->package_id,
				'status'     => (string) $op->status,
				'generated'  => gmdate( 'c' ),
				'records'    => isset( $payload['committed'] ) ? $payload['committed'] : array(),
				'summary'    => $this->summarize_committed( isset( $payload['committed'] ) ? $payload['committed'] : array() ),
			),
			200
		);
	}

	/**
	 * Run a bounded number of worker ticks inline (immediate feedback).
	 *
	 * @return void
	 */
	private function drain() {
		$max = (int) apply_filters( 'hlt_io_inline_ticks', 20 );
		( new Worker( $this->store ) )->run( $max );
		Scheduler::schedule_soon();
	}

	/**
	 * A safe public view of one validation result (no article text).
	 *
	 * @param array $result Rich result from the Validator.
	 * @return array
	 */
	private function public_result( array $result ) {
		return array(
			'item_id'         => isset( $result['item_id'] ) ? (string) $result['item_id'] : '',
			'object_id'       => isset( $result['object_id'] ) ? (int) $result['object_id'] : 0,
			'object_type'     => isset( $result['object_type'] ) ? (string) $result['object_type'] : '',
			'target_locale'   => isset( $result['target_locale'] ) ? (string) $result['target_locale'] : '',
			'status'          => isset( $result['status'] ) ? (string) $result['status'] : '',
			'message'         => isset( $result['message'] ) ? (string) $result['message'] : '',
			'segments_total'  => isset( $result['segments_total'] ) ? (int) $result['segments_total'] : 0,
			'segments_filled' => isset( $result['segments_filled'] ) ? (int) $result['segments_filled'] : 0,
		);
	}

	/**
	 * Build the export preview/selection summary.
	 *
	 * @param array $resolved Resolved selection.
	 * @return array
	 */
	private function selection_summary( array $resolved ) {
		return array(
			'items'                  => (int) $resolved['counts']['items'],
			'combinations'           => (int) $resolved['counts']['combos'],
			'approx_chars'           => (int) $resolved['counts']['approx_chars'],
			'target_locales'         => $resolved['target_locales'],
			'scope'                  => $resolved['scope'],
			'over_limit'             => (bool) $resolved['over_limit'],
			'limit'                  => (int) $resolved['limit'],
			'included_draft_private' => (bool) $resolved['included_draft_private'],
			'excluded_no_permission' => (int) $resolved['excluded_no_permission'],
		);
	}

	/**
	 * Present an export operation for output.
	 *
	 * @param object $op Operation.
	 * @return array
	 */
	private function present_export( $op ) {
		$payload = $this->store->payload( $op );
		$files   = array();
		foreach ( isset( $payload['files'] ) ? (array) $payload['files'] : array() as $locale => $names ) {
			foreach ( (array) $names as $name ) {
				$files[] = array(
					'locale' => (string) $locale,
					'file'   => (string) $name,
				);
			}
		}
		$bundles = array();
		if ( OperationStore::STATUS_READY === $op->status ) {
			foreach ( isset( $payload['target_locales'] ) ? (array) $payload['target_locales'] : array() as $locale ) {
				$files[]   = array(
					'locale' => (string) $locale,
					'file'   => 'INSTRUCTIONS-' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $locale ) . '.md',
				);
				$bundles[] = array(
					'locale' => (string) $locale,
					'name'   => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $locale ) . '.zip',
				);
			}
			$files[] = array(
				'locale' => '',
				'file'   => \HLT\IO\Instructions::schema_file_name(),
			);
		}

		return array(
			'id'         => (int) $op->id,
			'type'       => (string) $op->type,
			'status'     => (string) $op->status,
			'package_id' => (string) $op->package_id,
			'counts'     => isset( $payload['counts'] ) ? $payload['counts'] : array(),
			'processed'  => isset( $payload['cursor'] ) ? (int) $payload['cursor'] : 0,
			'total'      => isset( $payload['units'] ) ? count( (array) $payload['units'] ) : 0,
			'files'      => $files,
			'bundles'    => $bundles,
			'notes'      => array(
				'included_draft_private' => ! empty( $payload['included_draft_private'] ),
				'excluded_no_permission' => isset( $payload['excluded_no_permission'] ) ? (int) $payload['excluded_no_permission'] : 0,
			),
			'error'      => isset( $op->error ) ? (string) $op->error : '',
		);
	}

	/**
	 * Present an import operation for output.
	 *
	 * @param object $op Operation.
	 * @return array
	 */
	private function present_import( $op ) {
		$payload = $this->store->payload( $op );
		return array(
			'id'            => (int) $op->id,
			'type'          => (string) $op->type,
			'status'        => (string) $op->status,
			'package_id'    => (string) $op->package_id,
			'target_locale' => isset( $payload['target_locale'] ) ? (string) $payload['target_locale'] : '',
			'results'       => isset( $payload['results'] ) ? $payload['results'] : array(),
			'summary'       => isset( $payload['summary'] ) ? $payload['summary'] : array(),
			'committed'     => isset( $payload['committed'] ) ? $payload['committed'] : array(),
			'processed'     => isset( $payload['cursor'] ) ? (int) $payload['cursor'] : 0,
			'error'         => isset( $op->error ) ? (string) $op->error : '',
		);
	}

	/**
	 * Count validation results by status.
	 *
	 * @param array[] $results Results.
	 * @return array<string,int>
	 */
	private function summarize_results( array $results ) {
		$out = array();
		foreach ( $results as $r ) {
			$status         = isset( $r['status'] ) ? (string) $r['status'] : 'invalid';
			$out[ $status ] = isset( $out[ $status ] ) ? $out[ $status ] + 1 : 1;
		}
		return $out;
	}

	/**
	 * Count committed outcomes by status.
	 *
	 * @param array[] $committed Outcomes.
	 * @return array<string,int>
	 */
	private function summarize_committed( array $committed ) {
		$out = array();
		foreach ( $committed as $r ) {
			$status         = isset( $r['status'] ) ? (string) $r['status'] : 'invalid';
			$out[ $status ] = isset( $out[ $status ] ) ? $out[ $status ] + 1 : 1;
		}
		return $out;
	}
}
