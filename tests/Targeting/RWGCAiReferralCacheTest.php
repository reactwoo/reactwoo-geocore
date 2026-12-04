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
		$GLOBALS['rwgc_test_is_admin'] = false;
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

	public function test_only_server_mode_asks_for_utm_reclassification(): void {
		$this->assertTrue( RWGC_AI_Referral_Cache::directives( 'server', true )['reclassify'] );
		$this->assertFalse( RWGC_AI_Referral_Cache::directives( 'fragment', true )['reclassify'] );
		$this->assertFalse( RWGC_AI_Referral_Cache::directives( 'server', false )['reclassify'] );
		$this->assertFalse( RWGC_AI_Referral_Cache::directives( 'fragment', false )['reclassify'] );
	}

	public function test_server_script_config_carries_what_the_server_saw_and_never_persists(): void {
		$_GET = array();
		unset( $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_SEC_GPC'] );
		RWGC_AI_Referral::reset();
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_persist'] = static function () {
			return true;
		};
		$cfg = RWGC_AI_Referral_Cache::script_config( 'server' );
		$this->assertSame( 'server', $cfg['mode'] );
		$this->assertFalse( $cfg['persist'], 'in server mode the server writes the opt-in cookie, never the script' );
		$this->assertSame( 'rwgc_air_utm', $cfg['param'] );
		$this->assertSame( array( 'assistant' => '', 'via' => '' ), $cfg['server'] );

		RWGC_AI_Referral::reset();
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		$cfg = RWGC_AI_Referral_Cache::script_config( 'server' );
		$this->assertSame( array( 'assistant' => 'claude', 'via' => 'referrer' ), $cfg['server'] );
		unset( $_SERVER['HTTP_REFERER'] );
		RWGC_AI_Referral::reset();
	}

	public function test_fragment_script_config_keeps_its_previous_shape(): void {
		$cfg = RWGC_AI_Referral_Cache::script_config( 'fragment' );
		$this->assertSame( 'fragment', $cfg['mode'] );
		$this->assertArrayNotHasKey( 'server', $cfg );
		$this->assertFalse( $cfg['persist'], 'persistence stays off unless the owner opted in' );
	}

	public function test_reclassification_never_varies_a_cache_and_uses_no_network(): void {
		$js  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/rwgc-ai-referral.js' );
		$this->assertStringNotContainsString( 'XMLHttpRequest', $js );
		$this->assertStringNotContainsString( 'fetch(', $js );
		$this->assertStringNotContainsString( 'sendBeacon', $js );
	}


	public function test_init_hooks_the_script_on_wp_footer_before_priority_20(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-ai-referral-cache.php' );
		$this->assertMatchesRegularExpression(
			"/add_action\\(\\s*'wp_footer'\\s*,\\s*array\\(\\s*__CLASS__\\s*,\\s*'enqueue_pending_script'\\s*\\)\\s*,\\s*1\\s*\\)/",
			$src
		);
		$this->assertStringNotContainsString( "self::enqueue_script();", $src, 'note_dependency must not enqueue during render' );
		$this->assertStringContainsString( 'self::request_script(', $src );
		$this->assertStringContainsString( 'WP_Block::render', $src );
	}

	public function test_note_dependency_sets_a_flag_and_does_not_enqueue_during_render(): void {
		$this->boot_script_stubs();
		RWGC_AI_Referral_Cache::note_dependency();
		$this->assertTrue( RWGC_AI_Referral_Cache::script_is_needed() );
		$this->assertSame( 'server', RWGC_AI_Referral_Cache::pending_script_mode() );
		$this->assertArrayNotHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] ?? array(), 'enqueued during render, which WP_Block::render would drop' );
	}

	public function test_fragment_mode_also_defers_the_script_to_the_footer(): void {
		$this->boot_script_stubs();
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'fragment';
		};
		RWGC_AI_Referral_Cache::note_dependency();
		$this->assertTrue( RWGC_AI_Referral_Cache::script_is_needed() );
		$this->assertSame( 'fragment', RWGC_AI_Referral_Cache::pending_script_mode() );
		$this->assertArrayNotHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] ?? array() );
		RWGC_AI_Referral_Cache::enqueue_pending_script();
		$this->assertArrayHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] );
		$this->assertSame( 'fragment', $GLOBALS['rwgc_test_localized']['rwgc-ai-referral']['data']['mode'] );
	}

	public function test_empty_dynamic_block_render_still_prints_the_script_in_the_footer(): void {
		$this->boot_script_stubs();
		// The Geo Content block evaluates the rule (sets the flag), then returns "" when it does not match.
		RWGC_AI_Referral_Cache::note_dependency();
		$this->assertTrue( RWGC_AI_Referral_Cache::script_is_needed() );

		// Recreate what would happen if someone still enqueued during render, then WP_Block::render
		// restored the queue because the block HTML was empty (WordPress 6.9+ / 7.1.5).
		RWGC_AI_Referral_Cache::enqueue_script( RWGC_AI_Referral_Cache::MODE_SERVER );
		$this->assertArrayHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] );
		unset( $GLOBALS['rwgc_test_scripts']['rwgc-ai-referral'], $GLOBALS['rwgc_test_localized']['rwgc-ai-referral'] );

		RWGC_AI_Referral_Cache::enqueue_pending_script();
		$this->assertArrayHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'], 'footer hook re-enqueues after the empty-block dequeue' );
		$cfg = $GLOBALS['rwgc_test_localized']['rwgc-ai-referral']['data'];
		$this->assertSame( 'server', $cfg['mode'] );
		$this->assertSame( 'rwgc_air_utm', $cfg['param'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_mark_response_private_defines_donotcachepage_without_the_script(): void {
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		RWGC_AI_Referral_Cache::mark_response_private();
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertFalse( RWGC_AI_Referral_Cache::script_is_needed(), 'the classifier is still only for a page that evaluated a rule' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_mark_response_private_does_nothing_in_fragment_mode(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'fragment';
		};
		RWGC_AI_Referral_Cache::mark_response_private();
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		$this->assertFalse( RWGC_AI_Referral_Cache::script_is_needed() );
	}

	public function test_footer_hook_does_nothing_when_no_rule_ran(): void {
		$this->boot_script_stubs();
		RWGC_AI_Referral_Cache::enqueue_pending_script();
		$this->assertFalse( RWGC_AI_Referral_Cache::script_is_needed() );
		$this->assertArrayNotHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] ?? array() );
	}

	public function test_non_frontend_requests_do_not_request_the_script(): void {
		// directives() already cover this; also the flag must stay off.
		$this->assertFalse( RWGC_AI_Referral_Cache::directives( 'server', false )['reclassify'] );
		$this->assertFalse( RWGC_AI_Referral_Cache::directives( 'fragment', false )['script'] );
	}

	/**
	 * Define the constants and globals the script helpers need (no full WordPress).
	 *
	 * @return void
	 */
	private function boot_script_stubs(): void {
		if ( ! defined( 'RWGC_URL' ) ) {
			define( 'RWGC_URL', 'https://example.test/wp-content/plugins/reactwoo-geocore/' );
		}
		if ( ! defined( 'RWGC_VERSION' ) ) {
			define( 'RWGC_VERSION', '1.9.34' );
		}
		$GLOBALS['rwgc_test_scripts']            = array();
		$GLOBALS['rwgc_test_registered_scripts'] = array();
		$GLOBALS['rwgc_test_localized']          = array();
	}

	public function test_the_cache_stripping_limitation_is_documented_where_owners_read_it(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( array( 'readme.txt', 'docs/AI-REFERRAL-TARGETING.md', 'admin/views/settings-page.php' ) as $file ) {
			$text = (string) file_get_contents( $root . '/' . $file );
			$this->assertStringContainsString( 'utm_', $text, $file );
			$this->assertMatchesRegularExpression( '/Drop Query String/', $text, $file );
			$this->assertStringContainsString( 'rwgc_air_utm', $text, $file );
		}
	}

	public function test_client_catalogue_has_the_lookup_tables(): void {
		$cat = RWGC_AI_Referral::client_catalogue();
		foreach ( array( 'hosts', 'apps', 'utm_sources', 'paths' ) as $k ) {
			$this->assertArrayHasKey( $k, $cat );
			$this->assertIsObject( $cat[ $k ] );
		}
		$this->assertSame( 'chatgpt', $cat['hosts']->{'chatgpt.com'} );
		$this->assertFalse( isset( $cat['hosts']->{'google.com'} ) );
		$this->assertFalse( isset( $cat['hosts']->{'x.com'} ) );
		$this->assertSame( 'grok', $cat['paths']->{'x.com/i/grok'} );
		$this->assertSame( 'grok', $cat['hosts']->{'grok.com'} );
		$this->assertSame( 'deepseek', $cat['hosts']->{'chat.deepseek.com'} );
		$this->assertSame( 'grok', $cat['utm_sources']->grok );
		$this->assertSame( 'deepseek', $cat['utm_sources']->deepseek );
	}
}
