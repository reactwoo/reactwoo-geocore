<?php

use PHPUnit\Framework\TestCase;

/**
 * 1.9.35: the attribution cookies are written before the template prints, so a widget
 * that resolves attribution late (the Weather Strip) cannot lose them.
 *
 * Each case runs in its own process, where the response has not started. What was sent
 * is read from RWGC_Context_Attribution::sent_cookies().
 *
 * @covers RWGC_Context_Attribution
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RWGC_ContextAttributionEarlyTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_GET                         = array();
		$_COOKIE                      = array();
		$_SERVER['REQUEST_METHOD']    = 'GET';
		$GLOBALS['rwgc_test_filters'] = array();
		RWGC_Context_Attribution::reset();
	}

	public function test_early_persist_sets_both_cookies_on_a_first_visit(): void {
		RWGC_Context_Attribution::persist_early();
		$sent = RWGC_Context_Attribution::sent_cookies();
		$this->assertSame( 'n', $sent['rwgc_rv'] ?? null );
		$this->assertArrayHasKey( 'rwgc_returning', $sent );
		$this->assertMatchesRegularExpression( '/^\d{9,}$/', $sent['rwgc_returning'] );
	}

	public function test_a_later_resolve_reuses_the_early_state_and_sends_nothing_more(): void {
		RWGC_Context_Attribution::persist_early();
		$before = RWGC_Context_Attribution::sent_cookies();
		$late   = RWGC_Context_Attribution::resolve();
		$this->assertFalse( $late['returning_visitor'], 'a first visit stays new for the whole page' );
		$this->assertSame( $before, RWGC_Context_Attribution::sent_cookies() );
		// A second consumer, same request.
		RWGC_Context_Attribution::resolve();
		$this->assertSame( $before, RWGC_Context_Attribution::sent_cookies() );
	}

	public function test_returning_visit_keeps_its_returning_cookie_and_is_classified_returning(): void {
		$_COOKIE['rwgc_returning'] = '1700000000';
		RWGC_Context_Attribution::persist_early();
		$sent = RWGC_Context_Attribution::sent_cookies();
		$this->assertSame( '1700000000', $sent['rwgc_returning'] ?? null, 'the first-seen time is kept, not replaced' );
		$this->assertSame( 'r', $sent['rwgc_rv'] ?? null );
		$this->assertTrue( RWGC_Context_Attribution::resolve()['returning_visitor'] );
	}

	public function test_early_persist_writes_the_touch_cookies_when_the_request_carries_utm(): void {
		$_GET['utm_source'] = 'newsletter';
		RWGC_Context_Attribution::persist_early();
		$sent = RWGC_Context_Attribution::sent_cookies();
		$this->assertArrayHasKey( 'rwgc_ft', $sent );
		$this->assertArrayHasKey( 'rwgc_st', $sent );
		$this->assertSame( 'newsletter', RWGC_Context_Attribution::resolve()['source'] );
	}

	public function test_touch_cookie_is_json_and_the_next_page_still_has_the_campaign(): void {
		$_GET['utm_source']   = 'newsletter';
		$_GET['utm_campaign'] = 'spring sale';
		RWGC_Context_Attribution::persist_early();
		$sent = RWGC_Context_Attribution::sent_cookies();

		// The value handed to setcookie() is the JSON. setcookie() encodes it once, and PHP
		// urldecodes it back to this string. Pre-encoding it would leave %7B%22… in $_COOKIE,
		// which WordPress sanitize_text_field() deletes before json_decode().
		$stored_raw = (string) ( $sent['rwgc_ft'] ?? '' );
		$this->assertStringStartsWith( '{', $stored_raw );
		$stored = json_decode( $stored_raw, true );
		$this->assertIsArray( $stored );
		$this->assertSame( 'newsletter', $stored['source'] );
		$this->assertSame( 'spring sale', $stored['campaign'] );

		// The next page view has no UTM. PHP urldecodes the Set-Cookie value back to JSON.
		$_GET    = array();
		$_COOKIE = array(
			'rwgc_ft' => (string) $sent['rwgc_ft'],
			'rwgc_st' => (string) $sent['rwgc_st'],
			'rwgc_rv' => 'n',
		);
		RWGC_Context_Attribution::reset();
		$next = RWGC_Context_Attribution::resolve();
		$this->assertSame( 'newsletter', $next['source'] );
		$this->assertSame( 'spring sale', $next['campaign'] );
		$this->assertSame( 'newsletter', $next['first_touch']['source'] );
		$this->assertFalse( $next['returning_visitor'] );
	}

	public function test_early_persist_can_be_turned_off_and_the_first_resolve_still_writes_them(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_context_attribution_persist_early'] = static function () {
			return false;
		};
		RWGC_Context_Attribution::persist_early();
		$this->assertSame( array(), RWGC_Context_Attribution::sent_cookies() );
		RWGC_Context_Attribution::resolve();
		$this->assertSame( 'n', RWGC_Context_Attribution::sent_cookies()['rwgc_rv'] ?? null );
	}

	public function test_early_persist_respects_the_should_persist_filter(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_context_attribution_should_persist'] = static function () {
			return false;
		};
		RWGC_Context_Attribution::persist_early();
		$this->assertSame( array(), RWGC_Context_Attribution::sent_cookies() );
	}

	public function test_early_persist_skips_rest_requests(): void {
		define( 'REST_REQUEST', true );
		RWGC_Context_Attribution::persist_early();
		$this->assertSame( array(), RWGC_Context_Attribution::sent_cookies() );
	}

	public function test_early_persist_skips_a_post_request(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		RWGC_Context_Attribution::persist_early();
		$this->assertSame( array(), RWGC_Context_Attribution::sent_cookies() );
	}

	public function test_init_hooks_persist_early_before_the_template_prints(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/context/class-rwgc-context-attribution.php' );
		$this->assertMatchesRegularExpression(
			"/add_action\\(\\s*'template_redirect'\\s*,\\s*array\\(\\s*__CLASS__\\s*,\\s*'persist_early'\\s*\\)\\s*,\\s*0\\s*\\)/",
			$src
		);
		$plugin = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-rwgc-plugin.php' );
		$this->assertStringContainsString( 'RWGC_Context_Attribution::init();', $plugin );
	}
}
