<?php

use PHPUnit\Framework\TestCase;

/**
 * 417b: C2 keeps the WordPress.org zip off ReactWoo-channel Geo Core installs, and
 * D4 verifies the downloaded zip against the sha256 from /api/v5/updates/check.
 *
 * Each test runs in its own process with its own WordPress stubs, a mocked
 * updates API, and a mocked download_url() that writes a real temp file.
 *
 * @covers RWGC_Satellite_Updater
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RWGC_SatelliteUpdaterIntegrityTest extends TestCase {

	const CORE     = 'reactwoo-geocore/reactwoo-geocore.php';
	const COMMERCE = 'reactwoo-geo-commerce/reactwoo-geo-commerce.php';

	/** @var string[] */
	private $temp_files = array();

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/class-rwgc-platform-client.php';
		require_once $root . '/includes/class-rwgc-satellite-updater.php';
		$GLOBALS['rwgc_upd_posts']       = array();
		$GLOBALS['rwgc_upd_check']       = array();
		$GLOBALS['rwgc_upd_raw']         = null;
		$GLOBALS['rwgc_upd_code']        = 200;
		$GLOBALS['rwgc_upd_transport']   = false;
		$GLOBALS['rwgc_upd_transients']  = array();
		$GLOBALS['rwgc_upd_site']        = false;
		$GLOBALS['rwgc_upd_wporg']       = null;
		$GLOBALS['rwgc_upd_wporg_calls'] = 0;
		$GLOBALS['rwgc_upd_downloads']   = array();
		$GLOBALS['rwgc_upd_zip']         = "PK\x03\x04 fake reactwoo zip bytes";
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
			)
		);
	}

	protected function tearDown(): void {
		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		$this->temp_files = array();
		parent::tearDown();
	}

	private function wporg_row() {
		$row              = new stdClass();
		$row->slug        = 'reactwoo-geocore';
		$row->plugin      = self::CORE;
		$row->new_version = '1.9.37';
		$row->package     = 'https://downloads.wordpress.org/plugin/reactwoo-geocore.1.9.37.zip';
		$row->icons       = array( '1x' => 'https://ps.w.org/reactwoo-geocore/assets/icon.svg?rev=1' );
		return $row;
	}

	private function transient_with_wporg_row( string $basename = self::CORE ) {
		$t           = new stdClass();
		$t->checked  = array( $basename => '1.9.35' );
		$t->response = array( $basename => $this->wporg_row() );
		return $t;
	}

	// ------------------------------------------------------------------------- C2

	public function test_reactwoo_channel_core_strips_wporg_row_when_api_reports_no_update(): void {
		$GLOBALS['rwgc_upd_check'] = array( 'update' => false );
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient_with_wporg_row() );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
	}

	public function test_reactwoo_channel_core_strips_wporg_row_when_api_is_already_current(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '1.9.35',
			'download_url' => 'https://downloads.example/core.zip',
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient_with_wporg_row() );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
	}

	public function test_reactwoo_channel_core_strips_wporg_row_on_http_500(): void {
		$GLOBALS['rwgc_upd_code']  = 500;
		$GLOBALS['rwgc_upd_check'] = array( 'error' => 'server error' );
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient_with_wporg_row() );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
	}

	public function test_reactwoo_channel_core_strips_wporg_row_on_transport_error(): void {
		$GLOBALS['rwgc_upd_transport'] = true;
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient_with_wporg_row() );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
	}

	public function test_reactwoo_channel_core_strips_wporg_row_on_malformed_json(): void {
		$GLOBALS['rwgc_upd_raw'] = '<html>not json</html>';
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient_with_wporg_row() );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
	}

	public function test_reactwoo_channel_core_strips_wporg_row_when_offer_lacks_download_url(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'  => true,
			'version' => '1.9.37',
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient_with_wporg_row() );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
	}

	public function test_reactwoo_channel_core_replaces_wporg_row_when_reactwoo_offers_update(): void {
		$GLOBALS['rwgc_upd_check'] = array(
			'update'       => true,
			'version'      => '1.9.37',
			'download_url' => 'https://downloads.example/core.zip',
		);
		$out = RWGC_Satellite_Updater::filter_update_transient( $this->transient_with_wporg_row() );
		$this->assertStringStartsWith( 'reactwoo-update://reactwoo-geocore', $out->response[ self::CORE ]->package );
		$this->assertSame( $this->wporg_row()->icons, $out->response[ self::CORE ]->icons );
	}

	public function test_last_checked_only_save_strips_stored_wporg_row_without_remote_call(): void {
		$stored                  = $this->transient_with_wporg_row();
		$stored->last_checked    = 10;
		$incoming                = clone $stored;
		$incoming->last_checked  = 99;
		$GLOBALS['rwgc_upd_site'] = $stored;
		$out = RWGC_Satellite_Updater::filter_update_transient( $incoming );
		$this->assertArrayNotHasKey( self::CORE, $out->response );
		$this->assertSame( array(), $GLOBALS['rwgc_upd_posts'] );
	}

	public function test_saved_transient_read_strips_stale_wporg_row_but_keeps_reactwoo_row(): void {
		$stale = $this->transient_with_wporg_row();
		$out   = RWGC_Satellite_Updater::filter_saved_update_transient( $stale );
		$this->assertArrayNotHasKey( self::CORE, $out->response );

		$ours              = new stdClass();
		$ours->plugin      = self::CORE;
		$ours->new_version = '1.9.37';
		$ours->package     = RWGC_Satellite_Updater::package_placeholder( 'reactwoo-geocore', '1.9.37', '1.9.35' );
		$ours->icons       = array( '1x' => 'https://ps.w.org/reactwoo-geocore/assets/icon.svg?rev=1' );
		$t                 = new stdClass();
		$t->response       = array( self::CORE => $ours );
		$out               = RWGC_Satellite_Updater::filter_saved_update_transient( $t );
		$this->assertSame( $ours, $out->response[ self::CORE ] );
	}

	public function test_paid_satellite_rows_are_not_stripped_by_c2(): void {
		$GLOBALS['rwgc_upd_check'] = array( 'update' => false );
		$row          = new stdClass();
		$row->package = 'https://example.com/other.zip';
		$t            = new stdClass();
		$t->checked   = array( self::COMMERCE => '0.10.7' );
		$t->response  = array( self::COMMERCE => $row );
		$out          = RWGC_Satellite_Updater::filter_update_transient( $t );
		$this->assertSame( $row, $out->response[ self::COMMERCE ] );
	}

	public function test_wporg_channel_core_keeps_wordpress_org_row_untouched(): void {
		// The WordPress.org build loads the stub instead of the updater. Run it in a
		// fresh PHP process, because this process already loaded the real class.
		$stub   = dirname( __DIR__, 2 ) . '/includes/class-rwgc-satellite-updater-stub.php';
		$script = 'define("ABSPATH", "/"); require ' . var_export( $stub, true ) . ';'
			. '$t = new stdClass(); $t->checked = array("reactwoo-geocore/reactwoo-geocore.php" => "1.9.35");'
			. '$r = new stdClass(); $r->package = "https://downloads.wordpress.org/plugin/reactwoo-geocore.1.9.37.zip";'
			. '$t->response = array("reactwoo-geocore/reactwoo-geocore.php" => $r);'
			. 'RWGC_Satellite_Updater::register(array("catalog_slug" => "reactwoo-geocore"));'
			. '$o = RWGC_Satellite_Updater::filter_update_transient($t);'
			. 'echo json_encode(array("same" => $o === $t, "package" => isset($o->response["reactwoo-geocore/reactwoo-geocore.php"]) ? $o->response["reactwoo-geocore/reactwoo-geocore.php"]->package : null));';
		$output = shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $script ) );
		$data   = json_decode( (string) $output, true );
		$this->assertIsArray( $data, (string) $output );
		$this->assertTrue( $data['same'] );
		$this->assertSame( 'https://downloads.wordpress.org/plugin/reactwoo-geocore.1.9.37.zip', $data['package'] );
	}

	public function test_real_updater_does_not_strip_when_distribution_is_wporg(): void {
		if ( ! defined( 'RWGC_DISTRIBUTION' ) ) {
			define( 'RWGC_DISTRIBUTION', 'wporg' );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/functions-rwgc.php';
		$GLOBALS['rwgc_upd_check'] = array( 'update' => false );
		$t   = $this->transient_with_wporg_row();
		$row = $t->response[ self::CORE ];
		$out = RWGC_Satellite_Updater::filter_update_transient( $t );
		$this->assertSame( $row, $out->response[ self::CORE ] );
	}

	// ------------------------------------------------------------------------- D4

	private function offer( array $extra = array() ): array {
		return array_merge(
			array(
				'update'       => true,
				'version'      => '1.9.37',
				'download_url' => 'https://downloads.example/core.zip?sig=fresh',
			),
			$extra
		);
	}

	private function download( string $slug = 'reactwoo-geocore', string $current = '1.9.35' ) {
		$result = RWGC_Satellite_Updater::filter_upgrader_pre_download(
			false,
			RWGC_Satellite_Updater::package_placeholder( $slug, '1.9.37', $current ),
			null,
			array()
		);
		if ( is_string( $result ) && '' !== $result ) {
			$this->temp_files[] = $result;
		}
		return $result;
	}

	public function test_matching_sha256_returns_the_verified_local_file(): void {
		$GLOBALS['rwgc_upd_check'] = $this->offer( array( 'sha256' => hash( 'sha256', $GLOBALS['rwgc_upd_zip'] ) ) );
		$file = $this->download();
		$this->assertIsString( $file );
		$this->assertFileExists( $file );
		$this->assertSame( $GLOBALS['rwgc_upd_zip'], file_get_contents( $file ) );
		$this->assertCount( 1, $GLOBALS['rwgc_upd_downloads'] );
		$this->assertSame( 'https://downloads.example/core.zip?sig=fresh', $GLOBALS['rwgc_upd_downloads'][0] );
	}

	public function test_uppercase_sha256_is_normalized_and_matches(): void {
		$GLOBALS['rwgc_upd_check'] = $this->offer( array( 'sha256' => strtoupper( hash( 'sha256', $GLOBALS['rwgc_upd_zip'] ) ) ) );
		$file = $this->download();
		$this->assertIsString( $file );
		$this->assertFileExists( $file );
	}

	public function test_paid_satellite_matching_sha256_returns_verified_file(): void {
		$GLOBALS['rwgc_upd_check'] = $this->offer( array( 'sha256' => hash( 'sha256', $GLOBALS['rwgc_upd_zip'] ) ) );
		$file = $this->download( 'reactwoo-geo-commerce', '0.10.7' );
		$this->assertIsString( $file );
		$this->assertFileExists( $file );
	}

	public function test_tampered_zip_is_unlinked_and_returns_error(): void {
		$published = hash( 'sha256', $GLOBALS['rwgc_upd_zip'] );
		$tampered  = $GLOBALS['rwgc_upd_zip'];
		$tampered[3] = chr( ord( $tampered[3] ) ^ 0x01 );
		$GLOBALS['rwgc_upd_zip']   = $tampered;
		$GLOBALS['rwgc_upd_check'] = $this->offer( array( 'sha256' => $published ) );

		$result = $this->download();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rwgc_updater_sha256_mismatch', $result->get_error_code() );
		$this->assertNotSame( '', $GLOBALS['rwgc_upd_last_download_path'] );
		$this->assertFileDoesNotExist( $GLOBALS['rwgc_upd_last_download_path'] );
	}

	public function test_wrong_published_hash_is_unlinked_for_paid_satellite(): void {
		$GLOBALS['rwgc_upd_check'] = $this->offer( array( 'sha256' => str_repeat( 'a', 64 ) ) );
		$result = $this->download( 'reactwoo-geo-commerce', '0.10.7' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rwgc_updater_sha256_mismatch', $result->get_error_code() );
		$this->assertFileDoesNotExist( $GLOBALS['rwgc_upd_last_download_path'] );
	}

	/**
	 * @dataProvider malformed_hashes
	 *
	 * @param mixed $bad Malformed sha256.
	 */
	public function test_malformed_sha256_fails_closed_before_download( $bad ): void {
		$GLOBALS['rwgc_upd_check'] = $this->offer( array( 'sha256' => $bad ) );
		$result = $this->download();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rwgc_updater_sha256_invalid', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['rwgc_upd_downloads'], 'nothing is downloaded for a malformed checksum' );
	}

	public function malformed_hashes(): array {
		return array(
			'too short'   => array( 'abc123' ),
			'not hex'     => array( str_repeat( 'z', 64 ) ),
			'too long'    => array( str_repeat( 'a', 65 ) ),
			'prefixed'    => array( 'sha256:' . str_repeat( 'a', 64 ) ),
			'array'       => array( array( str_repeat( 'a', 64 ) ) ),
			'integerish'  => array( 12345 ),
		);
	}

	/**
	 * @dataProvider missing_hashes
	 *
	 * @param bool  $present Whether the response includes sha256.
	 * @param mixed $value   sha256 value when present.
	 */
	public function test_missing_or_empty_sha256_fails_closed_before_download( bool $present, $value ): void {
		$offer = $this->offer();
		if ( $present ) {
			$offer['sha256'] = $value;
		}
		$GLOBALS['rwgc_upd_check'] = $offer;
		$result = $this->download();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rwgc_updater_sha256_missing', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['rwgc_upd_downloads'], 'nothing is downloaded without a checksum' );
	}

	public function missing_hashes(): array {
		return array(
			'absent'     => array( false, null ),
			'null'       => array( true, null ),
			'empty'      => array( true, '' ),
			'whitespace' => array( true, '   ' ),
		);
	}

	public function test_paid_satellite_missing_sha256_fails_closed_before_download(): void {
		$GLOBALS['rwgc_upd_check'] = $this->offer();
		$result = $this->download( 'reactwoo-geo-commerce', '0.10.7' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rwgc_updater_sha256_missing', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['rwgc_upd_downloads'] );
	}

	public function test_paid_satellite_empty_sha256_fails_closed_before_download(): void {
		$GLOBALS['rwgc_upd_check'] = $this->offer( array( 'sha256' => '' ) );
		$result = $this->download( 'reactwoo-geo-commerce', '0.10.7' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rwgc_updater_sha256_missing', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['rwgc_upd_downloads'] );
	}

	public function test_download_error_is_returned_unchanged(): void {
		$GLOBALS['rwgc_upd_download_error'] = true;
		$GLOBALS['rwgc_upd_check']          = $this->offer( array( 'sha256' => hash( 'sha256', $GLOBALS['rwgc_upd_zip'] ) ) );
		$result = $this->download();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'http_404', $result->get_error_code() );
	}

	public function test_foreign_package_is_not_downloaded_or_verified(): void {
		$this->assertFalse( RWGC_Satellite_Updater::filter_upgrader_pre_download( false, 'https://downloads.wordpress.org/plugin/akismet.zip', null, array() ) );
		$this->assertSame( array(), $GLOBALS['rwgc_upd_downloads'] );
	}
}

// ----------------------------------------------------------------------- stubs

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;
		public function __construct( $code = '', $message = '', $data = '' ) {
			unset( $data );
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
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
		unset( $key );
		return $GLOBALS['rwgc_upd_site'];
	}
}
if ( ! function_exists( 'set_site_transient' ) ) {
	function set_site_transient( $key, $value, $ttl = 0 ) {
		unset( $key, $value, $ttl );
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
		if ( ! empty( $GLOBALS['rwgc_upd_transport'] ) ) {
			return new WP_Error( 'http_request_failed', 'timed out' );
		}
		return array(
			'response' => array( 'code' => $GLOBALS['rwgc_upd_code'] ),
			'body'     => null !== $GLOBALS['rwgc_upd_raw'] ? (string) $GLOBALS['rwgc_upd_raw'] : (string) wp_json_encode( $GLOBALS['rwgc_upd_check'] ),
		);
	}
}
if ( ! function_exists( 'download_url' ) ) {
	function download_url( $url, $timeout = 300 ) {
		unset( $timeout );
		$GLOBALS['rwgc_upd_downloads'][] = $url;
		if ( ! empty( $GLOBALS['rwgc_upd_download_error'] ) ) {
			return new WP_Error( 'http_404', 'not found' );
		}
		$file = tempnam( sys_get_temp_dir(), 'rwgc417b' );
		file_put_contents( $file, $GLOBALS['rwgc_upd_zip'] );
		$GLOBALS['rwgc_upd_last_download_path'] = $file;
		return $file;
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
