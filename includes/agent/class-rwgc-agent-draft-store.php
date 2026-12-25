<?php
/**
 * RG-102: the only code that writes for an agent.
 *
 * Capabilities never write. Their prepare() returns a draft spec; this class
 * validates it and writes it with the post status forced to "draft", so a
 * live status never reaches the database and no publish side effects
 * (transition hooks, notifications, webhooks, pings, sitemaps) can start.
 *
 * Spec: {title?, content?, excerpt?, meta?: {key: value}}. Only the
 * capability's declared post types and meta keys are accepted; every other
 * field (status, date, password, author, slug, parent, menu order) is refused.
 * Updates are refused unless the stored post is a draft.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post access used by the draft store (WordPress in production, memory in tests).
 */
interface RWGC_Agent_Post_Port {

	/**
	 * @param int $id Post.
	 * @return array{type:string, status:string, title:string, content:string, excerpt:string, modified:string, meta:array<string,mixed>}|null
	 */
	public function get( $id );

	/**
	 * Insert a draft. Returns the new id, 0 on failure.
	 *
	 * @param array<string, mixed> $fields post_type, post_title, post_content, post_excerpt.
	 * @param array<string, mixed> $meta   Meta.
	 * @return int
	 */
	public function insert_draft( array $fields, array $meta );

	/**
	 * Update a draft in place (status stays draft).
	 *
	 * @param int                  $id     Post.
	 * @param array<string, mixed> $fields Fields.
	 * @param array<string, mixed> $meta   Meta.
	 * @return bool
	 */
	public function update_draft( $id, array $fields, array $meta );

	/**
	 * Put a post back to draft (defence in depth).
	 *
	 * @param int $id Post.
	 * @return bool
	 */
	public function force_draft( $id );

	/**
	 * Live posts and the fields an agent write must not change.
	 *
	 * @return array<int, array{status:string, title:string, content:string, excerpt:string, meta:array<string,mixed>}>
	 */
	public function live_snapshot();

	/**
	 * Restore a previously live post after a blocked mutation.
	 *
	 * @param int                  $id  Post.
	 * @param array<string, mixed> $row Snapshot row.
	 * @return bool
	 */
	public function restore_live( $id, array $row );

	/**
	 * Whether the current user may create posts of a type.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	public function can_create( $type );

	/**
	 * Whether the current user may edit this post.
	 *
	 * @param int $id Post.
	 * @return bool
	 */
	public function can_edit( $id );
}

/**
 * Draft store.
 */
final class RWGC_Agent_Draft_Store {

	/** Spec fields an agent may set. */
	const FIELDS = array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' );

	/** @var RWGC_Agent_Post_Port|null */
	private static $port = null;

	/**
	 * @return RWGC_Agent_Post_Port
	 */
	public static function port() {
		if ( null === self::$port ) {
			self::$port = new RWGC_Agent_WP_Post_Port();
		}
		return self::$port;
	}

	/**
	 * For tests.
	 *
	 * @param RWGC_Agent_Post_Port|null $port Port.
	 * @return void
	 */
	public static function set_port( $port ) {
		self::$port = $port;
	}

