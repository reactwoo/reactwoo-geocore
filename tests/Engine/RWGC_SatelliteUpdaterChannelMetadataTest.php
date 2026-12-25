<?php

use PHPUnit\Framework\TestCase;

/**
 * 415a: free WordPress.org plugins keep WordPress.org metadata; paid/self-hosted
 * satellites get icons, banners, changelog_html, min_wp, and tested_up_to from
 * POST /api/v5/updates/check.
 *
 * Each test runs in its own process with its own WordPress stubs and a mocked
 * updates API.
 *
 * @covers RWGC_Satellite_Updater
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RWGC_SatelliteUpdaterChannelMetadataTest extends TestCase {

	const CORE     = 'reactwoo-geocore/reactwoo-geocore.php';
	const COMMERCE = 'reactwoo-geo-commerce/reactwoo-geo-commerce.php';
	const PRO      = 'reactwoo-geocore-pro/reactwoo-geocore-pro.php';

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/class-rwgc-platform-client.php';
		require_once $root . '/includes/class-rwgc-satellite-updater.php';
		$GLOBALS['rwgc_upd_posts']       = array();
		$GLOBALS['rwgc_upd_check']       = array();
		$GLOBALS['rwgc_upd_transients']  = array();
		$GLOBALS['rwgc_upd_site']        = array();
		$GLOBALS['rwgc_upd_wporg']       = null;
		$GLOBALS['rwgc_upd_wporg_calls'] = 0;
		$GLOBALS['rwgc_test_filters']    = array();

		RWGC_Satellite_Updater::register(
			array(
				'basename'            => self::CORE,
				'version'             => '1.9.35',
				'catalog_slug'        => 'reactwoo-geocore',
				'attach_bearer_token' => false,
				'name'                => 'ReactWoo Geo Core',
			)
		);
		RWGC_Satellite_Updater::register(
			array(
				'basename'            => self::COMMERCE,
				'version'             => '0.10.7',
				'catalog_slug'        => 'reactwoo-geo-commerce',
				'attach_bearer_token' => false,
				'name'                => 'ReactWoo Geo Commerce',
				'description'         => 'Commerce description',
			)
		);
		RWGC_Satellite_Updater::register(
			array(
				'basename'            => self::PRO,
				'version'             => '0.1.62',
				'catalog_slug'        => 'reactwoo-geocore-pro',
				'attach_bearer_token' => false,
				'name'                => 'ReactWoo Geo Core Pro',
			)
		);
	}

	/**
	 * @param array<string, string> $checked Basename => installed version.
	 * @param array<string, object> $response Basename => update row.
	 * @return stdClass
	 */
	private function transient( array $checked, array $response = array() ) {
		$t           = new stdClass();
		$t->checked  = $checked;
		$t->response = $response;
		return $t;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function rich_payload() {
		return array(
			'update'         => true,
			'version'        => '0.11.0',
			'download_url'   => 'https://downloads.example/commerce.zip',
			'icons'          => array(
				'1x'  => 'https://cdn.example/commerce-128.png',
				'2x'  => 'https://cdn.example/commerce-256.png',
				'svg' => 'https://cdn.example/commerce.svg',
			),
			'banners'        => array(
				'low'  => 'https://cdn.example/commerce-772x250.png',
				'high' => 'https://cdn.example/commerce-1544x500.png',
			),
			'changelog_html' => '<h4>0.11.0</h4><ul><li>Adds <strong>icons</strong>.</li></ul>',
			'min_wp'         => '6.5',
			'tested_up_to'   => '7.2',
			'min_php'        => '8.1',
		);
	}

	// ---------------------------------------------------------------- free WP.org

	public function test_free_wporg_slug_keeps_wordpress_org_icons_on_the_reactwoo_update_row(): void {
		$wporg              = new stdClass();
		$wporg->slug        = 'reactwoo-geocore';
		$wporg->plugin      = self::CORE;
		$wporg->new_version = '1.9.37';
		$wporg->package     = 'https://downloads.wordpress.org/plugin/reactwoo-geocore.1.9.37.zip';
		$wporg->icons       = array( '1x' => 'https://ps.w.org/reactwoo-geocore/assets/icon.svg?rev=1', 'svg' => 'https://ps.w.org/reactwoo-geocore/assets/icon.svg?rev=1' );
		$wporg->banners     = array( 'low' => 'https://ps.w.org/reactwoo-geocore/assets/banner-772x250.png' );
		$wporg->tested      = '7.2';
		$wporg->requires    = '6.2';

		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '1.9.38',
			'download_url' => 'https://downloads.example/core.zip',
			'tested_up_to' => '7.1',
			'icons'        => array( '1x' => 'https://cdn.example/api-icon.png' ),
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::CORE => '1.9.35' ), array( self::CORE => $wporg ) ) );
		$row = $out->response[ self::CORE ];
		$this->assertNotSame( $wporg, $row );
		$this->assertSame( '1.9.38', $row->new_version, 'the ReactWoo offer decides the version' );
		$this->assertStringStartsWith( 'reactwoo-update://reactwoo-geocore', $row->package, 'the ReactWoo package is kept' );
		$this->assertSame( $wporg->icons, $row->icons, 'wordpress.org icons are kept, not the API icons' );
		$this->assertSame( $wporg->banners, $row->banners );
		$this->assertSame( '7.2', $row->tested );
		$this->assertSame( '6.2', $row->requires );

		$saved = RWGC_Satellite_Updater::filter_saved_update_transient( $out );
		$this->assertSame( $wporg->icons, $saved->response[ self::CORE ]->icons );
		$this->assertSame( 0, $GLOBALS['rwgc_upd_wporg_calls'] );
	}

	public function test_free_wporg_slug_without_a_reactwoo_offer_drops_the_wordpress_org_row(): void {
		// 417b C2: a ReactWoo-channel install must not be offered the wordpress.org zip.
		$wporg          = new stdClass();
		$wporg->package = 'https://downloads.wordpress.org/plugin/reactwoo-geocore.1.9.37.zip';
		$wporg->icons   = array( '1x' => 'https://ps.w.org/reactwoo-geocore/assets/icon.svg?rev=1' );
		$GLOBALS['rwgc_upd_check'] = array( 'update' => false );
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::CORE => '1.9.35' ), array( self::CORE => $wporg ) ) );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
	}

	public function test_free_wporg_slug_plugins_api_is_passed_through(): void {
		$wporg        = new stdClass();
		$wporg->slug  = 'reactwoo-geocore';
		$wporg->icons = array( '2x' => 'https://ps.w.org/reactwoo-geocore/assets/icon-256x256.png' );
		$args         = (object) array( 'slug' => 'reactwoo-geocore' );

		$this->assertSame( $wporg, RWGC_Satellite_Updater::filter_plugins_api( $wporg, 'plugin_information', $args ) );
		$this->assertFalse( RWGC_Satellite_Updater::filter_plugins_api( false, 'plugin_information', $args ) );
		$this->assertSame( array(), $GLOBALS['rwgc_upd_posts'] );
	}

	public function test_free_wporg_slug_without_a_wordpress_org_row_gets_wordpress_org_icons(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '1.9.37',
			'download_url' => 'https://downloads.example/core.zip',
			'tested_up_to' => '7.2',
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::CORE => '1.9.35' ) ) );
		$this->assertArrayHasKey( self::CORE, $out->response );
		$this->assertStringStartsWith( 'reactwoo-update://reactwoo-geocore', $out->response[ self::CORE ]->package );

		$wporg          = new stdClass();
		$wporg->icons   = array(
			'1x' => 'https://ps.w.org/reactwoo-geocore/assets/icon-128x128.png',
			'2x' => 'https://ps.w.org/reactwoo-geocore/assets/icon-256x256.png',
		);
		$wporg->banners = array( 'low' => 'https://ps.w.org/reactwoo-geocore/assets/banner-772x250.png' );
		$GLOBALS['rwgc_upd_wporg'] = $wporg;

		$saved = RWGC_Satellite_Updater::filter_saved_update_transient( $out );
		$row   = $saved->response[ self::CORE ];
		$this->assertSame( $wporg->icons, $row->icons );
		$this->assertSame( $wporg->banners, $row->banners );
		$this->assertSame( '7.2', $row->tested );
		$this->assertStringStartsWith( 'reactwoo-update://', $row->package, 'the ReactWoo package stays' );
		$this->assertSame( 1, $GLOBALS['rwgc_upd_wporg_calls'] );

		RWGC_Satellite_Updater::filter_saved_update_transient( $saved );
		$this->assertSame( 1, $GLOBALS['rwgc_upd_wporg_calls'], 'a row that already has icons is not looked up again' );
	}

	public function test_free_wporg_row_moved_out_of_no_update_keeps_its_wordpress_org_icons(): void {
		$none           = new stdClass();
		$none->icons    = array( '1x' => 'https://ps.w.org/reactwoo-geocore/assets/icon.svg?rev=1' );
		$none->banners  = array( 'low' => 'https://ps.w.org/reactwoo-geocore/assets/banner-772x250.png' );
		$none->requires = '6.2';
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '1.9.37',
			'download_url' => 'https://downloads.example/core.zip',
			'tested_up_to' => '7.2',
		);
		$t            = $this->transient( array( self::CORE => '1.9.36' ) );
		$t->no_update = array( self::CORE => $none );
		$out          = RWGC_Satellite_Updater::filter_update_transient( $t );
		$this->assertArrayHasKey( self::CORE, $out->response );
		$this->assertArrayNotHasKey( self::CORE, $out->no_update );
		$row = $out->response[ self::CORE ];
		$this->assertSame( $none->icons, $row->icons );
		$this->assertSame( $none->banners, $row->banners );
		$this->assertSame( '6.2', $row->requires );
		$this->assertSame( '7.2', $row->tested, 'tested falls back to the ReactWoo offer when wordpress.org sent none' );

		$saved = RWGC_Satellite_Updater::filter_saved_update_transient( $out );
		$this->assertSame( $none->icons, $saved->response[ self::CORE ]->icons );
		$this->assertSame( 0, $GLOBALS['rwgc_upd_wporg_calls'] );
	}

	public function test_wordpress_org_lookup_failure_leaves_the_row_alone(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '1.9.37',
			'download_url' => 'https://downloads.example/core.zip',
		);
		$out   = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::CORE => '1.9.35' ) ) );
		$saved = RWGC_Satellite_Updater::filter_saved_update_transient( $out );
		$this->assertObjectNotHasProperty( 'icons', $saved->response[ self::CORE ] );
		$this->assertSame( '1.9.37', $saved->response[ self::CORE ]->new_version );
	}

	public function test_channel_can_be_changed_by_registration_or_filter(): void {
		$this->assertTrue( RWGC_Satellite_Updater::is_wporg_channel( 'reactwoo-geocore' ) );
		$this->assertFalse( RWGC_Satellite_Updater::is_wporg_channel( 'reactwoo-geo-commerce' ) );
		$this->assertFalse( RWGC_Satellite_Updater::is_wporg_channel( 'reactwoo-geocore', array( 'update_channel' => 'reactwoo' ) ) );
		$this->assertTrue( RWGC_Satellite_Updater::is_wporg_channel( 'reactwoo-geo-ai', array( 'update_channel' => 'wporg' ) ) );

		$GLOBALS['rwgc_test_filters']['rwgc_satellite_updater_wporg_slugs'] = static function ( $slugs ) {
			$slugs[] = 'reactwoo-free-two';
			return $slugs;
		};
		$this->assertTrue( RWGC_Satellite_Updater::is_wporg_channel( 'reactwoo-free-two' ) );
	}

	// --------------------------------------------------------- paid / self-hosted

	public function test_paid_satellite_update_row_gets_icons_banners_tested_and_requires(): void {
		$GLOBALS['rwgc_upd_check'] = $this->rich_payload();
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::COMMERCE => '0.10.7' ) ) );
		$row = $out->response[ self::COMMERCE ];
		$this->assertSame( '0.11.0', $row->new_version );
		$this->assertSame( $this->rich_payload()['icons'], $row->icons );
		$this->assertSame( $this->rich_payload()['banners'], $row->banners );
		$this->assertSame( '7.2', $row->tested );
		$this->assertSame( '6.5', $row->requires );
		$this->assertSame( '8.1', $row->requires_php, 'min_php reaches the update row so WordPress can block incompatible updates' );

		$saved = RWGC_Satellite_Updater::filter_saved_update_transient( $out );
		$this->assertSame( $this->rich_payload()['icons'], $saved->response[ self::COMMERCE ]->icons );
		$this->assertSame( '8.1', $saved->response[ self::COMMERCE ]->requires_php );
		$this->assertSame( 0, $GLOBALS['rwgc_upd_wporg_calls'], 'paid satellites are not looked up on wordpress.org' );
	}

	public function test_paid_satellite_details_modal_gets_metadata_and_sanitized_changelog(): void {
		$payload                   = $this->rich_payload();
		$payload['changelog_html'] = '<h4>0.11.0</h4><script>alert(1)</script><ul><li onclick="x()">Adds <strong>icons</strong>.</li></ul><a href="javascript:alert(2)">bad</a>';
		$GLOBALS['rwgc_upd_check'] = $payload;

		$info = RWGC_Satellite_Updater::filter_plugins_api( false, 'plugin_information', (object) array( 'slug' => 'reactwoo-geo-commerce' ) );
		$this->assertIsObject( $info );
		$this->assertSame( '0.11.0', $info->version );
		$this->assertSame( $payload['icons'], $info->icons );
		$this->assertSame( $payload['banners'], $info->banners );
		$this->assertSame( '6.5', $info->requires );
		$this->assertSame( '7.2', $info->tested );
		$this->assertSame( '8.1', $info->requires_php );
		$this->assertSame( 'Commerce description', $info->sections['description'] );
		$this->assertStringContainsString( '<strong>icons</strong>', $info->sections['changelog'] );
		$this->assertStringNotContainsString( '<script', $info->sections['changelog'] );
		$this->assertStringNotContainsString( 'onclick', $info->sections['changelog'] );
		$this->assertStringNotContainsString( 'javascript:', $info->sections['changelog'] );
	}

	public function test_pro_satellite_accepts_requires_and_tested_fallbacks(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '0.2.0',
			'download_url' => 'https://downloads.example/pro.zip',
			'requires'     => '6.4',
			'tested'       => '7.1',
			'icons'        => (object) array( 'default' => 'https://cdn.example/pro.svg' ),
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::PRO => '0.1.62' ) ) );
		$row = $out->response[ self::PRO ];
		$this->assertSame( '6.4', $row->requires );
		$this->assertSame( '7.1', $row->tested );
		$this->assertSame( array( 'default' => 'https://cdn.example/pro.svg' ), $row->icons );

		$info = RWGC_Satellite_Updater::filter_plugins_api( false, 'plugin_information', (object) array( 'slug' => 'reactwoo-geocore-pro' ) );
		$this->assertSame( '6.4', $info->requires );
		$this->assertSame( '7.1', $info->tested );
		$this->assertSame( array( 'default' => 'https://cdn.example/pro.svg' ), $info->icons );
	}

	public function test_requires_php_fallback_key_and_wordpress_org_precedence(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '0.2.0',
			'download_url' => 'https://downloads.example/pro.zip',
			'requires_php' => '8.2',
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::PRO => '0.1.62' ) ) );
		$this->assertSame( '8.2', $out->response[ self::PRO ]->requires_php, 'requires_php is accepted when min_php is absent' );

		$wporg               = new stdClass();
		$wporg->slug         = 'reactwoo-geocore';
		$wporg->plugin       = self::CORE;
		$wporg->new_version  = '1.9.37';
		$wporg->package      = 'https://downloads.wordpress.org/plugin/reactwoo-geocore.1.9.37.zip';
		$wporg->requires_php = '8.1';
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '1.9.38',
			'download_url' => 'https://downloads.example/core.zip',
			'min_php'      => '7.4',
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::CORE => '1.9.35' ), array( self::CORE => $wporg ) ) );
		$this->assertSame( '8.1', $out->response[ self::CORE ]->requires_php, 'a free wordpress.org plugin keeps the PHP requirement wordpress.org sent' );
	}

	public function test_invalid_or_empty_metadata_degrades_without_warnings_or_wiping_defaults(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'         => true,
			'version'        => '0.11.0',
			'download_url'   => 'https://downloads.example/commerce.zip',
			'icons'          => array(
				'1x'      => 'javascript:alert(1)',
				'2x'      => 'ftp://cdn.example/x.png',
				'svg'     => '',
				'default' => array( 'nested' ),
				'bad key' => 'https://cdn.example/ok.png',
			),
			'banners'        => 'not-an-array',
			'changelog_html' => '   ',
			'min_wp'         => '<b>6.5</b>',
			'tested_up_to'   => array( '7.2' ),
			'min_php'        => '8.1; rm -rf',
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::COMMERCE => '0.10.7' ) ) );
		$row = $out->response[ self::COMMERCE ];
		$this->assertSame( array( 'badkey' => 'https://cdn.example/ok.png' ), $row->icons );
		$this->assertObjectNotHasProperty( 'banners', $row );
		$this->assertObjectNotHasProperty( 'requires', $row );
		$this->assertObjectNotHasProperty( 'tested', $row );
		$this->assertObjectNotHasProperty( 'requires_php', $row, 'an invalid min_php is dropped, not passed through' );

		$existing           = new stdClass();
		$existing->icons    = array( '1x' => 'https://existing.example/icon.png' );
		$existing->sections = array( 'changelog' => '<p>Existing changelog</p>' );
		$info               = RWGC_Satellite_Updater::filter_plugins_api( $existing, 'plugin_information', (object) array( 'slug' => 'reactwoo-geo-commerce' ) );
		$this->assertSame( array( 'badkey' => 'https://cdn.example/ok.png' ), $info->icons );
		$this->assertObjectNotHasProperty( 'banners', $info );
		$this->assertSame( '', $info->requires );
		$this->assertSame( '', $info->tested );
		$this->assertSame( '', $info->requires_php );
		$this->assertSame( '<p>Existing changelog</p>', $info->sections['changelog'], 'empty changelog_html keeps the existing changelog' );
		$this->assertSame( 'Commerce description', $info->sections['description'] );
	}

	public function test_missing_metadata_keeps_existing_modal_icons_and_empty_changelog_fallback(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '0.11.0',
			'download_url' => 'https://downloads.example/commerce.zip',
		);
		$existing        = new stdClass();
		$existing->icons = array( '1x' => 'https://existing.example/icon.png' );
		$info            = RWGC_Satellite_Updater::filter_plugins_api( $existing, 'plugin_information', (object) array( 'slug' => 'reactwoo-geo-commerce' ) );
		$this->assertSame( $existing->icons, $info->icons );
		$this->assertSame( '', $info->sections['changelog'] );

		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient( array( self::COMMERCE => '0.10.7' ) ) );
		$this->assertObjectNotHasProperty( 'icons', $out->response[ self::COMMERCE ] );
	}
}

