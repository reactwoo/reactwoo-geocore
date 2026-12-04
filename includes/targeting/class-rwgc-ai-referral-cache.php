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
 * Cache layers that drop `utm_*` from the query string (LiteSpeed "Drop Query String", some CDNs) hide `utm_source`
 * from PHP, so a server-mode page cannot see it. On those pages (already private, no-store) a small same-site script
 * reads `utm_source` in the browser and, only when the server did not see the same signal, reloads the page once with
 * `rwgc_air_utm=<same value>` so the server renders for this request's own signal. See assets/js/rwgc-ai-referral.js.
 *
 * The script is never enqueued during render. `WP_Block::render()` snapshots the script queue and, when a dynamic
 * block (including Geo Content) returns empty HTML, restores it, which would drop a mid-render enqueue. The same
 * empty-render case is how an AI-only block looks when PHP has not yet seen `utm_source`. `note_dependency()` only
 * sets a flag; `enqueue_pending_script()` on `wp_footer` (before priority 20) performs the enqueue.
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
	 * True after wp_enqueue_script has run for this request (may be undone by WP_Block::render).
	 *
	 * @var bool
	 */
	private static $script_queued = false;

	/**
	 * True after an AI-referral rule was evaluated and the page should print the script.
	 * Survives WP_Block::render restoring the script queue when a dynamic block returns empty.
	 *
	 * @var bool
	 */
	private static $script_needed = false;

	/**
	 * Mode captured when the script was requested (server or fragment).
	 *
	 * @var string
	 */
	private static $script_mode = self::MODE_FRAGMENT;

	/**
	 * True after wp_register_script has run for this request.
	 *
	 * @var bool
	 */
	private static $script_registered = false;

	/**
	 * Reset per-request state (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$marked            = false;
		self::$script_queued     = false;
		self::$script_needed     = false;
		self::$script_mode       = self::MODE_FRAGMENT;
		self::$script_registered = false;
	}

	/**
	 * @return void
	 */
	public static function init() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_script' ) );
			// Before wp_print_footer_scripts (20). Must be after the content has been rendered.
			add_action( 'wp_footer', array( __CLASS__, 'enqueue_pending_script' ), 1 );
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
	 * @return array{cache_control:string,donotcachepage:bool,litespeed_nocache:bool,script:bool,reclassify:bool}
	 */
	public static function directives( $mode, $frontend ) {
		if ( ! $frontend ) {
			return array(
				'cache_control'     => '',
				'donotcachepage'    => false,
				'litespeed_nocache' => false,
				'script'            => false,
				'reclassify'        => false,
			);
		}
		if ( self::MODE_FRAGMENT === $mode ) {
			return array(
				'cache_control'     => '',
				'donotcachepage'    => false,
				'litespeed_nocache' => false,
				'script'            => true,
				'reclassify'        => false,
			);
		}
		return array(
			'cache_control'     => 'private, no-store',
			'donotcachepage'    => true,
			'litespeed_nocache' => true,
			'script'            => false,
			'reclassify'        => true,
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
			self::request_script( self::MODE_FRAGMENT );
		} elseif ( $d['reclassify'] ) {
			self::request_script( self::MODE_SERVER );
		}
		if ( self::$marked || ( '' === $d['cache_control'] && ! $d['donotcachepage'] ) ) {
			return;
		}
		self::apply_private_directives( $d );
	}

	/**
	 * Mark this response private before any template output.
	 *
	 * Used when the opt-in session cookie is about to be sent. Does not enqueue the
	 * classifier; that still happens only after a rule is evaluated.
	 *
	 * @return void
	 */
	public static function mark_response_private() {
		if ( self::$marked || self::is_fragment() || ! self::is_frontend_request() ) {
			return;
		}
		self::apply_private_directives( self::directives( self::MODE_SERVER, true ) );
	}

	/**
	 * @param array{cache_control:string,donotcachepage:bool,litespeed_nocache:bool,script:bool,reclassify:bool} $d Directives.
	 * @return void
	 */
	private static function apply_private_directives( array $d ) {
		self::$marked = true;

		if ( $d['donotcachepage'] && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constant read by page-cache plugins.
		}
		if ( '' !== $d['cache_control'] && ! headers_sent() ) {
			header( 'Cache-Control: ' . $d['cache_control'] );
		}
		if ( ! empty( $d['litespeed_nocache'] ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook. A prefixed name would not mark the request uncacheable.
			do_action( 'litespeed_control_set_nocache', 'reactwoo-geocore AI referral rule' );
		}
	}

	/**
	 * Whether an evaluated AI-referral rule has asked for the script on this request.
	 *
	 * @return bool
	 */
	public static function script_is_needed() {
		return self::$script_needed;
	}

	/**
	 * Mode the pending script should be localized with, or empty when none is pending.
	 *
	 * @return string
	 */
	public static function pending_script_mode() {
		return self::$script_needed ? self::$script_mode : '';
	}

	/**
	 * Remember that the page needs the script. Do not enqueue now: a Gutenberg dynamic block that
	 * renders empty (the AI-only Geo Content case when the rule does not yet match) restores the
	 * script queue and would drop a mid-render enqueue. The footer hook performs the enqueue.
	 *
	 * @param string $mode server|fragment.
	 * @return void
	 */
	public static function request_script( $mode ) {
		self::$script_needed = true;
		self::$script_mode   = self::MODE_FRAGMENT === $mode ? self::MODE_FRAGMENT : self::MODE_SERVER;
	}

	/**
	 * Enqueue the script if a rule asked for it earlier in the request. Hooked at wp_footer:1.
	 *
	 * @return void
	 */
	public static function enqueue_pending_script() {
		if ( ! self::$script_needed ) {
			return;
		}
		// A mid-render enqueue may have been dequeued by WP_Block::render; allow a fresh enqueue.
		self::$script_queued = false;
		self::enqueue_script( self::$script_mode );
	}

	public static function register_script() {
		if ( self::$script_registered || ! function_exists( 'wp_register_script' ) || ! defined( 'RWGC_URL' ) || ! defined( 'RWGC_VERSION' ) ) {
			return;
		}
		if ( function_exists( 'wp_script_is' ) && wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			self::$script_registered = true;
			return;
		}
		wp_register_script( self::SCRIPT_HANDLE, RWGC_URL . 'assets/js/rwgc-ai-referral.js', array(), RWGC_VERSION, true );
		self::$script_registered = true;
	}

	/**
	 * Script configuration. Pure apart from reading the request's own classification.
	 *
	 * Fragment mode: the script classifies and marks the document (and keeps the opt-in cookie).
	 * Server mode: the script only compares what it sees with what the server saw. It never writes the cookie; the
	 * server does, on the request that carries the mirror parameter, so Global Privacy Control and consent filters
	 * apply in one place.
	 *
	 * @param string $mode server|fragment.
	 * @return array<string, mixed>
	 */
	public static function script_config( $mode ) {
		$config = array(
			'mode'      => self::MODE_FRAGMENT === $mode ? self::MODE_FRAGMENT : self::MODE_SERVER,
			'catalogue' => RWGC_AI_Referral::client_catalogue(),
			'persist'   => self::MODE_FRAGMENT === $mode ? RWGC_AI_Referral::persistence_enabled() : false,
			'cookie'    => RWGC_AI_Referral::COOKIE,
			'secure'    => function_exists( 'is_ssl' ) ? (bool) is_ssl() : false,
			'param'     => RWGC_AI_Referral::UTM_MIRROR_PARAM,
		);
		if ( self::MODE_SERVER === $config['mode'] ) {
			$seen             = RWGC_AI_Referral::from_request();
			$config['server'] = array(
				'assistant' => is_array( $seen ) ? (string) $seen['assistant'] : '',
				'via'       => is_array( $seen ) ? (string) $seen['via'] : '',
			);
		}
		return $config;
	}

	/**
	 * Queue the browser script.
	 *
	 * @param string $mode fragment (default) or server (utm reclassification).
	 * @return void
	 */
	public static function enqueue_script( $mode = self::MODE_FRAGMENT ) {
		if ( self::$script_queued || ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		self::register_script();
		if ( ! self::$script_registered ) {
			return;
		}
		self::$script_queued = true;
		wp_localize_script( self::SCRIPT_HANDLE, 'rwgcAiReferral', self::script_config( $mode ) );
		wp_enqueue_script( self::SCRIPT_HANDLE );
	}
}
