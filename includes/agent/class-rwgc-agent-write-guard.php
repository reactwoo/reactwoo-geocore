<?php
/**
 * RG-102 (R2-1, R2-2, R2-3, R3-1, R3-2, R3-3): stops publication and live-post
 * mutation *before* the state changes, whatever code path is used, while an
 * agent write runs.
 *
 * Layers, all active only during an agent write phase:
 *
 * 1. SQL lexer. Executable comments (MySQL /*! ... and MariaDB /*M! ...) are refused
 *    rather than stripped. `--` is a comment only when MySQL would treat it as
 *    one (whitespace after the second dash). SET/WHERE are split at depth 0.
 *
 * 2. Database. Every SQL statement sent through $wpdb passes the `query`
 *    filter. During `prepare` every statement that is not a read is refused.
 *    During `apply` any statement that could leave a post live, delete a post,
 *    or mutate a live post (content, status, meta) is refused. Unbounded
 *    posts-table writes, JOINs, derived tables and subqueries are refused.
 *
 * 3. Hooks. A transition of a live post, or a transition to a live status,
 *    throws from the earliest listener. `prepare()` may not change `$wp_filter`.
 *    After the write window the SQL guard stays armed until shutdown so a
 *    deferred callback cannot publish once `apply` has returned.
 *
 * Every refusal is recorded; the runner treats any as a contract breach.
 * Code that opens its own database connection bypasses $wpdb and is outside
 * this guard; only reviewed first-party code may register capabilities.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown to stop a publication in progress.
 */
final class RWGC_Agent_Publish_Prevented extends RuntimeException {
}

/**
 * Write guard.
 */
final class RWGC_Agent_Write_Guard {

	/** Statuses that make a post visible or scheduled. */
	const LIVE = array( 'publish', 'future', 'private' );

	/** Literal statuses Core's own draft write may store. */
	const SAFE = array( 'draft', 'auto-draft', 'inherit', 'pending', 'trash' );

	/** @var string '' | 'prepare' | 'apply' | 'hold' */
	private static $phase = '';

	/** @var list<string> Why statements or transitions were refused. */
	private static $blocked = array();

	/** @var array<int, true> Posts seen in a transition during the phase. */
	private static $seen = array();

	/** @var string|null Posts table, for tests. */
	private static $table = null;

	/** @var string|null Postmeta table, for tests. */
	private static $meta_table = null;

	/** @var array<int, true> Live post ids snapshotted for this phase. */
	private static $live = array();

	/** @var string Hook fingerprint at the start of prepare. */
	private static $hooks = '';

	/** @var string Shutdown-hook fingerprint at the start of a phase. */
	private static $shutdown = '';

	/** @var bool Whether the shutdown hold has been armed this request. */
	private static $hold_armed = false;

	/**
	 * @param string             $phase 'prepare' or 'apply'.
	 * @param array<int, mixed>  $live  Live snapshot (ids as keys) or list of ids.
	 * @return void
	 */
	public static function begin( $phase, array $live = array() ) {
		self::$phase   = in_array( $phase, array( 'prepare', 'apply' ), true ) ? $phase : 'prepare';
		self::$blocked = array();
		self::$seen    = array();
		self::$live     = self::live_ids( $live );
		self::$hooks    = 'prepare' === self::$phase ? self::hook_fingerprint() : self::$hooks;
		self::$shutdown = self::shutdown_fingerprint();
	}

	/**
	 * Leave the prepare/apply window. Publication SQL stays refused until
	 * shutdown when WordPress hooks exist, so a deferred callback cannot
	 * publish after the runner returns.
	 *
	 * @return void
	 */
	public static function end() {
		if ( self::$hold_armed || ( function_exists( 'add_action' ) && function_exists( 'did_action' ) ) ) {
			self::arm_hold();
			return;
		}
		self::$phase = '';
		self::$live  = array();
	}

	/**
	 * Keep refusing publication SQL until shutdown.
	 *
	 * @return void
	 */
	public static function arm_hold() {
		self::$phase      = 'hold';
		self::$hold_armed = true;
		if ( function_exists( 'add_action' ) && ( ! function_exists( 'has_action' ) || false === has_action( 'shutdown', array( __CLASS__, 'release_hold' ) ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'release_hold' ), PHP_INT_MAX );
		}
	}

