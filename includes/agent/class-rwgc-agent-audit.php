<?php
/**
 * RG-102: durable, shared audit of agent writes.
 *
 * One table for every satellite ({prefix}rwgc_agent_audit), not autoloaded.
 * A write is only attempted after its "pending" row is stored; if the row
 * cannot be stored the write is refused (fail closed). Rows hold no raw input
 * or secrets: only a digest of the input. Rows are kept 12 months.
 *
 * The same rows are the source for rate limits, so denied calls never consume
 * an allowance. Rows are marked cloud_sync = 'pending' for forwarding to
 * Decision Cloud once that contract is agreed; nothing is sent from here.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audit store contract.
 */
interface RWGC_Agent_Audit_Store {

	/**
	 * @return bool Whether rows can be written right now.
	 */
	public function available();

	/**
	 * Store a pending row before the write runs.
	 *
	 * @param array<string, mixed> $row Row (see RWGC_Agent_Audit::row()).
	 * @return int Row id, 0 on failure.
	 */
	public function begin( array $row );

	/**
	 * Close a pending row.
	 *
	 * @param int                  $id      Row id.
	 * @param string               $outcome applied|failed.
	 * @param array<string, mixed> $fields  reason, object_id, revision_after.
	 * @return bool
	 */
	public function finish( $id, $outcome, array $fields );

	/**
	 * Store a refusal (best effort; the call is refused either way).
	 *
	 * @param array<string, mixed> $row Row.
	 * @return bool
	 */
	public function deny( array $row );

	/**
	 * Applied or in-flight writes since a time, site-wide or for one agent.
	 *
	 * @param int         $since    Unix time.
	 * @param string|null $agent_id Agent, or null for the site.
	 * @return int
	 */
	public function count_applied_since( $since, $agent_id );

	/**
	 * Delete rows older than a time.
	 *
	 * @param int $before Unix time.
	 * @return int Rows deleted.
	 */
	public function purge_before( $before );

	/**
	 * Serialise check-and-write for this site so concurrent calls cannot
	 * overshoot the rate limits.
	 *
	 * @return bool Lock acquired.
	 */
	public function lock();

	/**
	 * @return void
	 */
	public function unlock();

	/**
	 * Mark rows still pending since before a time as 'unconfirmed' (their
	 * close-out failed). They stay counted against rate limits.
	 *
	 * @param int $before Unix time.
	 * @return int Rows marked.
	 */
	public function mark_stale_pending( $before );

	/**
	 * The latest non-denied row for an agent's idempotency key.
	 *
	 * @param string $agent_id Agent.
	 * @param string $key      Idempotency key.
	 * @return array<string, mixed>|null
	 */
	public function find_by_idempotency( $agent_id, $key );
}

/**
 * Audit helpers and the default store.
 */
final class RWGC_Agent_Audit {

	const SCHEMA_VERSION = 2;
	const VERSION_OPTION = 'rwgc_agent_audit_db';
	const RETENTION_DAYS = 365;
	const PURGE_HOOK     = 'rwgc_agent_audit_purge';

	/** @var RWGC_Agent_Audit_Store|null */
	private static $store = null;

	/**
	 * @return RWGC_Agent_Audit_Store
	 */
	public static function store() {
		if ( null === self::$store ) {
			self::$store = new RWGC_Agent_Audit_Wpdb_Store();
		}
		return self::$store;
	}

	/**
	 * For tests.
	 *
	 * @param RWGC_Agent_Audit_Store|null $store Store.
	 * @return void
	 */
	public static function set_store( $store ) {
		self::$store = $store;
	}

