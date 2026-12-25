<?php
/**
 * RG-102 agent write foundation: policy order and every refusal, draft-only,
 * optimistic concurrency, rate limits that denied calls do not consume,
 * fail-closed audit, audit content without secrets, retention, registry
 * rules (commerce scope), entitlement parity and freshness.
 *
 * @package ReactWoo_Geo_Core
 */

use PHPUnit\Framework\TestCase;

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
 * @covers RWGC_Agent_Write_Policy
 * @covers RWGC_Agent_Writes
 * @covers RWGC_Agent_Audit
 * @covers RWGC_Agent_Write_Registry
 * @covers RWGC_Agent_Entitlement_Snapshot
 */
class RWGC_AgentWritesTest extends TestCase {

	/** @var RWGC_Agent_Audit_Memory_Store */
	private $store;

	/** @var list<array<string, mixed>> */
	private $executed = array();

	/** @var array<string, string> Stored object statuses (the "database"). */
	public $objects = array();

	/** @var bool */
	public $revert_works = true;

	protected function setUp(): void {
		RWGC_Agent_Write_Registry::reset();
		$this->store    = new RWGC_Agent_Audit_Memory_Store();
		$this->executed     = array();
		$this->objects      = array( '7' => 'draft', '999' => 'draft', '50' => 'publish' );
		$this->revert_works = true;
		$self               = $this;
		RWGC_Agent_Write_Registry::register(
			array(
				'id'               => 'geo.rule.save_draft',
				'group'            => 'targeting',
				'label'            => 'Save rule draft',
				'description'      => 'Create or update a targeting rule draft.',
				'provider'         => 'reactwoo-geocore-pro',
				'object_type'      => 'rwgc_rule',
				'input_schema'     => array( 'type' => 'object', 'properties' => array( 'title' => array( 'type' => 'string' ) ) ),
				'execute'          => static function ( array $input, array $ctx ) use ( $self ) {
					$self->executed[]     = array( $input, $ctx );
					$id                   = (string) ( $input['object_id'] ?? '42' );
					$self->objects[ $id ] = 'draft';
					return array( 'object_id' => $id, 'revision' => 'r2', 'status' => 'draft' );
				},
				'object_status'    => static function ( $id ) use ( $self ) {
					return $self->objects[ $id ] ?? 'missing';
				},
				'force_draft'      => static function ( $id ) use ( $self ) {
					if ( $self->revert_works ) {
						$self->objects[ $id ] = 'draft';
					}
					return $self->revert_works;
				},
				'authorize_object' => static function ( array $input, $user_id ) {
					return '999' !== (string) ( $input['object_id'] ?? '' );
				},
				'current_revision' => static function ( array $input ) {
					return 'r1';
				},
			)
		);
	}

