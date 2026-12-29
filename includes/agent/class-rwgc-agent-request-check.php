<?php
/**
 * RG-102 R6-1 / R6-2 / R6-3: the post-request check.
 *
 * In-process checks end when PHP runs the last shutdown function. After that,
 * destructors still run, and code with its own database connection is outside
 * $wpdb, so nothing in the agent's request can stop or see it (R6-1). A
 * crashed shutdown callback can also skip the final check (R6-3), and
 * refusals in destructors happen after it (R6-2).
 *
 * So an agent request leaves a small record: the live-set fingerprint when
 * the write settled, the writes it made, and how many refusals the hold had
 * counted. The next request on the site (checked very early, through a cheap
 * autoloaded flag) compares:
 * - the record is still "pending" (the final check never finished):
 *   final_check_incomplete;
 * - more hold refusals than the final check saw (refused in a destructor):
 *   post_request_blocked;
 * - the live set differs, for posts whose modified time is not after the
 *   agent request (a later, legitimate WordPress edit has a newer time):
 *   newly live posts go back to draft, lost ones get their status back:
 *   post_request_changed.
 * Any of these switches the groups off and marks the audit rows failed.
 *
 * Everything stays on the site (Decision 433). Code that both uses its own
 * connection and forges a later modified time is not attributed; that is the
 * job of the optional, independent Cloud audit.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post-request check.
 */
final class RWGC_Agent_Request_Check {

	/** The record (not autoloaded). */
	const OPTION = 'rwgc_agent_request_check';

	/** Autoloaded flag, so requests without a record cost nothing. */
	const FLAG = 'rwgc_agent_request_check_pending';

	/** Hold refusals, counted atomically. */
	const REFUSALS = 'rwgc_agent_hold_refusals';

	/** Seconds of clock tolerance when attributing changes. */
	const SLACK = 5;

	/** Leave a record alone this long: its request may still be finishing (destructors). */
	const MIN_AGE = 5;

	/** A "pending" record younger than this may still be running its final check. */
	const PENDING_GRACE = 60;

	/**
	 * R8-1: post meta holding the fingerprint a person's save left. Under the
	 * guarded "_rwgc_agent" prefix, so an agent request (and its shutdown
	 * callbacks and destructors, which run while holding) cannot write it
	 * through WordPress.
	 */
	const EDITOR_MARK = '_rwgc_agent_editor_change';

	/** @var array<string, mixed> Fallback storage without WordPress (tests). */
	private static $mem = array();

	/** @var bool Re-entry guard for the counter (it runs inside the query filter). */
	private static $counting = false;

	/** @var callable|null fn( int $post_id ): array<string, bool>, for tests (R8-1). */
	private static $editor_env = null;

	/**
	 * For tests: the request facts note_editor_change() reads.
	 *
	 * @param callable|null $fn fn( int $post_id ): array{active:bool, cron:bool, agent:bool, user:bool, can_edit:bool}.
	 * @return void
	 */
	public static function set_editor_env( $fn ) {
		self::$editor_env = is_callable( $fn ) ? $fn : null;
	}

	/**
	 * The facts about this request that decide whether a save is a person's.
	 *
	 * @param int $post_id Post.
	 * @return array{active:bool, cron:bool, agent:bool, user:bool, can_edit:bool}
	 */
	private static function editor_env( $post_id ) {
		if ( null !== self::$editor_env ) {
			return (array) call_user_func( self::$editor_env, (int) $post_id ) + array( 'active' => false, 'cron' => false, 'agent' => false, 'user' => false, 'can_edit' => false );
		}
		$wp   = function_exists( 'get_option' );
		$user = $wp && function_exists( 'get_current_user_id' ) && (int) get_current_user_id() > 0;
		return array(
			'active'   => $wp && ( (bool) get_option( RWGC_Agent_Write_Policy::OPTION_ENABLED, false ) || (bool) get_option( self::FLAG, 0 ) ),
			'cron'     => function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
			'agent'    => '' !== RWGC_Agent_Writes::agent_id(),
			'user'     => $user,
			'can_edit' => $user && function_exists( 'current_user_can' ) && current_user_can( 'edit_post', (int) $post_id ),
		);
	}