	/**
	 * Drop the hold after deferred work has run (or been refused).
	 *
	 * @return void
	 */
	public static function release_hold() {
		if ( 'hold' === self::$phase ) {
			self::$phase = '';
			self::$live  = array();
		}
		self::$hold_armed = false;
	}

	/**
	 * Tests: drop every phase, including a hold.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$phase      = '';
		self::$blocked    = array();
		self::$seen       = array();
		self::$live       = array();
		self::$hooks      = '';
		self::$hold_armed = false;
	}

	/**
	 * @return string
	 */
	public static function phase() {
		return self::$phase;
	}

	/**
	 * @return list<string>
	 */
	public static function blocked() {
		return self::$blocked;
	}

	/**
	 * Record a refusal from outside the SQL filter (live-post save, hook drift).
	 *
	 * @param string $why Reason.
	 * @return void
	 */
	public static function note( $why ) {
		self::$blocked[] = (string) $why;
	}

	/**
	 * Posts that went through a status transition during the phase (includes
	 * a newly created post whose id the caller never got back).
	 *
	 * @return list<int>
	 */
	public static function seen() {
		return array_keys( self::$seen );
	}

	/**
	 * Whether prepare() added or removed hooks.
	 *
	 * @return bool
	 */
	public static function hooks_changed() {
		return self::hook_fingerprint() !== self::$hooks;
	}

	/**
	 * Whether a shutdown callback was added or removed during the phase.
	 *
	 * @return bool
	 */
	public static function shutdown_changed() {
		return self::shutdown_fingerprint() !== self::$shutdown;
	}

	/**
	 * Whether this guard is still registered on `query`.
	 *
	 * @return bool
	 */
	public static function query_guard_intact() {
		if ( function_exists( 'has_filter' ) ) {
			return false !== has_filter( 'query', array( __CLASS__, 'filter_query' ) );
		}
		if ( ! isset( $GLOBALS['wp_filter'] ) || ! is_array( $GLOBALS['wp_filter'] ) ) {
			return true;
		}
		if ( ! isset( $GLOBALS['wp_filter']['query'] ) ) {
			return false;
		}
		return false !== strpos( self::callback_fingerprint( $GLOBALS['wp_filter']['query'] ), 'RWGC_Agent_Write_Guard::filter_query' );
	}

	/**
	 * For tests.
	 *
	 * @param string|null $table Posts table name.
	 * @return void
	 */
	public static function set_posts_table( $table ) {
		self::$table = null === $table ? null : (string) $table;
	}

	/**
	 * For tests.
	 *
	 * @param string|null $table Postmeta table name.
	 * @return void
	 */
	public static function set_postmeta_table( $table ) {
		self::$meta_table = null === $table ? null : (string) $table;
	}

	/**
	 * `query` filter. Returns '' to refuse a statement ($wpdb then returns
	 * false without touching the database).
	 *
	 * @param string $sql SQL.
	 * @return string
	 */
	public static function filter_query( $sql ) {
		if ( '' === self::$phase || ! is_string( $sql ) ) {
			return $sql;
		}
		$phase = 'hold' === self::$phase ? 'apply' : self::$phase;
		$why   = self::refusal( $sql, $phase, self::posts_table(), array_keys( self::$live ), self::postmeta_table() );
		if ( null === $why ) {
			return $sql;
		}
		self::$blocked[] = $why;
		return '';
	}

	/**
	 * Earliest `transition_post_status` listener.
	 *
	 * @param string $new  New status.
	 * @param string $old  Old status.
	 * @param mixed  $post Post.
	 * @return void
	 * @throws RWGC_Agent_Publish_Prevented When a post would become live or a live post would change.
	 */
	public static function on_transition( $new, $old, $post ) {
		if ( '' === self::$phase ) {
			return;
		}
		$id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		if ( $id > 0 ) {
			self::$seen[ $id ] = true;
		}
		$new = (string) $new;
		$old = (string) $old;
		if ( in_array( $new, self::LIVE, true ) && $new !== $old ) {
			self::$blocked[] = 'transition_' . $new;
			throw new RWGC_Agent_Publish_Prevented( 'Publication is not allowed during an agent write.' );
		}
		if ( in_array( $old, self::LIVE, true ) && $new !== $old ) {
			self::$blocked[] = 'live_transition';
			throw new RWGC_Agent_Publish_Prevented( 'A live item cannot be changed during an agent write.' );
		}
	}

