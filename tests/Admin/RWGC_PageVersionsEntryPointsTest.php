<?php
/**
 * Page versions entry points are hidden or guarded unless Geo Core Pro is licensed.
 *
 * @package ReactWoo_Geo_Core
 */

use PHPUnit\Framework\TestCase;

final class RWGC_PageVersionsEntryPointsTest extends TestCase {

	private function src( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	public function test_suite_home_page_versions_button_is_licence_guarded(): void {
		$src = $this->src( 'admin/views/suite-home.php' );
		$this->assertMatchesRegularExpression(
			'/\$rwgc_page_versions_available\s*=.*page_versions_available\(\).*if\s*\(\s*\$rwgc_page_versions_available\s*\)\s*:\s*\?>\s*<a href="<\?php echo esc_url\( admin_url\( \'admin\.php\?page=rwgc-suite-variants\' \) \); \?>" class="button"><\?php esc_html_e\( \'Page versions\'/s',
			$src
		);
	}

	public function test_geo_conditions_variants_quick_action_is_licence_guarded(): void {
		$src = $this->src( 'admin/views/target-types-page.php' );
		$this->assertStringContainsString( 'page_versions_available()', $src );
		$this->assertMatchesRegularExpression(
			'/if\s*\(\s*\$rwgc_page_versions_available\s*\)\s*\{\s*\$rwgc_quick_actions\[\]\s*=\s*array\(\s*\'url\'\s*=>[^\n]*rwgc-suite-variants/s',
			$src
		);
	}

	public function test_targeting_assistant_wizard_url_is_empty_when_unlicensed(): void {
		$src = $this->src( 'admin/views/targeting-assistant-page.php' );
		$this->assertStringContainsString( 'data-page-versions-available=', $src );
		$this->assertMatchesRegularExpression(
			'/\$rwgc_variant_wizard_url\s*=\s*\$rwgc_page_versions_available\s*\?\s*admin_url\(\s*\'admin\.php\?page=rwgc-workflow-variant\'\s*\)\s*:\s*\'\';/',
			$src
		);
	}

	public function test_targeting_assistant_js_shows_message_instead_of_navigating(): void {
		$src   = $this->src( 'admin/js/rwgc-targeting-assistant.js' );
		$start = strpos( $src, 'function persistPortableAndGo(' );
		$this->assertNotFalse( $start );
		$body = substr( $src, $start, 1400 );
		$this->assertStringContainsString( '! pageVersionsAvailable() && wizardTarget', $body );
		$this->assertStringContainsString( 'pageVersionsNeedPro', $body );
		$guard  = strpos( $body, '! pageVersionsAvailable()' );
		$assign = strpos( $body, 'window.location.href = target;' );
		$this->assertNotFalse( $assign );
		$this->assertLessThan( $assign, $guard, 'Guard must run before navigation.' );
	}
}
