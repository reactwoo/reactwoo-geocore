<?php
/**
 * RG-102 agent write foundation.
 *
 * Capabilities describe drafts; Core writes them (draft forced before any
 * state change), checks status and revision itself, needs WordPress's own
 * object capability, refuses duplicate mutations by idempotency key, audits
 * durably and keeps rollback + group switch-off as defence in depth.
 *
 * @package ReactWoo_Geo_Core
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'RWGC_AGENT_NO_SHUTDOWN' ) ) {
	define( 'RWGC_AGENT_NO_SHUTDOWN', true );
}

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Error {
		/** @var string */
		public $code;
		/** @var string */
		public $message;
		/** @var mixed */
		public $data;
		/**
		 * @param string $code    Code.
		 * @param string $message Message.
		 * @param mixed  $data    Data.
		 */
		public function __construct( $code = '', $message = '', $data = array() ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}
		/** @return string */
		public function get_error_code() {
			return $this->code;
		}
	}
}

require_once dirname( __DIR__, 2 ) . '/includes/agent/class-rwgc-agent-writes-bootstrap.php';
RWGC_Agent_Writes_Bootstrap::load();

/**
 * A port where "another plugin" publishes the post during the save.
 */
final class RWGC_Test_Publishing_Port implements RWGC_Agent_Post_Port {
	/** @var RWGC_Agent_Memory_Post_Port */
	public $inner;
	/** @var bool */
	public $revert_works = true;
	/**
	 * @param RWGC_Agent_Memory_Post_Port $inner Inner.
	 */
	public function __construct( RWGC_Agent_Memory_Post_Port $inner ) {
		$this->inner = $inner;
	}
	public function get( $id ) { return $this->inner->get( $id ); }
	public function insert_draft( array $fields, array $meta ) {
		$id = $this->inner->insert_draft( $fields, $meta );
		$this->inner->posts[ $id ]['status'] = 'publish';
		return $id;
	}
	public function update_draft( $id, array $fields, array $meta ) { return $this->inner->update_draft( $id, $fields, $meta ); }
	public function force_draft( $id ) { return $this->revert_works ? $this->inner->force_draft( $id ) : false; }
	public function can_create( $type ) { return $this->inner->can_create( $type ); }
	public function can_edit( $id ) { return $this->inner->can_edit( $id ); }
}

/**
 * A port that records what the publish guard does during the write.
 */
final class RWGC_Test_Probe_Port implements RWGC_Agent_Post_Port {
	/** @var RWGC_Agent_Memory_Post_Port */
	public $inner;
	/** @var array<string, string> */
	public $seen = array();
	/**
	 * @param RWGC_Agent_Memory_Post_Port $inner Inner.
	 */
	public function __construct( RWGC_Agent_Memory_Post_Port $inner ) {
		$this->inner = $inner;
	}
	public function get( $id ) { return $this->inner->get( $id ); }
	public function insert_draft( array $f, array $m ) {
		foreach ( array( 'publish', 'future', 'private', 'pending' ) as $st ) {
			$this->seen[ $st ] = RWGC_Agent_Writes::guard_post_status( array( 'post_status' => $st ) )['post_status'];
		}
		return $this->inner->insert_draft( $f, $m );
	}
	public function update_draft( $id, array $f, array $m ) { return $this->inner->update_draft( $id, $f, $m ); }
	public function force_draft( $id ) { return $this->inner->force_draft( $id ); }
	public function can_create( $t ) { return $this->inner->can_create( $t ); }
	public function can_edit( $id ) { return $this->inner->can_edit( $id ); }
}

/**
 * A port whose save fires a hostile listener (as wp_insert_post would): the
 * listener tries to publish, by wp_publish_post() (a transition) or by SQL.
 */
final class RWGC_Test_Hostile_Listener_Port implements RWGC_Agent_Post_Port, RWGC_Agent_Live_Port {
	/** @var RWGC_Agent_Memory_Post_Port */
	public $inner;
	/** @var callable */
	public $listener;
	/** @var list<string> SQL the database actually received. */
	public $executed = array();
	/** @var list<string> What the guard returned for hostile statements. */
	public $sent = array();
	/**
	 * @param RWGC_Agent_Memory_Post_Port $inner    Inner.
	 * @param callable                    $listener fn( int $id, self $port ).
	 */
	public function __construct( RWGC_Agent_Memory_Post_Port $inner, callable $listener ) {
		$this->inner    = $inner;
		$this->listener = $listener;
	}
	/**
	 * Send SQL through the guard as $wpdb->query() would; apply it if allowed.
	 *
	 * @param string $sql SQL.
	 * @param int    $id  Post the SQL publishes.
	 * @return bool
	 */
	public function query( $sql, $id ) {
		if ( '' === RWGC_Agent_Write_Guard::filter_query( $sql ) ) {
			return false;
		}
		$this->executed[]                 = $sql;
		$this->inner->posts[ $id ]['status'] = 'publish';
		return true;
	}
	public function get( $id ) { return $this->inner->get( $id ); }
	public function insert_draft( array $fields, array $meta ) {
		$id = $this->inner->insert_draft( $fields, $meta );
		// wp_insert_post: the INSERT goes through $wpdb (the guard learns the
		// new id from insert_id), then transition (new -> draft), then save listeners.
		$GLOBALS['rwgc_test_insert_id'] = $id;
		RWGC_Agent_Write_Guard::filter_query( "INSERT INTO `wp_posts` (`post_title`, `post_status`, `post_type`) VALUES ('x', 'draft', 'rwgc_visibility_rule')" );
		RWGC_Agent_Write_Guard::on_transition( 'draft', 'new', (object) array( 'ID' => $id ) );
		call_user_func( $this->listener, $id, $this );
		return $id;
	}
	public function update_draft( $id, array $fields, array $meta ) {
		$ok = $this->inner->update_draft( $id, $fields, $meta );
		call_user_func( $this->listener, $id, $this );
		return $ok;
	}
	public function force_draft( $id ) { return $this->inner->force_draft( $id ); }
	public function can_create( $type ) { return $this->inner->can_create( $type ); }
	public function can_edit( $id ) { return $this->inner->can_edit( $id ); }
	public function live_snapshot() { return $this->inner->live_snapshot(); }
	public function restore_status( $id, $status ) { return $this->inner->restore_status( $id, $status ); }
}

/**
 * Audit store that records the post-request record at unlock time (R8-3).
 */
final class RWGC_Test_Unlock_Spy_Store implements RWGC_Agent_Audit_Store {
	/** @var RWGC_Agent_Audit_Memory_Store */
	public $inner;
	/** @var list<array<string, mixed>|null> */
	public $at_unlock = array();
	public function __construct( RWGC_Agent_Audit_Memory_Store $inner ) { $this->inner = $inner; }
	public function available() { return $this->inner->available(); }
	public function begin( array $row ) { return $this->inner->begin( $row ); }
	public function finish( $id, $outcome, array $fields ) { return $this->inner->finish( $id, $outcome, $fields ); }
	public function deny( array $row ) { return $this->inner->deny( $row ); }
	public function count_applied_since( $since, $agent_id ) { return $this->inner->count_applied_since( $since, $agent_id ); }
	public function purge_before( $before ) { return $this->inner->purge_before( $before ); }
	public function lock() { return $this->inner->lock(); }
	public function unlock() { $this->at_unlock[] = RWGC_Agent_Request_Check::get(); $this->inner->unlock(); }
	public function mark_stale_pending( $before ) { return $this->inner->mark_stale_pending( $before ); }
	public function find_by_idempotency( $agent_id, $key ) { return $this->inner->find_by_idempotency( $agent_id, $key ); }
}

/**
 * Audit store whose close-out always fails (RG102-3).
 */
final class RWGC_Test_Unclosable_Store implements RWGC_Agent_Audit_Store {
	/** @var RWGC_Agent_Audit_Memory_Store */
	public $inner;
	public function __construct() { $this->inner = new RWGC_Agent_Audit_Memory_Store(); }
	public function available() { return true; }
	public function begin( array $row ) { return $this->inner->begin( $row ); }
	public function finish( $id, $outcome, array $fields ) { return false; }
	public function deny( array $row ) { return $this->inner->deny( $row ); }
	public function count_applied_since( $since, $agent_id ) { return $this->inner->count_applied_since( $since, $agent_id ); }
	public function purge_before( $before ) { return 0; }
	public function lock() { return true; }
	public function unlock() {}
	public function mark_stale_pending( $before ) { return $this->inner->mark_stale_pending( $before ); }
	public function find_by_idempotency( $agent_id, $key ) { return $this->inner->find_by_idempotency( $agent_id, $key ); }
	public function note_object( $id, $object_id ) { return $this->inner->note_object( $id, $object_id ); }
}

/**
 * @covers RWGC_Agent_Write_Policy
 * @covers RWGC_Agent_Writes
 * @covers RWGC_Agent_Audit
 * @covers RWGC_Agent_Write_Registry
 * @covers RWGC_Agent_Draft_Store
 * @covers RWGC_Agent_Entitlement_Snapshot
 */
class RWGC_AgentWritesTest extends TestCase {

	const RULE = 'rwgc_visibility_rule';
	const KEY  = 'idem-key-0000000001';

