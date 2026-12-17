<?php
/**
 * Durable storage and lifecycle for export/import operations.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

defined( 'ABSPATH' ) || exit;

/*
 * This class is the only direct database layer for export/import operations.
 * Every user-supplied value is bound through $wpdb->prepare(); the only
 * interpolated token is the plugin-owned table name, which is never user input.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * CRUD, atomic claiming and progress persistence for hlt_io_operations.
 *
 * Operations are claimed with a lease so a worker tick never processes one that
 * another tick is already working. Cancellation is a status flip the worker
 * re-checks before each commit, so cancelled work stops promptly.
 */
class OperationStore {

	const TYPE_EXPORT = 'export';
	const TYPE_IMPORT = 'import';

	const STATUS_PENDING   = 'pending';   // Queued for the worker (export build / import commit).
	const STATUS_RUNNING   = 'running';   // Claimed by a worker tick.
	const STATUS_READY     = 'ready';     // Export built / import validated; awaiting the user.
	const STATUS_COMPLETE  = 'complete';  // Finished successfully.
	const STATUS_FAILED    = 'failed';    // Terminal failure.
	const STATUS_CANCELLED = 'cancelled'; // Cancelled by the user.

	/**
	 * Statuses the worker may claim and advance.
	 *
	 * @return string[]
	 */
	public static function runnable_statuses() {
		return array( self::STATUS_PENDING, self::STATUS_RUNNING );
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
		return OperationsTable::name();
	}