	/**
	 * Facts for a call that passes every check.
	 *
	 * @return array<string, mixed>
	 */
	private function ok_facts(): array {
		return array(
			'enabled'                 => true,
			'group_enabled'           => true,
			'capability_known'        => true,
			'agent_id'                => 'user:3:app:abc',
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
	 * Facts provider for execute(): real counts from the store, overrides on top.
	 *
	 * @param array<string, mixed> $over Overrides.
	 * @return callable
	 */
	private function facts( array $over = array() ): callable {
		$base = $this->ok_facts();
		return static function ( $cap, array $input, $agent, RWGC_Agent_Audit_Store $store ) use ( $base, $over ) {
			$f                            = array_merge( $base, $over );
			$f['capability_known']        = $over['capability_known'] ?? is_array( $cap );
			$f['creating']                = $over['creating'] ?? empty( $input['object_id'] );
			$f['expected_revision']       = $over['expected_revision'] ?? ( $input['expected_revision'] ?? null );
			$f['current_revision']        = $over['current_revision'] ?? ( empty( $input['object_id'] ) ? null : 'r1' );
			$f['object_allowed']          = $over['object_allowed'] ?? ( '999' !== (string) ( $input['object_id'] ?? '' ) );
			$f['object_is_draft']         = $over['object_is_draft'] ?? ( '50' !== (string) ( $input['object_id'] ?? '' ) );
			$f['requested_status']        = $over['requested_status'] ?? ( $input['status'] ?? 'draft' );
			$f['site_writes_last_minute'] = $store->count_applied_since( time() - 60, null );
			$f['agent_writes_today']      = $store->count_applied_since( time() - 86400, (string) $agent );
			$f['audit_available']         = $over['audit_available'] ?? $store->available();
			$f['agent_id']                = (string) $agent;
			return $f;
		};
	}

	/**
	 * @param mixed $r Result.
	 * @return string Reason, or '' when not an error.
	 */
	private function reason( $r ): string {
		if ( ! $r instanceof WP_Error ) {
			return '';
		}
		$data = method_exists( $r, 'get_error_data' ) ? $r->get_error_data() : ( $r->data ?? array() );
		return is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : 'unknown';
	}

	private function run_write( array $input, array $over = array(), string $agent = 'user:3:app:abc' ) {
		return RWGC_Agent_Writes::execute( 'geo.rule.save_draft', $input, $agent, $this->store, $this->facts( $over ) );
	}

	public function test_all_checks_pass_when_every_fact_is_good(): void {
		$this->assertSame( array( 'allowed' => true, 'reason' => 'allowed' ), RWGC_Agent_Write_Policy::decide( $this->ok_facts() ) );
	}

	public function test_each_refusal_has_its_own_reason_in_order(): void {
		$cases = array(
			'writes_disabled'       => array( 'enabled' => false ),
			'group_disabled'        => array( 'group_enabled' => false ),
			'unknown_capability'    => array( 'capability_known' => false ),
			'agent_unauthenticated' => array( 'agent_id' => '' ),
			'capability_missing'    => array( 'user_can' => false ),
			'cloud_managed'         => array( 'management_mode' => 'cloud' ),
			'not_entitled'          => array( 'entitled' => false ),
			'entitlement_stale'     => array( 'snapshot_age' => 901 ),
			'draft_only'            => array( 'requested_status' => 'publish' ),
			'confirmation_required' => array( 'destructive' => true ),
			'object_forbidden'      => array( 'object_allowed' => false ),
			'object_not_draft'      => array( 'creating' => false ),
			'revision_required'     => array( 'creating' => false, 'object_is_draft' => true ),
			'revision_conflict'     => array( 'creating' => false, 'object_is_draft' => true, 'expected_revision' => 'r1', 'current_revision' => 'r2' ),
			'rate_limited_site'     => array( 'site_writes_last_minute' => 10 ),
			'rate_limited_agent'    => array( 'agent_writes_today' => 100 ),
			'audit_unavailable'     => array( 'audit_available' => false ),
		);
		$this->assertSame( RWGC_Agent_Write_Policy::REASONS, array_keys( $cases ), 'every documented reason is tested, in check order' );
		foreach ( $cases as $reason => $over ) {
			$this->assertSame( $reason, RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), $over ) )['reason'], $reason );
		}
	}

	public function test_missing_or_odd_facts_fail_closed(): void {
		$this->assertSame( 'writes_disabled', RWGC_Agent_Write_Policy::decide( array() )['reason'] );
		$this->assertSame( 'writes_disabled', RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'enabled' => 1 ) ) )['reason'], 'truthy is not true' );
		$this->assertSame( 'cloud_managed', RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'management_mode' => null ) ) )['reason'] );
		foreach ( array( null, -1, '60' ) as $age ) {
			$this->assertSame( 'entitlement_stale', RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'snapshot_age' => $age ) ) )['reason'] );
		}
		$this->assertTrue( RWGC_Agent_Write_Policy::decide( array_merge( $this->ok_facts(), array( 'snapshot_age' => 900 ) ) )['allowed'], '15 minutes is the limit, inclusive' );
		$f = $this->ok_facts();
		unset( $f['destructive'] );
		$this->assertSame( 'confirmation_required', RWGC_Agent_Write_Policy::decide( $f )['reason'], 'unknown destructiveness counts as destructive' );
		$f = $this->ok_facts();
		unset( $f['site_writes_last_minute'] );
		$this->assertSame( 'rate_limited_site', RWGC_Agent_Write_Policy::decide( $f )['reason'] );
	}

	public function test_create_runs_executor_as_draft_and_audits(): void {
		$r = $this->run_write( array( 'title' => 'UK only', 'confirm' => true ) );
		$this->assertSame( '', $this->reason( $r ) );
		$this->assertSame( array( 'object_id' => '42', 'revision' => 'r2', 'status' => 'draft', 'audit_id' => 1 ), $r );
		$this->assertSame( 'draft', $this->executed[0][0]['status'] );
		$this->assertArrayNotHasKey( 'confirm', $this->executed[0][0] );
		$this->assertSame( 'user:3:app:abc', $this->executed[0][1]['agent_id'] );
		$row = $this->store->rows[0];
		$this->assertSame( 'applied', $row['outcome'] );
		$this->assertSame( '42', $row['object_id'] );
		$this->assertSame( 'r2', $row['revision_after'] );
		$this->assertSame( 'pending', $row['cloud_sync'] );
		$this->assertFalse( $this->store->locked, 'lock released' );
	}

	public function test_update_needs_matching_revision_and_owned_object(): void {
		$this->assertSame( 'revision_required', $this->reason( $this->run_write( array( 'object_id' => '7' ) ) ) );
		$this->assertSame( 'revision_conflict', $this->reason( $this->run_write( array( 'object_id' => '7', 'expected_revision' => 'r0' ) ) ) );
		$this->assertSame( 'object_forbidden', $this->reason( $this->run_write( array( 'object_id' => '999', 'expected_revision' => 'r1' ) ) ) );
		$this->assertSame( array(), $this->executed, 'nothing ran' );
		$this->assertSame( '', $this->reason( $this->run_write( array( 'object_id' => '7', 'expected_revision' => 'r1' ) ) ) );
		$this->assertCount( 1, $this->executed );
	}

	public function test_publish_is_refused_and_not_executed(): void {
		$this->assertSame( 'draft_only', $this->reason( $this->run_write( array( 'status' => 'publish' ) ) ) );
		$this->assertSame( array(), $this->executed );
		$this->assertSame( 'denied', $this->store->rows[0]['outcome'] );
		$this->assertSame( 'draft_only', $this->store->rows[0]['reason'] );
	}

	public function test_executor_that_publishes_is_caught_and_recorded(): void {
		RWGC_Agent_Write_Registry::register(
			array_merge(
				RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ),
				array(
					'execute' => static function () {
						return array( 'object_id' => '5', 'revision' => 'r9', 'status' => 'publish' );
					},
					'object_status' => static function () {
						return 'draft';
					},
				)
			)
		);
		$this->assertSame( 'invalid_result', $this->reason( $this->run_write( array() ) ) );
		$this->assertSame( 'failed', $this->store->rows[0]['outcome'] );
		$this->assertSame( 'invalid_result', $this->store->rows[0]['reason'] );
	}

	public function test_audit_failure_blocks_the_write(): void {
		$this->store->writable = false;
		$this->assertSame( 'audit_unavailable', $this->reason( $this->run_write( array() ) ) );
		$this->assertSame( array(), $this->executed );

		// Store says available but the insert fails: still no write.
		$this->store = new class() implements RWGC_Agent_Audit_Store {
			public function available() { return true; }
			public function begin( array $row ) { return 0; }
			public function finish( $id, $outcome, array $fields ) { return true; }
			public function deny( array $row ) { return true; }
			public function count_applied_since( $since, $agent_id ) { return 0; }
			public function purge_before( $before ) { return 0; }
			public function lock() { return true; }
			public function unlock() {}
			public function mark_stale_pending( $before ) { return 0; }
		};
		$this->assertSame( 'audit_unavailable', $this->reason( $this->run_write( array() ) ) );
		$this->assertSame( array(), $this->executed );
	}

	public function test_rate_limits_count_writes_not_refusals(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->run_write( array( 'status' => 'publish' ) );
		}
		$this->assertSame( 0, $this->store->count_applied_since( 0, null ), 'denied calls consume nothing' );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( '', $this->reason( $this->run_write( array() ) ), "write {$i}" );
		}
		$this->assertSame( 'rate_limited_site', $this->reason( $this->run_write( array() ) ) );
		$this->assertCount( 10, $this->executed );
	}

	public function test_daily_limit_is_per_agent(): void {
		$day = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->store->rows[] = array( 'id' => $i + 1, 'created_at_gmt' => $day, 'agent_id' => 'user:3:app:abc', 'outcome' => 'applied' );
		}
		$this->assertSame( 'rate_limited_agent', $this->reason( $this->run_write( array() ) ) );
		$this->assertSame( '', $this->reason( $this->run_write( array(), array(), 'user:4:app:def' ) ), 'another agent has its own allowance' );
	}

	public function test_concurrent_call_is_refused_while_locked(): void {
		$this->store->locked = true;
		$this->assertSame( 'busy', $this->reason( $this->run_write( array() ) ) );
		$this->assertSame( array(), $this->executed );
	}

	public function test_audit_row_holds_no_raw_input_or_secrets(): void {
		$input = array( 'title' => 'Secret campaign name', 'api_key' => 'sk_live_123', 'nested' => array( 'password' => 'hunter2', 'x' => 1 ) );
		$this->run_write( $input );
		$flat = (string) json_encode( $this->store->rows );
		foreach ( array( 'Secret campaign name', 'sk_live_123', 'hunter2' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $flat );
		}
		$this->assertSame( RWGC_Agent_Audit::digest( array( 'nested' => array( 'x' => 1 ), 'title' => 'Secret campaign name' ) ), $this->store->rows[0]['input_digest'], 'digest ignores secrets and key order' );
	}

	public function test_retention_purges_rows_older_than_twelve_months(): void {
		$this->store->rows = array(
			array( 'id' => 1, 'created_at_gmt' => gmdate( 'Y-m-d H:i:s', time() - 366 * 86400 ), 'agent_id' => 'a', 'outcome' => 'applied' ),
			array( 'id' => 2, 'created_at_gmt' => gmdate( 'Y-m-d H:i:s', time() - 364 * 86400 ), 'agent_id' => 'a', 'outcome' => 'applied' ),
		);
		RWGC_Agent_Audit::set_store( $this->store );
		$this->assertSame( 1, RWGC_Agent_Audit::purge() );
		$this->assertSame( 2, $this->store->rows[0]['id'] );
		RWGC_Agent_Audit::set_store( null );
	}

	public function test_registry_refuses_forbidden_commerce_scope_and_bad_definitions(): void {
		$base = RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' );
		foreach ( array( 'prices', 'coupons', 'checkout', 'payments', 'shipping', 'tax', 'orders', 'inventory' ) as $area ) {
			$def = array_merge( $base, array( 'id' => 'commerce.x.' . $area, 'group' => 'commerce', 'touches' => array( 'content', $area ) ) );
			$this->assertNotNull( RWGC_Agent_Write_Registry::validate( $def ), $area );
		}
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( $base, array( 'group' => 'everything' ) ) ) );
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( array_merge( $base, array( 'id' => 'NoDots' ) ) ) );
		$no_auth = $base;
		unset( $no_auth['authorize_object'] );
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( $no_auth ), 'object-level authorisation is mandatory' );
		$this->assertNull( RWGC_Agent_Write_Registry::validate( $base ) );
	}

	public function test_registry_refuses_another_provider_taking_an_id(): void {
		$def = array_merge( RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ), array( 'provider' => 'someone-else' ) );
		$this->assertInstanceOf( WP_Error::class, RWGC_Agent_Write_Registry::register( $def ) );
		$this->assertSame( 'reactwoo-geocore-pro', RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' )['provider'] );
	}

	public function test_group_keys_and_capabilities(): void {
		$this->assertSame( 'mcp.write.targeting', RWGC_Agent_Write_Registry::entitlement_key( 'targeting' ) );
		$this->assertSame( 'reactwoo_agent_write_targeting', RWGC_Agent_Write_Registry::wp_capability( 'targeting' ) );
	}

	public function test_snapshot_age_fails_closed_on_unknown_or_future_times(): void {
		$now = 1767225600;
		$this->assertSame( 300, RWGC_Agent_Entitlement_Snapshot::age( $now - 300, $now ) );
		$this->assertNull( RWGC_Agent_Entitlement_Snapshot::age( null, $now ) );
		$this->assertNull( RWGC_Agent_Entitlement_Snapshot::age( 0, $now ) );
		$this->assertNull( RWGC_Agent_Entitlement_Snapshot::age( $now + 3600, $now ), 'a clock far ahead is not trusted' );
		$this->assertSame( 0, RWGC_Agent_Entitlement_Snapshot::age( $now + 30, $now ), 'small skew tolerated' );
	}

	public function test_rg102_1_executor_that_stores_live_but_reports_draft_is_reverted(): void {
		$self = $this;
		RWGC_Agent_Write_Registry::register(
			array_merge(
				RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ),
				array(
					'execute' => static function () use ( $self ) {
						$self->objects['31'] = 'publish';
						return array( 'object_id' => '31', 'revision' => 'r1', 'status' => 'draft' );
					},
				)
			)
		);
		$r = $this->run_write( array() );
		$this->assertSame( 'publish_blocked', $this->reason( $r ) );
		$this->assertSame( 'draft', $this->objects['31'], 'stored object put back to draft' );
		$this->assertSame( 'failed', $this->store->rows[0]['outcome'] );
		$this->assertSame( 'publish_reverted', $this->store->rows[0]['reason'] );
		$this->assertSame( '31', $this->store->rows[0]['object_id'] );
	}

	public function test_rg102_1_revert_failure_is_reported_loudly(): void {
		$self               = $this;
		$this->revert_works = false;
		RWGC_Agent_Write_Registry::register(
			array_merge(
				RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ),
				array(
					'execute' => static function () use ( $self ) {
						$self->objects['27'] = 'publish';
						return array( 'object_id' => '27', 'revision' => 'r1', 'status' => 'publish' );
					},
				)
			)
		);
		$this->assertSame( 'publish_blocked', $this->reason( $this->run_write( array() ) ) );
		$this->assertSame( 'publish_revert_failed', $this->store->rows[0]['reason'] );
	}

	public function test_rg102_1_throwing_executor_that_published_is_still_reverted(): void {
		$self = $this;
		RWGC_Agent_Write_Registry::register(
			array_merge(
				RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ),
				array(
					'execute' => static function () use ( $self ) {
						$self->objects['7'] = 'publish';
						throw new RuntimeException( 'boom' );
					},
				)
			)
		);
		$this->assertSame( 'publish_blocked', $this->reason( $this->run_write( array( 'object_id' => '7', 'expected_revision' => 'r1' ) ) ) );
		$this->assertSame( 'draft', $this->objects['7'] );
	}

	public function test_rg102_1_unreadable_status_counts_as_live(): void {
		RWGC_Agent_Write_Registry::register(
			array_merge(
				RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ),
				array(
					'object_status' => static function () {
						return null;
					},
					'force_draft'   => static function () {
						return false;
					},
				)
			)
		);
		$this->assertSame( 'publish_blocked', $this->reason( $this->run_write( array() ) ) );
	}

	public function test_live_objects_cannot_be_edited(): void {
		$this->assertSame( 'object_not_draft', $this->reason( $this->run_write( array( 'object_id' => '50', 'expected_revision' => 'r1' ) ) ) );
		$this->assertSame( array(), $this->executed );
		$this->assertSame( 'publish', $this->objects['50'] );
	}

	public function test_post_guard_blocks_live_statuses_only_during_an_agent_write(): void {
		$this->assertSame( 'publish', RWGC_Agent_Writes::guard_post_status( array( 'post_status' => 'publish' ) )['post_status'], 'normal saves untouched' );
		$self = $this;
		$seen = array();
		RWGC_Agent_Write_Registry::register(
			array_merge(
				RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ),
				array(
					'execute' => static function () use ( $self, &$seen ) {
						foreach ( array( 'publish', 'future', 'private', 'draft', 'pending' ) as $st ) {
							$seen[ $st ] = RWGC_Agent_Writes::guard_post_status( array( 'post_status' => $st ) )['post_status'];
						}
						$self->objects['42'] = 'draft';
						return array( 'object_id' => '42', 'revision' => 'r2', 'status' => 'draft' );
					},
				)
			)
		);
		$this->assertSame( '', $this->reason( $this->run_write( array() ) ) );
		$this->assertSame( array( 'publish' => 'draft', 'future' => 'draft', 'private' => 'draft', 'draft' => 'draft', 'pending' => 'pending' ), $seen );
		$this->assertFalse( RWGC_Agent_Writes::in_flight() );
	}

	public function test_rg102_2_audit_formats_keep_string_ids(): void {
		$row = RWGC_Agent_Audit::row( 'geo.rule.save_draft', 'targeting', 'a', 3, array( 'object_id' => 'rule_abc' ), 'rwgc_rule' );
		$fmt = array_combine( array_keys( $row ), RWGC_Agent_Audit_Wpdb_Store::formats( $row ) );
		$this->assertSame( '%s', $fmt['object_id'] );
		$this->assertSame( '%d', $fmt['user_id'] );
		$this->assertSame( 'rule_abc', $row['object_id'] );
	}

	public function test_rg102_3_failed_close_out_is_not_reported_as_success(): void {
		$store = new class() implements RWGC_Agent_Audit_Store {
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
		};
		$r = RWGC_Agent_Writes::execute( 'geo.rule.save_draft', array(), 'user:3:app:abc', $store, $this->facts() );
		$this->assertSame( 'audit_incomplete', $this->reason( $r ) );
		$this->assertSame( 'pending', $store->inner->rows[0]['outcome'], 'evidence kept' );

		$this->assertSame( 1, $store->mark_stale_pending( time() + 1 ) );
		$this->assertSame( 'unconfirmed', $store->inner->rows[0]['outcome'] );
		$this->assertSame( 1, $store->count_applied_since( 0, null ), 'still counts against limits' );
	}

	public function test_rg102_4_scope_terms_are_normalised(): void {
		foreach ( array( 'Prices', ' price', 'PRICING', 'Discount', 'sale_badges', 'Coupon-codes', 'checkout', 'Payment Gateways', 'Shipping-Zones', 'Taxes', 'order_notes', 'Stock levels', 'inventory' ) as $area ) {
			$this->assertTrue( RWGC_Agent_Write_Registry::is_forbidden_area( $area ), $area );
		}
		foreach ( array( 'content', 'headline', 'product_visibility', 'regional_banner', 'wholesale_note' ) as $area ) {
			$this->assertFalse( RWGC_Agent_Write_Registry::is_forbidden_area( $area ), $area );
		}
		$def = array_merge( RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' ), array( 'touches' => array( 'content', 42 ) ) );
		$this->assertNotNull( RWGC_Agent_Write_Registry::validate( $def ), 'non-string scope entries are refused' );
	}

	public function test_registry_requires_stored_status_and_revert_callables(): void {
		$base = RWGC_Agent_Write_Registry::get( 'geo.rule.save_draft' );
		foreach ( array( 'object_status', 'force_draft' ) as $k ) {
			$def = $base;
			unset( $def[ $k ] );
			$this->assertNotNull( RWGC_Agent_Write_Registry::validate( $def ), $k );
		}
	}

	public function test_base_capabilities_per_group(): void {
		$this->assertSame( 'manage_options', RWGC_Agent_Write_Registry::base_capability( 'targeting' ) );
		$this->assertSame( 'edit_pages', RWGC_Agent_Write_Registry::base_capability( 'page_versions' ) );
		$this->assertSame( 'manage_woocommerce', RWGC_Agent_Write_Registry::base_capability( 'commerce' ) );
	}

	public function test_every_reason_has_a_customer_message(): void {
		$generic = RWGC_Agent_Write_Policy::message( 'capability_missing' );
		foreach ( array( 'writes_disabled', 'cloud_managed', 'not_entitled', 'entitlement_stale', 'draft_only', 'confirmation_required', 'revision_conflict', 'rate_limited_site', 'audit_unavailable' ) as $r ) {
			$this->assertNotSame( $generic, RWGC_Agent_Write_Policy::message( $r ), $r );
		}
	}
}