	/**
	 * Why a statement must be refused in a phase, or null to allow it.
	 *
	 * @param string     $sql        SQL.
	 * @param string     $phase      'prepare' or 'apply'.
	 * @param string     $posts      Posts table.
	 * @param list<int>  $live_ids   Live post ids (apply).
	 * @param string     $postmeta   Postmeta table.
	 * @return string|null
	 */
	public static function refusal( $sql, $phase, $posts, $live_ids = array(), $postmeta = '' ) {
		if ( self::has_executable_comment( (string) $sql ) ) {
			return 'executable_comment';
		}
		$parsed = self::skeleton( (string) $sql );
		if ( null === $parsed ) {
			return 'unparseable';
		}
		list( $sk, $lits ) = $parsed;
		$verb              = preg_match( '/^\s*\(?\s*([a-z]+)/', $sk, $m ) ? $m[1] : '';

		if ( in_array( $verb, array( 'select', 'show', 'describe', 'desc', 'explain' ), true ) ) {
			return ( false !== strpos( $sk, ' into outfile' ) || false !== strpos( $sk, ' into dumpfile' ) ) ? 'read_' . $verb . '_into' : null;
		}
		if ( 'prepare' === $phase ) {
			return 'write_during_prepare';
		}
		if ( in_array( $verb, array( 'start', 'begin', 'commit', 'rollback', 'savepoint', 'release' ), true ) ) {
			return null;
		}
		if ( ! in_array( $verb, array( 'insert', 'update', 'delete', 'replace' ), true ) ) {
			return 'unchecked_' . ( '' === $verb ? 'statement' : $verb );
		}

		$posts    = strtolower( trim( (string) $posts, '`' ) );
		$postmeta = strtolower( trim( (string) $postmeta, '`' ) );
		if ( '' === $postmeta && '' !== $posts ) {
			$postmeta = (string) preg_replace( '/posts$/', 'postmeta', $posts );
		}
		$live_ids = array_map( 'intval', (array) $live_ids );

		if ( '' !== $postmeta && self::mentions_table( $sk, $postmeta ) ) {
			$why = self::refuse_live_meta( $verb, $sk, $lits, $live_ids );
			if ( null !== $why ) {
				return $why;
			}
		}

		if ( '' === $posts || ! self::mentions_table( $sk, $posts ) ) {
			return null;
		}
		if ( 'delete' === $verb ) {
			return 'posts_delete';
		}
		if ( 'update' === $verb ) {
			return self::refuse_posts_update( $sk, $lits, $posts, $live_ids );
		}
		// INSERT / REPLACE into a statement mentioning the posts table.
		if ( preg_match( '/\bselect\b|\bon duplicate key\b/', $sk ) ) {
			return 'posts_insert_unchecked';
		}
		if ( preg_match( '/^\s*(insert|replace)\s+(?:ignore\s+)?(?:into\s+)?\S+\s+set\s+(.*)$/s', $sk, $s ) ) {
			if ( ! preg_match_all( '/post_status\s*=\s*([^\s,]+)/', $s[2], $mm ) ) {
				return 'posts_insert_default_status';
			}
			foreach ( $mm[1] as $value ) {
				if ( ! self::safe_literal( $value, $lits ) ) {
					return 'posts_insert_status';
				}
			}
			return null;
		}
		if ( ! preg_match( '/^\s*(?:insert|replace)\s+(?:ignore\s+)?(?:into\s+)?\S+\s*\(([^()]*)\)\s*values?\s*(.*)$/s', $sk, $s ) ) {
			return 'posts_insert_unchecked';
		}
		$cols = array_map( 'trim', explode( ',', $s[1] ) );
		$at   = array_search( 'post_status', $cols, true );
		if ( false === $at ) {
			return 'posts_insert_default_status';
		}
		if ( ! preg_match_all( '/\(([^()]*)\)/', $s[2], $rows ) || '' !== trim( preg_replace( '/\(([^()]*)\)|,/', '', $s[2] ) ) ) {
			return 'posts_insert_unchecked';
		}
		foreach ( $rows[1] as $row ) {
			$vals = array_map( 'trim', explode( ',', $row ) );
			if ( count( $vals ) !== count( $cols ) || ! self::safe_literal( $vals[ $at ], $lits ) ) {
				return 'posts_insert_status';
			}
		}
		return null;
	}

