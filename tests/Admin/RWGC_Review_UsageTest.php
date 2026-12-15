<?php

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgc-countries.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgc-review-usage.php';

/** @covers RWGC_Review_Usage */
final class RWGC_Review_UsageTest extends TestCase {
	private function rule( $value, $type = 'country', $enabled = true ): array {
		return array(
			'enabled' => $enabled,
			'rules'   => array(
				array( 'conditions' => array( array( 'type' => $type, 'value' => $value ) ) ),
			),
		);
	}

	public function test_only_enabled_nonempty_country_rules_qualify(): void {
		$this->assertTrue( RWGC_Review_Usage::country_rule( $this->rule( array( 'GB', 'US' ) ) ) );
		$this->assertFalse( RWGC_Review_Usage::country_rule( $this->rule( array() ) ) );
		$this->assertFalse( RWGC_Review_Usage::country_rule( $this->rule( array( 'ZZ' ) ) ) );
		$this->assertFalse( RWGC_Review_Usage::country_rule( $this->rule( array( 'GB' ), 'country', false ) ) );
		$this->assertFalse( RWGC_Review_Usage::country_rule( $this->rule( array( 'GB' ), 'device' ) ) );
		$mixed = $this->rule( array( 'GB' ) );
		$mixed['rules'][] = array( 'conditions' => array( array( 'type' => 'device', 'value' => 'mobile' ) ) );
		$this->assertFalse( RWGC_Review_Usage::country_rule( $mixed ) );
	}

	private function variant( string $arm ): array {
		return array(
			'blockName'   => 'reactwoo-geocore/ab-variant',
			'attrs'       => array( 'variant' => $arm ),
			'innerBlocks' => array( array( 'blockName' => 'core/paragraph' ) ),
		);
	}

	public function test_ab_requires_two_distinct_arms(): void {
		$a = $this->variant( 'a' );
		$b = $this->variant( 'b' );
		$this->assertTrue( RWGC_Review_Usage::has_two_arms( array( $a, $b ) ) );
		$this->assertFalse( RWGC_Review_Usage::has_two_arms( array( $a, $a ) ) );
		$this->assertFalse( RWGC_Review_Usage::has_two_arms( array( $a ) ) );
		$b['innerBlocks'] = array();
		$this->assertFalse( RWGC_Review_Usage::has_two_arms( array( $a, $b ) ) );
	}

	public function test_recursive_scan_has_node_and_depth_limits(): void {
		$node = array( 'blockName' => 'core/group', 'innerBlocks' => array() );
		$budget = 0;
		$this->assertFalse( RWGC_Review_Usage::blocks( array( $node ), 1, false, $budget ) );
		$budget = 10;
		$this->assertFalse( RWGC_Review_Usage::blocks( array( $node ), 1, false, $budget, RWGC_Review_Usage::MAX_DEPTH ) );
		$this->assertSame( 10, $budget );
	}

	public function test_discovery_cursor_rotates_and_wraps(): void {
		$this->assertSame( 20, RWGC_Review_Usage::next_offset( 0, 20 ) );
		$this->assertSame( 40, RWGC_Review_Usage::next_offset( 20, 20 ) );
		$this->assertSame( 0, RWGC_Review_Usage::next_offset( 40, 7 ) );
		$this->assertSame( 0, RWGC_Review_Usage::next_offset( 2000, 20 ) );
	}

	public function test_elementor_pair_must_match_live_test_and_document(): void {
		$a = array( 'id' => 'a123', 'elType' => 'widget', 'settings' => array(
			'rwgc_ab_role' => 'a', 'rwgc_ab_test' => '5', 'rwgc_ab_pair_ok' => 'yes',
		) );
		$b = array( 'id' => 'b123', 'elType' => 'widget', 'settings' => array(
			'rwgc_ab_role' => array( 'value' => 'variant_b' ),
			'rwgc_ab_test' => array( 'value' => '5' ), 'rwgc_ab_pair_ok' => 'yes',
		) );
		$row = array( 'status' => 'publish', 'config' => array(
			'adapter' => 'elementor', 'source_post_id' => 42,
			'element_a' => 'a123', 'element_b' => 'b123',
			'variants' => array( array( 'id' => 'a' ), array( 'id' => 'b' ) ),
		) );
		$get = static function ( $id ) use ( &$row ) { return 5 === $id ? $row : null; };
		$budget = 10;
		$this->assertTrue( RWGC_Review_Usage::elementor_pair( array( $a, $b ), 42, $budget, $get ) );
		$budget = 10;
		$this->assertFalse( RWGC_Review_Usage::elementor_pair( array( $a, $b ), 43, $budget, $get ) );
		$budget = 10;
		$this->assertFalse( RWGC_Review_Usage::elementor_pair( array( $a ), 42, $budget, $get ) );
		$budget = 10;
		$row['status'] = 'draft';
		$this->assertFalse( RWGC_Review_Usage::elementor_pair( array( $a, $b ), 42, $budget, $get ) );
		$budget = 10;
		$row['status'] = 'publish';
		$row['config']['element_b'] = 'stale';
		$this->assertFalse( RWGC_Review_Usage::elementor_pair( array( $a, $b ), 42, $budget, $get ) );
		$budget = 10;
		$row['config']['element_b'] = 'b123';
		$b['settings']['rwgc_ab_pair_ok'] = '';
		$this->assertFalse( RWGC_Review_Usage::elementor_pair( array( $a, $b ), 42, $budget, $get ) );
	}
}
