<?php
/**
 * Targeting tabs: hide the Variants (Page versions) tab unless Geo Core Pro is licensed.
 *
 * @package ReactWoo_Geo_Core
 */

use PHPUnit\Framework\TestCase;

final class RWGC_Targeting_Nav_PageVersionsTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/functions-rwgc.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-rwgc-admin-targeting-nav.php';
		unset( $GLOBALS['rwgc_test_filters']['rwgc_page_variants_available'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['rwgc_test_filters']['rwgc_page_variants_available'] );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function routes(): array {
		return array(
			'rwgc-targeting-hub'      => array( 'section' => 'targeting', 'label' => 'Assistant' ),
			'rwgc-suite-variants'     => array( 'section' => 'targeting', 'label' => 'Page versions' ),
			'rwgc-visibility-rules'   => array( 'section' => 'targeting', 'label' => 'Rules' ),
			'rwgc-targeting-advanced' => array( 'section' => 'targeting', 'label' => 'Advanced' ),
		);
	}

	public function test_variants_tab_hidden_when_pro_not_licensed(): void {
		$routes = RWGC_Admin_Targeting_Nav::normalize_targeting_routes( $this->routes() );
		$this->assertArrayNotHasKey( 'rwgc-suite-variants', $routes );
		$this->assertArrayHasKey( 'rwgc-targeting-hub', $routes );
		$this->assertArrayHasKey( 'rwgc-visibility-rules', $routes );
		$this->assertArrayHasKey( 'rwgc-targeting-advanced', $routes );
	}

	public function test_variants_tab_visible_when_pro_licensed(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_page_variants_available'] = static function () {
			return true;
		};
		$routes = RWGC_Admin_Targeting_Nav::normalize_targeting_routes( $this->routes() );
		$this->assertArrayHasKey( 'rwgc-suite-variants', $routes );
	}
}
