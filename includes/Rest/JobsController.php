<?php
/**
 * Inspecting and controlling translation jobs (REST v2).
 *
 * @package HeadlessTranslations
 */

namespace HLT\Rest;

use HLT\Queue\Fallbacks;
use HLT\Queue\JobStore;
use HLT\Queue\Scheduler;
use HLT\Queue\Worker;
use HLT\Support\Locales;
use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Lists jobs and allows retry/cancel. Job rows carry no article text, and a
 * single job's detail requires edit access to its underlying post.
 */
class JobsController {

	const NS = 'hlt/v2';

	/**
	 * Job store.
	 *
	 * @var JobStore
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param JobStore|null $store Job store.
	 */
	public function __construct( $store = null ) {
		$this->store = $store ? $store : new JobStore();
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		register_rest_route(
			self::NS,
			'/jobs',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'can_list' ),
				'callback'            => array( $this, 'index' ),
				'args'                => array(
					'status'   => array( 'type' => 'string' ),
					'post_id'  => array( 'type' => 'integer' ),
					'batch'    => array( 'type' => 'string' ),
					'page'     => array( 'type' => 'integer' ),
					'per_page' => array( 'type' => 'integer' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/jobs/run',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_list' ),
				'callback'            => array( $this, 'run' ),
				'args'                => array(
					'max' => array( 'type' => 'integer' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/jobs/retry-all',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_list' ),
				'callback'            => array( $this, 'retry_all' ),
			)
		);

		register_rest_route(
			self::NS,
			'/jobs/clear',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'can_list' ),
				'callback'            => array( $this, 'clear' ),
				'args'                => array(
					'statuses' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/jobs/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'can_access_job' ),
				'callback'            => array( $this, 'show' ),
			)
		);

		foreach ( array( 'retry', 'cancel' ) as $action ) {
			register_rest_route(
				self::NS,
				'/jobs/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( $this, 'can_access_job' ),
					'callback'            => array( $this, $action ),
				)
			);
		}
	}

	/**
	 * Permission for listings: must be able to edit posts.
	 *
	 * @return bool
	 */
	public function can_list() {
		return Permissions::can_edit_posts();
	}

	/**
	 * Permission for a single job: must be able to edit its post.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return bool|WP_Error
	 */
	public function can_access_job( $req ) {
		$job = $this->store->get( (int) $req['id'] );
		if ( ! $job ) {
			return new WP_Error( 'hlt_not_found', __( 'Job not found.', 'headless-translations' ), array( 'status' => 404 ) );
		}
		return Permissions::can_edit_post( (int) $job->post_id )
			? true
			: new WP_Error( 'hlt_forbidden', __( 'You cannot access this job.', 'headless-translations' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * List jobs the user may see (filtered to editable posts).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public function index( $req ) {
		$filters  = array(
			'status'  => isset( $req['status'] ) ? (string) $req['status'] : '',
			'post_id' => isset( $req['post_id'] ) ? (int) $req['post_id'] : 0,
			'batch'   => isset( $req['batch'] ) ? (string) $req['batch'] : '',
		);
		$page     = isset( $req['page'] ) ? max( 1, (int) $req['page'] ) : 1;
		$per_page = isset( $req['per_page'] ) ? (int) $req['per_page'] : 20;

		$jobs = $this->store->query(
			array_merge(
				$filters,
				array(
					'page'     => $page,
					'per_page' => $per_page,
				)
			)
		);

		$out = array();
		foreach ( $jobs as $job ) {
			if ( ! Permissions::can_edit_post( (int) $job->post_id ) ) {
				continue; // Never leak jobs for posts the user cannot edit.
			}
			$out[] = $this->present( $job );
		}

		return new WP_REST_Response(
			array(
				'jobs'     => $out,
				'counts'   => $filters['batch'] ? $this->store->batch_counts( $filters['batch'] ) : $this->store->status_counts(),
				'total'    => $this->store->count( $filters ),
				'page'     => $page,
				'per_page' => $per_page,
				'stalled'  => $this->store->stalled_count(),
			),
			200
		);
	}

	/**
	 * Requeue every failed job (bounded).
	 *
	 * @return WP_REST_Response
	 */
	public function retry_all() {
		$count = $this->store->retry_all_failed();
		if ( $count > 0 ) {
			Scheduler::schedule_soon();
		}
		return new WP_REST_Response(
			array(
				'retried' => (int) $count,
				'counts'  => $this->store->status_counts(),
			),
			200
		);
	}

	/**
	 * Delete finished jobs (done/cancelled, or the given terminal statuses).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public function clear( $req ) {
		$statuses = isset( $req['statuses'] ) ? array_map( 'strval', (array) $req['statuses'] ) : array( 'done', 'cancelled' );
		$deleted  = $this->store->clear( $statuses );
		return new WP_REST_Response(
			array(
				'deleted' => (int) $deleted,
				'counts'  => $this->store->status_counts(),
			),
			200
		);
	}

	/**
	 * Process a bounded batch of jobs immediately (a manual queue kick).
	 *
	 * Lets an administrator drain pending work without waiting for WP-Cron or
	 * using WP-CLI. Bounded so the request cannot run unduly long.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public function run( $req ) {
		$max       = isset( $req['max'] ) ? (int) $req['max'] : Scheduler::per_run();
		$max       = max( 1, min( 50, $max ) );
		$processed = ( new Worker() )->run_batch( $max, 20 );
		return new WP_REST_Response(
			array(
				'processed' => (int) $processed,
				'counts'    => $this->store->status_counts(),
			),
			200
		);
	}

	/**
	 * Show one job.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public function show( $req ) {
		return new WP_REST_Response( $this->present( $this->store->get( (int) $req['id'] ) ), 200 );
	}

	/**
	 * Retry a failed job.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function retry( $req ) {
		if ( ! $this->store->retry( (int) $req['id'] ) ) {
			return new WP_Error( 'hlt_cannot_retry', __( 'This job cannot be retried.', 'headless-translations' ), array( 'status' => 409 ) );
		}
		\HLT\Queue\Scheduler::schedule_soon();
		return new WP_REST_Response( $this->present( $this->store->get( (int) $req['id'] ) ), 200 );
	}

	/**
	 * Cancel an active job.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel( $req ) {
		if ( ! $this->store->cancel( (int) $req['id'] ) ) {
			return new WP_Error( 'hlt_cannot_cancel', __( 'This job is not active.', 'headless-translations' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( $this->present( $this->store->get( (int) $req['id'] ) ), 200 );
	}

	/**
	 * Present a job row for output (no article text, no credentials).
	 *
	 * @param object $job Job row.
	 * @return array
	 */
	private function present( $job ) {
		$payload    = $this->store->payload( $job );
		$conn_index = isset( $payload['conn_index'] ) ? (int) $payload['conn_index'] : 0;
		$post       = get_post( (int) $job->post_id );
		$edit_link  = $post ? get_edit_post_link( (int) $job->post_id, 'raw' ) : '';
		$type_obj   = $post ? get_post_type_object( $post->post_type ) : null;

		return array(
			'id'          => (int) $job->id,
			'post_id'     => (int) $job->post_id,
			'post_title'  => $post ? html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ) ) : '',
			'post_exists' => (bool) $post,
			'post_type'   => $type_obj ? $type_obj->labels->singular_name : '',
			'edit_link'   => $edit_link ? $edit_link : '',
			'locale'      => (string) $job->locale,
			'label'       => Locales::label( (string) $job->locale ),
			'status'      => (string) $job->status,
			'attempts'    => (int) $job->attempts,
			'batch'       => (string) $job->batch,
			'connection'  => (string) $job->connection,
			'active'      => Fallbacks::active( (string) $job->connection, $conn_index ),
			'retry_after' => $job->retry_after,
			'error'       => $job->error,
			'reason'      => isset( $job->reason ) ? (string) $job->reason : '',
			'created'     => (string) $job->created,
			'updated'     => (string) $job->updated,
		);
	}
}
