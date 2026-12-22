<?php

use PHPUnit\Framework\TestCase;

/**
 * 1.9.36: builder-request detection must not call get_queried_object_id() before
 * WordPress has created the main query.
 *
 * On aplenty.co.uk, google-listings-and-ads asked for the WooCommerce currency on
 * plugins_loaded, Geo Commerce asked Geo Core whether this was a builder request,
 * and RWGC_Builder_Request::resolve_post_id() called get_queried_object_id() while
 * global $wp_query was still null: "Call to a member function get_queried_object_id() on null".
 *
 * Each case runs in its own process so it can define the WordPress stubs and set
 * $GLOBALS['wp_query'] itself. WP_Query is not loaded here, as in the rest of the suite.
 *
 * @covers RWGC_Builder_Request
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RWGC_BuilderRequestNullQueryTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/class-rwgc-builder-request.php';
		require_once $root . '/includes/functions-rwgc.php';

		if ( ! function_exists( 'is_user_logged_in' ) ) {
			eval( 'function is_user_logged_in() { return ! empty( $GLOBALS["rwgc_test_logged_in"] ); }' );
		}
		if ( ! function_exists( 'current_user_can' ) ) {
			eval( 'function current_user_can( $cap, ...$args ) { unset( $cap, $args ); return ! empty( $GLOBALS["rwgc_test_can_edit"] ); }' );
		}
		if ( ! function_exists( 'is_admin' ) ) {
			eval( 'function is_admin() { return false; }' );
		}
		if ( ! function_exists( 'get_queried_object_id' ) ) {
			// Same contract as core: reads the main query without checking it exists.
			eval(
				'function get_queried_object_id() {
					$GLOBALS["rwgc_test_queried_calls"] = ( $GLOBALS["rwgc_test_queried_calls"] ?? 0 ) + 1;
					return $GLOBALS["wp_query"]->get_queried_object_id();
				}'
			);
		}

		$_GET                              = array();
		$_REQUEST                          = array();
		$GLOBALS['rwgc_test_logged_in']    = true;
		$GLOBALS['rwgc_test_can_edit']     = true;
		$GLOBALS['rwgc_test_queried_calls'] = 0;
		unset( $GLOBALS['wp_query'] );
	}

	/**
	 * @return int
	 */
	private function resolve_post_id() {
		$method = new ReflectionMethod( RWGC_Builder_Request::class, 'resolve_post_id' );
		$method->setAccessible( true );
		return (int) $method->invoke( null, null );
	}

	public function test_resolve_post_id_with_null_wp_query_returns_zero_without_calling_core(): void {
		$GLOBALS['wp_query'] = null;
		$this->assertSame( 0, $this->resolve_post_id() );
		$this->assertSame( 0, $GLOBALS['rwgc_test_queried_calls'] );
	}

	public function test_resolve_post_id_with_unset_wp_query_returns_zero_without_calling_core(): void {
		$this->assertArrayNotHasKey( 'wp_query', $GLOBALS );
		$this->assertSame( 0, $this->resolve_post_id() );
		$this->assertSame( 0, $GLOBALS['rwgc_test_queried_calls'] );
	}

	public function test_builder_edit_request_with_null_wp_query_on_elementor_preview_does_not_fatal(): void {
		$GLOBALS['wp_query']       = null;
		$_GET['elementor-preview'] = '321';
		$this->assertTrue( rwgc_is_builder_edit_request() );
		$this->assertSame( 0, $GLOBALS['rwgc_test_queried_calls'] );
	}

	public function test_builder_edit_request_with_null_wp_query_and_no_document_id_does_not_fatal(): void {
		$GLOBALS['wp_query'] = null;
		// Logged-in editor on an Elementor admin surface, but no post ID in the request.
		$_GET['action'] = 'elementor';
		$this->assertTrue( rwgc_is_builder_edit_request() );
		$this->assertTrue( rwgc_is_builder_context(), "the alias gives the same answer" );
		$this->assertSame( 0, $GLOBALS['rwgc_test_queried_calls'] );
	}

	public function test_logged_out_request_with_null_wp_query_is_not_a_builder_request(): void {
		$GLOBALS['wp_query']            = null;
		$GLOBALS['rwgc_test_logged_in'] = false;
		$_GET['action']                 = 'elementor';
		$this->assertFalse( rwgc_is_builder_edit_request() );
		$this->assertSame( 0, $GLOBALS['rwgc_test_queried_calls'] );
	}

	public function test_explicit_request_ids_win_and_skip_the_main_query(): void {
		$GLOBALS['wp_query'] = null;
		$_REQUEST['post']    = '77';
		$this->assertSame( 77, $this->resolve_post_id() );
		$this->assertSame( 0, $GLOBALS['rwgc_test_queried_calls'] );
	}

	public function test_initialized_main_query_is_still_used(): void {
		$GLOBALS['wp_query'] = new RWGC_Test_Main_Query( 55 );
		$this->assertSame( 55, $this->resolve_post_id() );
		$this->assertSame( 1, $GLOBALS['rwgc_test_queried_calls'] );
	}

	public function test_initialized_main_query_with_no_queried_object_returns_zero(): void {
		$GLOBALS['wp_query'] = new RWGC_Test_Main_Query( 0 );
		$this->assertSame( 0, $this->resolve_post_id() );
		$this->assertSame( 1, $GLOBALS['rwgc_test_queried_calls'] );
	}
}

/**
 * Stand-in for the main query once WordPress has created it.
 */
final class RWGC_Test_Main_Query {

	/** @var int */
	private $id;

	public function __construct( int $id ) {
		$this->id = $id;
	}

	public function get_queried_object_id(): int {
		return $this->id;
	}
}