	/**
	 * Build a row with no raw input: the input is reduced to a digest of its
	 * canonical JSON, and secret-looking keys are dropped first.
	 *
	 * @param string               $capability Capability id.
	 * @param string               $group      Group.
	 * @param string               $agent_id   Agent.
	 * @param int                  $user_id    WordPress user.
	 * @param array<string, mixed> $input      Input.
	 * @param string               $object_type Object type.
	 * @return array<string, mixed>
	 */
	public static function row( $capability, $group, $agent_id, $user_id, array $input, $object_type ) {
		return array(
			'created_at_gmt'  => gmdate( 'Y-m-d H:i:s' ),
			'agent_id'        => substr( (string) $agent_id, 0, 191 ),
			'user_id'         => (int) $user_id,
			'capability'      => substr( (string) $capability, 0, 191 ),
			'write_group'     => substr( (string) $group, 0, 32 ),
			'object_type'     => substr( (string) $object_type, 0, 64 ),
			'object_id'       => isset( $input['object_id'] ) && is_scalar( $input['object_id'] ) ? substr( (string) $input['object_id'], 0, 191 ) : '',
			'revision_before' => isset( $input['expected_revision'] ) && is_scalar( $input['expected_revision'] ) ? substr( (string) $input['expected_revision'], 0, 64 ) : '',
			'idempotency_key' => isset( $input['idempotency_key'] ) && is_string( $input['idempotency_key'] ) ? substr( $input['idempotency_key'], 0, 64 ) : '',
			'input_digest'    => self::digest( $input ),
			'outcome'         => 'pending',
			'reason'          => '',
			'revision_after'  => '',
			'cloud_sync'      => 'pending',
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return string
	 */
	public static function digest( array $input ) {
		$clean = self::strip_secrets( $input );
		self::ksort_deep( $clean );
		return hash( 'sha256', (string) json_encode( $clean ) );
	}

	/**
	 * @param array<string, mixed> $a Array.
	 * @return array<string, mixed>
	 */
	private static function strip_secrets( array $a ) {
		foreach ( $a as $k => $v ) {
			if ( is_string( $k ) && preg_match( '/pass|secret|token|key|auth|cookie|card/i', $k ) ) {
				unset( $a[ $k ] );
			} elseif ( is_array( $v ) ) {
				$a[ $k ] = self::strip_secrets( $v );
			}
		}
		return $a;
	}

	/**
	 * @param array<string, mixed> $a Array.
	 * @return void
	 */
	private static function ksort_deep( array &$a ) {
		ksort( $a );
		foreach ( $a as &$v ) {
			if ( is_array( $v ) ) {
				self::ksort_deep( $v );
			}
		}
	}

	/**
	 * Create or upgrade the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::SCHEMA_VERSION && RWGC_Agent_Audit_Wpdb_Store::table_exists() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = RWGC_Agent_Audit_Wpdb_Store::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at_gmt datetime NOT NULL,
			agent_id varchar(191) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			capability varchar(191) NOT NULL DEFAULT '',
			write_group varchar(32) NOT NULL DEFAULT '',
			object_type varchar(64) NOT NULL DEFAULT '',
			object_id varchar(191) NOT NULL DEFAULT '',
			revision_before varchar(64) NOT NULL DEFAULT '',
			revision_after varchar(64) NOT NULL DEFAULT '',
			input_digest char(64) NOT NULL DEFAULT '',
			idempotency_key varchar(64) NOT NULL DEFAULT '',
			outcome varchar(16) NOT NULL DEFAULT 'pending',
			reason varchar(64) NOT NULL DEFAULT '',
			cloud_sync varchar(16) NOT NULL DEFAULT 'pending',
			PRIMARY KEY  (id),
			KEY created_outcome (created_at_gmt, outcome),
			KEY agent_created (agent_id, created_at_gmt),
			KEY cloud_sync (cloud_sync, id),
			KEY agent_idempotency (agent_id, idempotency_key)
			) {$charset};"
		);
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Reconcile rows whose close-out failed (RG102-3). Fires an action so the
	 * site owner can be alerted.
	 *
	 * @return int
	 */
	public static function reconcile() {
		$n = self::store()->mark_stale_pending( time() - 15 * 60 );
		if ( $n > 0 && function_exists( 'do_action' ) ) {
			do_action( 'reactwoo_agent_audit_unconfirmed', $n );
		}
		return $n;
	}

	/**
	 * Daily retention purge.
	 *
	 * @return int
	 */
	public static function purge() {
		return self::store()->purge_before( time() - self::RETENTION_DAYS * 86400 );
	}
}

/**
 * $wpdb store.
 */
final class RWGC_Agent_Audit_Wpdb_Store implements RWGC_Agent_Audit_Store {

	/** Lock in use: 'mysql', 'option' or ''. */
	private $lock_kind = '';

	/**
	 * Explicit formats (RG102-2): only id and user_id are integers.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return list<string>
	 */
	public static function formats( array $row ) {
		$f = array();
		foreach ( array_keys( $row ) as $k ) {
			$f[] = in_array( $k, array( 'id', 'user_id' ), true ) ? '%d' : '%s';
		}
		return $f;
	}

	/**
	 * MySQL/MariaDB GET_LOCK; where it is not supported (for example the
	 * SQLite drop-in, RG102-8) an atomic option row with a 30-second expiry.
	 *
	 * {@inheritdoc}
	 */
	public function lock() {
		global $wpdb;
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $wpdb->prefix . 'rwgc_agent_write' ) );
		if ( '1' === (string) $got ) {
			$this->lock_kind = 'mysql';
			return true;
		}
		if ( '0' === (string) $got ) {
			return false;
		}
		// Unsupported: fall back to add_option, which is an atomic INSERT.
		$name = 'rwgc_agent_write_lock';
		if ( add_option( $name, time() + 30, '', 'no' ) ) {
			$this->lock_kind = 'option';
			return true;
		}
		$until = (int) get_option( $name, 0 );
		if ( $until > 0 && $until < time() ) {
			delete_option( $name );
			if ( add_option( $name, time() + 30, '', 'no' ) ) {
				$this->lock_kind = 'option';
				return true;
			}
		}
		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function unlock() {
		global $wpdb;
		if ( 'mysql' === $this->lock_kind ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $wpdb->prefix . 'rwgc_agent_write' ) );
		} elseif ( 'option' === $this->lock_kind ) {
			delete_option( 'rwgc_agent_write_lock' );
		}
		$this->lock_kind = '';
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_by_idempotency( $agent_id, $key ) {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE agent_id = %s AND idempotency_key = %s AND outcome <> 'denied' ORDER BY id DESC LIMIT 1", (string) $agent_id, (string) $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function mark_stale_pending( $before ) {
		global $wpdb;
		$t = self::table();
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET outcome = 'unconfirmed', reason = 'audit_incomplete' WHERE outcome = 'pending' AND created_at_gmt < %s", gmdate( 'Y-m-d H:i:s', (int) $before ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return false === $n ? 0 : (int) $n;
	}