	/**
	 * Stored status ('' when missing).
	 *
	 * @param int $id Post.
	 * @return string
	 */
	public static function status( $id ) {
		$p = self::port()->get( (int) $id );
		return null === $p ? '' : (string) $p['status'];
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function live_snapshot() {
		return self::port()->live_snapshot();
	}

	/**
	 * Ids of live posts whose stored fields no longer match the snapshot,
	 * including posts that were unpublished, edited, or deleted.
	 *
	 * @param array<int, array<string, mixed>> $before Snapshot.
	 * @return list<int>
	 */
	public static function live_drift( array $before ) {
		$drift = array();
		$port  = self::port();
		foreach ( $before as $id => $row ) {
			$now = $port->get( (int) $id );
			if ( null === $now ) {
				$drift[] = (int) $id;
				continue;
			}
			foreach ( array( 'status', 'title', 'content', 'excerpt' ) as $field ) {
				if ( (string) ( $now[ $field ] ?? '' ) !== (string) ( $row[ $field ] ?? '' ) ) {
					$drift[] = (int) $id;
					continue 2;
				}
			}
			if ( wp_json_encode( $now['meta'] ?? array() ) !== wp_json_encode( $row['meta'] ?? array() ) ) {
				$drift[] = (int) $id;
			}
		}
		foreach ( $port->live_snapshot() as $id => $row ) {
			if ( ! isset( $before[ $id ] ) ) {
				$drift[] = (int) $id;
			}
		}
		return array_values( array_unique( $drift ) );
	}

	/**
	 * Put drifted live posts back to the snapshot.
	 *
	 * @param array<int, array<string, mixed>> $before Snapshot.
	 * @param list<int>                        $ids    Drifted ids.
	 * @return bool Whether every restore succeeded.
	 */
	public static function restore_live( array $before, array $ids ) {
		$ok = true;
		foreach ( $ids as $id ) {
			if ( ! isset( $before[ $id ] ) ) {
				if ( in_array( self::status( $id ), RWGC_Agent_Write_Guard::LIVE, true ) ) {
					self::port()->force_draft( $id );
					$ok = $ok && 'draft' === self::status( $id );
				}
				continue;
			}
			$ok = self::port()->restore_live( (int) $id, $before[ $id ] ) && $ok;
		}
		return $ok;
	}

	/**
	 * Revision token Core computes itself: changes whenever the post or any
	 * allowlisted meta changes.
	 *
	 * @param int          $id        Post.
	 * @param list<string> $meta_keys Meta keys the capability may write.
	 * @return string '' when missing.
	 */
	public static function revision( $id, array $meta_keys ) {
		$p = self::port()->get( (int) $id );
		if ( null === $p ) {
			return '';
		}
		$meta = array();
		foreach ( $meta_keys as $k ) {
			$meta[ $k ] = $p['meta'][ $k ] ?? null;
		}
		return substr( hash( 'sha256', (string) json_encode( array( $p['type'], $p['status'], $p['title'], $p['content'], $p['excerpt'], $p['modified'], $meta ) ) ), 0, 20 );
	}

	/**
	 * Whether a target object belongs to the capability (right post type).
	 *
	 * @param array<string, mixed> $cap Capability.
	 * @param int                  $id  Post.
	 * @return bool
	 */
	public static function owns( array $cap, $id ) {
		$p = self::port()->get( (int) $id );
		return null !== $p && in_array( $p['type'], $cap['post_types'], true );
	}

	/**
	 * Validate a spec against the capability. Pure apart from nothing.
	 *
	 * @param array<string, mixed> $cap  Capability.
	 * @param mixed                $spec prepare() result.
	 * @return string|null Error code, null when valid.
	 */
	public static function invalid( array $cap, $spec ) {
		if ( ! is_array( $spec ) ) {
			return 'spec_not_array';
		}
		$allowed = array_merge( array_keys( self::FIELDS ), array( 'meta', 'post_type' ) );
		foreach ( array_keys( $spec ) as $k ) {
			if ( ! in_array( $k, $allowed, true ) ) {
				return 'spec_field_not_allowed';
			}
		}
		if ( isset( $spec['post_type'] ) && ! in_array( $spec['post_type'], $cap['post_types'], true ) ) {
			return 'spec_post_type_not_allowed';
		}
		foreach ( array_keys( self::FIELDS ) as $k ) {
			if ( isset( $spec[ $k ] ) && ! is_string( $spec[ $k ] ) ) {
				return 'spec_field_type';
			}
		}
		if ( isset( $spec['meta'] ) ) {
			if ( ! is_array( $spec['meta'] ) ) {
				return 'spec_meta_not_array';
			}
			foreach ( array_keys( $spec['meta'] ) as $mk ) {
				if ( ! in_array( (string) $mk, $cap['meta_keys'], true ) ) {
					return 'spec_meta_not_allowed';
				}
			}
		}
		return null;
	}

	/**
	 * Write a validated spec as a draft.
	 *
	 * @param array<string, mixed> $cap       Capability.
	 * @param array<string, mixed> $spec      Valid spec.
	 * @param int                  $object_id Existing draft, or 0 to create.
	 * @return array{ok:bool, error:string, object_id:int}
	 */
	public static function apply( array $cap, array $spec, $object_id ) {
		$fields = array();
		foreach ( self::FIELDS as $k => $wp ) {
			if ( isset( $spec[ $k ] ) ) {
				$fields[ $wp ] = (string) $spec[ $k ];
			}
		}
		$meta = isset( $spec['meta'] ) && is_array( $spec['meta'] ) ? $spec['meta'] : array();
		$port = self::port();
		if ( (int) $object_id > 0 ) {
			$p = $port->get( (int) $object_id );
			if ( null === $p || ! in_array( $p['type'], $cap['post_types'], true ) ) {
				return array( 'ok' => false, 'error' => 'object_forbidden', 'object_id' => 0 );
			}
			if ( 'draft' !== $p['status'] ) {
				return array( 'ok' => false, 'error' => 'object_not_draft', 'object_id' => 0 );
			}
			$ok = $port->update_draft( (int) $object_id, $fields, $meta );
			return array( 'ok' => (bool) $ok, 'error' => $ok ? '' : 'write_failed', 'object_id' => (int) $object_id );
		}
		$fields['post_type'] = isset( $spec['post_type'] ) ? (string) $spec['post_type'] : (string) $cap['post_types'][0];
		$id                  = (int) $port->insert_draft( $fields, $meta );
		return array( 'ok' => $id > 0, 'error' => $id > 0 ? '' : 'write_failed', 'object_id' => $id );
	}
}

/**
 * WordPress implementation. Every write passes post_status "draft"
 * explicitly and runs inside RWGC_Agent_Writes' publish guard.
 */
final class RWGC_Agent_WP_Post_Port implements RWGC_Agent_Post_Port {

