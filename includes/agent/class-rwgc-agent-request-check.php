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

	/** @var array<string, mixed> Fallback storage without WordPress (tests). */
	private static $mem = array();

	/** @var bool Re-entry guard for the counter (it runs inside the query filter). */
	private static $counting = false;

	/**
	 * Save the record for this request.
	 *
	 * @param array<string, mixed> $rec at, sum, ids, writes, state, refusals_seen.
	 * @return void
	 */
	public static function put( array $rec ) {
		$old = self::get();
		// The runner passes every write of this request; keep the earliest time.
		if ( is_array( $old ) && (string) ( $old['request'] ?? '' ) === (string) ( $rec['request'] ?? '-' ) ) {
			$rec['at'] = min( (int) $old['at'], (int) $rec['at'] );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $rec, false );
			update_option( self::FLAG, 1, true );
			return;
		}
		self::$mem[ self::OPTION ] = $rec;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get() {
		$r = function_exists( 'get_option' ) ? get_option( self::OPTION, null ) : ( self::$mem[ self::OPTION ] ?? null );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * Update fields of the record.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @return void
	 */
	public static function update( array $fields ) {
		$r = self::get();
		if ( null === $r ) {
			return;
		}
		$r = array_merge( $r, $fields );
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
		$rec = self::get();
		if ( null === $rec ) {
			return array( 'state' => 'none', 'reasons' => array(), 'reverted' => array() );
		}
		$now = null === $now ? time() : (int) $now;
		$age = $now - (int) ( $rec['at'] ?? 0 );
		if ( $age < self::MIN_AGE || ( 'pending' === ( $rec['state'] ?? '' ) && $age < self::PENDING_GRACE ) ) {
			// The agent's own request may still be finishing (concurrent traffic).
			return array( 'state' => 'deferred', 'reasons' => array(), 'reverted' => array() );
		}
		$reasons  = array();
		$reverted = array();
		if ( 'pending' === ( $rec['state'] ?? '' ) ) {
			$reasons[] = 'final_check_incomplete';
		}
		if ( self::refusals() > (int) ( $rec['refusals_seen'] ?? 0 ) ) {
			$reasons[] = 'post_request_blocked';
		}
		$port = RWGC_Agent_Draft_Store::port();
		if ( $port instanceof RWGC_Agent_Live_Port && isset( $rec['sum'], $rec['ids'] ) ) {
			$now = $port->live_snapshot();
			if ( $now['sum'] !== $rec['sum'] ) {
				$cut      = (int) $rec['at'] + self::SLACK;
				$ours     = static function ( $id ) use ( $port, $cut ) {
					$p = $port->get( (int) $id );
					if ( null === $p ) {
						return true; // Gone: attributable, nothing later explains it.
					}
					$t = strtotime( (string) $p['modified'] . ' UTC' );
					return false === $t || $t <= $cut;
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
			RWGC_Agent_Writes::breach_after_request( (array) ( $rec['writes'] ?? array() ), $reasons[0], $store );
		}
		self::clear();
		return array( 'state' => array() === $reasons ? 'clean' : 'breach', 'reasons' => $reasons, 'reverted' => $reverted );
	}
}