	/**
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rwgc_agent_audit';
	}

	/**
	 * @return bool
	 */
	public static function table_exists() {
		global $wpdb;
		$t = self::table();
		return $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function available() {
		global $wpdb;
		return isset( $wpdb ) && self::table_exists();
	}

	/**
	 * {@inheritdoc}
	 */
	public function begin( array $row ) {
		global $wpdb;
		$ok = $wpdb->insert( self::table(), $row, self::formats( $row ) );
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * {@inheritdoc}
	 */
	public function finish( $id, $outcome, array $fields ) {
		global $wpdb;
		$data = array(
			'outcome'        => in_array( $outcome, array( 'applied', 'failed' ), true ) ? $outcome : 'failed',
			'reason'         => substr( (string) ( $fields['reason'] ?? '' ), 0, 64 ),
			'revision_after' => substr( (string) ( $fields['revision_after'] ?? '' ), 0, 64 ),
		);
		if ( ! empty( $fields['object_id'] ) ) {
			$data['object_id'] = substr( (string) $fields['object_id'], 0, 191 );
		}
		$n = $wpdb->update( self::table(), $data, array( 'id' => (int) $id, 'outcome' => 'pending' ), self::formats( $data ), array( '%d', '%s' ) );
		return is_int( $n ) && 1 === $n;
	}

	/**
	 * R4-1: mark a write failed after the response, when something was refused
	 * or changed later in the same request.
	 *
	 * @param int    $id     Row.
	 * @param string $reason Reason.
	 * @return bool
	 */
	public function note_breach( $id, $reason ) {
		global $wpdb;
		$n = $wpdb->update( self::table(), array( 'outcome' => 'failed', 'reason' => substr( (string) $reason, 0, 64 ) ), array( 'id' => (int) $id ), array( '%s', '%s' ), array( '%d' ) );
		return is_int( $n ) && $n >= 0;
	}

	/**
	 * R3-6: record the object on a still-pending row, so it can be found even
	 * if the close-out later fails.
	 *
	 * @param int    $id        Row.
	 * @param string $object_id Object.
	 * @return bool
	 */
	public function note_object( $id, $object_id ) {
		global $wpdb;
		$n = $wpdb->update( self::table(), array( 'object_id' => substr( (string) $object_id, 0, 191 ) ), array( 'id' => (int) $id, 'outcome' => 'pending' ), array( '%s' ), array( '%d', '%s' ) );
		return is_int( $n ) && $n >= 0;
	}

	/**
	 * {@inheritdoc}
	 */
	public function deny( array $row ) {
		global $wpdb;
		$row['outcome'] = 'denied';
		return isset( $wpdb ) && false !== $wpdb->insert( self::table(), $row, self::formats( $row ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_applied_since( $since, $agent_id ) {
		global $wpdb;
		$t    = self::table();
		$from = gmdate( 'Y-m-d H:i:s', (int) $since );
		if ( null === $agent_id ) {
			$sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE created_at_gmt >= %s AND outcome IN ('pending','applied','unconfirmed')", $from ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE agent_id = %s AND created_at_gmt >= %s AND outcome IN ('pending','applied','unconfirmed')", (string) $agent_id, $from ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$n = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return null === $n ? PHP_INT_MAX : (int) $n;
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_before( $before ) {
		global $wpdb;
		$t = self::table();
		$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at_gmt < %s", gmdate( 'Y-m-d H:i:s', (int) $before ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return false === $n ? 0 : (int) $n;
	}
}

/**
 * In-memory store (tests, and a reference for the contract).
 */
final class RWGC_Agent_Audit_Memory_Store implements RWGC_Agent_Audit_Store {

	/** @var list<array<string, mixed>> */
	public $rows = array();

	/** @var bool */
	public $writable = true;

	/** @var bool */
	public $locked = false;

	/**
	 * {@inheritdoc}
	 */
	public function lock() {
		if ( $this->locked ) {
			return false;
		}
		$this->locked = true;
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function unlock() {
		$this->locked = false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_by_idempotency( $agent_id, $key ) {
		$found = null;
		foreach ( $this->rows as $r ) {
			if ( ( $r['agent_id'] ?? '' ) === $agent_id && ( $r['idempotency_key'] ?? '' ) === $key && 'denied' !== $r['outcome'] ) {
				$found = $r;
			}
		}
		return $found;
	}

	/**
	 * {@inheritdoc}
	 */
	public function mark_stale_pending( $before ) {
		$n = 0;
		foreach ( $this->rows as $i => $r ) {
			if ( 'pending' === $r['outcome'] && strtotime( $r['created_at_gmt'] . ' UTC' ) < $before ) {
				$this->rows[ $i ]['outcome'] = 'unconfirmed';
				$this->rows[ $i ]['reason']  = 'audit_incomplete';
				++$n;
			}
		}
		return $n;
	}

	/**
	 * {@inheritdoc}
	 */
	public function available() {
		return $this->writable;
	}

	/**
	 * {@inheritdoc}
	 */
	public function begin( array $row ) {
		if ( ! $this->writable ) {
			return 0;
		}
		$row['id']    = count( $this->rows ) + 1;
		$this->rows[] = $row;
		return $row['id'];
	}

	/**
	 * {@inheritdoc}
	 */
	public function finish( $id, $outcome, array $fields ) {
		foreach ( $this->rows as $i => $r ) {
			if ( $r['id'] === (int) $id && 'pending' === $r['outcome'] ) {
				$this->rows[ $i ] = array_merge( $r, array_intersect_key( $fields, array_flip( array( 'reason', 'object_id', 'revision_after' ) ) ), array( 'outcome' => $outcome ) );
				return true;
			}
		}
		return false;
	}

	/**
	 * R4-1: mark a write failed after the response.
	 *
	 * @param int    $id     Row.
	 * @param string $reason Reason.
	 * @return bool
	 */
	public function note_breach( $id, $reason ) {
		foreach ( $this->rows as $i => $r ) {
			if ( $r['id'] === (int) $id ) {
				$this->rows[ $i ]['outcome'] = 'failed';
				$this->rows[ $i ]['reason']  = (string) $reason;
				return true;
			}
		}
		return false;
	}

	/**
	 * R3-6: record the object on a still-pending row.
	 *
	 * @param int    $id        Row.
	 * @param string $object_id Object.
	 * @return bool
	 */
	public function note_object( $id, $object_id ) {
		foreach ( $this->rows as $i => $r ) {
			if ( $r['id'] === (int) $id && 'pending' === $r['outcome'] ) {
				$this->rows[ $i ]['object_id'] = (string) $object_id;
				return true;
			}
		}
		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function deny( array $row ) {
		$row['outcome'] = 'denied';
		$row['id']      = count( $this->rows ) + 1;
		$this->rows[]   = $row;
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_applied_since( $since, $agent_id ) {
		$n = 0;
		foreach ( $this->rows as $r ) {
			if ( in_array( $r['outcome'], array( 'pending', 'applied', 'unconfirmed' ), true ) && strtotime( $r['created_at_gmt'] . ' UTC' ) >= $since && ( null === $agent_id || $r['agent_id'] === $agent_id ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_before( $before ) {
		$keep       = array_values(
			array_filter(
				$this->rows,
				static function ( $r ) use ( $before ) {
					return strtotime( $r['created_at_gmt'] . ' UTC' ) >= $before;
				}
			)
		);
		$n          = count( $this->rows ) - count( $keep );
		$this->rows = $keep;
		return $n;
	}
}
