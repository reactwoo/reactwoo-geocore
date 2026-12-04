<?php
/**
 * Hidden / empty render paths must still request the AI-referral script.
 *
 * Gutenberg Geo Content, Elementor widgets and [rwgc_if] all evaluate the rule
 * during render and return empty when it does not match. The script must be
 * requested (and printed later from wp_footer), not enqueued mid-render.
 *
 * @covers RWGC_AI_Referral_Cache
 * @covers RWGC_Targeting_Surface_Evaluator
 */

use PHPUnit\Framework\TestCase;

$rwgc_root = dirname( __DIR__, 2 );
require_once $rwgc_root . '/includes/targeting/class-rwgc-context-snapshot.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-target-operators.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-targeting-rule-set-schema.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-rule-evaluator.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-rule-registry.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-target-registry.php';
require_once $rwgc_root . '/includes/targeting/interface-rwgc-target-provider.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-ai-referral.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-ai-referral-cache.php';
require_once $rwgc_root . '/includes/targeting/providers/class-rwgc-target-provider-ai-referral.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-context-resolver.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-surface-settings.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-targeting-surface-evaluator.php';
require_once $rwgc_root . '/includes/class-rwgc-gutenberg.php';
require_once $rwgc_root . '/includes/class-rwgc-shortcodes.php';
require_once $rwgc_root . '/includes/integrations/elementor/class-rwgc-elementor-frontend.php';


if ( ! function_exists( 'wp_generate_password' ) ) {
	/**
	 * @param int  $length              Length.
	 * @param bool $special_chars       Special chars.
	 * @param bool $extra_special_chars Extra special chars.
	 * @return string
	 */
	function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
		unset( $special_chars, $extra_special_chars );
		return substr( str_repeat( 'abcdefghij', 8 ), 0, (int) $length );
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	/**
	 * @param mixed                $args     Args.
	 * @param array<string, mixed> $defaults Defaults.
	 * @return array<string, mixed>
	 */
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, is_array( $args ) ? $args : array() );
	}
}

if ( ! function_exists( 'rwgc_normalize_visibility_mode' ) ) {
	/**
	 * @param mixed $mode Mode.
	 * @return string
	 */
	function rwgc_normalize_visibility_mode( $mode ) {
		return 'hide_if' === $mode ? 'hide_if' : 'show_if';
	}
}

if ( ! function_exists( 'rwgc_visibility_mode_allows_render' ) ) {
	/**
	 * @param mixed $mode    Mode.
	 * @param bool  $matched Matched.
	 * @return bool
	 */
	function rwgc_visibility_mode_allows_render( $mode, $matched ) {
		return 'hide_if' === rwgc_normalize_visibility_mode( $mode ) ? ! $matched : (bool) $matched;
	}
}

if ( ! function_exists( 'rwgc_kses_geo_content_html' ) ) {
	/**
	 * @param string $html HTML.
	 * @return string
	 */
	function rwgc_kses_geo_content_html( $html ) {
		return (string) $html;
	}
}

if ( ! function_exists( 'do_shortcode' ) ) {
	/**
	 * @param string $content Content.
	 * @return string
	 */
	function do_shortcode( $content ) {
		return (string) $content;
	}
}

final class RWGCAiReferralEmptyRenderTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_SERVER = array_diff_key( $_SERVER, array_flip( array( 'HTTP_REFERER', 'HTTP_SEC_GPC' ) ) );
		$_GET    = array();
		$_COOKIE = array();
		$GLOBALS['rwgc_test_filters'] = array(
			'rwgc_context_attribution_should_persist' => static function () {
				return false;
			},
		);
		$GLOBALS['rwgc_test_scripts'] = array();
		$GLOBALS['rwgc_test_localized'] = array();
		$GLOBALS['rwgc_test_is_admin'] = false;
		RWGC_AI_Referral::reset();
		RWGC_AI_Referral_Cache::reset();
		if ( method_exists( 'RWGC_Context_Resolver', 'reset_cache' ) ) {
			RWGC_Context_Resolver::reset_cache();
		};
	}

	protected function tearDown(): void {
		$GLOBALS['rwgc_test_filters'] = array();
		$_GET    = array();
		$_COOKIE = array();
		RWGC_AI_Referral::reset();
		RWGC_AI_Referral_Cache::reset();
		if ( method_exists( 'RWGC_Context_Resolver', 'reset_cache' ) ) {
			RWGC_Context_Resolver::reset_cache();
		};
		parent::tearDown();
	}

	/**
	 * @return string
	 */
	private function portable_json() {
		return (string) wp_json_encode(
			array(
				'version' => 2,
				'enabled' => true,
				'mode'    => 'show_if',
				'match'   => 'any',
				'rules'   => array(
					array(
						'match'      => 'all',
						'conditions' => array(
							array( 'type' => 'ai_referral', 'operator' => 'in', 'value' => array( 'any' ) ),
						),
					),
				),
			)
		);
	}

	public function test_gutenberg_empty_render_still_requests_the_script(): void {
		$html = RWGC_Gutenberg::render_geo_content_block(
			array(
				'enableVisibilityRules' => true,
				'usePortableTargeting'  => true,
				'portableTargeting'     => $this->portable_json(),
				'visibilityRulesMode'   => 'show_if',
			),
			'<p id="ai-only">AI-ONLY-MARKER</p>'
		);
		$this->assertSame( '', $html, 'no AI signal: the dynamic block renders empty' );
		$this->assertTrue( RWGC_AI_Referral_Cache::script_is_needed(), 'the rule still ran, so the footer must print the script' );
		$this->assertArrayNotHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] ?? array(), 'must not enqueue during the empty render' );
	}

	public function test_shortcode_hidden_render_still_requests_the_script(): void {
		$html = RWGC_Shortcodes::render_conditional(
			array(
				'visibility_on' => 'yes',
				'portable'      => $this->portable_json(),
				'mode'          => 'show_if',
			),
			'<p id="ai-only">AI-ONLY-MARKER</p>'
		);
		$this->assertSame( '', $html, 'no AI signal: the shortcode hides its content' );
		$this->assertTrue( RWGC_AI_Referral_Cache::script_is_needed() );
		$this->assertArrayNotHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] ?? array() );
	}

	public function test_elementor_hidden_render_still_requests_the_script(): void {
		$settings = array(
			'rwgc_enable_visibility_rules'    => 'yes',
			'rwgc_use_portable_geo_targeting' => 'yes',
			'rwgc_portable_geo_targeting'     => $this->portable_json(),
			'rwgc_visibility_rules_mode'      => 'show_if',
		);
		$this->assertFalse( RWGC_Elementor_Frontend::settings_should_render( $settings ), 'no AI signal: the widget stays hidden' );
		$this->assertTrue( RWGC_AI_Referral_Cache::script_is_needed() );
		$this->assertArrayNotHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] ?? array() );
	}

	public function test_a_matching_request_renders_the_block_and_still_defers_the_script(): void {
		$_GET['rwgc_air_utm'] = 'chatgpt.com';
		$html                 = RWGC_Gutenberg::render_geo_content_block(
			array(
				'enableVisibilityRules' => true,
				'usePortableTargeting'  => true,
				'portableTargeting'     => $this->portable_json(),
			),
			'<p id="ai-only">AI-ONLY-MARKER</p>'
		);
		$this->assertStringContainsString( 'AI-ONLY-MARKER', $html );
		$this->assertTrue( RWGC_AI_Referral_Cache::script_is_needed() );
		$this->assertArrayNotHasKey( 'rwgc-ai-referral', $GLOBALS['rwgc_test_scripts'] ?? array(), 'even a visible block must not enqueue during render' );
	}
}
