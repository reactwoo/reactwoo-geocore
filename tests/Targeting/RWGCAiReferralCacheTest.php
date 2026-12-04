<?php
/**
 * Cache behaviour for AI referral rules (server vs fragment mode).
 *
 * @covers RWGC_AI_Referral_Cache
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-ai-referral.php';
require_once dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-ai-referral-cache.php';

final class RWGCAiReferralCacheTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['rwgc_test_filters'] = array();
		RWGC_AI_Referral_Cache::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['rwgc_test_filters'] = array();
		parent::tearDown();
	}

	public function test_server_mode_is_default(): void {
		$this->assertSame( 'server', RWGC_AI_Referral_Cache::mode() );
		$this->assertFalse( RWGC_AI_Referral_Cache::is_fragment() );
	}

	public function test_mode_filter_selects_fragment_and_rejects_junk(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'fragment';
		};
		$this->assertTrue( RWGC_AI_Referral_Cache::is_fragment() );
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'vary-by-referer';
		};
		$this->assertSame( 'server', RWGC_AI_Referral_Cache::mode() );
	}

	public function test_server_mode_marks_the_response_private_and_uncacheable(): void {
		$d = RWGC_AI_Referral_Cache::directives( 'server', true );
		$this->assertSame( 'private, no-store', $d['cache_control'] );
		$this->assertTrue( $d['donotcachepage'] );
		$this->assertTrue( $d['litespeed_nocache'] );
		$this->assertFalse( $d['script'] );
	}

	public function test_fragment_mode_keeps_the_page_cacheable_and_loads_the_script(): void {
		$d = RWGC_AI_Referral_Cache::directives( 'fragment', true );
		$this->assertSame( '', $d['cache_control'] );
		$this->assertFalse( $d['donotcachepage'] );
		$this->assertFalse( $d['litespeed_nocache'] );
		$this->assertTrue( $d['script'] );
	}

	public function test_non_frontend_requests_are_never_marked(): void {
		foreach ( array( 'server', 'fragment' ) as $mode ) {
			$d = RWGC_AI_Referral_Cache::directives( $mode, false );
			$this->assertSame( '', $d['cache_control'] );
			$this->assertFalse( $d['donotcachepage'] );
			$this->assertFalse( $d['script'] );
		}
	}

	public function test_no_directive_varies_a_cache_by_referrer(): void {
		foreach ( array( 'server', 'fragment' ) as $mode ) {
			foreach ( array( true, false ) as $frontend ) {
				$this->assertArrayNotHasKey( 'vary', RWGC_AI_Referral_Cache::directives( $mode, $frontend ) );
			}
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-ai-referral-cache.php' );
		$this->assertStringNotContainsString( 'litespeed_vary', $src );
		$this->assertStringNotContainsString( "'Vary", $src );
	}

	/**
	 * DONOTCACHEPAGE is a process-wide constant, so each case needs its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_evaluating_a_rule_in_server_mode_defines_donotcachepage(): void {
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		RWGC_AI_Referral_Cache::note_dependency();
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertTrue( DONOTCACHEPAGE );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_evaluating_a_rule_in_fragment_mode_leaves_the_page_cacheable(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'fragment';
		};
		RWGC_AI_Referral_Cache::note_dependency();
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_client_catalogue_has_the_three_lookup_tables(): void {
		$cat = RWGC_AI_Referral::client_catalogue();
		foreach ( array( 'hosts', 'apps', 'utm_sources' ) as $k ) {
			$this->assertArrayHasKey( $k, $cat );
			$this->assertIsObject( $cat[ $k ] );
		}
		$this->assertSame( 'chatgpt', $cat['hosts']->{'chatgpt.com'} );
		$this->assertFalse( isset( $cat['hosts']->{'google.com'} ) );
	}
}
