<?php
/**
 * Attribution context resolver for runtime targeting.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralized attribution source (request + cookie + extension filter).
 */
class RWGC_Context_Attribution {

	/**
	 * Per-request memo so multiple consumers see the same new/returning classification.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $resolved = null;

	/**
	 * Per-request memo of the classification and the cookie work. Built once, at
	 * `template_redirect` on a normal front-end page view, or on the first
	 * {@see resolve()} call otherwise. Later callers reuse it and never try to send
	 * headers again.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $state = null;

	/**
	 * Cookies this request actually queued, name => value. Lets callers and tests see
	 * what was sent without reading response headers.
	 *
	 * @var array<string, string>
	 */
	private static $sent = array();

	/**
	 * Cookies this request queued (name => value). A cookie skipped because the response
	 * had already started is not listed.
	 *
	 * @return array<string, string>
	 */
	public static function sent_cookies() {
		return self::$sent;
	}

	/**
	 * Front-end hook: classify the visit and write the attribution cookies before
	 * the template prints.
	 *
	 * @return void
	 */
	public static function init() {
		if ( function_exists( 'add_action' ) ) {
			// Before header.php. A widget that resolves visitor context while the body renders
			// (for example the Weather Strip) would otherwise call setcookie() after the theme
			// has sent its headers, which PHP reports as "headers already sent".
			add_action( 'template_redirect', array( __CLASS__, 'persist_early' ), 0 );
		}
	}

	/**
	 * Classify this visit and send the attribution cookies while headers are still open.
	 *
	 * Runs only for a normal front-end page view: not admin, AJAX, REST, cron, WP-CLI,
	 * feeds, robots.txt, embeds, or a non-GET/HEAD request. Those either have no template
	 * output to protect or do not need the page-view cookies. The result is memoised, so a
	 * consumer that calls {@see resolve()} later in the render reuses it and writes nothing.
	 *
	 * @return void
	 */
	public static function persist_early() {
		if ( ! self::is_page_view_request() ) {
			return;
		}
		/**
		 * Whether the attribution cookies are written at `template_redirect`.
		 *
		 * Return false to write them only when something first asks for the attribution
		 * context (the lazy behaviour). Late writes are skipped quietly when headers
		 * have already been sent, so the cookies are then not set for that page view.
		 * `rwgc_context_attribution_should_persist` still decides whether any cookie is written.
		 *
		 * @param bool $early Default true.
		 */
		if ( ! (bool) apply_filters( 'rwgc_context_attribution_persist_early', true ) ) {
			return;
		}
		self::state();
	}