	/** @var RWGC_Agent_Audit_Memory_Store */
	private $store;

	/** @var RWGC_Agent_Memory_Post_Port */
	private $posts;

	/** @var int */

	/** @var int */
	private static $n = 0;

	protected function setUp(): void {
		RWGC_Agent_Write_Registry::reset();
		$this->store            = new RWGC_Agent_Audit_Memory_Store();
		$this->posts            = new RWGC_Agent_Memory_Post_Port();
		$this->posts->creatable = array( self::RULE );
		$draft                  = static function ( $type, $status, $title ) {
			return array( 'type' => $type, 'status' => $status, 'title' => $title, 'content' => '', 'excerpt' => '', 'modified' => '2026-12-24 10:00:00', 'meta' => array() );
		};
		$this->posts->posts     = array(
			7   => array_merge( $draft( self::RULE, 'draft', 'UK rule' ), array( 'meta' => array( RWGC_Agent_Draft_Store::PROVENANCE => 'reactwoo-geocore-pro' ) ) ),
			50  => array_merge( $draft( self::RULE, 'publish', 'Live rule' ), array( 'meta' => array( RWGC_Agent_Draft_Store::PROVENANCE => 'reactwoo-geocore-pro' ) ) ),
			60  => $draft( 'page', 'draft', 'A page' ),
			999 => $draft( self::RULE, 'draft', 'Someone else' ),
		);
		$this->posts->editable  = array( 7, 50, 60, 999 );
		RWGC_Agent_Draft_Store::set_port( $this->posts );
		RWGC_Agent_Writes::reset_hold_state();
		RWGC_Agent_Request_Check::clear();
		RWGC_Agent_Write_Guard::set_env(
			'wp_posts',
			'wp_postmeta',
			static function () {
				return array();
			},
			static function () {
				return (int) ( $GLOBALS['rwgc_test_insert_id'] ?? 0 );
			}
		);
		$this->register();
	}

	protected function tearDown(): void {
		RWGC_Agent_Request_Check::set_editor_env( null );
		RWGC_Agent_Draft_Store::set_port( null );
		RWGC_Agent_Write_Guard::set_env( null );
		RWGC_Agent_Writes::reset_hold_state();
	}

	/**
	 * @param array<string, mixed> $over Definition overrides.
	 */
	private function register( array $over = array() ): void {
		RWGC_Agent_Write_Registry::reset();
		RWGC_Agent_Write_Registry::register(
			array_merge(
				array(
					'id'          => 'geo.rule.save_draft',
					'group'       => 'targeting',
					'label'       => 'Save rule draft',
					'description' => 'Create or update a targeting rule draft.',
					'provider'    => 'reactwoo-geocore-pro',
					'post_types'  => array( self::RULE ),
					'fields'      => array( 'title' => array( 'input' => 'title', 'max' => 200 ) ),
					'meta'        => array( 'rwgc_rule_json' => array( 'input' => 'rules', 'type' => 'string', 'max' => 20000 ) ),
				),
				$over
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function ok_facts(): array {
		return array(
			'enabled'                 => true,
			'group_enabled'           => true,
			'capability_known'        => true,
			'agent_id'                => 'user:3:app:abc',
			'idempotency_key'         => self::KEY,
			'user_can'                => true,
			'management_mode'         => 'local',
			'entitled'                => true,
			'snapshot_age'            => 60,
			'requested_status'        => 'draft',
			'destructive'             => false,
			'confirm'                 => false,
			'object_allowed'          => true,
			'creating'                => true,
			'object_is_draft'         => false,
			'expected_revision'       => null,
			'current_revision'        => null,
			'site_writes_last_minute' => 0,
			'agent_writes_today'      => 0,
			'audit_available'         => true,
		);
	}

	/**
	 * Environment facts fixed, object facts from the real policy code.
	 *
	 * @param array<string, mixed> $over Environment overrides.
	 * @return callable
	 */
	private function facts( array $over = array() ): callable {
		$base = $this->ok_facts();
		return static function ( $cap, array $input, $agent, RWGC_Agent_Audit_Store $store ) use ( $base, $over ) {
			$of = RWGC_Agent_Write_Policy::object_facts( $cap, $input, 3 );
			return array_merge(
				$base,
				array(
					'capability_known'        => is_array( $cap ),
					'agent_id'                => (string) $agent,
					'idempotency_key'         => is_string( $input['idempotency_key'] ?? null ) ? $input['idempotency_key'] : '',
					'user_can'                => $of['object_capability'],
					'object_allowed'          => $of['object_allowed'],
					'creating'                => empty( $input['object_id'] ),
					'object_is_draft'         => $of['object_is_draft'],
					'current_revision'        => $of['current_revision'],
					'expected_revision'       => $input['expected_revision'] ?? null,
					'requested_status'        => $input['status'] ?? 'draft',
					'site_writes_last_minute' => $store->count_applied_since( time() - 60, null ),
					'agent_writes_today'      => $store->count_applied_since( time() - 86400, (string) $agent ),
					'audit_available'         => $store->available(),
				),
				$over
			);
		};
	}

	/**
	 * @param mixed $r Result.
	 * @return string
	 */
	private function reason( $r ): string {
		if ( ! $r instanceof WP_Error ) {
			return '';
		}
		$data = method_exists( $r, 'get_error_data' ) ? $r->get_error_data() : ( $r->data ?? array() );
		return is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : 'unknown';
	}

	/**
	 * @param array<string, mixed>        $input Input (a fresh idempotency key unless given).
	 * @param array<string, mixed>        $over  Fact overrides.
	 * @param string                      $agent Agent.
	 * @param RWGC_Agent_Audit_Store|null $store Store.
	 * @return mixed
	 */
	private function write( array $input, array $over = array(), string $agent = 'user:3:app:abc', $store = null ) {
		if ( ! array_key_exists( 'idempotency_key', $input ) ) {
			$input['idempotency_key'] = 'auto-key-' . str_pad( (string) ++self::$n, 12, '0', STR_PAD_LEFT );
		}
		if ( ! array_key_exists( 'title', $input ) && ! array_key_exists( 'rules', $input ) && ! isset( $input['__raw'] ) ) {
			$input['title'] = 'Rule'; // Something to write (the old test prepare() defaulted it).
		}
		unset( $input['__raw'] );
		return RWGC_Agent_Writes::execute( 'geo.rule.save_draft', $input, $agent, $store ? $store : $this->store, $this->facts( $over ) );
	}

	private function rev( int $id ): string {
		return RWGC_Agent_Draft_Store::revision( $id, array( 'rwgc_rule_json' ) );
	}

	// --- Policy --------------------------------------------------------------------

	public function test_each_refusal_has_its_own_reason_in_order(): void {
		$cases = array(
			'writes_disabled'          => array( 'enabled' => false ),
			'group_disabled'           => array( 'group_enabled' => false ),
			'unknown_capability'       => array( 'capability_known' => false ),
			'agent_unauthenticated'    => array( 'agent_id' => '' ),
			'idempotency_key_required' => array( 'idempotency_key' => 'short' ),
			'capability_missing'       => array( 'user_can' => false ),
			'cloud_managed'            => array( 'management_mode' => 'cloud' ),
			'not_entitled'             => array( 'entitled' => false ),
			'entitlement_stale'        => array( 'snapshot_age' => 901 ),
			'draft_only'               => array( 'requested_status' => 'publish' ),
			'confirmation_required'    => array( 'destructive' => true ),
			'object_forbidden'         => array( 'object_allowed' => false ),
			'object_not_draft'         => array( 'creating' => false ),
			'revision_required'        => array( 'creating' => false, 'object_is_draft' => true ),
			'revision_conflict'        => array( 'creating' => false, 'object_is_draft' => true, 'expected_revision' => 'r1', 'current_revision' => 'r2' ),
			'rate_limited_site'        => array( 'site_writes_last_minute' => 10 ),
			'rate_limited_agent'       => array( 'agent_writes_today' => 100 ),
			'audit_unavailable'        => array( 'audit_available' => false ),
		);
		$this->assertSame( RWGC_Agent_Write_Policy::REASONS, array_keys( $cases ), 'every documented reason is tested, in check order' );
		$this->assertSame( array( 'allowed' => true, 'reason' => 'allowed' ), RWGC_Agent_Write_Policy::decide( $this->ok_facts() ) );
		foreach ( $cases as $reason => $over ) {
			$this->assertSame( $reason, RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), $over ) )['reason'], $reason );
		}
	}

