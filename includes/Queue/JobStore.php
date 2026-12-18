<?php
/**
 * Durable storage and lifecycle for translation jobs.
 *
 * @package HeadlessTranslations
 */

namespace HLT\Queue;

defined( 'ABSPATH' ) || exit;

/*
 * This class is the plugin's only direct database layer for the queue. Every
 * user-supplied value is bound through $wpdb->prepare() with placeholders; the
 * only interpolated token is the plugin-owned table name, which can never be a
 * placeholder and is never user input. Row-level queue state is intentionally
 * uncached. These sniffs are therefore disabled for this file alone.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * CRUD and atomic claiming for the hlt_jobs table.
 *
 * A job represents one (post, locale, source revision). Active jobs are
 * de-duplicated via a unique dedup key; the key is cleared on terminal states
 * so the same post+locale can be re-queued later. Jobs are claimed atomically
 * with a lease, and stalled leases are recoverable.
 */
class JobStore {

	const STATUS_PENDING   = 'pending';
	const STATUS_CLAIMED   = 'claimed';
	const STATUS_DONE      = 'done';
	const STATUS_FAILED    = 'failed';
	const STATUS_CANCELLED = 'cancelled';

	/**
	 * Active (non-terminal) statuses.
	 *
	 * @return string[]
	 */
	public static function active_statuses() {
		return array( self::STATUS_PENDING, self::STATUS_CLAIMED );
	}

	/**
	 * Current GMT datetime for the table.
	 *
	 * @return string
	 */
	private function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table() {
		return JobsTable::name();
	}

