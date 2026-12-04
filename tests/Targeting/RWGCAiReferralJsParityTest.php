<?php
/**
 * The browser classifier (fragment cache mode) must agree with the PHP classifier.
 *
 * Generates cases from the vendored catalogue (every host, path rule, app and utm value, with common URL variants) plus
 * hand-picked false positives, classifies them in PHP, then asks Node to classify the same inputs.
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-ai-referral.php';

final class RWGCAiReferralJsParityTest extends TestCase {

	/**
	 * @return array<int, array{referrer: string|null, utm: string|null}>
	 */
	private function inputs(): array {
		$cat   = RWGC_AI_Referral::client_catalogue();
		$cases = array();
		foreach ( array_keys( (array) $cat['hosts'] ) as $host ) {
			foreach ( array( "https://{$host}/", "http://www.{$host}/a/b?q=1#x", "https://sub.{$host}/", 'https://' . strtoupper( $host ) . '/', "https://{$host}./", "https://{$host}:8443/p", "https://user:pw@{$host}/" ) as $url ) {
				$cases[] = array( 'referrer' => $url, 'utm' => null );
			}
			$cases[] = array( 'referrer' => "https://{$host}.evil.example/", 'utm' => null );
			$cases[] = array( 'referrer' => "https://evil{$host}/", 'utm' => null );
		}
		foreach ( array_keys( (array) ( $cat['paths'] ?? array() ) ) as $rule ) {
			$slash = strpos( $rule, '/' );
			if ( false === $slash ) {
				continue;
			}
			$host = substr( $rule, 0, $slash );
			$path = substr( $rule, $slash );
			$cases[] = array( 'referrer' => "https://{$host}{$path}", 'utm' => null );
			$cases[] = array( 'referrer' => "https://www.{$host}{$path}/share/abc?q=1", 'utm' => null );
			$cases[] = array( 'referrer' => "https://{$host}/", 'utm' => null );
			$cases[] = array( 'referrer' => "https://{$host}{$path}bot", 'utm' => null );
		}
		foreach ( array_keys( (array) $cat['apps'] ) as $app ) {
			$cases[] = array( 'referrer' => "android-app://{$app}", 'utm' => null );
			$cases[] = array( 'referrer' => "android-app://{$app}/https/example.com", 'utm' => null );
		}
		foreach ( array_keys( (array) $cat['utm_sources'] ) as $utm ) {
			foreach ( array( $utm, strtoupper( $utm ), "www.{$utm}", "https://{$utm}/x", " {$utm} ", "{$utm}?x=1" ) as $v ) {
				$cases[] = array( 'referrer' => null, 'utm' => $v );
			}
		}
		$hand = array(
			array( 'https://www.google.com/search?q=chatgpt.com', null ),
			array( 'https://www.bing.com/', null ),
			array( 'https://duckduckgo.com/', null ),
			array( 'chatgpt.com', null ),
			array( 'javascript://chatgpt.com/', null ),
			array( 'ftp://chatgpt.com/', null ),
			array( '', '' ),
			array( null, null ),
			array( 'https://claude.ai/', 'chatgpt.com' ),
			array( 'https://claude.ai/', 'newsletter' ),
			array( 'https://example.org/', str_repeat( 'a', 101 ) ),
			array( 'https://example.org/' . str_repeat( 'a', 2100 ), null ),
			array( null, 'constructor' ),
			array( 'https://constructor/', null ),
			array( 'https://__proto__/', null ),
			array( null, '__proto__' ),
			array( 'https://x.com/', null ),
			array( 'https://x.com/home', null ),
			array( 'https://x.com/i/grok', null ),
			array( 'https://www.x.com/i/grok/share/1', null ),
			array( 'https://x.com/i/grokbot', null ),
			array( 'https://deepseek.com/', null ),
			array( 'https://chat.deepseek.com/', null ),
			array( 'https://grok.com/', null ),
			array( null, 'grok' ),
			array( null, 'deepseek' ),
			array( null, 'x.com' ),
			array( null, 'xai' ),
		);
		foreach ( $hand as $h ) {
			$cases[] = array( 'referrer' => $h[0], 'utm' => $h[1] );
		}
		return $cases;
	}

	public function test_js_and_php_classify_identically(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'Node is not installed.' );
		}
		$out = array();
		foreach ( $this->inputs() as $in ) {
			$r     = RWGC_AI_Referral::classify( $in['referrer'], $in['utm'] );
			$out[] = array(
				'referrer'  => $in['referrer'],
				'utm'       => $in['utm'],
				'assistant' => null === $r ? null : $r['assistant'],
				'via'       => null === $r ? null : $r['via'],
			);
		}
		$this->assertGreaterThan( 100, count( $out ) );
		$this->assertGreaterThan( 50, count( array_filter( array_column( $out, 'assistant' ) ) ), 'the parity set must contain many positive classifications' );
		$this->assertGreaterThan( 20, count( array_filter( $out, static fn( $r ) => null === $r['assistant'] ) ), 'and many negatives' );
		$file = sys_get_temp_dir() . '/rwgc-ai-parity-' . bin2hex( random_bytes( 4 ) ) . '.json';
		file_put_contents( $file, json_encode( array( 'catalogue' => RWGC_AI_Referral::client_catalogue(), 'cases' => $out ) ) );
		$lines = array();
		$rc    = 1;
		exec( escapeshellarg( $node ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/test-rwgc-ai-referral.js' ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $lines, $rc );
		unlink( $file );
		$this->assertSame( 0, $rc, implode( "\n", $lines ) );
		$this->assertStringContainsString( 'PHP parity', implode( "\n", $lines ) );
	}
}