// ---------------------------------------------------------------- stubs

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error {
		public function __construct( $code = '', $message = '', $data = '' ) {
			unset( $code, $message, $data );
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( ...$args ) {
		unset( $args );
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ) {
		unset( $args );
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( ...$args ) {
		unset( $args );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url() {
		return 'https://example.test/';
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $value ) {
		return rtrim( (string) $value, '/' ) . '/';
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( (string) $value, '/' );
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['rwgc_upd_transients'][ $key ] ?? false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) {
		unset( $ttl );
		$GLOBALS['rwgc_upd_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_site_transient' ) ) {
	function get_site_transient( $key ) {
		return $GLOBALS['rwgc_upd_site'][ $key ] ?? false;
	}
}
if ( ! function_exists( 'set_site_transient' ) ) {
	function set_site_transient( $key, $value, $ttl = 0 ) {
		unset( $ttl );
		$GLOBALS['rwgc_upd_site'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return (int) ( $response['response']['code'] ?? 0 );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return (string) ( $response['body'] ?? '' );
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['rwgc_upd_posts'][] = array(
			'url'  => $url,
			'args' => $args,
		);
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => (string) wp_json_encode( $GLOBALS['rwgc_upd_check'] ),
		);
	}
}
if ( ! function_exists( 'plugins_api' ) ) {
	function plugins_api( $action, $args = array() ) {
		unset( $action, $args );
		++$GLOBALS['rwgc_upd_wporg_calls'];
		return null !== $GLOBALS['rwgc_upd_wporg'] ? $GLOBALS['rwgc_upd_wporg'] : new WP_Error();
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url, $protocols = null ) {
		unset( $protocols );
		$url = trim( (string) $url );
		return preg_match( '#^https?://#i', $url ) ? $url : '';
	}
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	/** Minimal stand-in: drops script/style blocks, event handlers, and javascript: URLs. */
	function wp_kses_post( $html ) {
		$html = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $html );
		$html = preg_replace( '#\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')#i', '', (string) $html );
		return preg_replace( '#(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2#i', '', (string) $html );
	}
}