	/**
	 * {@inheritdoc}
	 */
	public function get( $id ) {
		$p = function_exists( 'get_post' ) ? get_post( (int) $id ) : null;
		if ( ! $p instanceof WP_Post ) {
			return null;
		}
		$meta = array();
		foreach ( (array) get_post_meta( $p->ID ) as $k => $v ) {
			$meta[ $k ] = is_array( $v ) && 1 === count( $v ) ? maybe_unserialize( $v[0] ) : $v;
		}
		return array(
			'type'     => (string) $p->post_type,
			'status'   => (string) $p->post_status,
			'title'    => (string) $p->post_title,
			'content'  => (string) $p->post_content,
			'excerpt'  => (string) $p->post_excerpt,
			'modified' => (string) $p->post_modified_gmt,
			'meta'     => $meta,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function insert_draft( array $fields, array $meta ) {
		$fields['post_status'] = 'draft';
		$id                    = wp_insert_post( wp_slash( $fields ), true );
		if ( is_wp_error( $id ) || (int) $id <= 0 ) {
			return 0;
		}
		foreach ( $meta as $k => $v ) {
			update_post_meta( (int) $id, (string) $k, wp_slash( $v ) );
		}
		return (int) $id;
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_draft( $id, array $fields, array $meta ) {
		$fields['ID']          = (int) $id;
		$fields['post_status'] = 'draft';
		$res                   = wp_update_post( wp_slash( $fields ), true );
		if ( is_wp_error( $res ) ) {
			return false;
		}
		foreach ( $meta as $k => $v ) {
			update_post_meta( (int) $id, (string) $k, wp_slash( $v ) );
		}
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function force_draft( $id ) {
		$res = wp_update_post( array( 'ID' => (int) $id, 'post_status' => 'draft' ), true );
		return ! is_wp_error( $res );
	}

	/**
	 * {@inheritdoc}
	 */
	public function live_snapshot() {
		$out = array();
		if ( ! function_exists( 'get_posts' ) ) {
			return $out;
		}
		$posts = get_posts(
			array(
				'post_type'              => 'any',
				'post_status'            => array( 'publish', 'future', 'private' ),
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);
		foreach ( (array) $posts as $p ) {
			$row = $this->get( (int) $p->ID );
			if ( null !== $row ) {
				$out[ (int) $p->ID ] = array(
					'status'  => $row['status'],
					'title'   => $row['title'],
					'content' => $row['content'],
					'excerpt' => $row['excerpt'],
					'meta'    => $row['meta'],
				);
			}
		}
		return $out;
	}

	/**
	 * {@inheritdoc}
	 */
	public function restore_live( $id, array $row ) {
		$id = (int) $id;
		if ( ! get_post( $id ) ) {
			return false;
		}
		$res = wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_status'  => (string) ( $row['status'] ?? 'publish' ),
					'post_title'   => (string) ( $row['title'] ?? '' ),
					'post_content' => (string) ( $row['content'] ?? '' ),
					'post_excerpt' => (string) ( $row['excerpt'] ?? '' ),
				)
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$want = isset( $row['meta'] ) && is_array( $row['meta'] ) ? $row['meta'] : array();
		$have = $this->get( $id );
		$now  = is_array( $have ) ? $have['meta'] : array();
		foreach ( $now as $k => $v ) {
			if ( ! array_key_exists( $k, $want ) ) {
				delete_post_meta( $id, (string) $k );
			}
		}
		foreach ( $want as $k => $v ) {
			update_post_meta( $id, (string) $k, wp_slash( $v ) );
		}
		$check = $this->get( $id );
		return null !== $check && (string) $check['status'] === (string) ( $row['status'] ?? '' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function can_create( $type ) {
		$obj = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $type ) : null;
		return $obj && isset( $obj->cap->create_posts ) && current_user_can( $obj->cap->create_posts );
	}

	/**
	 * {@inheritdoc}
	 */
	public function can_edit( $id ) {
		return current_user_can( 'edit_post', (int) $id );
	}
}

/**
 * In-memory implementation (tests).
 */
final class RWGC_Agent_Memory_Post_Port implements RWGC_Agent_Post_Port {

	/** @var array<int, array<string, mixed>> */
	public $posts = array();

	/** @var list<string> Post types the user may create. */
	public $creatable = array();

	/** @var list<int> Posts the user may edit. */
	public $editable = array();

	/** @var int */
	private $next = 100;

	/** @var list<string> Every status ever written, in order (proves no live status). */
	public $written_statuses = array();

	/**
	 * {@inheritdoc}
	 */
	public function get( $id ) {
		return $this->posts[ (int) $id ] ?? null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function insert_draft( array $fields, array $meta ) {
		$id                       = $this->next++;
		$this->written_statuses[] = 'draft';
		$this->posts[ $id ]       = array(
			'type'     => (string) $fields['post_type'],
			'status'   => 'draft',
			'title'    => (string) ( $fields['post_title'] ?? '' ),
			'content'  => (string) ( $fields['post_content'] ?? '' ),
			'excerpt'  => (string) ( $fields['post_excerpt'] ?? '' ),
			'modified' => '2026-12-25 10:00:' . sprintf( '%02d', $id % 60 ),
			'meta'     => $meta,
		);
		$this->editable[] = $id;
		return $id;
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_draft( $id, array $fields, array $meta ) {
		if ( ! isset( $this->posts[ $id ] ) ) {
			return false;
		}
		$this->written_statuses[] = 'draft';
		$map                      = array( 'post_title' => 'title', 'post_content' => 'content', 'post_excerpt' => 'excerpt' );
		foreach ( $map as $wp => $k ) {
			if ( isset( $fields[ $wp ] ) ) {
				$this->posts[ $id ][ $k ] = (string) $fields[ $wp ];
			}
		}
		$this->posts[ $id ]['meta']     = array_merge( $this->posts[ $id ]['meta'], $meta );
		$this->posts[ $id ]['status']   = 'draft';
		$this->posts[ $id ]['modified'] = '2026-12-25 11:00:' . sprintf( '%02d', count( $this->written_statuses ) % 60 );
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function force_draft( $id ) {
		if ( ! isset( $this->posts[ $id ] ) ) {
			return false;
		}
		$this->posts[ $id ]['status'] = 'draft';
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function live_snapshot() {
		$out = array();
		foreach ( $this->posts as $id => $p ) {
			if ( in_array( (string) ( $p['status'] ?? '' ), array( 'publish', 'future', 'private' ), true ) ) {
				$out[ (int) $id ] = array(
					'status'  => (string) $p['status'],
					'title'   => (string) ( $p['title'] ?? '' ),
					'content' => (string) ( $p['content'] ?? '' ),
					'excerpt' => (string) ( $p['excerpt'] ?? '' ),
					'meta'    => isset( $p['meta'] ) && is_array( $p['meta'] ) ? $p['meta'] : array(),
				);
			}
		}
		return $out;
	}

	/**
	 * {@inheritdoc}
	 */
	public function restore_live( $id, array $row ) {
		$id = (int) $id;
		if ( ! isset( $this->posts[ $id ] ) ) {
			$this->posts[ $id ] = array(
				'type'     => 'page',
				'status'   => (string) ( $row['status'] ?? 'publish' ),
				'title'    => (string) ( $row['title'] ?? '' ),
				'content'  => (string) ( $row['content'] ?? '' ),
				'excerpt'  => (string) ( $row['excerpt'] ?? '' ),
				'modified' => '2026-12-25 12:00:00',
				'meta'     => isset( $row['meta'] ) && is_array( $row['meta'] ) ? $row['meta'] : array(),
			);
			return true;
		}
		$this->posts[ $id ]['status']  = (string) ( $row['status'] ?? $this->posts[ $id ]['status'] );
		$this->posts[ $id ]['title']   = (string) ( $row['title'] ?? $this->posts[ $id ]['title'] );
		$this->posts[ $id ]['content'] = (string) ( $row['content'] ?? $this->posts[ $id ]['content'] );
		$this->posts[ $id ]['excerpt'] = (string) ( $row['excerpt'] ?? $this->posts[ $id ]['excerpt'] );
		$this->posts[ $id ]['meta']    = isset( $row['meta'] ) && is_array( $row['meta'] ) ? $row['meta'] : array();
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function can_create( $type ) {
		return in_array( (string) $type, $this->creatable, true );
	}

	/**
	 * {@inheritdoc}
	 */
	public function can_edit( $id ) {
		return in_array( (int) $id, $this->editable, true );
	}
}
