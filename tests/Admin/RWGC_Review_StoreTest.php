<?php

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgc-review-store.php';

/** @covers RWGC_Review_Store */
final class RWGC_Review_StoreTest extends TestCase {
	const START = 1700000000;
	private $raw = null;
	private $fail_writes = false;
	private $before_write = null;

	private function store(): RWGC_Review_Store {
		return new RWGC_Review_Store(
			function () { return $this->raw; },
			function ( $old, $new ) {
				if ( null !== $this->before_write ) {
					$callback = $this->before_write;
					$this->before_write = null;
					$callback();
				}
				if ( $this->fail_writes || $old !== $this->raw ) {
					return false;
				}
				$this->raw = $new;
				return true;
			}
		);
	}

	private function ready(): RWGC_Review_Store {
		$store = $this->store();
		$this->assertTrue( $store->initialize( self::START ) );
		$this->assertTrue( $store->mark_first_use( self::START + 1 ) );
		return $store;
	}

	public function test_discovery_stops_after_first_use(): void {
		$store = $this->store();
		$this->assertTrue( $store->initialize( self::START ) );
		$this->assertTrue( $store->needs_evidence( self::START ) );
		$this->assertTrue( $store->mark_first_use( self::START + 1 ) );
		$this->assertFalse( $store->needs_evidence( self::START + 1 ) );
	}

	public function test_initialize_preserves_original_state(): void {
		$store = $this->ready();
		$original = $this->raw;
		$this->assertTrue( $store->initialize( self::START + 100 ) );
		$this->assertSame( $original, $this->raw );
	}

	public function test_atomic_claim_and_snooze(): void {
		$store = $this->ready();
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$this->assertNull( $store->claim( 1, $t, false ) );
		$this->assertSame( $t, $store->claim( 1, $t, true ) );
		$this->assertNull( $store->claim( 2, $t, true ) );
		$this->assertTrue( $store->respond( 1, 'snooze', $t, $t + 1 ) );
		$this->assertFalse( $store->respond( 1, 'dismiss', $t, $t + 2 ) );
		$this->assertNull( $store->claim( 1, $t + RWGC_Review_Policy::COOLDOWN, true ) );
		$next = $t + RWGC_Review_Policy::COOLDOWN + 1;
		$this->assertSame( $next, $store->claim( 1, $next, true ) );
		$this->assertTrue( $store->respond( 1, 'review', $next, $next ) );
		$this->assertNull( $store->claim( 1, $next + 2 * RWGC_Review_Policy::COOLDOWN, true ) );
	}

	public function test_competing_claim_retries_without_double_impression(): void {
		$store = $this->ready();
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$this->before_write = function () use ( $store, $t ) {
			$this->assertSame( $t, $store->claim( 2, $t, true ) );
		};
		$this->assertNull( $store->claim( 1, $t, true ) );
		$data = json_decode( $this->raw, true );
		$this->assertArrayNotHasKey( 'u1', $data['users'] );
		$this->assertSame( 1, $data['users']['u2']['prompt_count'] );
	}

	public function test_failed_writes_do_not_claim_or_reset(): void {
		$store = $this->ready();
		$old = $this->raw;
		$this->fail_writes = true;
		$this->assertNull( $store->claim( 1, self::START + RWGC_Review_Policy::MIN_AGE, true ) );
		$this->assertSame( $old, $this->raw );
	}

	public function test_malformed_state_and_capacity_fail_closed(): void {
		$store = $this->ready();
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$this->raw = '{broken';
		$this->assertNull( $store->claim( 1, $t, true ) );
		$this->assertFalse( $store->initialize( $t ) );
		$this->assertSame( '{broken', $this->raw );
		$this->raw = null;
		$store = $this->ready();
		$data = json_decode( $this->raw, true );
		for ( $i = 1; $i <= RWGC_Review_Store::MAX_USERS; ++$i ) {
			$data['users']['u' . $i] = RWGC_Review_Policy::initial_user();
		}
		$this->raw = json_encode( $data );
		$old = $this->raw;
		$this->assertNull( $store->claim( 999, $t, true ) );
		$this->assertSame( $old, $this->raw );
	}
}
