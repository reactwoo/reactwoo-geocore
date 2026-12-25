<?php
/**
 * RG-102 (R2-1, R2-2, R2-3): stops publication *before* the state changes,
 * whatever code path is used, while an agent write runs.
 *
 * Two layers, both active only during an agent write phase:
 *
 * 1. Database. Every SQL statement sent through $wpdb passes the `query`
 *    filter. During `prepare` (which must be pure) every statement that is not
 *    a read is refused. During `apply` (Core's own draft write and the hooks
 *    it fires) any statement that could leave a post live is refused: an
 *    UPDATE of the posts table that sets post_status to anything other than a
 *    literal non-live status, an INSERT/REPLACE into the posts table whose
 *    post_status is missing (the column defaults to "publish"), live or not a
 *    literal, and SQL that cannot be checked (stored procedures, prepared SQL,
 *    DDL). A refused statement never reaches the database.
 *
 * 2. Hooks. wp_publish_post() fires its hooks even when its UPDATE fails, so
 *    a transition to a live status throws from the earliest transition
 *    listener. That stops wp_publish_post() and wp_insert_post() before any
 *    later publication listener runs (notifications, webhooks, pings).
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

	/** @var string '' | 'prepare' | 'apply' */
	private static $phase = '';

	/** @var list<string> Why statements or transitions were refused. */
	private static $blocked = array();

	/** @var array<int, true> Posts seen in a transition during the phase. */
	private static $seen = array();

	/** @var string|null Posts table, for tests. */
	private static $table = null;

	/**
	 * @param string $phase 'prepare' or 'apply'.
	 * @return void
	 */
	public static function begin( $phase ) {
		self::$phase   = in_array( $phase, array( 'prepare', 'apply' ), true ) ? $phase : 'prepare';
		self::$blocked = array();
		self::$seen    = array();
	}

	/**
	 * @return void
	 */
	public static function end() {
		self::$phase = '';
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
	 * Posts that went through a status transition during the phase (includes
	 * a newly created post whose id the caller never got back).
	 *
	 * @return list<int>
	 */
	public static function seen() {
		return array_keys( self::$seen );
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
		$why = self::refusal( $sql, self::$phase, self::posts_table() );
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
	 * @throws RWGC_Agent_Publish_Prevented When a post would become live.
	 */
	public static function on_transition( $new, $old, $post ) {
		if ( '' === self::$phase ) {
			return;
		}
		$id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		if ( $id > 0 ) {
			self::$seen[ $id ] = true;
		}
		if ( in_array( (string) $new, self::LIVE, true ) && (string) $new !== (string) $old ) {
			self::$blocked[] = 'transition_' . (string) $new;
			throw new RWGC_Agent_Publish_Prevented( 'Publication is not allowed during an agent write.' );
		}
	}

	/**
	 * Why a statement must be refused in a phase, or null to allow it.
	 *
	 * @param string $sql   SQL.
	 * @param string $phase 'prepare' or 'apply'.
	 * @param string $posts Posts table.
	 * @return string|null
	 */
	public static function refusal( $sql, $phase, $posts ) {
		$parsed = self::skeleton( (string) $sql );
		if ( null === $parsed ) {
			return 'unparseable';
		}
		list( $sk, $lits ) = $parsed;
		$verb = preg_match( '/^\s*\(?\s*([a-z]+)/', $sk, $m ) ? $m[1] : '';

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
		$table = strtolower( trim( (string) $posts, '`' ) );
		if ( '' === $table || ! preg_match( '/(^|[^a-z0-9_$])' . preg_quote( $table, '/' ) . '([^a-z0-9_$]|$)/', $sk ) ) {
			return null;
		}
		if ( 'delete' === $verb ) {
			return null;
		}
		if ( 'update' === $verb ) {
			$set = preg_split( '/\bwhere\b/', $sk, 2 )[0];
			if ( ! preg_match_all( '/post_status\s*=\s*([^\s,]+)/', $set, $mm ) ) {
				return null;
			}
			foreach ( $mm[1] as $value ) {
				if ( ! self::safe_literal( $value, $lits ) ) {
					return 'posts_update_status';
				}
			}
			return null;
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
	 * identifier quotes and comments removed. Null when it cannot be read
	 * safely (unterminated quote or comment).
	 *
	 * @param string $sql SQL.
	 * @return array{0:string, 1:array<int, string>}|null
	 */
	public static function skeleton( $sql ) {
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
			if ( '#' === $c || ( '-' === $c && $i + 1 < $len && '-' === $sql[ $i + 1 ] ) ) {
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
	 * @return string
	 */
	private static function posts_table() {
		if ( null !== self::$table ) {
			return self::$table;
		}
		global $wpdb;
		return is_object( $wpdb ) && isset( $wpdb->posts ) ? (string) $wpdb->posts : '';
	}
}
