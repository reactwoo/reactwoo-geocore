<?php
/**
 * Cache behaviour for rules that depend on an AI referral.
 *
 * A referral belongs to one landing request, so a page cache cannot be keyed on it: the Referer header is
 * different for nearly every visitor and a cache that varied on it would stop being a cache. Geo Core follows the
 * same two modes as free A/B tests (Settings → General → A/B cache, `ab_cache_mode`):
 *
 * - server (default): the page is rendered for this visitor's own referral. A response that evaluated an
 *   AI-referral rule is marked `private, no-store` (plus DONOTCACHEPAGE and LiteSpeed's no-cache action) so no
 *   cache stores one visitor's version and serves it to another. Pages with no such rule stay cacheable.
 * - fragment: the page stays cacheable and is rendered once for everyone as "no AI referral". A script on this
 *   site classifies the landing in the browser from document.referrer and utm_source (the same catalogue, no
 *   network request), marks the document, and fires an event so AI-specific tweaks can be applied on the client.
 *
 * Nothing here varies a full-page cache by referrer.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mode, response directives and the fragment-mode script.
 */
class RWGC_AI_Referral_Cache {

	const MODE_SERVER   = 'server';
	const MODE_FRAGMENT = 'fragment';

	const SCRIPT_HANDLE = 'rwgc-ai-referral';

	/**
	 * @var bool
	 */
	private static $marked = false;

	/**
	 * @var bool
	 */
	private static $script_queued = false;

	/**
	 * Reset per-request state (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$marked        = false;
		self::$script_queued = false;
	}

	/**
	 * @return void
	 */
	public static function init() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_script' ) );
		}
	}

	/**
	 * Cache mode, shared with A/B tests so there is one setting to explain.
	 *
	 * @return string server|fragment
	 */
	public static function mode() {
		$mode = self::MODE_SERVER;
		if ( class_exists( 'RWGC_AB_Cache', false ) ) {
			$mode = RWGC_AB_Cache::mode();
		} elseif ( class_exists( 'RWGC_Settings', false ) ) {
			$mode = (string) RWGC_Settings::get( 'ab_cache_mode', self::MODE_SERVER );
		}
		/**
		 * Filter the AI-referral cache mode.
		 *
		 * @param string $mode server|fragment.
		 */
		$filtered = apply_filters( 'rwgc_ai_referral_cache_mode', $mode );
		return self::MODE_FRAGMENT === $filtered ? self::MODE_FRAGMENT : self::MODE_SERVER;
	}

	/**
	 * @return bool
	 */
	public static function is_fragment() {
		return self::MODE_FRAGMENT === self::mode();
	}

	/**
	 * Response directives for a request that evaluated an AI-referral rule. Pure.
	 *
	 * @param string $mode     server|fragment.
	 * @param bool   $frontend True for a visitor-facing page request.
	 * @return array{cache_control:string,donotcachepage:bool,litespeed_nocache:bool,script:bool}
	 */
	public static function directives( $mode, $frontend ) {
		if ( ! $frontend ) {
			return array(
				'cache_control'     => '',
				'donotcachepage'    => false,
				'litespeed_nocache' => false,
				'script'            => false,
			);
		}
		if ( self::MODE_FRAGMENT === $mode ) {
			return array(
				'cache_control'     => '',
				'donotcachepage'    => false,
				'litespeed_nocache' => false,
				'script'            => true,
			);
		}
		return array(
			'cache_control'     => 'private, no-store',
			'donotcachepage'    => true,
			'litespeed_nocache' => true,
			'script'            => false,
		);
	}

	/**
	 * Whether this is a request whose HTML a visitor receives.
	 *
	 * @return bool
	 */
	public static function is_frontend_request() {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		return true;
	}

	/**
	 * Called when an AI-referral condition is evaluated for real output.
	 *
	 * @return void
	 */
	public static function note_dependency() {
		$d = self::directives( self::mode(), self::is_frontend_request() );
		if ( $d['script'] ) {
			self::enqueue_script();
		}
		if ( self::$marked || ( '' === $d['cache_control'] && ! $d['donotcachepage'] ) ) {
			return;
		}
		self::$marked = true;

		if ( $d['donotcachepage'] && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constant read by page-cache plugins.
		}
		if ( '' !== $d['cache_control'] && ! headers_sent() ) {
			header( 'Cache-Control: ' . $d['cache_control'] );
		}
		if ( $d['litespeed_nocache'] ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook. A prefixed name would not mark the request uncacheable.
			do_action( 'litespeed_control_set_nocache', 'reactwoo-geocore AI referral rule' );
		}
	}

	/**
	 * @return void
	 */
	public static function register_script() {
		if ( ! function_exists( 'wp_register_script' ) || wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}
		wp_register_script( self::SCRIPT_HANDLE, RWGC_URL . 'assets/js/rwgc-ai-referral.js', array(), RWGC_VERSION, true );
	}

	/**
	 * Queue the browser classifier (fragment mode).
	 *
	 * @return void
	 */
	public static function enqueue_script() {
		if ( self::$script_queued || ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		self::register_script();
		if ( ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}
		self::$script_queued = true;
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'rwgcAiReferral',
			array(
				'catalogue' => RWGC_AI_Referral::client_catalogue(),
				'persist'   => RWGC_AI_Referral::persistence_enabled(),
				'cookie'    => RWGC_AI_Referral::COOKIE,
				'secure'    => function_exists( 'is_ssl' ) ? (bool) is_ssl() : false,
			)
		);
		wp_enqueue_script( self::SCRIPT_HANDLE );
	}
}