	/**
	 * Save the record for this request.
	 *
	 * @param array<string, mixed> $rec at, sum, ids, writes, state, refusals_seen.
	 * @return void
	 */
	public static function put( array $rec ) {
		$old = self::get();
		if ( is_array( $old ) && (string) ( $old['request'] ?? '' ) === (string) ( $rec['request'] ?? '-' ) ) {
			// The runner passes every write of this request; keep the earliest time.
			$rec['at'] = min( (int) $old['at'], (int) $rec['at'] );
			if ( isset( $old['carried'] ) ) {
				$rec['carried'] = $old['carried'];
			}
		} elseif ( is_array( $old ) ) {
			// R7-1 / R7-5: a record from another agent request is still unverified
			// (the next request's check was deferred, or no request came). Never
			// replace it: carry its baseline, writes, pending state and refusal
			// count forward, so its destructors are still judged against the live
			// set from before them. Agent writes only change drafts, so the old
			// baseline stays valid for this request too.
			$rec['carried'] = self::carry( $old );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $rec, false );
			update_option( self::FLAG, 1, true );
			return;
		}
		self::$mem[ self::OPTION ] = $rec;
	}

	/**
	 * Everything an unverified record must keep when another request's
	 * record takes its place (R7-1 / R7-5).
	 *
	 * @param array<string, mixed> $old Unverified record.
	 * @return array<string, mixed>
	 */
	private static function carry( array $old ) {
		$prev    = isset( $old['carried'] ) && is_array( $old['carried'] ) ? $old['carried'] : null;
		$pending = null === $prev ? array() : (array) ( $prev['pending'] ?? array() );
		if ( 'pending' === ( $old['state'] ?? '' ) ) {
			$pending[ (string) ( $old['request'] ?? '' ) ] = (int) ( $old['at'] ?? 0 );
		}
		$seen = (int) ( $old['refusals_seen'] ?? 0 );

		return array(
			// The baseline: the oldest unverified request's view of the live set.
			'sum'           => null === $prev ? (string) ( $old['sum'] ?? '' ) : (string) ( $prev['sum'] ?? '' ),
			'ids'           => null === $prev ? (array) ( $old['ids'] ?? array() ) : (array) ( $prev['ids'] ?? array() ),
			'has_baseline'  => null === $prev ? isset( $old['sum'], $old['ids'] ) : ! empty( $prev['has_baseline'] ),
			'at'            => null === $prev ? (int) ( $old['at'] ?? 0 ) : min( (int) $prev['at'], (int) ( $old['at'] ?? 0 ) ),
			'windows'       => array_values( array_merge( null === $prev ? array() : (array) ( $prev['windows'] ?? array() ), array( (int) ( $old['at'] ?? 0 ) ) ) ),
			'writes'        => array_values( array_merge( null === $prev ? array() : (array) ( $prev['writes'] ?? array() ), (array) ( $old['writes'] ?? array() ) ) ),
			'pending'       => $pending,
			'refusals_seen' => null === $prev ? $seen : min( $seen, (int) ( $prev['refusals_seen'] ?? $seen ) ),
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get() {
		$r = function_exists( 'get_option' ) ? get_option( self::OPTION, null ) : ( self::$mem[ self::OPTION ] ?? null );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * Update fields of the record. With a request id, only that request's own
	 * record is changed; a carried request whose final check now finished only
	 * drops out of the pending list (its baseline and refusal count stay).
	 *
	 * @param array<string, mixed> $fields  Fields.
	 * @param string|null          $request Request id.
	 * @return void
	 */
	public static function update( array $fields, $request = null ) {
		$r = self::get();
		if ( null === $r ) {
			return;
		}
		if ( null !== $request && (string) ( $r['request'] ?? '' ) !== (string) $request ) {
			if ( ! isset( $r['carried']['pending'][ (string) $request ] ) || ! in_array( $fields['state'] ?? '', array( 'final_ok', 'final_breach' ), true ) ) {
				return;
			}
			unset( $r['carried']['pending'][ (string) $request ] );
		} else {
			$r = array_merge( $r, $fields );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $r, false );
			return;
		}
		self::$mem[ self::OPTION ] = $r;
	}

	/**
	 * @return void
	 */
	public static function clear() {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::OPTION );
			delete_option( self::FLAG );
			delete_option( self::REFUSALS );
			return;
		}
		self::$mem = array();
	}

	/**
	 * Count a refusal made while holding (R6-2). One atomic statement, so it
	 * also works from a destructor while $wpdb is still alive.
	 *
	 * @return void
	 */
	public static function bump_refusals() {
		if ( self::$counting ) {
			return;
		}
		self::$counting = true;
		try {
			global $wpdb;
			if ( is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core options table.
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1", self::REFUSALS ) );
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( self::REFUSALS, 'options' );
				}
			} else {
				self::$mem[ self::REFUSALS ] = (int) ( self::$mem[ self::REFUSALS ] ?? 0 ) + 1;
			}
		} finally {
			self::$counting = false;
		}
	}

	/**
	 * @return int
	 */
	public static function refusals() {
		global $wpdb;
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core options table, read past the cache.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::REFUSALS ) );
		}
		return (int) ( self::$mem[ self::REFUSALS ] ?? 0 );
	}

	/**
	 * R8-1 (wp_after_insert_post): a person saved a post in their own request.
	 * Leave its fingerprint so the post-request check does not take this
	 * change for a late agent change. Only for a logged-in user with edit
	 * rights on the post, in a request that is not an agent request (no
	 * agent write or hold in this process, no application password), and
	 * not from cron. Only while agent writes are on or a record is waiting.
	 *
	 * @param int $post_id Post.
	 * @return void
	 */
	public static function note_editor_change( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}
		if ( RWGC_Agent_Write_Guard::held() || '' !== RWGC_Agent_Write_Guard::phase() ) {
			return; // An agent request, including its shutdown and destructors.
		}
		$env = self::editor_env( $post_id );
		if ( ! $env['active'] || $env['cron'] || $env['agent'] || ! $env['user'] || ! $env['can_edit'] ) {
			return;
		}
		$port = RWGC_Agent_Draft_Store::port();
		if ( ! $port instanceof RWGC_Agent_Editor_Port ) {
			return;
		}
		$fp = $port->fingerprint( $post_id );
		if ( '' !== $fp ) {
			$port->set_editor_mark( $post_id, $fp );
		}
	}

	/**
	 * R8-1: the post's last change was a person's save (the mark still
	 * matches the post as it is now). Any later change, by any path, changes
	 * the fingerprint and the mark no longer excuses it.
	 *
	 * @param object $port Port.
	 * @param int    $id   Post.
	 * @return bool
	 */
	private static function editor_owned( $port, $id ) {
		if ( ! $port instanceof RWGC_Agent_Editor_Port ) {
			return false;
		}
		$mark = $port->editor_mark( (int) $id );
		$fp   = $port->fingerprint( (int) $id );
		return '' !== $mark && '' !== $fp && hash_equals( $mark, $fp );
	}

	/**
	 * init: run the check when a record is waiting.
	 *
	 * @return void
	 */
	public static function verify_if_pending() {
		if ( function_exists( 'get_option' ) && ! get_option( self::FLAG, 0 ) ) {
			return;
		}
		if ( '' !== RWGC_Agent_Write_Guard::phase() ) {
			return; // Never inside an agent write.
		}
		self::verify();
	}

	/**
	 * Compare the site with the record left by the last agent request.
	 *
	 * @param RWGC_Agent_Audit_Store|null $store Audit store (default: Core's).
	 * @param int|null                    $now   Time (tests).
	 * @return array{state:string, reasons:list<string>, reverted:list<int>}
	 */
	public static function verify( $store = null, $now = null ) {
		if ( null === self::get() ) {
			return array( 'state' => 'none', 'reasons' => array(), 'reverted' => array() );
		}
		// R8-3: judge and clear the record under the same lock agent requests
		// hold while they write it, so a concurrent agent request's record is
		// never cleared unseen.
		$lock = null !== $store ? $store : ( class_exists( 'RWGC_Agent_Audit', false ) && function_exists( 'get_option' ) ? RWGC_Agent_Audit::store() : null );
		if ( is_object( $lock ) && method_exists( $lock, 'lock' ) ) {
			if ( ! $lock->lock() ) {
				return array( 'state' => 'deferred', 'reasons' => array(), 'reverted' => array() );
			}
			try {
				return self::evaluate( $store, $now );
			} finally {
				$lock->unlock();
			}
		}
		return self::evaluate( $store, $now );
	}

	/**
	 * The check itself (under the lock).
	 *
	 * @param RWGC_Agent_Audit_Store|null $store Audit store.
	 * @param int|null                    $now   Time.
	 * @return array{state:string, reasons:list<string>, reverted:list<int>}
	 */
	private static function evaluate( $store, $now ) {
		$rec = self::get();
		if ( null === $rec ) {
			return array( 'state' => 'none', 'reasons' => array(), 'reverted' => array() );
		}
		$now     = null === $now ? time() : (int) $now;
		$age     = $now - (int) ( $rec['at'] ?? 0 );
		$carried = isset( $rec['carried'] ) && is_array( $rec['carried'] ) ? $rec['carried'] : null;
		if ( $age < self::MIN_AGE || ( 'pending' === ( $rec['state'] ?? '' ) && $age < self::PENDING_GRACE ) ) {
			// The agent's own request may still be finishing (concurrent traffic).
			return array( 'state' => 'deferred', 'reasons' => array(), 'reverted' => array() );
		}
		$incomplete = 'pending' === ( $rec['state'] ?? '' );
		foreach ( null === $carried ? array() : (array) ( $carried['pending'] ?? array() ) as $at ) {
			if ( $now - (int) $at < self::PENDING_GRACE ) {
				return array( 'state' => 'deferred', 'reasons' => array(), 'reverted' => array() ); // R7-5: still in its grace.
			}
			$incomplete = true;
		}
		$reasons  = array();
		$reverted = array();
		if ( $incomplete ) {
			$reasons[] = 'final_check_incomplete';
		}
		$seen = (int) ( $rec['refusals_seen'] ?? 0 );
		if ( null !== $carried ) {
			$seen = min( $seen, (int) ( $carried['refusals_seen'] ?? $seen ) );
		}
		if ( self::refusals() > $seen ) {
			$reasons[] = 'post_request_blocked';
		}
		// The baseline is the oldest unverified request's (R7-1).
		$base = null !== $carried
			? ( ! empty( $carried['has_baseline'] ) ? array( 'sum' => $carried['sum'], 'ids' => (array) $carried['ids'] ) : null )
			: ( isset( $rec['sum'], $rec['ids'] ) ? array( 'sum' => $rec['sum'], 'ids' => (array) $rec['ids'] ) : null );
		// A change belongs to the agent requests when its modified time is not
		// after the first of them, or falls inside any of their windows.
		$first   = null !== $carried ? min( (int) $carried['at'], (int) ( $rec['at'] ?? 0 ) ) : (int) ( $rec['at'] ?? 0 );
		$windows = array_merge( null !== $carried ? array_map( 'intval', (array) ( $carried['windows'] ?? array() ) ) : array(), array( (int) ( $rec['at'] ?? 0 ) ) );
		$port    = RWGC_Agent_Draft_Store::port();
		if ( $port instanceof RWGC_Agent_Live_Port && null !== $base ) {
			$rec['sum'] = $base['sum'];
			$rec['ids'] = $base['ids'];
			$now        = $port->live_snapshot();
			if ( $now['sum'] !== $rec['sum'] ) {
				$ours     = static function ( $id ) use ( $port, $first, $windows ) {
					$p = $port->get( (int) $id );
					if ( null === $p ) {
						return true; // Gone: attributable, nothing later explains it.
					}
					if ( self::editor_owned( $port, (int) $id ) ) {
						return false; // R8-1: a person saved it last, in their own request.
					}
					$t = strtotime( (string) $p['modified'] . ' UTC' );
					if ( false === $t || $t <= $first + self::SLACK ) {
						return true;
					}
					foreach ( $windows as $w ) {
						if ( $t >= $w - self::SLACK && $t <= $w + self::SLACK ) {
							return true;
						}
					}
					return false;
				};
				$changed  = false;
				foreach ( $now['ids'] as $id => $fp ) {
					if ( ! isset( $rec['ids'][ $id ] ) && $ours( $id ) ) {
						$port->force_draft( (int) $id );
						$reverted[] = (int) $id;
						$changed    = true;
					} elseif ( isset( $rec['ids'][ $id ] ) && $rec['ids'][ $id ] !== $fp && $ours( $id ) ) {
						$changed = true; // Altered; content can't be restored (hashes only).
					}
				}
				foreach ( (array) $rec['ids'] as $id => $fp ) {
					if ( ! isset( $now['ids'][ $id ] ) && $ours( $id ) ) {
						if ( null !== $port->get( (int) $id ) ) {
							$port->restore_status( (int) $id, (string) strtok( (string) $fp, '|' ) );
							$reverted[] = (int) $id;
						}
						$changed = true;
					}
				}
				if ( $changed ) {
					$reasons[] = 'post_request_changed';
				}
			}
		}
		if ( array() !== $reasons ) {
			$writes = array_merge( null !== $carried ? (array) ( $carried['writes'] ?? array() ) : array(), (array) ( $rec['writes'] ?? array() ) );
			RWGC_Agent_Writes::breach_after_request( $writes, $reasons[0], $store );
		}
		self::clear();
		return array( 'state' => array() === $reasons ? 'clean' : 'breach', 'reasons' => $reasons, 'reverted' => $reverted );
	}
}