	/**
	 * A front-end page view where the template is still to come.
	 *
	 * @return bool
	 */
	private static function is_page_view_request() {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		foreach ( array( 'is_feed', 'is_robots', 'is_embed', 'is_trackback' ) as $check ) {
			if ( function_exists( $check ) && call_user_func( $check ) ) {
				return false;
			}
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against fixed verbs.
		return 'GET' === $method || 'HEAD' === $method;
	}

	/**
	 * Reset per-request memo (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$resolved = null;
		self::$state    = null;
		self::$sent     = array();
	}

	/**
	 * Resolve normalized attribution payload for current request.
	 *
	 * @return array<string, mixed>
	 */
	public static function resolve() {
		if ( is_array( self::$resolved ) ) {
			return self::$resolved;
		}

		$state        = self::state();
		$merged_touch = $state['merged_touch'];
		$first_touch  = $state['first_touch'];
		$returning    = $state['returning'];

		$audiences = apply_filters( 'rwgc_analytics_audiences', array(), array() );
		$audiences = is_array( $audiences ) ? array_values( array_filter( array_map( 'sanitize_key', $audiences ) ) ) : array();

		$out = array(
			'source'              => (string) ( $merged_touch['source'] ?? '' ),
			'medium'              => (string) ( $merged_touch['medium'] ?? '' ),
			'campaign'            => (string) ( $merged_touch['campaign'] ?? '' ),
			'campaign_id'         => (string) ( $merged_touch['campaign_id'] ?? '' ),
			'content'             => (string) ( $merged_touch['content'] ?? '' ),
			'term'                => (string) ( $merged_touch['term'] ?? '' ),
			'gclid'               => (string) ( $merged_touch['gclid'] ?? '' ),
			'fbclid'              => (string) ( $merged_touch['fbclid'] ?? '' ),
			'li_fat_id'           => (string) ( $merged_touch['li_fat_id'] ?? '' ),
			'msclkid'             => (string) ( $merged_touch['msclkid'] ?? '' ),
			'returning_visitor'   => $returning,
			'analytics_audiences' => $audiences,
			'first_touch'         => $first_touch,
			'session_touch'       => $merged_touch,
		);

		/**
		 * Filter normalized attribution payload before consumers read it.
		 *
		 * @param array<string, mixed> $out Attribution payload.
		 */
		$out = apply_filters( 'rwgc_context_attribution', $out );
		self::$resolved = is_array( $out ) ? $out : array();
		return self::$resolved;
	}

	/**
	 * Classify the visit and write the cookies, once per request.
	 *
	 * @return array{merged_touch: array<string, string>, first_touch: array<string, string>, returning: bool}
	 */
	private static function state() {
		if ( is_array( self::$state ) ) {
			return self::$state;
		}

		$prior_first_touch = self::read_cookie_snapshot( 'rwgc_ft' );
		$session_touch     = self::read_cookie_snapshot( 'rwgc_st' );
		$request_touch     = self::read_touch_from_request();

		$merged_touch = self::merge_touch( $session_touch, $request_touch );
		$first_touch  = self::merge_touch( $prior_first_touch, $request_touch );

		/**
		 * Whether attribution / returning-visitor cookies may be written for this request.
		 *
		 * @param bool $should_persist Default true.
		 */
		$should_persist = (bool) apply_filters( 'rwgc_context_attribution_should_persist', true );

		if ( $should_persist && self::has_attribution_data( $request_touch ) ) {
			self::write_cookie_snapshot( 'rwgc_ft', $first_touch );
			self::write_cookie_snapshot( 'rwgc_st', $merged_touch );
		}

		$returning = self::is_returning_visitor( $prior_first_touch );
		if ( $should_persist ) {
			self::persist_visit_class( $returning );
			self::persist_returning_cookie();
		}

		self::$state = array(
			'merged_touch' => $merged_touch,
			'first_touch'  => $first_touch,
			'returning'    => $returning,
		);
		return self::$state;
	}

	/**
	 * @return array<string, string>
	 */
	private static function read_touch_from_request() {
		$map = array(
			'source'   => 'utm_source',
			'medium'   => 'utm_medium',
			'campaign' => 'utm_campaign',
			'content'  => 'utm_content',
			'term'     => 'utm_term',
			'gclid'    => 'gclid',
			'fbclid'   => 'fbclid',
			'li_fat_id'=> 'li_fat_id',
			'msclkid'  => 'msclkid',
		);
		$out = self::empty_touch();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only context enrichment.
		foreach ( $map as $key => $request_key ) {
			if ( isset( $_GET[ $request_key ] ) ) {
				$out[ $key ] = sanitize_text_field( wp_unslash( (string) $_GET[ $request_key ] ) );
			}
		}

		$campaign_id_keys = array( 'campaignid', 'gad_campaignid', 'utm_campaign_id' );
		/**
		 * Google Ads auto-tagging and custom trackers may pass a numeric campaign id separately from utm_campaign.
		 *
		 * @param string[] $campaign_id_keys Request parameter names (first non-empty wins).
		 */
		$campaign_id_keys = apply_filters( 'rwgc_attribution_campaign_id_keys', $campaign_id_keys );
		if ( is_array( $campaign_id_keys ) ) {
			foreach ( $campaign_id_keys as $request_key ) {
				$request_key = sanitize_key( (string) $request_key );
				if ( '' === $request_key || ! isset( $_GET[ $request_key ] ) ) {
					continue;
				}
				$out['campaign_id'] = sanitize_text_field( wp_unslash( (string) $_GET[ $request_key ] ) );
				if ( '' !== $out['campaign_id'] ) {
					break;
				}
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $out;
	}

	/**
	 * @param string $cookie_key Cookie name.
	 * @return array<string, string>
	 */
	private static function read_cookie_snapshot( $cookie_key ) {
		if ( ! isset( $_COOKIE[ $cookie_key ] ) ) {
			return self::empty_touch();
		}

		$val = self::decode_touch_cookie( wp_unslash( (string) $_COOKIE[ $cookie_key ] ) );
		if ( ! is_array( $val ) ) {
			return self::empty_touch();
		}

		return array(
			'source'      => sanitize_text_field( (string) ( $val['source'] ?? '' ) ),
			'medium'      => sanitize_text_field( (string) ( $val['medium'] ?? '' ) ),
			'campaign'    => sanitize_text_field( (string) ( $val['campaign'] ?? '' ) ),
			'campaign_id' => sanitize_text_field( (string) ( $val['campaign_id'] ?? '' ) ),
			'content'     => sanitize_text_field( (string) ( $val['content'] ?? '' ) ),
			'term'        => sanitize_text_field( (string) ( $val['term'] ?? '' ) ),
			'gclid'       => sanitize_text_field( (string) ( $val['gclid'] ?? '' ) ),
			'fbclid'      => sanitize_text_field( (string) ( $val['fbclid'] ?? '' ) ),
			'li_fat_id'   => sanitize_text_field( (string) ( $val['li_fat_id'] ?? '' ) ),
			'msclkid'     => sanitize_text_field( (string) ( $val['msclkid'] ?? '' ) ),
		);
	}

	/**
	 * Write a cookie only while response headers are still open.
	 *
	 * Widgets can resolve attribution after WordPress has printed styles.
	 * setcookie() then warns and the cookie is not stored. The request still
	 * updates $_COOKIE where the caller does that.
	 *
	 * @param string $name   Cookie name.
	 * @param string $value  Cookie value.
	 * @param int    $expire Unix expiry.
	 * @param string $path   Cookie path.
	 * @param string $domain Cookie domain.
	 * @param bool   $secure Secure flag.
	 * @return void
	 */
	private static function send_cookie( $name, $value, $expire, $path, $domain, $secure ) {
		if ( function_exists( 'headers_sent' ) && headers_sent() ) {
			return;
		}
		if ( function_exists( 'setcookie' ) ) {
			setcookie( $name, $value, $expire, $path, $domain, $secure, true );
			self::$sent[ $name ] = $value;
		}
	}

	/**
	 * @param string               $cookie_key Cookie name.
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return void
	 */
	private static function write_cookie_snapshot( $cookie_key, array $snapshot ) {
		$json = wp_json_encode(
			array(
				'source'      => (string) ( $snapshot['source'] ?? '' ),
				'medium'      => (string) ( $snapshot['medium'] ?? '' ),
				'campaign'    => (string) ( $snapshot['campaign'] ?? '' ),
				'campaign_id' => (string) ( $snapshot['campaign_id'] ?? '' ),
				'content'     => (string) ( $snapshot['content'] ?? '' ),
				'term'        => (string) ( $snapshot['term'] ?? '' ),
				'gclid'       => (string) ( $snapshot['gclid'] ?? '' ),
				'fbclid'      => (string) ( $snapshot['fbclid'] ?? '' ),
				'li_fat_id'   => (string) ( $snapshot['li_fat_id'] ?? '' ),
				'msclkid'     => (string) ( $snapshot['msclkid'] ?? '' ),
			)
		);
		if ( ! is_string( $json ) || '' === $json ) {
			return;
		}

		$ttl           = defined( 'MONTH_IN_SECONDS' ) ? (int) MONTH_IN_SECONDS : 2592000;
		$expire       = time() + $ttl;
		$cookie_path  = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$cookie_domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
		$secure = function_exists( 'is_ssl' ) ? (bool) is_ssl() : false;
		// Pass the JSON itself. setcookie() URL-encodes once, and PHP urldecodes it back to
		// this string on the next request. Encoding it here as well leaves %[0-9A-F]{2} in
		// $_COOKIE. WordPress sanitize_text_field() deletes those octets, so the campaign
		// snapshot never decodes on the next page.
		self::send_cookie( $cookie_key, $json, $expire, $cookie_path, $cookie_domain, $secure );
		$_COOKIE[ $cookie_key ] = $json;
	}

	/**
	 * Decode a first-touch or session-touch cookie.
	 *
	 * New cookies are JSON. Cookies written by 1.9.35 were percent-encoded before
	 * setcookie(), so PHP presents those still percent-encoded. The blob is not passed
	 * through sanitize_text_field(): that removes percent-encoded octets and the JSON
	 * is gone. Each field is sanitized after a successful decode.
	 *
	 * @param string $raw Cookie value after wp_unslash().
	 * @return array<string, mixed>|null
	 */
	private static function decode_touch_cookie( $raw ) {
		$raw = (string) $raw;
		$val = json_decode( $raw, true );
		if ( is_array( $val ) ) {
			return $val;
		}
		$once = rawurldecode( $raw );
		if ( $once === $raw ) {
			return null;
		}
		$val = json_decode( $once, true );
		return is_array( $val ) ? $val : null;
	}

	/**
	 * @param array<string, string> $base Base touch.
	 * @param array<string, string> $incoming Incoming touch.
	 * @return array<string, string>
	 */
	private static function merge_touch( array $base, array $incoming ) {
		$out = self::empty_touch();
		foreach ( $out as $key => $unused ) {
			$base_val     = isset( $base[ $key ] ) ? (string) $base[ $key ] : '';
			$incoming_val = isset( $incoming[ $key ] ) ? (string) $incoming[ $key ] : '';
			$out[ $key ]  = '' !== $incoming_val ? $incoming_val : $base_val;
		}
		return $out;
	}

	/**
	 * @param array<string, string> $touch Touch payload.
	 * @return bool
	 */
	private static function has_attribution_data( array $touch ) {
		foreach ( $touch as $value ) {
			if ( '' !== (string) $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returning is true only when a previous visit already left a cookie.
	 * Current-request UTM / click IDs do not count as returning.
	 * A session class cookie keeps the first visit "new" across page views and AJAX.
	 *
	 * @param array<string, string> $prior_first_touch First-touch cookie from before this request.
	 * @return bool
	 */
	private static function is_returning_visitor( array $prior_first_touch ) {
		$session = self::read_visit_class();
		if ( 'new' === $session ) {
			return false;
		}
		if ( 'returning' === $session ) {
			return true;
		}
		if ( self::has_returning_cookie() ) {
			return true;
		}
		return self::has_attribution_data( $prior_first_touch );
	}

	/**
	 * @return string '' | 'new' | 'returning'
	 */
	private static function read_visit_class() {
		if ( ! isset( $_COOKIE['rwgc_rv'] ) ) {
			return '';
		}
		$raw = sanitize_key( wp_unslash( (string) $_COOKIE['rwgc_rv'] ) );
		if ( 'n' === $raw || 'new' === $raw ) {
			return 'new';
		}
		if ( 'r' === $raw || 'returning' === $raw ) {
			return 'returning';
		}
		return '';
	}

	/**
	 * @return bool
	 */
	private static function has_returning_cookie() {
		if ( ! isset( $_COOKIE['rwgc_returning'] ) ) {
			return false;
		}
		$legacy = sanitize_text_field( wp_unslash( (string) $_COOKIE['rwgc_returning'] ) );
		return '' !== $legacy;
	}

	/**
	 * Pin new vs returning for this browsing session so the next page view / XHR
	 * does not flip a first visit to returning.
	 *
	 * @param bool $returning Classification for this visit.
	 * @return void
	 */
	private static function persist_visit_class( $returning ) {
		$value = $returning ? 'r' : 'n';
		$ttl   = defined( 'MINUTE_IN_SECONDS' ) ? 30 * (int) MINUTE_IN_SECONDS : 1800;
		/**
		 * Sliding session used to keep first-visit classification stable.
		 *
		 * @param int $ttl Default 30 minutes.
		 */
		$ttl           = (int) apply_filters( 'rwgc_returning_visitor_session_ttl', $ttl );
		$expire        = time() + max( 60, $ttl );
		$cookie_path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$cookie_domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
		$secure = function_exists( 'is_ssl' ) ? (bool) is_ssl() : false;
		self::send_cookie( 'rwgc_rv', $value, $expire, $cookie_path, $cookie_domain, $secure );
		$_COOKIE['rwgc_rv'] = $value;
	}

	/**
	 * Persist a first-seen cookie so the next visit classifies as returning.
	 * Does not change this request's classification.
	 *
	 * @return void
	 */
	private static function persist_returning_cookie() {
		$existing = '';
		if ( isset( $_COOKIE['rwgc_returning'] ) && self::has_returning_cookie() ) {
			$existing = sanitize_text_field( wp_unslash( (string) $_COOKIE['rwgc_returning'] ) );
		}
		$value = '' !== $existing ? $existing : (string) time();
		$ttl   = defined( 'YEAR_IN_SECONDS' ) ? (int) YEAR_IN_SECONDS : 31536000;
		/**
		 * Returning-visitor cookie lifetime in seconds.
		 *
		 * @param int $ttl Default one year.
		 */
		$ttl           = (int) apply_filters( 'rwgc_returning_visitor_cookie_ttl', $ttl );
		$expire        = time() + max( 86400, $ttl );
		$cookie_path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$cookie_domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
		$secure = function_exists( 'is_ssl' ) ? (bool) is_ssl() : false;
		self::send_cookie( 'rwgc_returning', $value, $expire, $cookie_path, $cookie_domain, $secure );
		// Do not populate $_COOKIE['rwgc_returning'] — session class cookie owns this visit.
	}

	/**
	 * @return array<string, string>
	 */
	private static function empty_touch() {
		return array(
			'source'      => '',
			'medium'      => '',
			'campaign'    => '',
			'campaign_id' => '',
			'content'     => '',
			'term'        => '',
			'gclid'       => '',
			'fbclid'      => '',
			'li_fat_id'   => '',
			'msclkid'     => '',
		);
	}
}
