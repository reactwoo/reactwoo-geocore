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
 * R3 hardening (Grok 5x):
 * - Executable comments ("/*!" and "/*M!" forms) are refused in every phase; MySQL
 *   runs them. `--` is a comment only when followed by whitespace, as in
 *   MySQL, so `menu_order--1, post_status='publish'` is seen in full.
 * - During apply the posts and postmeta tables are allowlisted: only the
 *   statement shapes $wpdb builds for wp_insert_post()/wp_update_post() and
 *   post meta, and only for Core's own draft (the target, and posts Core's
 *   write inserted, i.e. the draft and its revisions). No subqueries, joins,
 *   derived tables or multi-table statements. Other posts can't be changed,
 *   deleted or given meta (R3-3).
 * - Mail and outbound HTTP are blocked during agent writes (R3-5).
 *
 * Every refusal is recorded; the runner treats any as a contract breach.
 * Code that opens its own database connection bypasses $wpdb and is outside
 * this guard; only reviewed first-party code may register capabilities. The
 * runner adds a live-set fingerprint and a hook snapshot as safety nets.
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
	const SAFE = array( 'draft', 'auto-draft', 'inherit', 'pending' );

	/** @var string '' | 'prepare' | 'apply' */
	private static $phase = '';

	/** @var list<string> Why statements or transitions were refused. */
	private static $blocked = array();

	/** @var array<int, true> Posts seen in a transition during the phase. */
	private static $seen = array();

	/** @var array<int, true> Posts Core's own write may change during apply. */
	private static $allowed = array();

	/** @var array<int, true> Drafts Core's own writes changed this request (R7-6: their meta may still change while holding). */
	private static $own = array();

	/** @var bool A posts INSERT was allowed; its id is read on the next call. */
	private static $pending_insert = false;

	/** @var list<string> Cron events skipped during apply/hold. */
	private static $cron_skipped = array();

	/** @var bool R4-1 hold for the rest of the request. */
	private static $held = false;

	/** @var list<string> Refusals while holding. */
	private static $hold_blocked = array();

	/** @var string|null Posts table, for tests. */
	private static $table = null;

	/** @var string|null Postmeta table, for tests. */
	private static $meta_table = null;

	/** @var callable|null fn( string $what, list<int> $ids ): array, for tests. */
	private static $lookup = null;

	/** @var callable|null fn(): int, for tests. */
	private static $insert_id = null;

	/** @var array{add:callable, remove:callable}|null Hook functions, for tests. */
	private static $hook_ops = null;

	/**
	 * For tests: replace add_filter()/remove_filter() used by hooks_restore().
	 *
	 * @param callable|null $add    fn( hook, fn, priority, args ).
	 * @param callable|null $remove fn( hook, fn, priority ).
	 * @return void
	 */
	public static function set_hook_ops( $add, $remove ) {
		self::$hook_ops = ( null === $add || null === $remove ) ? null : array( 'add' => $add, 'remove' => $remove );
	}

	/**
	 * @param string $phase 'prepare' or 'apply'.
	 * @return void
	 */
	public static function begin( $phase ) {
		self::$phase          = in_array( $phase, array( 'prepare', 'apply' ), true ) ? $phase : 'prepare';
		self::$held           = true; // R4-1: hold once any agent write has started.
		self::$blocked        = array();
		self::$seen           = array();
		self::$allowed        = array();
		self::$pending_insert = false;
	}

	/**
	 * @return void
	 */
	public static function end() {
		self::capture_insert();
		if ( 'apply' === self::$phase ) {
			self::$own += self::$allowed;
		}
		self::$phase = self::$held ? 'hold' : '';
	}

	/**
	 * R4-1: after an agent write, keep refusing publication and every
	 * posts/postmeta write for the rest of the request. It is never released:
	 * shutdown callbacks, register_shutdown_function() and destructors that
	 * code queued during the write all run while the hold is on.
	 *
	 * @return void
	 */
	public static function hold() {
		self::$held           = true;
		self::$phase          = 'hold';
		self::$allowed        = array();
		self::$pending_insert = false;
		self::$hold_blocked   = array();
	}

	/**
	 * Record a refusal whatever the phase (runner's own checks).
	 *
	 * @param string $why Reason.
	 * @return void
	 */
	public static function record_now( $why ) {
		self::$blocked[] = (string) $why;
	}

	/**
	 * @return void
	 */
	public static function clear_hold_blocked() {
		self::$hold_blocked = array();
	}

	/**
	 * Whether the hold is on.
	 *
	 * @return bool
	 */
	public static function held() {
		return self::$held;
	}

	/**
	 * Refusals recorded while holding (after the response was decided).
	 *
	 * @return list<string>
	 */
	public static function hold_blocked() {
		return self::$hold_blocked;
	}

	/**
	 * Run Core's own repair (reverts, restores) with the guard stood aside.
	 *
	 * @param callable $fn Work.
	 * @return mixed
	 */
	public static function as_core( callable $fn ) {
		$phase       = self::$phase;
		self::$phase = '';
		try {
			return $fn();
		} finally {
			self::$phase = $phase;
		}
	}

	/**
	 * For tests: drop the hold.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$own = array();
		self::$held         = false;
		self::$phase        = '';
		self::$hold_blocked = array();
		self::$cron_skipped = array();
	}

	/**
	 * Allow Core's own write to change a post (the update target).
	 *
	 * @param int $id Post.
	 * @return void
	 */
	public static function allow( $id ) {
		if ( (int) $id > 0 ) {
			self::$allowed[ (int) $id ] = true;
		}
	}

	/**
	 * @return list<int>
	 */
	public static function allowed() {
		return array_keys( self::$allowed );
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
	 * Record a refusal made elsewhere (hooks, status filter).
	 *
	 * @param string $why Reason.
	 * @return void
	 */
	public static function record( $why ) {
		if ( '' !== self::$phase ) {
			self::$blocked[] = (string) $why;
		}
	}

	/**
	 * Posts that went through a status transition during the phase.
	 *
	 * @return list<int>
	 */
	public static function seen() {
		return array_keys( self::$seen );
	}

	/**
	 * For tests.
	 *
	 * @param string|null   $posts     Posts table.
	 * @param string|null   $postmeta  Postmeta table.
	 * @param callable|null $lookup    fn( 'meta_posts'|'revision_parents', list<int> ): array<int,int>.
	 * @param callable|null $insert_id fn(): int.
	 * @return void
	 */
	public static function set_env( $posts, $postmeta = null, $lookup = null, $insert_id = null ) {
		self::$table      = null === $posts ? null : (string) $posts;
		self::$meta_table = null === $postmeta ? null : (string) $postmeta;
		self::$lookup     = $lookup;
		self::$insert_id  = $insert_id;
	}

	/**
	 * For tests (older name).
	 *
	 * @param string|null $table Posts table name.
	 * @return void
	 */
	public static function set_posts_table( $table ) {
		self::set_env( $table );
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
		self::capture_insert();
		$why = self::refusal( $sql, self::$phase, self::posts_table(), self::context() );
		if ( null === $why ) {
			if ( 'apply' === self::$phase && self::is_posts_insert( $sql ) ) {
				self::$pending_insert = true;
			}
			return $sql;
		}
		self::$blocked[] = $why;
		if ( 'hold' === self::$phase ) {
			self::$hold_blocked[] = $why;
			if ( class_exists( 'RWGC_Agent_Request_Check', false ) ) {
				RWGC_Agent_Request_Check::bump_refusals(); // R6-2: survives into destructors.
			}
		}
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
			if ( 'hold' === self::$phase ) {
				self::$hold_blocked[] = 'transition_' . (string) $new;
				if ( class_exists( 'RWGC_Agent_Request_Check', false ) ) {
					RWGC_Agent_Request_Check::bump_refusals();
				}
			}
			throw new RWGC_Agent_Publish_Prevented( 'Publication is not allowed during an agent write.' );
		}
	}

	/**
	 * pre_wp_mail: no mail during an agent write (R3-5).
	 *
	 * @param mixed $short Short-circuit value.
	 * @return mixed
	 */
	public static function block_mail( $short ) {
		if ( ! in_array( self::$phase, array( 'prepare', 'apply' ), true ) ) {
			return $short;
		}
		self::$blocked[] = 'mail';
		return false;
	}

	/**
	 * pre_http_request: no outbound HTTP during an agent write (R3-5).
	 *
	 * @param mixed $pre Short-circuit value.
	 * @return mixed
	 */
	public static function block_http( $pre ) {
		if ( ! in_array( self::$phase, array( 'prepare', 'apply' ), true ) ) {
			return $pre;
		}
		self::$blocked[] = 'http';
		// Never false: false means "carry on with the request".
		return class_exists( 'WP_Error' ) ? new WP_Error( 'rwgc_agent_write_no_http', 'Outbound requests are not allowed during an agent write.' ) : array(
			'headers'  => array(),
			'body'     => '',
			'response' => array( 'code' => 403, 'message' => 'Forbidden' ),
			'cookies'  => array(),
		);
	}

	/**
	 * pre_schedule_event / pre_reschedule_event: no new cron work while an
	 * agent write runs or holds (R4-1). Cron runs later in another request,
	 * outside every in-process guard. Scheduling from prepare() is a breach;
	 * from other plugins' hooks during the write it is skipped and noted.
	 *
	 * @param mixed $pre   Short-circuit value.
	 * @param mixed $event Event.
	 * @return mixed
	 */
	public static function block_cron( $pre, $event = null ) {
		if ( '' === self::$phase ) {
			return $pre;
		}
		$hook = is_object( $event ) && isset( $event->hook ) ? (string) $event->hook : '';
		if ( 'prepare' === self::$phase ) {
			self::$blocked[] = 'cron:' . $hook;
		} else {
			self::$cron_skipped[] = $hook;
		}
		return false;
	}

	/**
	 * Cron events skipped during apply/hold.
	 *
	 * @return list<string>
	 */
	public static function cron_skipped() {
		return self::$cron_skipped;
	}

	/**
	 * Why a statement must be refused in a phase, or null to allow it.
	 *
	 * @param string               $sql   SQL.
	 * @param string               $phase 'prepare' or 'apply'.
	 * @param string               $posts Posts table.
	 * @param array<string, mixed> $ctx   postmeta (table), allowed (list<int>), lookup (callable).
	 * @return string|null
	 */
	public static function refusal( $sql, $phase, $posts, array $ctx = array() ) {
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
		if ( 'hold' === $phase ) {
			$ctx['allowed'] = array(); // No post may change after the write; meta only on own drafts (below).
		}
		if ( in_array( $verb, array( 'start', 'begin', 'commit', 'rollback', 'savepoint', 'release' ), true ) ) {
			return null;
		}
		if ( ! in_array( $verb, array( 'insert', 'update', 'delete', 'replace' ), true ) ) {
			return 'unchecked_' . ( '' === $verb ? 'statement' : $verb );
		}
		$posts    = strtolower( trim( (string) $posts, '`' ) );
		$postmeta = strtolower( trim( (string) ( $ctx['postmeta'] ?? '' ), '`' ) );
		$hit      = static function ( $table ) use ( $sk ) {
			return '' !== $table && preg_match( '/(^|[^a-z0-9_$])' . preg_quote( $table, '/' ) . '([^a-z0-9_$]|$)/', $sk );
		};
		$on_posts = $hit( $posts );
		$on_meta  = $hit( $postmeta );
		if ( ! $on_posts && ! $on_meta ) {
			return null;
		}
		if ( $on_posts && $on_meta ) {
			return 'multi_table';
		}
		if ( 'hold' === $phase ) {
			if ( $on_posts ) {
				return 'hold_post_write'; // R4-1: nothing may change posts after the write.
			}
			// R7-6: a plugin's deferred (shutdown) meta save on the agent's own
			// draft is harmless while that draft is not live. Everything else,
			// and Core's own provenance keys, stays refused.
			foreach ( $lits as $lit ) {
				if ( is_string( $lit ) && 0 === strpos( strtolower( $lit ), '_rwgc_agent' ) ) {
					return 'hold_post_write';
				}
			}
			$own = array_values( array_filter( array_map( 'intval', (array) ( $ctx['own'] ?? array() ) ), $ctx['not_live'] ?? array( __CLASS__, 'not_live' ) ) );
			if ( array() === $own ) {
				return 'hold_post_write';
			}
			return null === self::meta_refusal( $sk, $lits, $verb, $postmeta, $own, $ctx['lookup'] ?? null ) ? null : 'hold_post_write';
		}
		$allowed = array_map( 'intval', (array) ( $ctx['allowed'] ?? array() ) );
		$lookup  = $ctx['lookup'] ?? null;
		return $on_posts
			? self::posts_refusal( $sk, $lits, $verb, $posts, $allowed, $lookup )
			: self::meta_refusal( $sk, $lits, $verb, $postmeta, $allowed, $lookup );
	}

	/**
	 * Allowlisted posts-table writes during apply.
	 *
	 * @param string             $sk      Skeleton.
	 * @param array<int, string> $lits    Literals.
	 * @param string             $verb    Verb.
	 * @param string             $t       Posts table.
	 * @param list<int>          $allowed Allowed ids.
	 * @param callable|null      $lookup  Lookup.
	 * @return string|null
	 */
	private static function posts_refusal( $sk, array $lits, $verb, $t, array $allowed, $lookup ) {
		$tq = preg_quote( $t, '/' );
		if ( 'update' === $verb ) {
			// R5-1: wp_delete_post() of one of the draft's revisions points its
			// attachments and child revisions at the draft:
			// UPDATE posts SET post_parent = <draft> WHERE post_parent = <rev> AND post_type = 'attachment'|'revision'.
			if ( preg_match( '/^update ' . $tq . ' set post_parent = (\S+) where post_parent = (\S+) and post_type = (\?\d+)$/', $sk, $m ) ) {
				$to   = self::int_value( $m[1], $lits );
				$from = self::int_value( $m[2], $lits );
				$type = strtolower( (string) ( $lits[ (int) substr( $m[3], 1 ) ] ?? '' ) );
				if ( null === $to || null === $from || ! in_array( $type, array( 'attachment', 'revision' ), true ) ) {
					return 'posts_reparent_other';
				}
				$parents = is_callable( $lookup ) ? (array) call_user_func( $lookup, 'revision_parents', array( $from ) ) : array();
				// The new parent is the draft, or (R6-4) one of its revisions when a
				// pruned revision itself had child revisions.
				$to_ok = in_array( $to, $allowed, true ) || self::owned_revision( $to, $allowed, $lookup );
				return $to_ok && isset( $parents[ $from ] ) && (int) $parents[ $from ] === $to ? null : 'posts_reparent_other';
			}
			// UPDATE posts SET col = literal, ... WHERE ID = n  (what $wpdb->update builds).
			if ( ! preg_match( '/^update ' . $tq . ' set (.+) where id = (\S+)$/', $sk, $m ) ) {
				return 'posts_update_shape';
			}
			$assigns = self::assignments( $m[1] );
			$id      = self::int_value( $m[2], $lits );
			if ( null === $assigns || null === $id ) {
				return 'posts_update_shape';
			}
			if ( ! in_array( $id, $allowed, true ) ) {
				return 'posts_update_other';
			}
			if ( isset( $assigns['post_status'] ) && ! self::safe_literal( $assigns['post_status'], $lits ) ) {
				return 'posts_update_status';
			}
			// R5-3: the draft keeps its type and parent; only a revision may be inherit.
			$rows = is_callable( $lookup ) ? (array) call_user_func( $lookup, 'post_rows', array( $id ) ) : array();
			if ( isset( $rows[ $id ] ) && is_array( $rows[ $id ] ) ) {
				$cur = $rows[ $id ];
				if ( isset( $assigns['post_type'] ) && strtolower( self::literal( $assigns['post_type'], $lits ) ) !== strtolower( (string) $cur['type'] ) ) {
					return 'posts_update_type';
				}
				if ( isset( $assigns['post_parent'] ) && (string) self::int_value( $assigns['post_parent'], $lits ) !== (string) (int) $cur['parent'] ) {
					return 'posts_update_parent';
				}
				if ( isset( $assigns['post_status'] ) && 'inherit' === strtolower( self::literal( $assigns['post_status'], $lits ) ) && 'revision' !== (string) $cur['type'] ) {
					return 'posts_update_status';
				}
			}
			return null;
		}
		if ( 'delete' === $verb ) {
			// Only revisions of Core's own draft (revision limit pruning).
			if ( ! preg_match( '/^delete from ' . $tq . ' where id = (\S+)$/', $sk, $m ) || null === ( $id = self::int_value( $m[1], $lits ) ) ) {
				return 'posts_delete_shape';
			}
			return self::owned_revision( $id, $allowed, $lookup ) ? null : 'posts_delete_other';
		}
		if ( 'replace' === $verb ) {
			return 'posts_replace';
		}
		// INSERT INTO posts (cols) VALUES (row): a new draft or revision.
		if ( ! preg_match( '/^insert into ' . $tq . ' \(([^()]*)\) values \(([^()]*)\)$/', $sk, $m ) ) {
			return 'posts_insert_shape';
		}
		$cols = array_map( 'trim', explode( ',', $m[1] ) );
		$vals = array_map( 'trim', explode( ',', $m[2] ) );
		if ( count( $cols ) !== count( $vals ) ) {
			return 'posts_insert_shape';
		}
		foreach ( $vals as $v ) {
			if ( ! self::is_literal( $v ) ) {
				return 'posts_insert_shape';
			}
		}
		$at = array_search( 'post_status', $cols, true );
		if ( false === $at ) {
			return 'posts_insert_default_status';
		}
		return self::safe_literal( $vals[ $at ], $lits ) ? null : 'posts_insert_status';
	}

	/**
	 * Allowlisted postmeta writes during apply: only for allowed posts.
	 *
	 * @param string             $sk      Skeleton.
	 * @param array<int, string> $lits    Literals.
	 * @param string             $verb    Verb.
	 * @param string             $t       Postmeta table.
	 * @param list<int>          $allowed Allowed ids.
	 * @param callable|null      $lookup  Lookup.
	 * @return string|null
	 */
	private static function meta_refusal( $sk, array $lits, $verb, $t, array $allowed, $lookup ) {
		$tq  = preg_quote( $t, '/' );
		$ids = null;
		if ( 'insert' === $verb && preg_match( '/^insert into ' . $tq . ' \(([^()]*)\) values \(([^()]*)\)$/', $sk, $m ) ) {
			$cols = array_map( 'trim', explode( ',', $m[1] ) );
			$vals = array_map( 'trim', explode( ',', $m[2] ) );
			$at   = array_search( 'post_id', $cols, true );
			$all  = count( $cols ) === count( $vals ) && array() === array_filter( $vals, static function ( $v ) { return ! self::is_literal( $v ); } );
			if ( $all && false !== $at && null !== ( $id = self::int_value( $vals[ $at ], $lits ) ) ) {
				$ids = array( $id );
			}
		} elseif ( 'update' === $verb && preg_match( '/^update ' . $tq . ' set (.+) where (.+)$/', $sk, $m ) && null !== self::assignments( $m[1] ) ) {
			if ( preg_match( '/^post_id = (\S+)(?: and meta_key = \?\d+)?$/', $m[2], $w ) || preg_match( '/^meta_key = \?\d+ and post_id = (\S+)$/', $m[2], $w ) ) {
				$id  = self::int_value( $w[1], $lits );
				$ids = null === $id ? null : array( $id );
			} elseif ( preg_match( '/^meta_id = (\S+)$/', $m[2], $w ) && null !== ( $mid = self::int_value( $w[1], $lits ) ) ) {
				$ids = self::meta_posts( array( $mid ), $lookup );
			}
		} elseif ( 'delete' === $verb && preg_match( '/^delete from ' . $tq . ' where meta_id = (\S+)$/', $sk, $m ) && null !== ( $mid = self::int_value( $m[1], $lits ) ) ) {
			$ids = self::meta_posts( array( $mid ), $lookup ); // delete_metadata_by_mid().
		} elseif ( 'delete' === $verb && preg_match( '/^delete from ' . $tq . ' where meta_id in ?\(([^()]*)\)$/', $sk, $m ) ) {
			$mids = array();
			foreach ( array_map( 'trim', explode( ',', $m[1] ) ) as $v ) {
				$n = self::int_value( $v, $lits );
				if ( null === $n ) {
					return 'meta_delete_shape';
				}
				$mids[] = $n;
			}
			$ids = self::meta_posts( $mids, $lookup );
		}
		if ( null === $ids ) {
			return 'meta_' . $verb . '_shape';
		}
		$others = array_values( array_diff( array_map( 'intval', $ids ), $allowed ) );
		if ( array() === $others ) {
			return null;
		}
		// Meta of one of the draft's revisions (deleted when pruning, R5-1/R6-4).
		foreach ( $others as $id ) {
			if ( ! self::owned_revision( $id, $allowed, $lookup ) ) {
				return 'meta_other';
			}
		}
		return null;
	}

	/**
	 * Whether a post is a revision whose chain of revision parents (at most
	 * five levels) leads to an allowed post.
	 *
	 * @param int           $id      Post.
	 * @param list<int>     $allowed Allowed ids.
	 * @param callable|null $lookup  Lookup.
	 * @return bool
	 */
	private static function owned_revision( $id, array $allowed, $lookup ) {
		if ( ! is_callable( $lookup ) ) {
			return false;
		}
		$id = (int) $id;
		for ( $i = 0; $i < 5; $i++ ) {
			$parents = (array) call_user_func( $lookup, 'revision_parents', array( $id ) );
			if ( ! isset( $parents[ $id ] ) ) {
				return false;
			}
			$id = (int) $parents[ $id ];
			if ( in_array( $id, $allowed, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Posts owning meta rows (null when unknown).
	 *
	 * @param list<int>     $mids   Meta ids.
	 * @param callable|null $lookup Lookup.
	 * @return list<int>|null
	 */
	private static function meta_posts( array $mids, $lookup ) {
		if ( ! is_callable( $lookup ) ) {
			return null;
		}
		$map = (array) call_user_func( $lookup, 'meta_posts', $mids );
		$out = array();
		foreach ( $mids as $mid ) {
			if ( ! isset( $map[ $mid ] ) ) {
				return null;
			}
			$out[] = (int) $map[ $mid ];
		}
		return $out;
	}

	/**
	 * `col = literal, ...` with literal values only; null otherwise.
	 *
	 * @param string $set SET part of a skeleton.
	 * @return array<string, string>|null
	 */
	private static function assignments( $set ) {
		$out = array();
		foreach ( explode( ',', $set ) as $part ) {
			if ( ! preg_match( '/^\s*([a-z0-9_]+)\s*=\s*(\S+)\s*$/', $part, $m ) || ! self::is_literal( $m[2] ) ) {
				return null;
			}
			$out[ $m[1] ] = $m[2];
		}
		return array() === $out ? null : $out;
	}

	/**
	 * Text of a quoted literal token ('' when not one).
	 *
	 * @param string             $v    Token.
	 * @param array<int, string> $lits Literals.
	 * @return string
	 */
	private static function literal( $v, array $lits ) {
		return preg_match( '/^\?(\d+)$/', trim( (string) $v ), $m ) && isset( $lits[ (int) $m[1] ] ) ? (string) $lits[ (int) $m[1] ] : '';
	}

	/**
	 * @param string $v Skeleton token.
	 * @return bool
	 */
	private static function is_literal( $v ) {
		return (bool) preg_match( '/^(\?\d+|-?\d+(\.\d+)?|null)$/', trim( (string) $v ) );
	}

	/**
	 * Integer from a skeleton token (number or quoted digits).
	 *
	 * @param string             $v    Token.
	 * @param array<int, string> $lits Literals.
	 * @return int|null
	 */
	private static function int_value( $v, array $lits ) {
		$v = trim( (string) $v );
		if ( preg_match( '/^\d+$/', $v ) ) {
			return (int) $v;
		}
		if ( preg_match( '/^\?(\d+)$/', $v, $m ) && isset( $lits[ (int) $m[1] ] ) && preg_match( '/^\d+$/', $lits[ (int) $m[1] ] ) ) {
			return (int) $lits[ (int) $m[1] ];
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
	 * identifier quotes and ordinary comments removed. Null when it cannot be
	 * read safely: unterminated quote or comment, an executable comment
	 * (MySQL and MariaDB run "/*! ... *\/" and "/*M! ... *\/"), or more than
	 * one statement.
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
				$rest = substr( $sql, $i + 2, 2 );
				if ( '' !== $rest && ( '!' === $rest[0] || 0 === strncasecmp( $rest, 'm!', 2 ) ) ) {
					return null; // Executable comment.
				}
				$end = strpos( $sql, '*/', $i + 2 );
				if ( false === $end ) {
					return null;
				}
				$out .= ' ';
				$i    = $end + 1;
				continue;
			}
			// "--" starts a comment only when followed by whitespace, a control
			// character or the end (MySQL); "x--1" is arithmetic.
			$dash = '-' === $c && $i + 1 < $len && '-' === $sql[ $i + 1 ] && ( $i + 2 >= $len || ord( $sql[ $i + 2 ] ) <= 32 );
			if ( '#' === $c || $dash ) {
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
		$out = strtolower( preg_replace( '/\s+/', ' ', trim( str_replace( ';', ' ', $out ) ) ) );
		// Normalise spacing around punctuation so shapes can be matched exactly.
		$out = preg_replace( '/\s*([(),=])\s*/', ' $1 ', $out );
		$out = preg_replace( '/\s+/', ' ', trim( $out ) );
		$out = str_replace( array( '( ', ' )' ), array( '(', ')' ), $out );
		$out = str_replace( ' ,', ',', $out );
		return array( $out, $lits );
	}

	/**
	 * Read the id of an allowed posts INSERT once it has run.
	 *
	 * @return void
	 */
	private static function capture_insert() {
		if ( ! self::$pending_insert ) {
			return;
		}
		self::$pending_insert = false;
		if ( is_callable( self::$insert_id ) ) {
			$id = (int) call_user_func( self::$insert_id );
		} else {
			global $wpdb;
			$id = is_object( $wpdb ) && isset( $wpdb->insert_id ) ? (int) $wpdb->insert_id : 0;
		}
		self::allow( $id );
	}

	/**
	 * @param string $sql SQL.
	 * @return bool
	 */
	private static function is_posts_insert( $sql ) {
		$p = self::skeleton( (string) $sql );
		$t = strtolower( trim( self::posts_table(), '`' ) );
		return null !== $p && '' !== $t && 0 === strpos( $p[0], 'insert into ' . $t . ' (' );
	}

	/**
	 * Whether a post exists and is not live (R7-6).
	 *
	 * @param int $id Post.
	 * @return bool
	 */
	public static function not_live( $id ) {
		$status = RWGC_Agent_Draft_Store::status( (int) $id );

		return '' !== $status && ! in_array( $status, self::LIVE, true );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function context() {
		return array(
			'postmeta' => self::meta_table(),
			'allowed'  => array_keys( self::$allowed ),
			'own'      => array_keys( self::$own ),
			'lookup'   => null !== self::$lookup ? self::$lookup : array( __CLASS__, 'db_lookup' ),
		);
	}

	/**
	 * Database lookups for the allowlist (reads only, so allowed by the guard).
	 *
	 * @param string    $what 'meta_posts', 'revision_parents' or 'post_rows'.
	 * @param list<int> $ids  Ids.
	 * @return array<int, mixed>
	 */
	public static function db_lookup( $what, array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! is_object( $wpdb ) || array() === $ids || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}
		$in  = implode( ',', $ids );
		$out = array();
		if ( 'meta_posts' === $what ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
			foreach ( (array) $wpdb->get_results( "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_id IN ({$in})", ARRAY_A ) as $r ) {
				$out[ (int) $r['meta_id'] ] = (int) $r['post_id'];
			}
		} elseif ( 'post_rows' === $what ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
			foreach ( (array) $wpdb->get_results( "SELECT ID, post_type, post_parent FROM {$wpdb->posts} WHERE ID IN ({$in})", ARRAY_A ) as $r ) {
				$out[ (int) $r['ID'] ] = array( 'type' => (string) $r['post_type'], 'parent' => (int) $r['post_parent'] );
			}
		} elseif ( 'revision_parents' === $what ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
			foreach ( (array) $wpdb->get_results( "SELECT ID, post_parent FROM {$wpdb->posts} WHERE ID IN ({$in}) AND post_type = 'revision'", ARRAY_A ) as $r ) {
				$out[ (int) $r['ID'] ] = (int) $r['post_parent'];
			}
		}
		return $out;
	}

	/**
	 * Hook snapshot (R3-2): every callback on every hook.
	 *
	 * @return array<string, array<string, array<int|string, mixed>>> hook => "priority|idx" => callable.
	 */
	public static function hooks_snapshot() {
		global $wp_filter;
		$out = array();
		foreach ( is_array( $wp_filter ) ? $wp_filter : array() as $hook => $obj ) {
			$cbs = is_object( $obj ) && isset( $obj->callbacks ) ? $obj->callbacks : ( is_array( $obj ) ? $obj : array() );
			foreach ( (array) $cbs as $prio => $list ) {
				foreach ( (array) $list as $idx => $cb ) {
					$out[ (string) $hook ][ $prio . '|' . $idx ] = array(
						'function'      => is_array( $cb ) && array_key_exists( 'function', $cb ) ? $cb['function'] : $cb,
						'priority'      => $prio,
						'accepted_args' => is_array( $cb ) && isset( $cb['accepted_args'] ) ? (int) $cb['accepted_args'] : 1,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Undo hook changes made since a snapshot. Returns what changed.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $before Snapshot.
	 * @return list<string>
	 */
	public static function hooks_restore( array $before, $remove_added = true ) {
		$after   = self::hooks_snapshot();
		$changes = array();
		foreach ( $after as $hook => $cbs ) {
			foreach ( $cbs as $k => $cb ) {
				if ( ! isset( $before[ $hook ][ $k ] ) ) {
					$changes[] = 'added:' . $hook;
					if ( ! $remove_added ) {
						continue;
					}
					if ( null !== self::$hook_ops ) {
						call_user_func( self::$hook_ops['remove'], $hook, $cb['function'], $cb['priority'] );
					} elseif ( function_exists( 'remove_filter' ) ) {
						remove_filter( $hook, $cb['function'], $cb['priority'] );
					}
				}
			}
		}
		foreach ( $before as $hook => $cbs ) {
			foreach ( $cbs as $k => $cb ) {
				if ( ! isset( $after[ $hook ][ $k ] ) ) {
					$changes[] = 'removed:' . $hook;
					if ( null !== self::$hook_ops ) {
						call_user_func( self::$hook_ops['add'], $hook, $cb['function'], $cb['priority'], $cb['accepted_args'] );
					} elseif ( function_exists( 'add_filter' ) ) {
						add_filter( $hook, $cb['function'], $cb['priority'], $cb['accepted_args'] );
					}
				}
			}
		}
		return $changes;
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
	private static function meta_table() {
		if ( null !== self::$meta_table ) {
			return self::$meta_table;
		}
		if ( null !== self::$table ) {
			return '';
		}
		global $wpdb;
		return is_object( $wpdb ) && isset( $wpdb->postmeta ) ? (string) $wpdb->postmeta : '';
	}
}
