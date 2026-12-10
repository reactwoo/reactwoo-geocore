<?php

use PHPUnit\Framework\TestCase;

/**
 * 1.9.35: attribution resolved after the response has started (a widget in the page
 * body) must not call setcookie(). PHP would report "Cannot modify header information -
 * headers already sent", and PHPUnit turns that warning into a failure.
 *
 * Runs in the main PHPUnit process, where the progress output has already started the
 * response. A run with --stderr leaves headers unsent, so the cases skip there.
 *
 * @covers RWGC_Context_Attribution
 */
final class RWGC_ContextAttributionHeadersSentTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ! headers_sent() ) {
			$this->markTestSkipped( 'The response has not started (PHPUnit --stderr); the guard cannot be exercised.' );
		}
		$_GET                         = array();
		$_COOKIE                      = array();
		$_SERVER['REQUEST_METHOD']    = 'GET';
		$GLOBALS['rwgc_test_filters'] = array();
		RWGC_Context_Attribution::reset();
	}

	protected function tearDown(): void {
		RWGC_Context_Attribution::reset();
		parent::tearDown();
	}

	public function test_first_visit_resolved_after_output_sets_no_cookie_and_raises_no_warning(): void {
		$_GET['utm_source'] = 'google';
		$payload            = RWGC_Context_Attribution::resolve();
		$this->assertFalse( $payload['returning_visitor'] );
		$this->assertSame( 'google', $payload['source'] );
		$this->assertSame( array(), RWGC_Context_Attribution::sent_cookies() );
		// As in 1.9.34: the request still records the visit class and touch in $_COOKIE.
		$this->assertSame( 'n', $_COOKIE['rwgc_rv'] ?? '' );
		$this->assertArrayHasKey( 'rwgc_ft', $_COOKIE );
		$this->assertArrayHasKey( 'rwgc_st', $_COOKIE );
	}

	public function test_returning_visitor_resolved_after_output_is_classified_and_quiet(): void {
		$_COOKIE['rwgc_returning'] = '1700000000';
		$payload                   = RWGC_Context_Attribution::resolve();
		$this->assertTrue( $payload['returning_visitor'] );
		$this->assertSame( array(), RWGC_Context_Attribution::sent_cookies() );
	}

	public function test_early_persist_after_output_is_quiet_too(): void {
		RWGC_Context_Attribution::persist_early();
		$this->assertSame( array(), RWGC_Context_Attribution::sent_cookies() );
		$this->assertFalse( RWGC_Context_Attribution::resolve()['returning_visitor'] );
	}
}
