<?php
/**
 * Elementor widgets saved with the pre-split hide mode must keep hiding.
 *
 * Elementor get_settings() fills unsaved controls with defaults, including
 * country visibility show_if. That default must not override a stored
 * rwgc_visibility_mode of hide_if.
 */

use PHPUnit\Framework\TestCase;

$rwgc_root = dirname( __DIR__, 2 );
require_once $rwgc_root . '/includes/targeting/class-rwgc-surface-settings.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-targeting-surface-evaluator.php';
require_once $rwgc_root . '/includes/integrations/elementor/class-rwgc-elementor-frontend.php';

if ( ! function_exists( 'rwgc_normalize_visibility_mode' ) ) {
	/**
	 * @param mixed $mode Raw mode.
	 * @return string
	 */
	function rwgc_normalize_visibility_mode( $mode ) {
		$raw = sanitize_key( (string) $mode );
		if ( in_array( $raw, array( 'hide_if', 'hide', 'restrict', 'suppress' ), true ) ) {
			return 'hide_if';
		}
		return 'show_if';
	}
}

if ( ! function_exists( 'rwgc_visibility_mode_allows_render' ) ) {
	/**
	 * @param mixed $mode    Raw visibility mode.
	 * @param bool  $matched Whether rules matched.
	 * @return bool
	 */
	function rwgc_visibility_mode_allows_render( $mode, $matched ) {
		if ( 'hide_if' === rwgc_normalize_visibility_mode( $mode ) ) {
			return ! $matched;
		}
		return (bool) $matched;
	}
}

if ( ! function_exists( 'rwgc_get_visitor_country' ) ) {
	/**
	 * @return string
	 */
	function rwgc_get_visitor_country() {
		if ( array_key_exists( 'rwgc_test_visitor_country', $GLOBALS ) ) {
			return (string) $GLOBALS['rwgc_test_visitor_country'];
		}
		// PHPUnit loads this file before tests that define the real helper.
		// Keep suite behaviour: resolve through RWGC_API when it is available.
		if ( class_exists( 'RWGC_API', false ) ) {
			return RWGC_API::get_visitor_country();
		}
		return '';
	}
}

/**
 * Elementor-like element: saved JSON, defaults on get_settings(), inactive controls nulled for display.
 */
final class RWGC_Test_Elementor_Legacy_Hide_Element {

	/** @var array<string, mixed> */
	private $saved;

	/**
	 * @param array<string, mixed> $saved Saved settings JSON.
	 */
	public function __construct( array $saved ) {
		$this->saved = $saved;
	}

	/**
	 * @param string|null $item Item.
	 * @return mixed
	 */
	public function get_data( $item = null ) {
		$data = array( 'settings' => $this->saved );
		if ( null === $item ) {
			return $data;
		}
		return array_key_exists( $item, $data ) ? $data[ $item ] : null;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_settings() {
		return array_merge(
			array(
				'egp_enable_geo_targeting'     => '',
				'rwgc_country_visibility_mode' => 'show_if',
				'egp_countries'                => '',
				'rwgc_enable_visibility_rules' => '',
				'rwgc_visibility_rules_mode'   => 'show_if',
				'rwgc_visibility_mode'         => 'show_if',
				'egp_geo_enabled'              => '',
			),
			$this->saved
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_settings_for_display() {
		$settings = $this->get_settings();
		$enable   = isset( $settings['egp_enable_geo_targeting'] ) ? (string) $settings['egp_enable_geo_targeting'] : '';
		if ( 'yes' !== $enable ) {
			$settings['rwgc_country_visibility_mode'] = null;
			$settings['egp_countries']                = null;
		}
		return $settings;
	}
}

final class RWGCElementorLegacyHideModeTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['rwgc_test_visitor_country'] );
	}

	public function test_legacy_hide_widget_hides_in_the_listed_country(): void {
		$element = new RWGC_Test_Elementor_Legacy_Hide_Element(
			array(
				'egp_geo_enabled'      => 'yes',
				'rwgc_visibility_mode' => 'hide_if',
				'egp_countries'        => array( 'US' ),
			)
		);

		$GLOBALS['rwgc_test_visitor_country'] = 'US';
		$this->assertFalse( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );

		$GLOBALS['rwgc_test_visitor_country'] = 'GB';
		$this->assertTrue( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );
	}

	public function test_legacy_hide_with_new_enable_key_still_hides(): void {
		$element = new RWGC_Test_Elementor_Legacy_Hide_Element(
			array(
				'egp_enable_geo_targeting' => 'yes',
				'egp_geo_enabled'          => 'yes',
				'rwgc_visibility_mode'     => 'hide_if',
				'egp_countries'            => array( 'US' ),
			)
		);

		$GLOBALS['rwgc_test_visitor_country'] = 'US';
		$this->assertFalse( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );

		$GLOBALS['rwgc_test_visitor_country'] = 'GB';
		$this->assertTrue( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );
	}

	public function test_explicit_new_hide_mode_still_hides(): void {
		$element = new RWGC_Test_Elementor_Legacy_Hide_Element(
			array(
				'egp_enable_geo_targeting'     => 'yes',
				'rwgc_country_visibility_mode' => 'hide_if',
				'egp_countries'                => array( 'US' ),
			)
		);

		$GLOBALS['rwgc_test_visitor_country'] = 'US';
		$this->assertFalse( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );

		$GLOBALS['rwgc_test_visitor_country'] = 'GB';
		$this->assertTrue( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );
	}

	public function test_explicit_new_show_mode_wins_over_stale_legacy_hide(): void {
		$element = new RWGC_Test_Elementor_Legacy_Hide_Element(
			array(
				'egp_enable_geo_targeting'     => 'yes',
				'rwgc_country_visibility_mode' => 'show_if',
				'rwgc_visibility_mode'         => 'hide_if',
				'egp_countries'                => array( 'US' ),
			)
		);

		$GLOBALS['rwgc_test_visitor_country'] = 'US';
		$this->assertTrue( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );

		$GLOBALS['rwgc_test_visitor_country'] = 'GB';
		$this->assertFalse( RWGC_Elementor_Frontend::filter_should_render( true, $element ) );
	}
}
