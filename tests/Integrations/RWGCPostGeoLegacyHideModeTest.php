<?php
/**
 * Post-level Gutenberg geo: legacy hide must survive a split-schema save.
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_post_meta' ) ) {
	/**
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param bool   $single  Single value.
	 * @return mixed
	 */
	function get_post_meta( $post_id, $key = '', $single = false ) {
		$post_id = (int) $post_id;
		if ( ! isset( $GLOBALS['rwgc_test_post_meta'][ $post_id ] ) || ! is_array( $GLOBALS['rwgc_test_post_meta'][ $post_id ] ) ) {
			return $single ? '' : array();
		}
		if ( '' === $key ) {
			return $GLOBALS['rwgc_test_post_meta'][ $post_id ];
		}
		if ( ! array_key_exists( $key, $GLOBALS['rwgc_test_post_meta'][ $post_id ] ) ) {
			return $single ? '' : array();
		}
		return $GLOBALS['rwgc_test_post_meta'][ $post_id ][ $key ];
	}
}

if ( ! function_exists( 'rwgc_get_visitor_country' ) ) {
	/**
	 * @return string
	 */
	function rwgc_get_visitor_country() {
		return isset( $GLOBALS['rwgc_test_visitor_country'] ) ? (string) $GLOBALS['rwgc_test_visitor_country'] : '';
	}
}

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
	 * @param mixed $mode    Raw mode.
	 * @param bool  $matched Whether the visitor matched.
	 * @return bool
	 */
	function rwgc_visibility_mode_allows_render( $mode, $matched ) {
		$normalized = rwgc_normalize_visibility_mode( $mode );
		if ( 'hide_if' === $normalized ) {
			return ! $matched;
		}
		return (bool) $matched;
	}
}

require_once dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-surface-settings.php';
require_once dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-targeting-surface-evaluator.php';
require_once dirname( __DIR__, 2 ) . '/includes/integrations/gutenberg/class-rwgc-gutenberg-post-geo.php';

/**
 * Isolated so this file can stub get_post_meta() and visitor country.
 * The shared suite already defines those from AB and functions-rwgc.php.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RWGCPostGeoLegacyHideModeTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['rwgc_test_post_meta']       = array();
		$GLOBALS['rwgc_ab_test_meta']         = array();
		$GLOBALS['rwgc_test_visitor_country'] = 'US';
	}

	public function test_sanitize_mode_keeps_an_unset_value_empty(): void {
		$this->assertSame( '', RWGC_Gutenberg_Post_Geo::sanitize_mode( '' ) );
		$this->assertSame( 'hide_if', RWGC_Gutenberg_Post_Geo::sanitize_mode( 'hide' ) );
		$this->assertSame( 'hide_if', RWGC_Gutenberg_Post_Geo::sanitize_mode( 'hide_if' ) );
		$this->assertSame( 'show_if', RWGC_Gutenberg_Post_Geo::sanitize_mode( 'show' ) );
		$this->assertSame( 'show_if', RWGC_Gutenberg_Post_Geo::sanitize_mode( 'show_if' ) );
	}

	public function test_legacy_hide_hides_the_listed_country_before_any_split_keys_exist(): void {
		$this->seed_legacy_hide_post();

		$settings = RWGC_Surface_Settings::from_post_meta( 42 );
		$this->assertSame( 'hide_if', $settings['rwgc_country_visibility_mode'] );
		$this->assertFalse( $this->renders_for( 'US' ) );
		$this->assertTrue( $this->renders_for( 'GB' ) );
	}

	public function test_gutenberg_save_of_empty_split_mode_does_not_invert_legacy_hide(): void {
		$this->seed_legacy_hide_post();
		$this->set_meta( 42, '_rwgc_post_country_visibility_mode', RWGC_Gutenberg_Post_Geo::sanitize_mode( '' ) );

		$settings = RWGC_Surface_Settings::from_post_meta( 42 );
		$this->assertSame( 'hide_if', $settings['rwgc_country_visibility_mode'] );
		$this->assertFalse( $this->renders_for( 'US' ) );
		$this->assertTrue( $this->renders_for( 'GB' ) );
	}

	public function test_already_saved_default_show_if_does_not_override_legacy_hide(): void {
		$this->seed_legacy_hide_post();
		$this->set_meta( 42, '_rwgc_post_country_visibility_mode', 'show_if' );

		$settings = RWGC_Surface_Settings::from_post_meta( 42 );
		$this->assertSame( 'hide_if', $settings['rwgc_country_visibility_mode'] );
		$this->assertFalse( $this->renders_for( 'US' ) );
		$this->assertTrue( $this->renders_for( 'GB' ) );
	}

	public function test_explicit_split_show_if_is_unchanged(): void {
		$this->seed_meta(
			42,
			array(
				'_rwgc_post_country_enabled'         => 'yes',
				'_rwgc_post_country_visibility_mode' => 'show_if',
				'_rwgc_post_geo_countries'           => array( 'US' ),
				'_rwgc_post_geo_mode'                => 'hide',
			)
		);

		$settings = RWGC_Surface_Settings::from_post_meta( 42 );
		$this->assertSame( 'show_if', $settings['rwgc_country_visibility_mode'] );
		$this->assertTrue( $this->renders_for( 'US' ) );
		$this->assertFalse( $this->renders_for( 'GB' ) );
	}

	public function test_legacy_portable_hide_survives_a_defaulted_visibility_mode(): void {
		$this->seed_meta(
			42,
			array(
				'_rwgc_post_geo_enabled'            => 'yes',
				'_rwgc_post_use_portable_targeting' => 'yes',
				'_rwgc_post_geo_mode'               => 'hide',
				'_rwgc_post_visibility_rules_mode'  => 'show_if',
				'_rwgc_post_portable_targeting'     => '{"version":1,"mode":"hide_if","conditions":[]}',
			)
		);

		$settings = RWGC_Surface_Settings::from_post_meta( 42 );
		$this->assertSame( 'hide_if', $settings['rwgc_visibility_rules_mode'] );
	}

	/**
	 * @return void
	 */
	private function seed_legacy_hide_post() {
		$this->seed_meta(
			42,
			array(
				'_rwgc_post_geo_enabled'   => 'yes',
				'_rwgc_post_geo_mode'      => 'hide',
				'_rwgc_post_geo_countries' => array( 'US' ),
			)
		);
	}

	/**
	 * The full suite loads AB get_post_meta() first, which reads rwgc_ab_test_meta.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $meta    Meta bag.
	 * @return void
	 */
	private function seed_meta( $post_id, array $meta ) {
		$GLOBALS['rwgc_test_post_meta'][ $post_id ] = $meta;
		$GLOBALS['rwgc_ab_test_meta'][ $post_id ]   = $meta;
	}

	/**
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Meta value.
	 * @return void
	 */
	private function set_meta( $post_id, $key, $value ) {
		$GLOBALS['rwgc_test_post_meta'][ $post_id ][ $key ] = $value;
		$GLOBALS['rwgc_ab_test_meta'][ $post_id ][ $key ]   = $value;
	}

	/**
	 * @param string $country Visitor country.
	 * @return bool
	 */
	private function renders_for( $country ) {
		$GLOBALS['rwgc_test_visitor_country'] = $country;
		$settings = RWGC_Surface_Settings::from_post_meta( 42 );
		$result   = RWGC_Targeting_Surface_Evaluator::evaluate( $settings );
		return ! empty( $result['should_render'] );
	}
}
