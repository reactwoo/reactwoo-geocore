<?php

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgc-review-policy.php';

/** @covers RWGC_Review_Policy */
final class RWGC_Review_PolicyTest extends TestCase {
	const START = 1700000000;

	private function used_site(): array {
		return RWGC_Review_Policy::mark_first_use(
			RWGC_Review_Policy::initial_site( self::START ),
			self::START + 1
		);
	}

	public function test_age_boundary_and_meaningful_use(): void {
		$user = RWGC_Review_Policy::initial_user();
		$day14 = self::START + RWGC_Review_Policy::MIN_AGE;
		$this->assertFalse( RWGC_Review_Policy::eligible( $this->used_site(), $user, $day14 - 1, true ) );
		$this->assertTrue( RWGC_Review_Policy::eligible( $this->used_site(), $user, $day14, true ) );
		$this->assertFalse( RWGC_Review_Policy::eligible( RWGC_Review_Policy::initial_site( self::START ), $user, $day14, true ) );
		$this->assertFalse( RWGC_Review_Policy::eligible( $this->used_site(), $user, $day14, false ) );
		$this->assertSame( $this->used_site(), RWGC_Review_Policy::mark_first_use( $this->used_site(), $day14 ) );
	}

	public function test_snooze_and_lifetime_cap(): void {
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$first = RWGC_Review_Policy::record_prompt( $this->used_site(), RWGC_Review_Policy::initial_user(), $t, true );
		$this->assertNotNull( $first );
		$user = RWGC_Review_Policy::respond( $first['user'], 'snooze', $t, $t + 10 );
		$until = $t + 10 + RWGC_Review_Policy::COOLDOWN;
		$this->assertSame( $until, $user['snooze_until'] );
		$this->assertFalse( RWGC_Review_Policy::eligible( $first['site'], $user, $until - 1, true ) );
		$second = RWGC_Review_Policy::record_prompt( $first['site'], $user, $until, true );
		$this->assertNotNull( $second );
		$this->assertSame( 2, $second['user']['prompt_count'] );
		$this->assertFalse( RWGC_Review_Policy::eligible( $second['site'], $second['user'], $until + 2 * RWGC_Review_Policy::COOLDOWN, true ) );
	}

	public function test_permanent_dismissal_and_review_click(): void {
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$first = RWGC_Review_Policy::record_prompt( $this->used_site(), RWGC_Review_Policy::initial_user(), $t, true );
		foreach ( array( 'dismiss', 'review' ) as $action ) {
			$user = RWGC_Review_Policy::respond( $first['user'], $action, $t, $t );
			$this->assertTrue( $user['dismissed'] );
			$this->assertFalse( RWGC_Review_Policy::eligible( $first['site'], $user, $t + 100 * 86400, true ) );
		}
	}

	public function test_site_cooldown_across_administrators(): void {
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$new_user = RWGC_Review_Policy::initial_user();
		$first = RWGC_Review_Policy::record_prompt( $this->used_site(), $new_user, $t, true );
		$this->assertNull( RWGC_Review_Policy::record_prompt( $first['site'], $new_user, $t, true ) );
		$this->assertTrue( RWGC_Review_Policy::eligible( $first['site'], $new_user, $t + RWGC_Review_Policy::COOLDOWN, true ) );
		$this->assertTrue( RWGC_Review_Policy::eligible( $this->used_site(), $new_user, $t, true ) );
	}

	public function test_repeated_or_stale_response_is_noop(): void {
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$first = RWGC_Review_Policy::record_prompt( $this->used_site(), RWGC_Review_Policy::initial_user(), $t, true );
		$user = $first['user'];
		$this->assertSame( $user, RWGC_Review_Policy::respond( $user, 'snooze', $t - 1, $t ) );
		$this->assertSame( $user, RWGC_Review_Policy::respond( $user, 'unknown', $t, $t ) );
		$snoozed = RWGC_Review_Policy::respond( $user, 'snooze', $t, $t );
		$this->assertSame( $snoozed, RWGC_Review_Policy::respond( $snoozed, 'snooze', $t, $t + 50 ) );
		$this->assertSame( $snoozed, RWGC_Review_Policy::respond( $snoozed, 'dismiss', $t, $t + 50 ) );
	}

	public function test_malformed_and_future_state_fails_closed(): void {
		$t = self::START + RWGC_Review_Policy::MIN_AGE;
		$user = RWGC_Review_Policy::initial_user();
		$this->assertFalse( RWGC_Review_Policy::eligible( array(), $user, $t, true ) );
		$this->assertFalse( RWGC_Review_Policy::eligible( $this->used_site(), array(), $t, true ) );
		$site = $this->used_site();
		$site['first_use_at'] = $t + 1;
		$this->assertFalse( RWGC_Review_Policy::eligible( $site, $user, $t, true ) );
		$user['prompt_count'] = '0';
		$this->assertFalse( RWGC_Review_Policy::eligible( $this->used_site(), $user, $t, true ) );
	}
}