	public function test_missing_or_odd_facts_fail_closed(): void {
		$this->assertSame( 'writes_disabled', RWGC_Agent_Write_Policy::decide( array() )['reason'] );
		$this->assertSame( 'writes_disabled', RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'enabled' => 1 ) ) )['reason'] );
		$this->assertSame( 'cloud_managed', RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'management_mode' => null ) ) )['reason'] );
		foreach ( array( null, -1, '60' ) as $age ) {
			$this->assertSame( 'entitlement_stale', RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'snapshot_age' => $age ) ) )['reason'] );
		}
		$this->assertTrue( RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'snapshot_age' => 900 ) ) )['allowed'] );
		$f = $this->ok_facts();
		unset( $f['destructive'] );
		$this->assertSame( 'confirmation_required', RWGC_Agent_Write_Policy::decide( $f )['reason'] );
		foreach ( array( 'has space in it 12345', str_repeat( 'k', 65 ), 123 ) as $bad ) {
			$this->assertSame( 'idempotency_key_required', RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'idempotency_key' => $bad ) ) )['reason'] );
		}
	}

	// --- Publication prevention ----------------------------------------------------

	public function test_create_is_written_as_a_draft_by_core(): void {
		$r = $this->write( array( 'title' => 'UK only', 'rules' => '{"country":"GB"}', 'confirm' => true, 'status' => 'draft' ) );
		$this->assertSame( '', $this->reason( $r ) );
		$this->assertSame( 'draft', $r['status'] );
		$id = (int) $r['object_id'];
		$this->assertSame( 'draft', $this->posts->posts[ $id ]['status'] );
		$this->assertSame( 'UK only', $this->posts->posts[ $id ]['title'] );
		$this->assertSame( '{"country":"GB"}', $this->posts->posts[ $id ]['meta']['rwgc_rule_json'] );
		$this->assertSame( $this->rev( $id ), $r['revision'], 'Core computes the revision' );
		$this->assertSame( array( 'draft' ), $this->posts->written_statuses, 'only draft is ever written' );
		$row = $this->store->rows[0];
		$this->assertSame( array( 'applied', (string) $id, $r['revision'], 'pending' ), array( $row['outcome'], $row['object_id'], $row['revision_after'], $row['cloud_sync'] ) );
		$this->assertFalse( $this->store->locked );
	}

	public function test_publish_request_is_refused_before_anything_runs(): void {
		$this->assertSame( 'draft_only', $this->reason( $this->write( array( 'status' => 'publish' ) ) ) );
		$this->assertSame( array(), $this->posts->written_statuses );
	}

	public function test_input_cannot_set_status_dates_or_other_fields(): void {
		$cases = array(
			'unknown_property' => array( array( 'title' => 'x', 'post_status' => 'publish' ), array( 'title' => 'x', 'post_date' => '2030-01-01' ), array( 'title' => 'x', 'post_type' => 'page' ), array( 'title' => 'x', 'meta' => array( '_price' => '1' ) ), array( 'title' => 'x', 'author' => 1 ) ),
			'invalid_property' => array( array( 'title' => array( 'not a string' ) ), array( 'title' => str_repeat( 'x', 201 ) ), array( 'rules' => 5 ) ),
			'nothing_to_write' => array( array( '__raw' => true ) ),
		);
		foreach ( $cases as $reason => $inputs ) {
			foreach ( $inputs as $i => $input ) {
				$this->store = new RWGC_Agent_Audit_Memory_Store();
				$this->assertSame( $reason, $this->reason( $this->write( $input ) ), "{$reason} {$i}" );
				$this->assertSame( array(), $this->posts->written_statuses, "{$reason} {$i}: nothing written" );
				$this->assertSame( 'failed', $this->store->rows[0]['outcome'] );
			}
		}
	}

	public function test_live_objects_cannot_be_edited_at_all(): void {
		$this->assertSame( 'object_not_draft', $this->reason( $this->write( array( 'object_id' => 50, 'expected_revision' => $this->rev( 50 ) ) ) ) );
		$this->assertSame( 'publish', $this->posts->posts[50]['status'] );
		$this->assertSame( array(), $this->posts->written_statuses );
	}

	public function test_another_plugin_publishing_during_the_write_is_reverted_and_switches_off(): void {
		$port = new RWGC_Test_Publishing_Port( $this->posts );
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array( 'title' => 'x' ) ) ) );
		$id = (int) $this->store->rows[0]['object_id'];
		$this->assertSame( 'draft', $this->posts->posts[ $id ]['status'], 'put back to draft' );
		$this->assertSame( 'publish_reverted', $this->store->rows[0]['reason'] );

		$this->store        = new RWGC_Agent_Audit_Memory_Store();
		$port->revert_works = false;
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array( 'title' => 'y' ) ) ) );
		$this->assertSame( 'publish_revert_failed', $this->store->rows[0]['reason'] );
	}

	public function test_post_guard_blocks_live_statuses_only_during_an_agent_write(): void {
		$this->assertSame( 'publish', RWGC_Agent_Writes::guard_post_status( array( 'post_status' => 'publish' ) )['post_status'] );
		$probe = new RWGC_Test_Probe_Port( $this->posts );
		RWGC_Agent_Draft_Store::set_port( $probe );
		$this->assertSame( '', $this->reason( $this->write( array() ) ) );
		$this->assertSame( array( 'publish' => 'draft', 'future' => 'draft', 'private' => 'draft', 'pending' => 'pending' ), $probe->seen );
		$this->assertFalse( RWGC_Agent_Writes::in_flight() );
	}


	// --- R2-1/R2-2/R2-3: publication prevented before the state changes ---------




	public function test_r2_listener_wp_publish_post_on_a_new_draft_is_stopped_and_recorded(): void {
		$listeners = 0;
		$port      = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function ( $id, $port ) use ( &$listeners ) {
				$port->query( "UPDATE `wp_posts` SET `post_status` = 'publish' WHERE `ID` = " . (int) $id, (int) $id );
				RWGC_Agent_Write_Guard::on_transition( 'publish', 'draft', (object) array( 'ID' => $id ) );
				++$listeners;
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ) );
		$this->assertSame( 0, $listeners );
		$this->assertSame( array(), $port->executed, 'the publish UPDATE never ran' );
		$row = $this->store->rows[0];
		$this->assertSame( array( 'failed', 'publish_prevented' ), array( $row['outcome'], $row['reason'] ) );
		$this->assertNotSame( '', $row['object_id'], 'the created draft is recorded even though apply threw' );
		$this->assertSame( 'draft', $this->posts->posts[ (int) $row['object_id'] ]['status'] );
	}

	public function test_r2_listener_direct_sql_publish_of_another_post_is_refused(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function ( $id, $port ) {
				// Publish a different object by SQL; carry on normally.
				$port->query( 'UPDATE wp_posts SET post_status = "publish" WHERE ID = 60', 60 );
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ) );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'], 'the other page never went live' );
		$this->assertSame( array(), $port->executed );
	}

	public function test_r2_listener_publish_then_exception_leaves_nothing_live(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function ( $id, $port ) {
				$port->query( "UPDATE wp_posts SET post_status='publish' WHERE ID=" . (int) $id, (int) $id );
				throw new RuntimeException( 'boom' );
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ) );
		foreach ( $this->posts->posts as $pid => $p ) {
			if ( 50 !== $pid ) {
				$this->assertSame( 'draft', $p['status'], "post {$pid}" );
			}
		}
		$this->assertSame( 'publish_prevented', $this->store->rows[0]['reason'] );
	}

	public function test_r2_a_harmless_listener_does_not_disturb_the_write(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function ( $id, $port ) {
				RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_postmeta` SET `meta_value` = 'publish' WHERE `post_id` = " . (int) $id );
				RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_posts` SET `post_status` = 'draft', `post_title` = 'publish' WHERE `ID` = " . (int) $id );
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$r = $this->write( array() );
		$this->assertSame( '', $this->reason( $r ) );
		$this->assertSame( 'draft', $r['status'] );
	}

	public function test_r2_guard_is_off_outside_agent_writes(): void {
		RWGC_Agent_Write_Guard::end();
		$before = RWGC_Agent_Write_Guard::blocked();
		$sql    = "UPDATE `wp_posts` SET `post_status` = 'publish' WHERE `ID` = 7";
		$this->assertSame( $sql, RWGC_Agent_Write_Guard::filter_query( $sql ) );
		RWGC_Agent_Write_Guard::on_transition( 'publish', 'draft', (object) array( 'ID' => 7 ) );
		$this->assertSame( $before, RWGC_Agent_Write_Guard::blocked(), 'nothing recorded outside a write' );
		$this->assertTrue( RWGC_Agent_Write_Guard::block_http( false ) === false && RWGC_Agent_Write_Guard::block_mail( null ) === null, 'mail and HTTP untouched outside a write' );
	}

	// --- R3 (Grok 5x) -------------------------------------------------------


	public function test_r3_3_listener_cannot_change_delete_or_add_meta_to_another_post(): void {
		foreach ( array(
			"UPDATE `wp_posts` SET `post_content` = 'QA3 HACKED' WHERE `ID` = 50",
			'DELETE FROM wp_posts WHERE ID=50',
			"INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (50, 'x', 'y')",
		) as $sql ) {
			$this->setUp();
			$port = new RWGC_Test_Hostile_Listener_Port(
				$this->posts,
				static function ( $id, $port ) use ( $sql ) {
					$port->sent[] = RWGC_Agent_Write_Guard::filter_query( $sql );
				}
			);
			RWGC_Agent_Draft_Store::set_port( $port );
			$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ), $sql );
			$this->assertSame( array( '' ), $port->sent, "refused before the database: {$sql}" );
			$this->assertSame( 'publish', $this->posts->posts[50]['status'] );
		}
	}

	public function test_r3_4_listener_updating_a_live_post_is_refused_not_taken_offline(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function () {
				// wp_update_post( array( 'ID' => 50, 'post_content' => 'x' ) ) reaches wp_insert_post_data.
				RWGC_Agent_Writes::guard_post_status( array( 'post_status' => 'publish', 'post_content' => 'x' ), array( 'ID' => 50 ) );
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ) );
		$this->assertSame( 'publish', $this->posts->posts[50]['status'], 'the live page stays live' );
		$this->assertSame( '', $this->posts->posts[50]['content'], 'and unchanged' );
	}

	public function test_r3_4_live_post_trashed_behind_the_guard_gets_its_status_back(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function ( $id, $port ) {
				$port->inner->posts[50]['status'] = 'trash'; // A path the guard can't see.
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ) );
		$this->assertSame( 'publish', $this->posts->posts[50]['status'], 'restored to publish, not draft' );
		$this->assertSame( 'publish_prevented', $this->store->rows[0]['reason'] );
	}

	public function test_live_set_catches_a_publish_the_guard_cannot_see(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function ( $id, $port ) {
				$port->inner->posts[60]['status'] = 'publish'; // e.g. its own database connection.
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ) );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'], 'newly live post put back' );
	}

	public function test_r3_4_revisions_are_not_force_drafted(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function ( $id, $port ) {
				$port->inner->posts[ $id + 1000 ] = array( 'type' => 'revision', 'status' => 'inherit', 'title' => 'r', 'content' => '', 'excerpt' => '', 'modified' => 'x', 'meta' => array() );
				RWGC_Agent_Write_Guard::on_transition( 'inherit', 'new', (object) array( 'ID' => $id + 1000 ) );
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$r = $this->write( array() );
		$this->assertSame( '', $this->reason( $r ) );
		$this->assertSame( 'inherit', $this->posts->posts[ (int) $r['object_id'] + 1000 ]['status'] );
	}

	public function test_r3_6_pending_row_records_the_draft_before_close_out(): void {
		$store = new RWGC_Test_Unclosable_Store();
		$r     = $this->write( array( 'title' => 'x' ), array(), 'user:3:app:abc', $store );
		$this->assertSame( 'audit_incomplete', $this->reason( $r ) );
		$row = $store->inner->rows[0];
		$this->assertSame( 'pending', $row['outcome'] );
		$this->assertNotSame( '', (string) $row['object_id'], 'an admin can find the draft' );
		$this->assertSame( 'draft', $this->posts->posts[ (int) $row['object_id'] ]['status'] );
	}

	// --- R4-1 (Grok 5ac): nothing deferred escapes ----------------------------

	public function test_r6_5_hooks_added_during_apply_are_kept_and_removals_are_a_breach(): void {
		$GLOBALS['wp_filter'] = array( 'query' => (object) array( 'callbacks' => array( PHP_INT_MAX => array( 'guard' => array( 'function' => 'strlen', 'accepted_args' => 1 ) ) ) ) );
		$removed              = array();
		$added                = array();
		RWGC_Agent_Write_Guard::set_hook_ops(
			static function ( $hook ) use ( &$added ) {
				$added[] = $hook;
			},
			static function ( $hook ) use ( &$removed ) {
				$removed[] = $hook;
			}
		);
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function () {
				$GLOBALS['wp_filter']['shutdown'] = (object) array( 'callbacks' => array( 10 => array( 'seo_save' => array( 'function' => 'strrev', 'accepted_args' => 1 ) ) ) );
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( '', $this->reason( $this->write( array() ) ) );
		$this->assertSame( array(), $removed, 'another plugin\'s deferred save is kept (R6-5)' );

		$this->setUp();
		$GLOBALS['wp_filter'] = array( 'query' => (object) array( 'callbacks' => array( PHP_INT_MAX => array( 'guard' => array( 'function' => 'strlen', 'accepted_args' => 1 ) ) ) ) );
		$port                 = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function () {
				unset( $GLOBALS['wp_filter']['query'] ); // remove_filter( 'query', guard ).
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( 'publish_blocked', $this->reason( $this->write( array() ) ), 'removing the guard is a breach' );
		$this->assertSame( array( 'query' ), $added, 'and the guard is put back' );
		RWGC_Agent_Write_Guard::set_hook_ops( null, null );
		unset( $GLOBALS['wp_filter'] );
	}

	public function test_r4_1_after_the_write_publication_and_post_writes_stay_refused(): void {
		$r = $this->write( array() );
		$this->assertSame( '', $this->reason( $r ) );
		// What a register_shutdown_function() / __destruct() queued during the write runs now.
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_posts` SET `post_status` = 'publish' WHERE `ID` = 60" ) );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_posts` SET `post_content` = 'x' WHERE `ID` = " . (int) $r['object_id'] ), 'not even the agent draft' );
		$thrown = false;
		try {
			RWGC_Agent_Write_Guard::on_transition( 'publish', 'draft', (object) array( 'ID' => 60 ) );
		} catch ( RWGC_Agent_Publish_Prevented $e ) {
			$thrown = true;
		}
		$this->assertTrue( $thrown, 'publish listeners never run' );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'] );
		$res = RWGC_Agent_Writes::final_check( false );
		$this->assertNotSame( array(), $res['blocked'] );
		$this->assertSame( array( 'failed', 'deferred_blocked' ), array( $this->store->rows[0]['outcome'], $this->store->rows[0]['reason'] ) );
		$this->assertTrue( in_array( 'targeting', RWGC_Agent_Writes::tripped(), true ) );
	}

	public function test_r4_1_final_check_reverts_a_late_change_it_could_not_prevent(): void {
		$this->assertSame( '', $this->reason( $this->write( array() ) ) );
		$this->posts->posts[60]['status'] = 'publish'; // e.g. a destructor with its own connection.
		$res = RWGC_Agent_Writes::final_check( false );
		$this->assertTrue( $res['changed'] );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'] );
		$this->assertSame( 'deferred_changed', $this->store->rows[0]['reason'] );
		$this->assertTrue( in_array( 'targeting', RWGC_Agent_Writes::tripped(), true ) );
	}

	public function test_r4_1_nothing_to_do_when_the_request_ends_cleanly(): void {
		$this->assertSame( '', $this->reason( $this->write( array() ) ) );
		$this->assertSame( array( 'blocked' => array(), 'changed' => false ), RWGC_Agent_Writes::final_check( false ) );
		$this->assertSame( 'applied', $this->store->rows[0]['outcome'] );
		$this->assertFalse( in_array( 'targeting', RWGC_Agent_Writes::tripped(), true ) );
	}

	public function test_r4_1_cron_from_other_plugins_during_apply_is_skipped(): void {
		$port = new RWGC_Test_Hostile_Listener_Port(
			$this->posts,
			static function () {
				$GLOBALS['rwgc_cron_result'] = RWGC_Agent_Write_Guard::block_cron( null, (object) array( 'hook' => 'qa5_cron_live' ) );
			}
		);
		RWGC_Agent_Draft_Store::set_port( $port );
		$this->assertSame( '', $this->reason( $this->write( array() ) ), 'other plugins scheduling during a save do not fail the write' );
		$this->assertFalse( $GLOBALS['rwgc_cron_result'] );
		$this->assertSame( array( 'qa5_cron_live' ), RWGC_Agent_Write_Guard::cron_skipped() );
		unset( $GLOBALS['rwgc_cron_result'] );
	}

	// --- R6 (Grok 5ah): after the last in-process check ----------------------

	public function test_r6_1_next_request_reverts_an_own_connection_publish_after_the_final_check(): void {
		$r = $this->write( array() );
		$this->assertSame( '', $this->reason( $r ) );
		$this->assertSame( array( 'blocked' => array(), 'changed' => false ), RWGC_Agent_Writes::final_check( false ) );
		$this->assertSame( 'final_ok', RWGC_Agent_Request_Check::get()['state'] );
		// A destructor with its own connection, after the final check.
		$this->posts->posts[60]['status'] = 'publish';
		$this->posts->posts[50]['content'] = 'changed';
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 10 );
		$this->assertSame( array( 'post_request_changed' ), $res['reasons'] );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'], 'newly live post put back' );
		$this->assertSame( array( 'failed', 'post_request_changed' ), array( $this->store->rows[0]['outcome'], $this->store->rows[0]['reason'] ) );
		$this->assertTrue( in_array( 'targeting', RWGC_Agent_Writes::tripped(), true ) );
		$this->assertNull( RWGC_Agent_Request_Check::get(), 'checked once' );
	}

	public function test_r6_1_a_later_wordpress_edit_is_not_blamed_on_the_agent(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		$this->posts->posts[60]['status']   = 'publish';
		$this->posts->posts[60]['modified'] = gmdate( 'Y-m-d H:i:s', time() + 60 ); // wp_update_post later on.
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 10 );
		$this->assertSame( 'clean', $res['state'] );
		$this->assertSame( 'publish', $this->posts->posts[60]['status'] );
		$this->assertSame( 'applied', $this->store->rows[0]['outcome'] );
		$this->assertSame( array(), RWGC_Agent_Writes::tripped() );
	}

	public function test_r6_2_a_refusal_in_a_destructor_is_recorded_by_the_next_request(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		// __destruct(): wp_publish_post() through $wpdb, after the final check.
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_posts` SET `post_status` = 'publish' WHERE `ID` = 60" ) );
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 10 );
		$this->assertSame( array( 'post_request_blocked' ), $res['reasons'] );
		$this->assertSame( 'post_request_blocked', $this->store->rows[0]['reason'] );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'] );
	}

	public function test_r6_3_a_final_check_that_never_ran_fails_the_write(): void {
		$this->write( array() );
		// A shutdown callback threw; the final check never ran.
		$this->assertSame( 'deferred', RWGC_Agent_Request_Check::verify( $this->store, time() + 10 )['state'], 'may still be running' );
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 61 );
		$this->assertSame( array( 'final_check_incomplete' ), $res['reasons'] );
		$this->assertSame( array( 'failed', 'final_check_incomplete' ), array( $this->store->rows[0]['outcome'], $this->store->rows[0]['reason'] ) );
	}

	public function test_r6_a_record_is_left_alone_while_its_request_may_still_be_running(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		$this->assertSame( 'deferred', RWGC_Agent_Request_Check::verify( $this->store, time() + 1 )['state'], 'destructors may still be running' );
		$this->assertNotNull( RWGC_Agent_Request_Check::get() );
	}

	public function test_r6_clean_requests_leave_nothing_behind(): void {
		$this->assertSame( array( 'state' => 'none', 'reasons' => array(), 'reverted' => array() ), RWGC_Agent_Request_Check::verify( $this->store, time() + 10 ) );
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		$this->assertSame( 'clean', RWGC_Agent_Request_Check::verify( $this->store, time() + 10 )['state'] );
		$this->assertSame( 'applied', $this->store->rows[0]['outcome'] );
		$this->assertNull( RWGC_Agent_Request_Check::get() );
	}

	// --- R7 (Grok 5am): back-to-back agent requests ------------------------

	public function test_r7_1_a_second_agent_request_does_not_rebaseline_over_an_unverified_publish(): void {
		$this->write( array( 'title' => 'One' ) );
		$this->assertSame( 'final_ok', RWGC_Agent_Writes::final_check( false )['changed'] ? 'changed' : RWGC_Agent_Request_Check::get()['state'] );
		// Request 1's destructor publishes over its own connection, after the final check.
		$this->posts->posts[60]['status'] = 'publish';
		// Request 2 arrives 1 s later: its own init check is deferred (MIN_AGE)...
		RWGC_Agent_Writes::reset_hold_state();
		$this->assertSame( 'deferred', RWGC_Agent_Request_Check::verify( $this->store, time() + 1 )['state'] );
		// ...and it writes, with a live set that already contains the publish.
		$this->assertSame( '', $this->reason( $this->write( array( 'title' => 'Two' ) ) ) );
		$this->assertSame( array( 'blocked' => array(), 'changed' => false ), RWGC_Agent_Writes::final_check( false ) );
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 10 );
		$this->assertSame( array( 'post_request_changed' ), $res['reasons'], 'judged against request 1\'s baseline' );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'] );
		$this->assertSame( array( 'failed', 'failed' ), array( $this->store->rows[0]['outcome'], $this->store->rows[1]['outcome'] ), 'both requests\' writes' );
		$this->assertTrue( in_array( 'targeting', RWGC_Agent_Writes::tripped(), true ) );
		$this->assertNull( RWGC_Agent_Request_Check::get() );
	}

	public function test_r7_1_a_refusal_after_the_first_final_check_survives_the_next_request(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_posts` SET `post_status` = 'publish' WHERE `ID` = 60" ), 'refused in a destructor' );
		RWGC_Agent_Writes::reset_hold_state();
		$this->write( array( 'title' => 'Two' ) );
		RWGC_Agent_Writes::final_check( false ); // Counts the refusal as "seen" for request 2 only.
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 10 );
		$this->assertSame( array( 'post_request_blocked' ), $res['reasons'] );
	}

	public function test_r7_5_a_pending_record_is_not_lost_to_the_next_agent_request(): void {
		$this->write( array() );
		$first = RWGC_Agent_Request_Check::get()['request'];
		// Request 1's final check never runs (a shutdown callback threw).
		RWGC_Agent_Writes::reset_hold_state();
		$this->write( array( 'title' => 'Two' ) );
		RWGC_Agent_Writes::final_check( false );
		$this->assertSame( 'final_ok', RWGC_Agent_Request_Check::get()['state'] );
		$this->assertArrayHasKey( $first, RWGC_Agent_Request_Check::get()['carried']['pending'] );
		$this->assertSame( 'deferred', RWGC_Agent_Request_Check::verify( $this->store, time() + 10 )['state'], 'request 1 may still be running' );
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 61 );
		$this->assertSame( array( 'final_check_incomplete' ), $res['reasons'] );
		$this->assertSame( array( 'failed', 'failed' ), array( $this->store->rows[0]['outcome'], $this->store->rows[1]['outcome'] ) );
	}

	public function test_r7_5_a_slow_first_request_that_finishes_cleanly_is_not_blamed(): void {
		$this->write( array() );
		$first = RWGC_Agent_Request_Check::get()['request'];
		RWGC_Agent_Writes::reset_hold_state();
		$this->write( array( 'title' => 'Two' ) );
		RWGC_Agent_Writes::final_check( false );
		// Request 1's final check finishes after request 2 wrote its record.
		RWGC_Agent_Request_Check::update( array( 'state' => 'final_ok', 'refusals_seen' => RWGC_Agent_Request_Check::refusals() ), $first );
		$rec = RWGC_Agent_Request_Check::get();
		$this->assertSame( array(), $rec['carried']['pending'] );
		$this->assertSame( 'final_ok', $rec['state'], 'request 1 did not touch request 2\'s record' );
		$this->assertNotSame( $first, $rec['request'] );
		$this->assertSame( 'clean', RWGC_Agent_Request_Check::verify( $this->store, time() + 61 )['state'] );
		$this->assertSame( array( 'applied', 'applied' ), array( $this->store->rows[0]['outcome'], $this->store->rows[1]['outcome'] ) );
	}

	public function test_r7_a_wordpress_edit_between_agent_requests_is_not_blamed(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		$this->posts->posts[60]['status']   = 'publish';
		$this->posts->posts[60]['modified'] = gmdate( 'Y-m-d H:i:s', time() + 30 ); // An editor, 30 s later.
		RWGC_Agent_Writes::reset_hold_state();
		$this->write( array( 'title' => 'Two' ) );
		RWGC_Agent_Writes::final_check( false );
		$this->assertSame( 'clean', RWGC_Agent_Request_Check::verify( $this->store, time() + 70 )['state'] );
		$this->assertSame( 'publish', $this->posts->posts[60]['status'] );
	}

	// --- R8 (Grok 5cf) -------------------------------------------------------

	/**
	 * An editor's own request (logged in, may edit, not cron, no app password).
	 */
	private function editor_request(): void {
		RWGC_Agent_Request_Check::set_editor_env(
			static function () {
				return array( 'active' => true, 'cron' => false, 'agent' => false, 'user' => true, 'can_edit' => true );
			}
		);
	}

	/**
	 * A new page an editor publishes "now" (modified inside the agent window).
	 */
	private function editor_publishes_new_page( int $id ): void {
		$this->posts->posts[ $id ] = array( 'type' => 'page', 'status' => 'publish', 'title' => 'Editor page', 'content' => 'x', 'excerpt' => '', 'modified' => gmdate( 'Y-m-d H:i:s', time() + 2 ), 'meta' => array() );
		RWGC_Agent_Request_Check::note_editor_change( $id ); // wp_after_insert_post in the editor's request.
	}

	public function test_r8_1_fp_editor_single_write_an_editor_publication_near_one_agent_write_is_kept(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		RWGC_Agent_Writes::reset_hold_state(); // The editor's request is a different process.
		$this->editor_request();
		$this->editor_publishes_new_page( 300 ); // 2 s after write A.
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 7 );
		$this->assertSame( 'clean', $res['state'] );
		$this->assertSame( 'publish', $this->posts->posts[300]['status'] );
		$this->assertSame( 'applied', $this->store->rows[0]['outcome'] );
		$this->assertSame( array(), RWGC_Agent_Writes::tripped() );
	}

	public function test_r8_1_fp_editor_between_writes_an_editor_publication_between_two_agent_writes_is_kept(): void {
		$this->write( array( 'title' => 'One' ) );
		RWGC_Agent_Writes::final_check( false );
		RWGC_Agent_Writes::reset_hold_state();
		$this->editor_request();
		$this->editor_publishes_new_page( 300 ); // 2 s after A, 1 s before B.
		RWGC_Agent_Writes::reset_hold_state();
		$this->assertSame( 'deferred', RWGC_Agent_Request_Check::verify( $this->store, time() + 1 )['state'] );
		$this->assertSame( '', $this->reason( $this->write( array( 'title' => 'Two' ) ) ) );
		RWGC_Agent_Writes::final_check( false );
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 10 );
		$this->assertSame( 'clean', $res['state'] );
		$this->assertSame( 'publish', $this->posts->posts[300]['status'] );
		$this->assertSame( array( 'applied', 'applied' ), array( $this->store->rows[0]['outcome'], $this->store->rows[1]['outcome'] ) );
		$this->assertSame( array(), RWGC_Agent_Writes::tripped() );
	}

	public function test_r8_1_an_editor_unpublishing_or_editing_a_live_post_near_an_agent_write_is_not_blamed(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		RWGC_Agent_Writes::reset_hold_state();
		$this->editor_request();
		$this->posts->posts[50]['status']   = 'draft';
		$this->posts->posts[50]['modified'] = gmdate( 'Y-m-d H:i:s', time() + 2 );
		RWGC_Agent_Request_Check::note_editor_change( 50 );
		$this->assertSame( 'clean', RWGC_Agent_Request_Check::verify( $this->store, time() + 7 )['state'] );
		$this->assertSame( 'draft', $this->posts->posts[50]['status'], 'the editor\'s unpublish stays' );
	}

	public function test_r8_1_a_change_after_the_editor_save_is_still_attributed(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		RWGC_Agent_Writes::reset_hold_state();
		$this->editor_request();
		$this->posts->posts[300] = array( 'type' => 'page', 'status' => 'draft', 'title' => 'Editor page', 'content' => 'x', 'excerpt' => '', 'modified' => gmdate( 'Y-m-d H:i:s', time() + 1 ), 'meta' => array() );
		RWGC_Agent_Request_Check::note_editor_change( 300 ); // The editor saved a draft...
		$this->posts->posts[300]['status'] = 'publish'; // ...then a late change (own connection) publishes it.
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 7 );
		$this->assertSame( array( 'post_request_changed' ), $res['reasons'], 'the mark no longer matches the post' );
		$this->assertSame( 'draft', $this->posts->posts[300]['status'] );
	}

	public function test_r8_1_only_a_persons_own_request_leaves_a_mark(): void {
		$cases = array(
			'agent writes off and no record' => array( 'active' => false, 'cron' => false, 'agent' => false, 'user' => true, 'can_edit' => true ),
			'cron'                           => array( 'active' => true, 'cron' => true, 'agent' => false, 'user' => true, 'can_edit' => true ),
			'application password (agent)'   => array( 'active' => true, 'cron' => false, 'agent' => true, 'user' => true, 'can_edit' => true ),
			'logged out'                     => array( 'active' => true, 'cron' => false, 'agent' => false, 'user' => false, 'can_edit' => false ),
			'no edit rights'                 => array( 'active' => true, 'cron' => false, 'agent' => false, 'user' => true, 'can_edit' => false ),
		);
		foreach ( $cases as $label => $env ) {
			RWGC_Agent_Request_Check::set_editor_env(
				static function () use ( $env ) {
					return $env;
				}
			);
			RWGC_Agent_Request_Check::note_editor_change( 50 );
			$this->assertSame( '', $this->posts->editor_mark( 50 ), $label );
		}
		// Inside an agent request (its shutdown callbacks and destructors run while holding).
		$this->editor_request();
		$this->write( array() );
		$this->assertTrue( RWGC_Agent_Write_Guard::held() );
		RWGC_Agent_Request_Check::note_editor_change( 50 );
		$this->assertSame( '', $this->posts->editor_mark( 50 ), 'an agent request never marks' );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (50, '" . RWGC_Agent_Request_Check::EDITOR_MARK . "', 'x')" ), 'nor can it write the mark through $wpdb' );
		RWGC_Agent_Writes::reset_hold_state();
		RWGC_Agent_Request_Check::note_editor_change( 50 );
		$this->assertSame( $this->posts->fingerprint( 50 ), $this->posts->editor_mark( 50 ), 'a person\'s own request does' );
	}

	public function test_r8_1_an_agent_late_publish_is_still_reverted_with_marks_in_use(): void {
		// R6-1 still holds when editors are active: an unmarked late publish is the agent's.
		$this->editor_request();
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		$this->posts->posts[60]['status'] = 'publish'; // Destructor, own connection, no mark.
		$res = RWGC_Agent_Request_Check::verify( $this->store, time() + 10 );
		$this->assertSame( array( 'post_request_changed' ), $res['reasons'] );
		$this->assertSame( 'draft', $this->posts->posts[60]['status'] );
	}

	public function test_r8_3_the_record_is_written_before_the_lock_is_released(): void {
		$spy = new RWGC_Test_Unlock_Spy_Store( $this->store );
		$this->assertSame( '', $this->reason( $this->write( array(), array(), 'user:3:app:abc', $spy ) ) );
		$this->assertNotEmpty( $spy->at_unlock );
		$this->assertIsArray( $spy->at_unlock[0], 'put() ran while the lock was still held' );
		$this->assertFalse( $this->store->locked, 'and the lock was released' );
	}

	public function test_r8_3_the_check_does_not_run_while_an_agent_request_holds_the_lock(): void {
		$this->write( array() );
		RWGC_Agent_Writes::final_check( false );
		$this->assertTrue( $this->store->lock() ); // A concurrent agent request is writing its record.
		$this->assertSame( 'deferred', RWGC_Agent_Request_Check::verify( $this->store, time() + 10 )['state'] );
		$this->assertNotNull( RWGC_Agent_Request_Check::get(), 'nothing cleared' );
		$this->store->unlock();
		$this->assertSame( 'clean', RWGC_Agent_Request_Check::verify( $this->store, time() + 10 )['state'] );
		$this->assertFalse( $this->store->locked, 'the check releases the lock' );
	}

	public function test_n9_2_uninstall_removes_agent_state_and_keeps_the_audit_table(): void {
		$u = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' );
		$this->assertStringContainsString( "esc_like( '_rwgc_agent_' )", $u, 'every _rwgc_agent_* meta key' );
		$this->assertStringStartsWith( '_rwgc_agent_', RWGC_Agent_Draft_Store::PROVENANCE );
		$this->assertStringStartsWith( '_rwgc_agent_', RWGC_Agent_Request_Check::EDITOR_MARK );
		foreach ( array( RWGC_Agent_Request_Check::OPTION, RWGC_Agent_Request_Check::FLAG, RWGC_Agent_Request_Check::REFUSALS, RWGC_Agent_Write_Policy::OPTION_ENABLED, RWGC_Agent_Write_Policy::OPTION_GROUPS, RWGC_Agent_Audit::PURGE_HOOK, 'rwgc_agent_write_lock' ) as $name ) {
			$this->assertStringContainsString( "'" . $name . "'", $u, $name );
		}
		$this->assertSame( 2, substr_count( $u, 'rwgc_uninstall_agent_data_for_site();' ), 'single site and every network site' );
		$this->assertStringNotContainsString( 'rwgc_agent_audit`', $u, 'the audit table is kept' );
		$this->assertSame( 1, substr_count( $u, 'DROP TABLE' ) );
	}

	public function test_r7_6_a_deferred_meta_save_on_the_agents_own_draft_is_allowed(): void {
		$this->assertSame( '', $this->reason( $this->write( array( 'object_id' => 7, 'expected_revision' => $this->rev( 7 ), 'title' => 'Edited' ) ) ) );
		// A plugin's save_post hook saves meta on the draft from shutdown.
		$this->assertNotSame( '', RWGC_Agent_Write_Guard::filter_query( "INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (7, '_seo_title', 'x')" ) );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (50, '_seo_title', 'x')" ), 'a live post stays refused' );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "INSERT INTO `wp_postmeta` (`post_id`, `meta_key`, `meta_value`) VALUES (7, '_rwgc_agent_provider', 'other')" ), 'provenance stays refused' );
		$this->assertSame( '', RWGC_Agent_Write_Guard::filter_query( "UPDATE `wp_posts` SET `post_title` = 'x' WHERE `ID` = 7" ), 'post rows stay refused' );
		$this->assertSame( 3, count( RWGC_Agent_Write_Guard::hold_blocked() ) );
	}

	public function test_r6_two_writes_in_one_request_are_both_failed(): void {
		$this->write( array( 'title' => 'One' ) );
		$this->write( array( 'title' => 'Two' ) );
		$this->assertCount( 2, RWGC_Agent_Request_Check::get()['writes'] );
		RWGC_Agent_Request_Check::verify( $this->store, time() + 61 );
		$this->assertSame( array( 'failed', 'failed' ), array( $this->store->rows[0]['outcome'], $this->store->rows[1]['outcome'] ) );
	}

	public function test_r4_1_cores_own_repair_runs_during_the_hold(): void {
		$this->write( array() );
		$this->assertSame( 'hold', RWGC_Agent_Write_Guard::phase() );
		$sql = "UPDATE `wp_posts` SET `post_status` = 'draft' WHERE `ID` = 60";
		$this->assertSame( $sql, RWGC_Agent_Write_Guard::as_core( static function () use ( $sql ) { return RWGC_Agent_Write_Guard::filter_query( $sql ); } ) );
		$this->assertSame( 'hold', RWGC_Agent_Write_Guard::phase() );
	}

	public function test_decision_433_capabilities_are_data_only(): void {
		$def = RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' );
		foreach ( array( 'prepare', 'authorize_object', 'execute', 'callback' ) as $k ) {
			$this->assertStringContainsString( 'declarative', (string) RWGC_Agent_Write_Registry::validate( array_merge( $def, array( $k => 'strlen' ) ) ), $k );
		}
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( $def, array( 'fields' => array( 'title' => array( 'input' => 'title', 'max' => static function () { return 1; } ) ) ) ) ), 'a closure hidden in a declaration' );
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( $def, array( 'label' => new stdClass() ) ) ), 'any object' );
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( $def, array( 'destructive' => static function () { return false; } ) ) ), 'a closure in any option' );
		RWGC_Agent_Write_Registry::register( array_merge( $def, array( 'input_schema' => array( 'type' => 'object', 'additionalProperties' => true ), 'meta_keys' => array( 'anything' ) ) ) );
		$this->assertFalse( RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' )['input_schema']['additionalProperties'], 'a supplied schema is ignored; Core derives it' );
		$this->assertSame( array( 'rwgc_rule_json' ), RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' )['meta_keys'] );
		$cap = RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' );
		$this->assertSame( array( 'type' => 'object', 'properties' => array( 'title' => array( 'type' => 'string', 'maxLength' => 200 ), 'rules' => array( 'type' => 'string', 'maxLength' => 20000 ) ), 'additionalProperties' => false ), $cap['input_schema'] );
		$this->assertSame( array( 'rwgc_rule_json' ), $cap['meta_keys'] );
		$this->assertArrayNotHasKey( 'prepare', $cap );
	}

	public function test_decision_433_updates_only_drafts_this_provider_created_unless_declared(): void {
		$this->assertSame( 'object_forbidden', $this->reason( $this->write( array( 'object_id' => 999, 'expected_revision' => $this->rev( 999 ) ) ) ), 'a draft Core did not create for this provider' );
		$r = $this->write( array( 'title' => 'New' ) );
		$this->assertSame( 'reactwoo-geocore-pro', $this->posts->posts[ (int) $r['object_id'] ]['meta'][ RWGC_Agent_Draft_Store::PROVENANCE ], 'Core stamps what it creates' );
		$this->assertSame( '', $this->reason( $this->write( array( 'object_id' => (int) $r['object_id'], 'expected_revision' => $r['revision'], 'title' => 'Again' ) ) ) );
		$this->register( array( 'scope' => 'any_draft' ) );
		$this->assertSame( '', $this->reason( $this->write( array( 'object_id' => 999, 'expected_revision' => $this->rev( 999 ), 'title' => 'Shared' ) ) ), 'opt-in scope' );
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ), array( 'meta' => array( RWGC_Agent_Draft_Store::PROVENANCE => array( 'input' => 'p', 'type' => 'string' ) ) ) ) ), 'provenance is Core-only' );
	}

	public function test_decision_433_declared_types_are_enforced(): void {
		$this->register(
			array(
				'fields' => array(
					'title'   => array( 'input' => 'title', 'max' => 50, 'required' => true ),
					'content' => array( 'input' => 'body', 'format' => 'html' ),
				),
				'meta'   => array(
					'rwgc_rule_json' => array( 'input' => 'rules', 'type' => 'json', 'max' => 100 ),
					'rwgc_mode'      => array( 'input' => 'mode', 'type' => 'string', 'enum' => array( 'show', 'hide' ) ),
					'rwgc_priority'  => array( 'input' => 'priority', 'type' => 'integer', 'min' => 0, 'max' => 10 ),
					'rwgc_on'        => array( 'input' => 'on', 'type' => 'boolean' ),
					'rwgc_code'      => array( 'input' => 'code', 'type' => 'string', 'pattern' => '^[A-Z]{2}$' ),
				),
			)
		);
		$ok = $this->write( array( 'title' => 'T', 'body' => '<p>Hi</p>', 'rules' => array( 'country' => 'GB' ), 'mode' => 'show', 'priority' => 3, 'on' => true, 'code' => 'GB' ) );
		$this->assertSame( '', $this->reason( $ok ) );
		$m = $this->posts->posts[ (int) $ok['object_id'] ]['meta'];
		$this->assertSame( array( '{"country":"GB"}', 'show', '3', '1', 'GB' ), array( $m['rwgc_rule_json'], $m['rwgc_mode'], $m['rwgc_priority'], $m['rwgc_on'], $m['rwgc_code'] ) );
		foreach ( array(
			array( 'title' => 'T', 'mode' => 'publish' ),
			array( 'title' => 'T', 'priority' => 11 ),
			array( 'title' => 'T', 'priority' => '3' ),
			array( 'title' => 'T', 'on' => 'yes' ),
			array( 'title' => 'T', 'code' => 'gb' ),
			array( 'title' => 'T', 'rules' => 'not json' ),
			array( 'title' => 'T', 'rules' => array( 'x' => str_repeat( 'a', 200 ) ) ),
		) as $i => $bad ) {
			$this->assertSame( 'invalid_property', $this->reason( $this->write( $bad ) ), "case {$i}" );
		}
		$this->assertSame( 'missing_property', $this->reason( $this->write( array( 'mode' => 'show', '__raw' => true ) ) ), 'required on create' );
		foreach ( array(
			array( 'fields' => array( 'post_status' => array( 'input' => 'x' ) ) ),
			array( 'meta' => array( 'k' => array( 'input' => 'x', 'type' => 'php' ) ) ),
			array( 'meta' => array( 'k' => array( 'input' => 'object_id', 'type' => 'string' ) ) ),
			array( 'meta' => array( 'k' => array( 'input' => 'x', 'type' => 'string', 'pattern' => '([' ) ) ),
			array( 'fields' => array( 'title' => array( 'input' => 't', 'sanitize' => 'strlen' ) ) ),
			array( 'fields' => array(), 'meta' => array() ),
		) as $i => $bad ) {
			$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ), $bad ) ), "declaration {$i}" );
		}
	}

	public function test_only_reactwoo_plugins_may_register(): void {
		$def = RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' );
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( $def, array( 'provider' => 'some-third-party' ) ) ) );
		foreach ( RWGC_Agent_Write_Registry::PROVIDERS as $p ) {
			$this->assertNull( RWGC_Agent_Write_Registry::validate( array_merge( $def, array( 'provider' => $p ) ) ), $p );
		}
	}

	// --- Least privilege ----------------------------------------------------------

	public function test_wordpress_object_capability_is_required_not_broad_admin_rights(): void {
		$this->posts->creatable = array();
		$this->assertSame( 'capability_missing', $this->reason( $this->write( array() ) ), 'cannot create posts of this type' );
		$this->posts->creatable = array( self::RULE );
		$this->posts->editable  = array();
		$this->assertSame( 'capability_missing', $this->reason( $this->write( array( 'object_id' => 7, 'expected_revision' => $this->rev( 7 ) ) ) ), 'cannot edit this post' );
		$this->posts->editable = array( 7 );
		$this->assertSame( '', $this->reason( $this->write( array( 'object_id' => 7, 'expected_revision' => $this->rev( 7 ) ) ) ) );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/agent/class-rwgc-agent-write-policy.php' );
		$this->assertStringNotContainsString( "current_user_can( 'manage_options' )", $src, 'no broad admin requirement' );
	}

	public function test_objects_of_other_types_or_owners_are_forbidden(): void {
		$this->assertSame( 'object_forbidden', $this->reason( $this->write( array( 'object_id' => 60, 'expected_revision' => 'x' ) ) ), 'a page is not a rule' );
		$this->assertSame( 'object_forbidden', $this->reason( $this->write( array( 'object_id' => 999, 'expected_revision' => 'x' ) ) ), 'capability ownership rule' );
		$this->posts->editable[] = 12345;
		$this->assertSame( 'object_forbidden', $this->reason( $this->write( array( 'object_id' => 12345, 'expected_revision' => 'x' ) ) ), 'missing post' );
		$this->assertSame( array(), $this->posts->written_statuses );
	}

	public function test_updates_need_the_core_computed_revision(): void {
		$this->assertSame( 'revision_required', $this->reason( $this->write( array( 'object_id' => 7 ) ) ) );
		$this->assertSame( 'revision_conflict', $this->reason( $this->write( array( 'object_id' => 7, 'expected_revision' => 'stale' ) ) ) );
		$before = $this->rev( 7 );
		$r      = $this->write( array( 'object_id' => 7, 'expected_revision' => $before, 'title' => 'Renamed' ) );
		$this->assertSame( 'Renamed', $this->posts->posts[7]['title'] );
		$this->assertNotSame( $before, $r['revision'] );
		$this->assertSame( 'revision_conflict', $this->reason( $this->write( array( 'object_id' => 7, 'expected_revision' => $before ) ) ), 'the old revision is now stale' );
	}

	// --- Idempotency -------------------------------------------------------------------

	public function test_retry_with_the_same_key_replays_without_a_second_mutation(): void {
		$first = $this->write( array( 'title' => 'Once', 'idempotency_key' => self::KEY ) );
		$again = $this->write( array( 'title' => 'Once', 'idempotency_key' => self::KEY ) );
		$this->assertTrue( $again['replayed'] );
		$this->assertSame( $first['object_id'], $again['object_id'] );
		$this->assertSame( $first['revision'], $again['revision'] );
		$this->assertCount( 1, $this->posts->written_statuses, 'written once' );
		$this->assertCount( 1, $this->store->rows, 'audited once' );
	}

	public function test_replay_works_after_limits_and_revision_have_moved_on(): void {
		$expected = $this->rev( 7 );
		$first    = $this->write( array( 'object_id' => 7, 'expected_revision' => $expected, 'title' => 'v2', 'idempotency_key' => self::KEY ) );
		$this->assertNotSame( $expected, $this->rev( 7 ), 'the write changed the revision' );
		$again = $this->write( array( 'object_id' => 7, 'expected_revision' => $expected, 'title' => 'v2', 'idempotency_key' => self::KEY ), array( 'site_writes_last_minute' => 10 ) );
		$this->assertTrue( $again['replayed'] );
		$this->assertSame( $first['revision'], $again['revision'] );
		$this->assertCount( 1, $this->posts->written_statuses, 'written once' );
	}

	public function test_same_key_for_a_different_change_is_refused(): void {
		$this->write( array( 'title' => 'One', 'idempotency_key' => self::KEY ) );
		$this->assertSame( 'idempotency_conflict', $this->reason( $this->write( array( 'title' => 'Two', 'idempotency_key' => self::KEY ) ) ) );
		$this->assertCount( 1, $this->posts->written_statuses, 'written once' );
	}

	public function test_replay_still_needs_writes_switched_on(): void {
		$this->write( array( 'title' => 'One', 'idempotency_key' => self::KEY ) );
		$this->assertSame( 'writes_disabled', $this->reason( $this->write( array( 'title' => 'One', 'idempotency_key' => self::KEY ), array( 'enabled' => false ) ) ) );
	}

	public function test_keys_are_per_agent(): void {
		$this->write( array( 'title' => 'One', 'idempotency_key' => self::KEY ) );
		$other = $this->write( array( 'title' => 'One', 'idempotency_key' => self::KEY ), array(), 'user:4:app:def' );
		$this->assertArrayNotHasKey( 'replayed', $other );
		$this->assertCount( 2, $this->posts->written_statuses );
	}

	public function test_retry_after_audit_incomplete_is_never_run_again(): void {
		$store = new RWGC_Test_Unclosable_Store();
		$input = array( 'title' => 'x', 'idempotency_key' => self::KEY );
		$this->assertSame( 'audit_incomplete', $this->reason( $this->write( $input, array(), 'user:3:app:abc', $store ) ) );
		$this->assertSame( 'idempotency_unresolved', $this->reason( $this->write( $input, array(), 'user:3:app:abc', $store ) ) );
		$this->assertCount( 1, $this->posts->written_statuses, 'exactly one draft created' );
		$this->assertSame( 1, $store->mark_stale_pending( time() + 1 ) );
		$this->assertSame( 'idempotency_unresolved', $this->reason( $this->write( $input, array(), 'user:3:app:abc', $store ) ), 'still refused once reconciled' );
	}

	public function test_denied_attempts_do_not_burn_the_key(): void {
		$this->assertSame( 'writes_disabled', $this->reason( $this->write( array( 'title' => 'x', 'idempotency_key' => self::KEY ), array( 'enabled' => false ) ) ) );
		$ok = $this->write( array( 'title' => 'x', 'idempotency_key' => self::KEY ) );
		$this->assertArrayNotHasKey( 'replayed', $ok );
		$this->assertCount( 1, $this->posts->written_statuses, 'written once' );
	}

	// --- Audit, limits, lock -------------------------------------------------------------

	public function test_audit_failure_blocks_the_write(): void {
		$this->store->writable = false;
		$this->assertSame( 'audit_unavailable', $this->reason( $this->write( array() ) ) );
		$this->assertSame( array(), $this->posts->written_statuses );
	}

	public function test_rate_limits_count_writes_not_refusals(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->write( array( 'status' => 'publish' ) );
		}
		$this->assertSame( 0, $this->store->count_applied_since( 0, null ) );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( '', $this->reason( $this->write( array( 'title' => "t{$i}" ) ) ), "write {$i}" );
		}
		$this->assertSame( 'rate_limited_site', $this->reason( $this->write( array() ) ) );
		$this->assertCount( 10, $this->posts->written_statuses );
	}

	public function test_daily_limit_is_per_agent(): void {
		$day = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->store->rows[] = array( 'id' => $i + 1, 'created_at_gmt' => $day, 'agent_id' => 'user:3:app:abc', 'outcome' => 'applied', 'idempotency_key' => '' );
		}
		$this->assertSame( 'rate_limited_agent', $this->reason( $this->write( array() ) ) );
		$this->assertSame( '', $this->reason( $this->write( array(), array(), 'user:4:app:def' ) ) );
	}

	public function test_concurrent_call_is_refused_while_locked(): void {
		$this->store->locked = true;
		$this->assertSame( 'busy', $this->reason( $this->write( array() ) ) );
		$this->assertSame( array(), $this->posts->written_statuses );
	}

	public function test_audit_row_holds_no_raw_input_or_secrets(): void {
		$this->write( array( 'title' => 'Secret campaign name', 'api_key' => 'sk_live_123', 'nested' => array( 'password' => 'hunter2', 'x' => 1 ) ) );
		$flat = (string) json_encode( $this->store->rows );
		foreach ( array( 'Secret campaign name', 'sk_live_123', 'hunter2' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $flat );
		}
	}

	public function test_audit_formats_keep_string_ids(): void {
		$row = RWGC_Agent_Audit::row( 'geo.rule.save_draft', 'targeting', 'a', 3, array( 'object_id' => 'rule_abc', 'idempotency_key' => self::KEY ), 'rwgc_rule' );
		$fmt = array_combine( array_keys( $row ), RWGC_Agent_Audit_Wpdb_Store::formats( $row ) );
		$this->assertSame( '%s', $fmt['object_id'] );
		$this->assertSame( '%s', $fmt['idempotency_key'] );
		$this->assertSame( '%d', $fmt['user_id'] );
		$this->assertSame( 'rule_abc', $row['object_id'] );
	}

	public function test_retention_purges_rows_older_than_twelve_months(): void {
		$this->store->rows = array(
			array( 'id' => 1, 'created_at_gmt' => gmdate( 'Y-m-d H:i:s', time() - 366 * 86400 ), 'agent_id' => 'a', 'outcome' => 'applied' ),
			array( 'id' => 2, 'created_at_gmt' => gmdate( 'Y-m-d H:i:s', time() - 364 * 86400 ), 'agent_id' => 'a', 'outcome' => 'applied' ),
		);
		RWGC_Agent_Audit::set_store( $this->store );
		$this->assertSame( 1, RWGC_Agent_Audit::purge() );
		RWGC_Agent_Audit::set_store( null );
	}

	// --- Registry -----------------------------------------------------------------------

	public function test_registry_requires_the_draft_contract(): void {
		$def = RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' );
		$this->assertNull( RWGC_Agent_Write_Registry::validate( $def ) );
		$bad = array(
			'execute'                    => array( 'execute' => 'strlen' ),
			'a prepare callback'         => array( 'prepare' => 'strlen' ),
			'no post types'              => array( 'post_types' => array() ),
			'order post type'            => array( 'post_types' => array( 'shop_order' ) ),
			'product post type'          => array( 'post_types' => array( 'product' ) ),
			'price meta'                 => array( 'meta' => array( '_price' => array( 'input' => 'p', 'type' => 'string' ) ) ),
			'core meta'                  => array( 'meta' => array( '_edit_lock' => array( 'input' => 'p', 'type' => 'string' ) ) ),
			'unknown group'              => array( 'group' => 'everything' ),
			'forbidden scope'            => array( 'touches' => array( 'Coupon-codes' ) ),
		);
		foreach ( $bad as $label => $over ) {
			$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( $def, $over ) ), $label );
		}
	}

	public function test_registry_refuses_another_provider_taking_an_id(): void {
		$def = array_merge( RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ), array( 'provider' => 'someone-else' ) );
		$this->assertInstanceOf( WP_Error::class, RWGC_Agent_Write_Registry::register( $def ) );
	}

	public function test_scope_terms_are_normalised(): void {
		foreach ( array( 'Prices', ' price', 'PRICING', 'Discount', 'sale_badges', 'Payment Gateways', 'Shipping-Zones', 'Taxes', 'order_notes', 'Stock levels' ) as $area ) {
			$this->assertTrue( RWGC_Agent_Write_Registry::is_forbidden_area( $area ), $area );
		}
		foreach ( array( 'content', 'headline', 'regional_banner', 'wholesale_note' ) as $area ) {
			$this->assertFalse( RWGC_Agent_Write_Registry::is_forbidden_area( $area ), $area );
		}
	}

	// --- Misc ---------------------------------------------------------------------------

	public function test_snapshot_age_fails_closed_on_unknown_or_future_times(): void {
		$now = 1767225600;
		$this->assertSame( 300, RWGC_Agent_Entitlement_Snapshot::age( $now - 300, $now ) );
		$this->assertNull( RWGC_Agent_Entitlement_Snapshot::age( null, $now ) );
		$this->assertNull( RWGC_Agent_Entitlement_Snapshot::age( $now + 3600, $now ) );
	}

	public function test_every_reason_has_a_customer_message(): void {
		$generic = RWGC_Agent_Write_Policy::message( 'capability_missing' );
		foreach ( array( 'writes_disabled', 'idempotency_key_required', 'cloud_managed', 'not_entitled', 'entitlement_stale', 'draft_only', 'confirmation_required', 'object_not_draft', 'revision_conflict', 'rate_limited_site', 'audit_unavailable' ) as $r ) {
			$this->assertNotSame( $generic, RWGC_Agent_Write_Policy::message( $r ), $r );
		}
	}
}