	/**
	 * Enqueue a job, de-duplicating against any active job for the same pair.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $locale  Locale.
	 * @param array  $args    source_revision, connection, batch, payload (array).
	 * @return array{id:int,created:bool}
	 */
	public function enqueue( $post_id, $locale, array $args = array() ) {
		global $wpdb;
		$post_id = (int) $post_id;
		$locale  = (string) $locale;
		$table   = $this->table();

		$existing = $this->active_job_id( $post_id, $locale );
		if ( $existing ) {
			return array(
				'id'      => $existing,
				'created' => false,
			);
		}

		$now = $this->now();
		$ok  = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"INSERT INTO `{$table}` (post_id, locale, source_revision, status, connection, batch, attempts, dedup_key, payload, created, updated)
				 VALUES (%d, %s, %d, %s, %s, %s, 0, %s, %s, %s, %s)",
				$post_id,
				$locale,
				isset( $args['source_revision'] ) ? (int) $args['source_revision'] : 0,
				self::STATUS_PENDING,
				isset( $args['connection'] ) ? (string) $args['connection'] : '',
				isset( $args['batch'] ) ? (string) $args['batch'] : '',
				$this->dedup_key( $post_id, $locale ),
				wp_json_encode( isset( $args['payload'] ) ? $args['payload'] : array() ),
				$now,
				$now
			)
		);

		if ( false === $ok || ! $wpdb->insert_id ) {
			// Likely a concurrent insert hit the unique dedup key; return the winner.
			$existing = $this->active_job_id( $post_id, $locale );
			return array(
				'id'      => (int) $existing,
				'created' => false,
			);
		}

		return array(
			'id'      => (int) $wpdb->insert_id,
			'created' => true,
		);
	}

	/**
	 * The id of an active job for a post+locale, or 0.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $locale  Locale.
	 * @return int
	 */
	public function active_job_id( $post_id, $locale ) {
		global $wpdb;
		$table = $this->table();
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT id FROM `{$table}` WHERE dedup_key = %s LIMIT 1", $this->dedup_key( $post_id, $locale ) )
		);
	}

	/**
	 * Return expired-lease claimed jobs to pending (or fail if over attempts).
	 *
	 * @param int $max_attempts Maximum attempts before failing.
	 * @return int Number of jobs reset.
	 */
	public function reclaim_stalled( $max_attempts = 5 ) {
		global $wpdb;
		$table = $this->table();
		$now   = $this->now();

		// Over-attempt stalled jobs become failed.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, dedup_key = NULL, lease_token = NULL, lease_expires = NULL, error = %s, reason = %s, updated = %s
				 WHERE status = %s AND lease_expires IS NOT NULL AND lease_expires < %s AND attempts >= %d",
				self::STATUS_FAILED,
				'stalled: exceeded attempts',
				'stalled',
				$now,
				self::STATUS_CLAIMED,
				$now,
				(int) $max_attempts
			)
		);

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, lease_token = NULL, lease_expires = NULL, updated = %s
				 WHERE status = %s AND lease_expires IS NOT NULL AND lease_expires < %s AND attempts < %d",
				self::STATUS_PENDING,
				$now,
				self::STATUS_CLAIMED,
				$now,
				(int) $max_attempts
			)
		);
	}

	/**
	 * Atomically claim the next runnable job.
	 *
	 * @param int $lease_ttl Lease length in seconds.
	 * @return object|null Claimed job row, or null.
	 */
	public function claim( $lease_ttl = 300 ) {
		global $wpdb;
		$table   = $this->table();
		$now     = $this->now();
		$token   = wp_generate_password( 32, false );
		$expires = gmdate( 'Y-m-d H:i:s', time() + (int) $lease_ttl );

		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, lease_token = %s, lease_expires = %s, attempts = attempts + 1, updated = %s
				 WHERE status = %s AND (retry_after IS NULL OR retry_after <= %s)
				 ORDER BY id ASC LIMIT 1",
				self::STATUS_CLAIMED,
				$token,
				$expires,
				$now,
				self::STATUS_PENDING,
				$now
			)
		);

		if ( ! $updated ) {
			return null;
		}

		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE lease_token = %s AND status = %s LIMIT 1", $token, self::STATUS_CLAIMED )
		);
	}

	/**
	 * Whether a claimed job is still owned by this lease (not cancelled/stolen).
	 *
	 * @param int    $id    Job id.
	 * @param string $token Lease token.
	 * @return bool
	 */
	public function still_owned( $id, $token ) {
		global $wpdb;
		$table = $this->table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT status, lease_token FROM `{$table}` WHERE id = %d", (int) $id )
		);
		return $row && self::STATUS_CLAIMED === $row->status && (string) $row->lease_token === (string) $token;
	}

	/**
	 * Mark a job done.
	 *
	 * @param int $id Job id.
	 * @return void
	 */
	public function complete( $id ) {
		$this->terminal( $id, self::STATUS_DONE, '' );
	}

	/**
	 * Record a failure, scheduling a retry when appropriate.
	 *
	 * @param object $job          Claimed job row.
	 * @param string $error        Error summary (no credentials/content).
	 * @param bool   $retryable    Whether the error is transient.
	 * @param int    $retry_after  Seconds to wait, if provided by the provider.
	 * @param int    $max_attempts Attempt ceiling.
	 * @param string $reason       Failure category (quota, auth, rate_limited, …).
	 * @return void
	 */
	public function fail( $job, $error, $retryable, $retry_after = 0, $max_attempts = 5, $reason = '' ) {
		global $wpdb;
		$table = $this->table();
		$now   = $this->now();

		if ( $retryable && (int) $job->attempts < (int) $max_attempts ) {
			$delay = $retry_after > 0 ? (int) $retry_after : $this->backoff( (int) $job->attempts );
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					"UPDATE `{$table}` SET status = %s, lease_token = NULL, lease_expires = NULL, retry_after = %s, error = %s, reason = %s, updated = %s WHERE id = %d",
					self::STATUS_PENDING,
					gmdate( 'Y-m-d H:i:s', time() + $delay ),
					$this->trim_error( $error ),
					(string) $reason,
					$now,
					(int) $job->id
				)
			);
			return;
		}

		$this->terminal( (int) $job->id, self::STATUS_FAILED, $this->trim_error( $error ), (string) $reason );
	}

	/**
	 * Move a job to a terminal state and clear its dedup key.
	 *
	 * @param int    $id     Job id.
	 * @param string $status Terminal status.
	 * @param string $error  Error text.
	 * @param string $reason Failure category, if any.
	 * @return void
	 */
	private function terminal( $id, $status, $error, $reason = '' ) {
		global $wpdb;
		$table = $this->table();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, dedup_key = NULL, lease_token = NULL, lease_expires = NULL, error = %s, reason = %s, updated = %s WHERE id = %d",
				$status,
				$error,
				(string) $reason,
				$this->now(),
				(int) $id
			)
		);
	}

	/**
	 * Cancel a specific job if it is still active.
	 *
	 * @param int $id Job id.
	 * @return bool Whether a job was cancelled.
	 */
	public function cancel( $id ) {
		global $wpdb;
		$table = $this->table();
		return (bool) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, dedup_key = NULL, lease_token = NULL, lease_expires = NULL, updated = %s WHERE id = %d AND status IN (%s, %s)",
				self::STATUS_CANCELLED,
				$this->now(),
				(int) $id,
				self::STATUS_PENDING,
				self::STATUS_CLAIMED
			)
		);
	}

	/**
	 * Cancel all active jobs for a post (e.g. when it is unpublished/deleted).
	 *
	 * @param int $post_id Post ID.
	 * @return int Number cancelled.
	 */
	public function cancel_for_post( $post_id ) {
		global $wpdb;
		$table = $this->table();
		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, dedup_key = NULL, lease_token = NULL, lease_expires = NULL, updated = %s WHERE post_id = %d AND status IN (%s, %s)",
				self::STATUS_CANCELLED,
				$this->now(),
				(int) $post_id,
				self::STATUS_PENDING,
				self::STATUS_CLAIMED
			)
		);
	}

	/**
	 * Retry a failed job by returning it to pending.
	 *
	 * @param int $id Job id.
	 * @return bool
	 */
	public function retry( $id ) {
		global $wpdb;
		$table = $this->table();
		$job   = $this->get( $id );
		if ( ! $job || self::STATUS_FAILED !== $job->status ) {
			return false;
		}
		if ( $this->active_job_id( (int) $job->post_id, (string) $job->locale ) ) {
			return false; // Another active job already covers this pair.
		}
		return (bool) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET status = %s, attempts = 0, retry_after = NULL, error = NULL, reason = NULL, dedup_key = %s, updated = %s WHERE id = %d",
				self::STATUS_PENDING,
				$this->dedup_key( (int) $job->post_id, (string) $job->locale ),
				$this->now(),
				(int) $id
			)
		);
	}

	/**
	 * Fetch a job by id.
	 *
	 * @param int $id Job id.
	 * @return object|null
	 */
	public function get( $id ) {
		global $wpdb;
		$table = $this->table();
		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", (int) $id )
		);
	}

	/**
	 * Query jobs with optional filters and pagination.
	 *
	 * @param array $args status, post_id, batch, per_page, page.
	 * @return object[]
	 */
	public function query( array $args = array() ) {
		global $wpdb;
		$table  = $this->table();
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = (string) $args['status'];
		}
		if ( ! empty( $args['post_id'] ) ) {
			$where[]  = 'post_id = %d';
			$params[] = (int) $args['post_id'];
		}
		if ( ! empty( $args['batch'] ) ) {
			$where[]  = 'batch = %s';
			$params[] = (string) $args['batch'];
		}

		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset   = ( $page - 1 ) * $per_page;

		$params[] = $per_page;
		$params[] = $offset;

		$sql = "SELECT * FROM `{$table}` WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d';

		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Count jobs matching the same filters as query() (for pagination totals).
	 *
	 * @param array $args status, post_id, batch.
	 * @return int
	 */
	public function count( array $args = array() ) {
		global $wpdb;
		$table  = $this->table();
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = (string) $args['status'];
		}
		if ( ! empty( $args['post_id'] ) ) {
			$where[]  = 'post_id = %d';
			$params[] = (int) $args['post_id'];
		}
		if ( ! empty( $args['batch'] ) ) {
			$where[]  = 'batch = %s';
			$params[] = (string) $args['batch'];
		}

		$sql = "SELECT COUNT(*) FROM `{$table}` WHERE " . implode( ' AND ', $where );
		if ( $params ) {
			return (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		}
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Return all currently failed jobs to pending (bounded), skipping any whose
	 * post+locale already has another active job.
	 *
	 * @param int $limit Maximum jobs to requeue.
	 * @return int Number requeued.
	 */
	public function retry_all_failed( $limit = 500 ) {
		global $wpdb;
		$table = $this->table();
		$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT id FROM `{$table}` WHERE status = %s ORDER BY id ASC LIMIT %d", self::STATUS_FAILED, max( 1, (int) $limit ) )
		);
		$count = 0;
		foreach ( (array) $ids as $id ) {
			if ( $this->retry( (int) $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Delete finished jobs in the given terminal statuses (housekeeping).
	 *
	 * Only terminal statuses are ever removed, so active work is never touched.
	 *
	 * @param string[] $statuses Statuses to clear (done, cancelled, failed).
	 * @return int Number deleted.
	 */
	public function clear( array $statuses = array() ) {
		global $wpdb;
		$table    = $this->table();
		$allowed  = array( self::STATUS_DONE, self::STATUS_CANCELLED, self::STATUS_FAILED );
		$statuses = array_values( array_intersect( $statuses ? $statuses : $allowed, $allowed ) );
		if ( ! $statuses ) {
			return 0;
		}
		// Placeholders are generated solely from the fixed statuses count; each
		// value is bound through prepare(), so the IN() list is fully prepared.
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare( "DELETE FROM `{$table}` WHERE status IN ( {$placeholders} )", $statuses )
		);
	}

	/**
	 * Count jobs grouped by status.
	 *
	 * @return array<string,int>
	 */
	public function status_counts() {
		global $wpdb;
		$table = $this->table();
		$sql   = "SELECT status, COUNT(*) AS n FROM `{$table}` GROUP BY status"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Count the jobs belonging to one translation batch by status.
	 *
	 * @param string $batch Batch reference.
	 * @return array<string,int>
	 */
	public function batch_counts( $batch ) {
		global $wpdb;
		$table = $this->table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT status, COUNT(*) AS n FROM `{$table}` WHERE batch = %s GROUP BY status", (string) $batch ),
			ARRAY_A
		);
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Count stalled (expired-lease) claimed jobs, for health display.
	 *
	 * @return int
	 */
	public function stalled_count() {
		global $wpdb;
		$table = $this->table();
		$sql   = "SELECT COUNT(*) FROM `{$table}` WHERE status = %s AND lease_expires IS NOT NULL AND lease_expires < %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( $sql, self::STATUS_CLAIMED, $this->now() )
		);
	}

	/**
	 * Persist the active connection index into a job's payload.
	 *
	 * Used by the worker to advance through the provider fallback chain between
	 * retries. Leaves every other payload value untouched.
	 *
	 * @param int $id    Job id.
	 * @param int $index New connection index.
	 * @return void
	 */
	public function set_conn_index( $id, $index ) {
		global $wpdb;
		$table                 = $this->table();
		$job                   = $this->get( (int) $id );
		$payload               = $job ? $this->payload( $job ) : array();
		$payload['conn_index'] = (int) $index;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"UPDATE `{$table}` SET payload = %s WHERE id = %d",
				wp_json_encode( $payload ),
				(int) $id
			)
		);
	}

	/**
	 * Decode a job's payload.
	 *
	 * @param object $job Job row.
	 * @return array
	 */
	public function payload( $job ) {
		$data = json_decode( isset( $job->payload ) ? $job->payload : '', true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * The dedup key for an active job.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $locale  Locale.
	 * @return string
	 */
	private function dedup_key( $post_id, $locale ) {
		return (int) $post_id . ':' . (string) $locale;
	}

	/**
	 * Exponential-ish backoff with a ceiling.
	 *
	 * @param int $attempts Attempts already made.
	 * @return int Seconds.
	 */
	private function backoff( $attempts ) {
		$delay = (int) min( 3600, 30 * pow( 2, max( 0, $attempts - 1 ) ) );
		return max( 30, $delay );
	}

	/**
	 * Bound and clean an error string (never store credentials or article text).
	 *
	 * @param string $error Error text.
	 * @return string
	 */
	private function trim_error( $error ) {
		$error = (string) $error;
		if ( strlen( $error ) > 500 ) {
			$error = substr( $error, 0, 500 );
		}
		return $error;
	}
}
