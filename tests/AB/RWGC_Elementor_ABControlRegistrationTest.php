<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/integrations/elementor/class-rwgc-elementor-ab.php';

/**
 * Elementor stores sections and controls in one stack and drops a second control
 * with the same name ("Cannot redeclare control with same name").
 */
final class RWGC_Elementor_ABControlRegistrationTest extends TestCase {

	protected function setUp(): void {
		if ( class_exists( 'RWGC_Elementor_AB', false ) ) {
			\RWGC_Elementor_AB::reset_for_tests();
		}
	}

	public function test_section_id_does_not_collide_with_test_setting(): void {
		$this->assertNotSame( \RWGC_Elementor_AB::CLASSIC_SECTION_ID, \RWGC_Elementor_AB::SETTING_TEST );
		$this->assertSame( 'rwgc_ab_test_section', \RWGC_Elementor_AB::CLASSIC_SECTION_ID );
		$this->assertSame( 'rwgc_ab_test', \RWGC_Elementor_AB::SECTION_ID );
		$this->assertSame( 'rwgc_ab_test', \RWGC_Elementor_AB::SETTING_TEST );
	}

	public function test_registering_controls_twice_keeps_the_test_picker_and_does_not_redeclare(): void {
		if ( ! class_exists( '\Elementor\Controls_Manager', false ) ) {
			eval( 'namespace Elementor { class Controls_Manager { const TAB_ADVANCED = "advanced"; const SELECT = "select"; const TEXT = "text"; const TEXTAREA = "textarea"; const HIDDEN = "hidden"; } }' );
		}

		$element = new RWGC_Elementor_AB_Control_Stack( 'common-optimized' );
		\RWGC_Elementor_AB::register_controls( $element );
		\RWGC_Elementor_AB::register_controls( $element );

		$this->assertSame( array(), $element->redeclared, 'Elementor would emit the redeclare notice for: ' . implode( ', ', $element->redeclared ) );
		$this->assertArrayHasKey( 'rwgc_ab_test_section', $element->controls );
		$this->assertSame( 'section', $element->controls['rwgc_ab_test_section']['type'] );
		$this->assertArrayHasKey( 'rwgc_ab_test', $element->controls );
		$this->assertSame( 'select', $element->controls['rwgc_ab_test']['type'] );
		$this->assertArrayHasKey( 'rwgc_ab_role', $element->controls );
		$this->assertSame( 1, $element->section_starts['rwgc_ab_test_section'] ?? 0 );
	}
}

/**
 * Minimal Elementor controls stack: sections and controls share one name map.
 */
final class RWGC_Elementor_AB_Control_Stack {

	/** @var string */
	private $name;

	/** @var array<string, array<string, mixed>> */
	public $controls = array();

	/** @var array<int, string> */
	public $redeclared = array();

	/** @var array<string, int> */
	public $section_starts = array();

	public function __construct( string $name ) {
		$this->name = $name;
	}

	public function get_unique_name(): string {
		return $this->name;
	}

	public function get_name(): string {
		return $this->name;
	}

	/** @return array<string, array<string, mixed>> */
	public function get_controls() {
		return $this->controls;
	}

	/**
	 * @param string               $section_id Section id.
	 * @param array<string, mixed> $args       Args.
	 * @return void
	 */
	public function start_controls_section( $section_id, array $args = array() ) {
		$args['type'] = 'section';
		$this->section_starts[ $section_id ] = ( $this->section_starts[ $section_id ] ?? 0 ) + 1;
		$this->add_control( $section_id, $args );
	}

	public function end_controls_section() {
	}

	/**
	 * @param string               $id   Control id.
	 * @param array<string, mixed> $args Args.
	 * @return bool
	 */
	public function add_control( $id, array $args = array() ) {
		if ( isset( $this->controls[ $id ] ) ) {
			$this->redeclared[] = (string) $id;
			return false;
		}
		$this->controls[ $id ] = $args;
		return true;
	}
}