	/**
	 * Whether a skeleton value is a quoted literal with a non-live status.
	 *
	 * @param string             $value Skeleton token.
	 * @param array<int, string> $lits  Literals.
	 * @return bool
	 */
	private static function safe_literal( $value, array $lits ) {
		if ( ! preg_match( '/^\?(\d+)$/', trim( $value ), $m ) || ! isset( $lits[ (int) $m[1] ] ) ) {
			return false;
		}
		return in_array( strtolower( $lits[ (int) $m[1] ] ), self::SAFE, true );
	}

	/**
	 * Lower-cased statement with every string literal replaced by ?N,
	 * identifier quotes and ordinary comments removed. Null when it cannot
	 * be read safely (unterminated quote or comment, executable comment).
	 *
	 * @param string $sql SQL.
	 * @return array{0:string, 1:array<int, string>}|null
	 */
	public static function skeleton( $sql ) {
		if ( self::has_executable_comment( (string) $sql ) ) {
			return null;
		}
		$out  = '';
		$lits = array();
		$len  = strlen( $sql );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $sql[ $i ];
			if ( "'" === $c || '"' === $c ) {
				$val = '';
				$i++;
				$closed = false;
				for ( ; $i < $len; $i++ ) {
					$d = $sql[ $i ];
					if ( '\\' === $d && $i + 1 < $len ) {
						$val .= $sql[ ++$i ];
						continue;
					}
					if ( $d === $c ) {
						if ( $i + 1 < $len && $sql[ $i + 1 ] === $c ) {
							$val .= $c;
							$i++;
							continue;
						}
						$closed = true;
						break;
					}
					$val .= $d;
				}
				if ( ! $closed ) {
					return null;
				}
				$out   .= ' ?' . count( $lits ) . ' ';
				$lits[] = $val;
				continue;
			}
			if ( '`' === $c ) {
				$end = strpos( $sql, '`', $i + 1 );
				if ( false === $end ) {
					return null;
				}
				$out .= substr( $sql, $i + 1, $end - $i - 1 );
				$i    = $end;
				continue;
			}
			if ( '/' === $c && $i + 1 < $len && '*' === $sql[ $i + 1 ] ) {
				$end = strpos( $sql, '*/', $i + 2 );
				if ( false === $end ) {
					return null;
				}
				$out .= ' ';
				$i    = $end + 1;
				continue;
			}
			if ( '#' === $c ) {
				$end  = strpos( $sql, "\n", $i );
				$out .= ' ';
				$i    = false === $end ? $len : $end;
				continue;
			}
			if ( '-' === $c && $i + 1 < $len && '-' === $sql[ $i + 1 ] && self::dash_comment_at( $sql, $i ) ) {
				$end  = strpos( $sql, "\n", $i );
				$out .= ' ';
				$i    = false === $end ? $len : $end;
				continue;
			}
			$out .= $c;
		}
		if ( false !== strpos( $out, ';' ) && '' !== trim( substr( $out, strpos( $out, ';' ) + 1 ) ) ) {
			return null; // More than one statement.
		}
		return array( strtolower( preg_replace( '/\s+/', ' ', trim( str_replace( ';', ' ', $out ) ) ) ), $lits );
	}

	/**
	 * MySQL/MariaDB run executable comments starting with /*! or /*M!; they are not comments.
	 *
	 * @param string $sql SQL.
	 * @return bool
	 */
	public static function has_executable_comment( $sql ) {
		return (bool) preg_match( '/\/\*(?:!|M!)/i', $sql );
	}

	/**
	 * `--` starts a comment only when the next character is whitespace, a
	 * control character, or the end of the statement. `menu_order--1` is
	 * arithmetic.
	 *
	 * @param string $sql SQL.
	 * @param int    $i   Index of the first dash.
	 * @return bool
	 */
	private static function dash_comment_at( $sql, $i ) {
		$len = strlen( $sql );
		if ( $i + 2 >= $len ) {
			return true;
		}
		$n = $sql[ $i + 2 ];
		return ctype_space( $n ) || ord( $n ) < 32;
	}

	/**
	 * @param string $sk    Skeleton.
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function mentions_table( $sk, $table ) {
		return (bool) preg_match( '/(^|[^a-z0-9_$])' . preg_quote( $table, '/' ) . '([^a-z0-9_$]|$)/', $sk );
	}

	/**
	 * @param string             $sk       Skeleton.
	 * @param array<int, string> $lits     Literals.
	 * @param string             $posts    Posts table.
	 * @param list<int>          $live_ids Live ids.
	 * @return string|null
	 */
	private static function refuse_posts_update( $sk, array $lits, $posts, array $live_ids ) {
		if ( preg_match( '/\b(join|straight_join)\b/', $sk ) || preg_match( '/\bupdate\s+(?:low_priority\s+)?(?:ignore\s+)?' . preg_quote( $posts, '/' ) . '\s*,/', $sk ) ) {
			return 'posts_update_unchecked';
		}
		if ( false !== strpos( $sk, '(select' ) || false !== strpos( $sk, '( select' ) ) {
			return 'posts_update_unchecked';
		}
		$set_at = self::keyword_at_depth0( $sk, 'set' );
		if ( false === $set_at ) {
			return 'posts_update_unchecked';
		}
		$where_at = self::keyword_at_depth0( $sk, 'where', $set_at + 3 );
		$set      = false === $where_at ? substr( $sk, $set_at + 3 ) : substr( $sk, $set_at + 3, $where_at - ( $set_at + 3 ) );
		$where    = false === $where_at ? '' : substr( $sk, $where_at + 5 );
		if ( preg_match_all( '/post_status\s*=\s*([^\s,]+)/', $set, $mm ) ) {
			foreach ( $mm[1] as $value ) {
				if ( ! self::safe_literal( $value, $lits ) ) {
					return 'posts_update_status';
				}
			}
		}
		$id = self::single_id( $where, 'id' );
		if ( null === $id ) {
			return 'posts_update_unbounded';
		}
		if ( in_array( $id, $live_ids, true ) ) {
			return 'live_post_sql';
		}
		return null;
	}

	/**
	 * @param string             $verb     Verb.
	 * @param string             $sk       Skeleton.
	 * @param array<int, string> $lits     Literals.
	 * @param list<int>          $live_ids Live ids.
	 * @return string|null
	 */
	private static function refuse_live_meta( $verb, $sk, array $lits, array $live_ids ) {
		if ( array() === $live_ids ) {
			return null;
		}
		if ( false !== strpos( $sk, '(select' ) || false !== strpos( $sk, '( select' ) || preg_match( '/\b(join|straight_join)\b/', $sk ) ) {
			return 'live_meta_sql';
		}
		$id = null;
		if ( 'insert' === $verb || 'replace' === $verb ) {
			if ( preg_match( '/\(([^()]*)\)\s*values?\s*\(([^()]*)\)/', $sk, $m ) ) {
				$cols = array_map( 'trim', explode( ',', $m[1] ) );
				$vals = array_map( 'trim', explode( ',', $m[2] ) );
				$at   = array_search( 'post_id', $cols, true );
				if ( false !== $at && isset( $vals[ $at ] ) && ctype_digit( $vals[ $at ] ) ) {
					$id = (int) $vals[ $at ];
				}
			} elseif ( preg_match( '/\bset\b(.*)$/', $sk, $m ) && preg_match( '/post_id\s*=\s*(\d+)/', $m[1], $p ) ) {
				$id = (int) $p[1];
			}
		} else {
			$where_at = self::keyword_at_depth0( $sk, 'where' );
			$where    = false === $where_at ? '' : substr( $sk, $where_at + 5 );
			$id       = self::single_id( $where, 'post_id' );
			if ( null === $id ) {
				// meta_id-only updates are checked by the live snapshot after apply.
				return null;
			}
		}
		if ( null === $id ) {
			return 'live_meta_sql';
		}
		return in_array( $id, $live_ids, true ) ? 'live_meta_sql' : null;
	}

	/**
	 * Literal id from a depth-0 WHERE, or null when the target is not a single id.
	 *
	 * @param string $where WHERE clause skeleton.
	 * @param string $col   Column.
	 * @return int|null
	 */
	private static function single_id( $where, $col ) {
		$where = trim( (string) $where );
		if ( '' === $where ) {
			return null;
		}
		$col = preg_quote( $col, '/' );
		if ( preg_match( '/(?:^|[^a-z0-9_])(?:[a-z0-9_]+\.)?' . $col . '\s*=\s*(\d+)\b/', $where, $m ) ) {
			return (int) $m[1];
		}
		return null;
	}

	/**
	 * Byte offset of a keyword at parenthesis depth 0, or false.
	 *
	 * @param string $sk      Skeleton.
	 * @param string $keyword Keyword.
	 * @param int    $from    Start offset.
	 * @return int|false
	 */
	private static function keyword_at_depth0( $sk, $keyword, $from = 0 ) {
		$len  = strlen( $sk );
		$klen = strlen( $keyword );
		$depth = 0;
		for ( $i = (int) $from; $i < $len; $i++ ) {
			$c = $sk[ $i ];
			if ( '(' === $c ) {
				++$depth;
				continue;
			}
			if ( ')' === $c ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}
			if ( 0 !== $depth || substr( $sk, $i, $klen ) !== $keyword ) {
				continue;
			}
			$before = 0 === $i || ! self::ident_char( $sk[ $i - 1 ] );
			$after  = $i + $klen >= $len || ! self::ident_char( $sk[ $i + $klen ] );
			if ( $before && $after ) {
				return $i;
			}
		}
		return false;
	}

	/**
	 * @param string $c Character.
	 * @return bool
	 */
	private static function ident_char( $c ) {
		return (bool) preg_match( '/[a-z0-9_]/', $c );
	}

	/**
	 * @param array<int|string, mixed> $live Snapshot or id list.
	 * @return array<int, true>
	 */
	private static function live_ids( array $live ) {
		$ids = array();
		foreach ( $live as $k => $v ) {
			$id = is_array( $v ) ? (int) $k : (int) $v;
			if ( is_array( $v ) ) {
				$id = (int) $k;
			}
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Stable fingerprint of registered hooks, or '' when WordPress is absent.
	 *
	 * @return string
	 */
	public static function shutdown_fingerprint() {
		if ( ! isset( $GLOBALS['wp_filter']['shutdown'] ) ) {
			return '';
		}
		return self::callback_fingerprint( $GLOBALS['wp_filter']['shutdown'] );
	}

	/**
	 * Stable fingerprint of registered hooks, or '' when WordPress is absent.
	 *
	 * @return string
	 */
	public static function hook_fingerprint() {
		$filters = null;
		if ( isset( $GLOBALS['wp_filter'] ) && is_array( $GLOBALS['wp_filter'] ) ) {
			$filters = $GLOBALS['wp_filter'];
		}
		if ( null === $filters ) {
			return '';
		}
		$bits = array();
		foreach ( $filters as $hook => $callbacks ) {
			$bits[] = (string) $hook . ':' . self::callback_fingerprint( $callbacks );
		}
		sort( $bits );
		return hash( 'sha256', implode( '|', $bits ) );
	}

	/**
	 * @param mixed $callbacks Hook callbacks.
	 * @return string
	 */
	private static function callback_fingerprint( $callbacks ) {
		if ( is_object( $callbacks ) && isset( $callbacks->callbacks ) ) {
			$callbacks = $callbacks->callbacks;
		}
		if ( ! is_array( $callbacks ) ) {
			return '';
		}
		$bits = array();
		foreach ( $callbacks as $prio => $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( $group as $item ) {
				$fn = is_array( $item ) && isset( $item['function'] ) ? $item['function'] : $item;
				if ( is_array( $fn ) ) {
					$fn = ( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0] ) . '::' . (string) $fn[1];
				} elseif ( $fn instanceof \Closure ) {
					$fn = 'closure';
				} else {
					$fn = is_string( $fn ) ? $fn : 'callable';
				}
				$bits[] = (string) $prio . '=' . $fn;
			}
		}
		return implode( ',', $bits );
	}

	/**
	 * @return string
	 */
	private static function posts_table() {
		if ( null !== self::$table ) {
			return self::$table;
		}
		global $wpdb;
		return is_object( $wpdb ) && isset( $wpdb->posts ) ? (string) $wpdb->posts : '';
	}

	/**
	 * @return string
	 */
	private static function postmeta_table() {
		if ( null !== self::$meta_table ) {
			return self::$meta_table;
		}
		global $wpdb;
		if ( is_object( $wpdb ) && isset( $wpdb->postmeta ) ) {
			return (string) $wpdb->postmeta;
		}
		$posts = self::posts_table();
		return '' === $posts ? '' : (string) preg_replace( '/posts$/', 'postmeta', $posts );
	}
}
