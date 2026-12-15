<?php
/**
 * Atomic, site-local storage for review invitations.
 *
 * @package ReactWooGeoCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rwgc-review-policy.php';

/**
 * Site and per-admin state share one non-autoloaded options row so recording
 * an impression is indivisible across competing requests. Only internal
 * WordPress user IDs and policy state are stored; no content or visitor data.
 *
 * The caller must gate all access to appropriate authenticated admin requests.
 */
final class RWGC_Review_Store {
	const OPTION = 'rwgc_review_state_v1';
	const MAX_USERS = 128;
	const MAX_BYTES = 65536;
	const MAX_RETRIES = 3;

	private $read;
	private $compare_exchange;

	/**
	 * @param callable $read Returns raw JSON string, null for absent row, false on error.
	 * @param callable $compare_exchange Receives expected raw value and new JSON; true only if committed.
	 */
	public function __construct( callable $read, callable $compare_exchange ) {
		$this->read = $read;
		$this->compare_exchange = $compare_exchange;
	}

	/**
	 * Use the current blog's options table, never the network options table.
	 * Uncached reads and a byte-exact conditional update are necessary for
	 * concurrency; get_option/update_option alone cannot provide atomic CAS.
	 */
	public static function for_current_site(): self {
		global $wpdb;
		$table = $wpdb->options;
		$read = static function () use ( $wpdb, $table ) {
			if ( $table !== $wpdb->options ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress-owned table name; uncached CAS read.
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", self::OPTION ) );
			return '' !== $wpdb->last_error ? false : $raw;
		};
		$exchange = static function ( $old, string $new ) use ( $wpdb, $table ): bool {
			// A store instance must not be reused across switch_to_blog().
			if ( $table !== $wpdb->options ) {
				return false;
			}
			if ( null === $old ) {
				// INSERT IGNORE never overwrites an existing row on a concurrent first visit.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic initialization.
				$changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION, $new ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Exact compare-and-swap, including case and whitespace.
				$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s", $new, self::OPTION, $old ) );
			}
			if ( 1 !== $changed ) {
				return false;
			}
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return true;
		};
		return new self( $read, $exchange );
	}

	/**
	 * Initialize only absent storage. Existing dates and permanent decisions
	 * survive reactivation and upgrades; unknown state is never overwritten.
	 */
	public function initialize( int $now ): bool {
		return true === $this->mutate( $now, static function ( array $state ): array {
			return array( $state, true );
		} );
	}

	/** Whether the initialized state still lacks qualifying usage evidence. */
	public function needs_evidence( int $now ): bool {
		return true === $this->mutate( $now, static function ( array $state ): array {
			return array( $state, 0 === $state['site']['first_use_at'] );
		} );
	}

	/** Call only after verifying an actual qualifying published use. */
	public function mark_first_use( int $now ): bool {
		return true === $this->mutate( $now, static function ( array $state ) use ( $now ): array {
			$state['site'] = RWGC_Review_Policy::mark_first_use( $state['site'], $now );
			return array( $state, ! empty( $state['site']['first_use_at'] ) );
		} );
	}

	/**
	 * Claim an impression; render the card only if this returns a timestamp.
	 * The caller supplies the authenticated current user ID, never request data.
	 */
	public function claim( int $user_id, int $now, bool $allowed_screen ): ?int {
		if ( $user_id <= 0 || ! $allowed_screen ) {
			return null;
		}
		$key = 'u' . $user_id;
		$result = $this->mutate( $now, static function ( array $state ) use ( $key, $now ): array {
			if ( ! isset( $state['users'][ $key ] ) && count( $state['users'] ) >= self::MAX_USERS ) {
				// Do not evict dismissed users and risk prompting them again.
				return array( $state, null );
			}
			$user = $state['users'][ $key ] ?? RWGC_Review_Policy::initial_user();
			$next = RWGC_Review_Policy::record_prompt( $state['site'], $user, $now, true );
			if ( null === $next ) {
				return array( $state, null );
			}
			$state['site'] = $next['site'];
			$state['users'][ $key ] = $next['user'];
			return array( $state, $now );
		} );
		return is_int( $result ) ? $result : null;
	}

	/**
	 * Caller must validate POST, nonce, site identity and capability first.
	 * Duplicate or stale responses are harmless and return false.
	 */
	public function respond( int $user_id, string $action, int $prompt_at, int $now ): bool {
		if ( $user_id <= 0 || ! in_array( $action, array( 'review', 'snooze', 'dismiss' ), true ) ) {
			return false;
		}
		$key = 'u' . $user_id;
		return true === $this->mutate( $now, static function ( array $state ) use ( $key, $action, $prompt_at, $now ): array {
			if ( ! isset( $state['users'][ $key ] ) ) {
				return array( $state, false );
			}
			$old = $state['users'][ $key ];
			$new = RWGC_Review_Policy::respond( $old, $action, $prompt_at, $now );
			$state['users'][ $key ] = $new;
			return array( $state, $old !== $new );
		} );
	}

	/**
	 * Read, apply policy and compare-and-swap; retry using the latest state.
	 * A failed write is never interpreted as a successful impression.
	 *
	 * @return mixed Policy result or null on storage failure.
	 */
	private function mutate( int $now, callable $change ) {
		if ( $now <= 0 ) {
			return null;
		}
		for ( $i = 0; $i < self::MAX_RETRIES; ++$i ) {
			$raw = ( $this->read )();
			if ( null === $raw ) {
				$state = array( 'site' => RWGC_Review_Policy::initial_site( $now ), 'users' => array() );
			} elseif ( is_string( $raw ) && strlen( $raw ) <= self::MAX_BYTES ) {
				$state = json_decode( $raw, true, 8 );
			} else {
				return null;
			}
			if ( ! is_array( $state ) || ! is_array( $state['site'] ?? null ) || ! is_array( $state['users'] ?? null )
				|| count( $state['users'] ) > self::MAX_USERS || ! RWGC_Review_Policy::valid_site( $state['site'], $now ) ) {
				return null;
			}
			foreach ( $state['users'] as $key => $user ) {
				if ( ! is_string( $key ) || ! preg_match( '/^u[1-9][0-9]*$/D', $key ) || ! is_array( $user ) || ! RWGC_Review_Policy::valid_user( $user, $now ) ) {
					return null;
				}
			}
			list( $next, $result ) = $change( $state );
			if ( null !== $raw && $state === $next ) {
				return $result;
			}
			$json = json_encode( $next );
			if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
				return null;
			}
			if ( ( $this->compare_exchange )( $raw, $json ) ) {
				return $result;
			}
		}
		return null;
	}
}
