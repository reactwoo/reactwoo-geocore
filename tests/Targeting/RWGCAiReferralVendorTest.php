<?php
/**
 * Drift guard for the vendored AI detection library.
 *
 * Runs `scripts/vendor-ai-detect.php --verify`, which recomputes every file hash against VENDORED.json.
 * Editing a vendored file by hand fails this test; regenerate it from the AI Insights library instead.
 */

use PHPUnit\Framework\TestCase;

final class RWGCAiReferralVendorTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/**
	 * @param string $dir Directory to verify.
	 * @return array{0:int,1:string}
	 */
	private function verify( string $dir ): array {
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( self::ROOT . '/scripts/vendor-ai-detect.php' ) . ' --verify --target=' . escapeshellarg( $dir ) . ' 2>&1';
		$out = array();
		$rc  = 1;
		exec( $cmd, $out, $rc );
		return array( $rc, implode( "\n", $out ) );
	}

	/**
	 * @return string Temp copy of the vendored directory.
	 */
	private function copy_vendored(): string {
		$tmp = sys_get_temp_dir() . '/rwgc-vendor-' . bin2hex( random_bytes( 4 ) );
		mkdir( $tmp . '/src', 0777, true );
		mkdir( $tmp . '/data', 0777, true );
		$base = realpath( self::ROOT . '/includes/vendor/ai-detect' );
		foreach ( array( 'VENDORED.json', 'autoload.php' ) as $f ) {
			copy( $base . '/' . $f, $tmp . '/' . $f );
		}
		foreach ( array( 'src', 'data' ) as $sub ) {
			foreach ( glob( $base . '/' . $sub . '/*.php' ) as $f ) {
				copy( $f, $tmp . '/' . $sub . '/' . basename( $f ) );
			}
		}
		return $tmp;
	}

	private function remove( string $dir ): void {
		foreach ( array( 'src', 'data' ) as $sub ) {
			foreach ( glob( $dir . '/' . $sub . '/*' ) ?: array() as $f ) {
				unlink( $f );
			}
			@rmdir( $dir . '/' . $sub );
		}
		foreach ( glob( $dir . '/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		@rmdir( $dir );
	}

	public function test_vendored_library_is_intact(): void {
		list( $rc, $out ) = $this->verify( (string) realpath( self::ROOT . '/includes/vendor/ai-detect' ) );
		$this->assertSame( 0, $rc, $out );
	}

	public function test_vendored_copy_uses_the_private_namespace_only(): void {
		$meta = json_decode( (string) file_get_contents( self::ROOT . '/includes/vendor/ai-detect/VENDORED.json' ), true );
		$this->assertSame( 'ReactWoo\\GeoCore\\Vendor\\AiDetect', $meta['namespace'] );
		foreach ( array_merge( glob( self::ROOT . '/includes/vendor/ai-detect/src/*.php' ), glob( self::ROOT . '/includes/vendor/ai-detect/data/*.php' ) ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/ReactWoo\\\\AiDetect(?![A-Za-z])/', (string) file_get_contents( $file ), basename( $file ) );
		}
	}

	public function test_an_edited_file_fails_verification(): void {
		$tmp = $this->copy_vendored();
		try {
			file_put_contents( $tmp . '/src/Detector.php', "\n// hand edit\n", FILE_APPEND );
			list( $rc, $out ) = $this->verify( $tmp );
			$this->assertSame( 1, $rc );
			$this->assertStringContainsString( 'changed: src/Detector.php', $out );
		} finally {
			$this->remove( $tmp );
		}
	}

	public function test_an_extra_file_fails_verification(): void {
		$tmp = $this->copy_vendored();
		try {
			file_put_contents( $tmp . '/src/Extra.php', "<?php\n" );
			list( $rc, $out ) = $this->verify( $tmp );
			$this->assertSame( 1, $rc );
			$this->assertStringContainsString( 'unlisted: src/Extra.php', $out );
		} finally {
			$this->remove( $tmp );
		}
	}

	public function test_a_missing_file_fails_verification(): void {
		$tmp = $this->copy_vendored();
		try {
			unlink( $tmp . '/data/crawlers.php' );
			list( $rc, $out ) = $this->verify( $tmp );
			$this->assertSame( 1, $rc );
			$this->assertStringContainsString( 'missing: data/crawlers.php', $out );
		} finally {
			$this->remove( $tmp );
		}
	}

	public function test_a_file_using_the_shared_namespace_fails_verification(): void {
		$tmp = $this->copy_vendored();
		try {
			$path = $tmp . '/src/CrawlerMatch.php';
			$code = (string) file_get_contents( $path ) . "\n// use ReactWoo\\AiDetect\\Detector;\n";
			file_put_contents( $path, $code );
			// Also fix the hash so only the namespace rule can fail.
			$meta                                  = json_decode( (string) file_get_contents( $tmp . '/VENDORED.json' ), true );
			$meta['files']['src/CrawlerMatch.php'] = hash( 'sha256', $code );
			file_put_contents( $tmp . '/VENDORED.json', json_encode( $meta ) );
			list( $rc, $out ) = $this->verify( $tmp );
			$this->assertSame( 1, $rc );
			$this->assertStringContainsString( 'uses the shared namespace: src/CrawlerMatch.php', $out );
		} finally {
			$this->remove( $tmp );
		}
	}

	public function test_missing_manifest_fails(): void {
		$tmp = sys_get_temp_dir() . '/rwgc-vendor-empty-' . bin2hex( random_bytes( 4 ) );
		mkdir( $tmp );
		try {
			list( $rc, $out ) = $this->verify( $tmp );
			$this->assertSame( 1, $rc );
			$this->assertStringContainsString( 'VENDORED.json', $out );
		} finally {
			@rmdir( $tmp );
		}
	}

	public function test_classifier_loads_from_the_vendored_copy(): void {
		require_once self::ROOT . '/includes/targeting/class-rwgc-ai-referral.php';
		$this->assertTrue( RWGC_AI_Referral::load_library() );
		$this->assertTrue( class_exists( 'ReactWoo\\GeoCore\\Vendor\\AiDetect\\Detector', false ) );
		$this->assertFalse( class_exists( 'ReactWoo\\AiDetect\\Detector', false ), 'the shared namespace must never be loaded by Geo Core' );
	}
}