	/**
	 * Create an operation.
	 *
	 * @param array $args type, status, user_id, package_id, origin, payload, manifest.
	 * @return int New operation id (0 on failure).
	 */
	public function create( array $args ) {
		global $wpdb;
		$now = $this->now();
		$ok  = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$this->table()}` (type, status, user_id, package_id, origin, payload, manifest, created, updated)
				 VALUES (%s, %s, %d, %s, %s, %s, %s, %s, %s)",
				isset( $args['type'] ) ? (string) $args['type'] : self::TYPE_EXPORT,
				isset( $args['status'] ) ? (string) $args['status'] : self::STATUS_PENDING,
				isset( $args['user_id'] ) ? (int) $args['user_id'] : 0,
				isset( $args['package_id'] ) ? (string) $args['package_id'] : '',
				isset( $args['origin'] ) ? (string) $args['origin'] : '',
				wp_json_encode( isset( $args['payload'] ) ? $args['payload'] : array() ),
				wp_json_encode( isset( $args['manifest'] ) ? $args['manifest'] : array() ),
				$now,
				$now
			)
		);
		return ( false === $ok ) ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Fetch an operation by id.
	 *
	 * @param int $id Operation id.
	 * @return object|null
	 */
	public function get( $id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$this->table()}` WHERE id = %d", (int) $id )
		);
	}

	/**
	 * Decode an operation's payload.
	 *
	 * @param object $op Operation row.
	 * @return array
	 */
	public function payload( $op ) {
		$data = json_decode( isset( $op->payload ) ? $op->payload : '', true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Decode an operation's manifest.
	 *
	 * @param object $op Operation row.
	 * @return array
	 */
	public function manifest( $op ) {
		$data = json_decode( isset( $op->manifest ) ? $op->manifest : '', true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Persist a new payload for an operation (full replace).
	 *
	 * @param int   $id      Operation id.
	 * @param array $payload Payload.
	 * @return void
	 */
	public function set_payload( $id, array $payload ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$this->table()}` SET payload = %s, updated = %s WHERE id = %d",
				wp_json_encode( $payload ),
				$this->now(),
				(int) $id
			)
		);
	}

	/**
	 * Persist a new manifest for an operation (full replace).
	 *
	 * @param int   $id       Operation id.
	 * @param array $manifest Manifest.
	 * @return void
	 */
	public function set_manifest( $id, array $manifest ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$this->table()}` SET manifest = %s, updated = %s WHERE id = %d",
				wp_json_encode( $manifest ),
				$this->now(),
				(int) $id
			)
		);
	}

	/**
	 * Set an operation's status (and optional error text).
	 *
	 * @param int    $id     Operation id.
	 * @param string $status New status.
	 * @param string $error  Optional error text.
	 * @return void
	 */
	public function set_status( $id, $status, $error = '' ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$this->table()}` SET status = %s, error = %s, lease_token = NULL, lease_expires = NULL, updated = %s WHERE id = %d",
				(string) $status,
				(string) $error,
				$this->now(),
				(int) $id
			)
		);
	}

	/**
	 * Atomically claim the next runnable operation of a given type.
	 *
	 * @param int $lease_ttl Lease length in seconds.
	 * @return object|null Claimed operation, or null.
	 */
	public function claim( $lease_ttl = 300 ) {
		global $wpdb;
		$now     = $this->now();
		$token   = wp_generate_password( 32, false );
		$expires = gmdate( 'Y-m-d H:i:s', time() + (int) $lease_ttl );

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$this->table()}` SET status = %s, lease_token = %s, lease_expires = %s, updated = %s
				 WHERE status = %s OR ( status = %s AND lease_expires IS NOT NULL AND lease_expires < %s )
				 ORDER BY id ASC LIMIT 1",
				self::STATUS_RUNNING,
				$token,
				$expires,
				$now,
				self::STATUS_PENDING,
				self::STATUS_RUNNING,
				$now
			)
		);

		if ( ! $updated ) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$this->table()}` WHERE lease_token = %s AND status = %s LIMIT 1", $token, self::STATUS_RUNNING )
		);
	}

	/**
	 * Whether a running operation is still owned by this lease and not cancelled.
	 *
	 * @param int    $id    Operation id.
	 * @param string $token Lease token.
	 * @return bool
	 */
	public function still_owned( $id, $token ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT status, lease_token FROM `{$this->table()}` WHERE id = %d", (int) $id )
		);
		return $row && self::STATUS_RUNNING === $row->status && (string) $row->lease_token === (string) $token;
	}

	/**
	 * Extend the lease on a running operation during a long tick.
	 *
	 * @param int    $id        Operation id.
	 * @param string $token     Lease token.
	 * @param int    $lease_ttl Lease length in seconds.
	 * @return bool
	 */
	public function touch_lease( $id, $token, $lease_ttl = 300 ) {
		global $wpdb;
		return (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$this->table()}` SET lease_expires = %s, updated = %s WHERE id = %d AND lease_token = %s AND status = %s",
				gmdate( 'Y-m-d H:i:s', time() + (int) $lease_ttl ),
				$this->now(),
				(int) $id,
				(string) $token,
				self::STATUS_RUNNING
			)
		);
	}

	/**
	 * Release a running operation back to pending (end of a tick, not finished).
	 *
	 * @param int    $id    Operation id.
	 * @param string $token Lease token.
	 * @return void
	 */
	public function release( $id, $token ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$this->table()}` SET status = %s, lease_token = NULL, lease_expires = NULL, updated = %s WHERE id = %d AND lease_token = %s AND status = %s",
				self::STATUS_PENDING,
				$this->now(),
				(int) $id,
				(string) $token,
				self::STATUS_RUNNING
			)
		);
	}

	/**
	 * Cancel an operation if it has not reached a terminal state.
	 *
	 * @param int $id Operation id.
	 * @return bool Whether it was cancelled.
	 */
	public function cancel( $id ) {
		global $wpdb;
		return (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$this->table()}` SET status = %s, lease_token = NULL, lease_expires = NULL, updated = %s
				 WHERE id = %d AND status IN (%s, %s, %s)",
				self::STATUS_CANCELLED,
				$this->now(),
				(int) $id,
				self::STATUS_PENDING,
				self::STATUS_RUNNING,
				self::STATUS_READY
			)
		);
	}

	/**
	 * List operations for a user and optional type, newest first (paginated).
	 *
	 * @param array $args user_id, type, per_page, page.
	 * @return object[]
	 */
	public function query( array $args = array() ) {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = (int) $args['user_id'];
		}
		if ( ! empty( $args['type'] ) ) {
			$where[]  = 'type = %s';
			$params[] = (string) $args['type'];
		}

		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$params[] = $per_page;
		$params[] = ( $page - 1 ) * $per_page;

		$sql = "SELECT * FROM `{$this->table()}` WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * Delete an operation row.
	 *
	 * @param int $id Operation id.
	 * @return void
	 */
	public function delete( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$this->table()}` WHERE id = %d", (int) $id ) );
	}

	/**
	 * The authoritative export snapshot for a package, keyed by object_id.
	 *
	 * Looks up the most recent export operation that produced the package on this
	 * installation. Returns an empty array when none is found (the export may have
	 * been cleaned up); the importer then validates against the live source alone.
	 *
	 * @param string $package_id Package id.
	 * @return array<int,array>
	 */
	public function export_manifest( $package_id ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT manifest FROM `{$this->table()}` WHERE package_id = %s AND type = %s ORDER BY id DESC LIMIT 1",
				(string) $package_id,
				self::TYPE_EXPORT
			)
		);
		if ( ! $row || empty( $row->manifest ) ) {
			return array();
		}
		$data = json_decode( $row->manifest, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $snap ) {
			if ( is_array( $snap ) && isset( $snap['object_id'] ) ) {
				$out[ (int) $snap['object_id'] ] = $snap;
			}
		}
		return $out;
	}

	/**
	 * Operations older than a cutoff, for retention cleanup.
	 *
	 * @param int $older_than_days Age in days.
	 * @return object[]
	 */
	public function expired( $older_than_days ) {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $older_than_days * DAY_IN_SECONDS ) );
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM `{$this->table()}` WHERE updated < %s", $cutoff )
		);
	}
}
