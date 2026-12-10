<?php
/**
 * AI assistant referral classification for the current request.
 *
 * A visit counts as an AI referral only when this request carries the signal: the Referer header names a known AI
 * assistant, or `utm_source` is a known AI tag. The result is never read from rwgc_st, rwgc_ft or any other
 * attribution cookie, so a visitor who arrived from a campaign last week is not treated as an AI visitor today.
 *
 * Persisting the result for later page views is opt-in (Settings → General → AI referral). It uses its own
 * session cookie, `rwgc_air`, which holds one assistant key and nothing else.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ReactWoo\GeoCore\Vendor\AiDetect\Catalogue;
use ReactWoo\GeoCore\Vendor\AiDetect\Detector;

/**
 * Request-scoped classifier, opt-in persistence and the choice list for the rule builder.
 */
class RWGC_AI_Referral {

	const COOKIE = 'rwgc_air';

	/**
	 * Query parameter the browser script adds when a cache layer strips `utm_*` before PHP runs (for example LiteSpeed
	 * "Drop Query String"). It carries the same `utm_source` value the browser saw, for this request only, and is read
	 * exactly like `utm_source`. It does not start with `utm`, so those cache settings leave it alone.
	 */
	const UTM_MIRROR_PARAM = 'rwgc_air_utm';

	const SETTING_PERSIST = 'ai_referral_persist';

	/**
	 * Memo for the request.
	 *
	 * @var array{assistant:string,label:string,via:string,matched:string}|null|false
	 */
	private static $request_match = false;

	/**
	 * Assistant key resolved for this request (including a persisted one).
	 *
	 * @var string|null
	 */
	private static $resolved = null;

	/**
	 * Hook the rule builder: adds the AI assistant referral condition to the shared builder's field list.
	 *
	 * @return void
	 */
	public static function init() {
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'rwgc_portable_targeting_editor_context', array( __CLASS__, 'add_builder_field' ), 20 );
		}
		if ( function_exists( 'add_action' ) ) {
			// Before header.php. A classic theme echoes the header before the body, and setcookie()
			// after that never reaches the browser, so the next page cannot remember the assistant.
			add_action( 'template_redirect', array( __CLASS__, 'prepare_frontend_response' ), 0 );
		}
	}

	/**
	 * Persist this request's own AI referral before the template prints.
	 *
	 * The cookie is otherwise written while a visibility rule renders in the body. On a classic
	 * theme, Elementor, Divi, or Bricks, that is after the header has been sent, so the opt-in
	 * session cookie never sticks and the next page is not an AI visit. Fragment mode is left
	 * alone: the page stays cacheable and the browser script keeps the cookie.
	 *
	 * A new Set-Cookie is sent only for a landing that carries its own signal. The response is
	 * marked private first so a page cache does not store that header and replay it.
	 *
	 * @return void
	 */
	public static function prepare_frontend_response() {
		if ( ! class_exists( 'RWGC_AI_Referral_Cache', false ) ) {
			return;
		}
		if ( ! RWGC_AI_Referral_Cache::is_frontend_request() || RWGC_AI_Referral_Cache::is_fragment() ) {
			return;
		}
		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return;
		}
		if ( ! self::persistence_enabled() ) {
			return;
		}
		$match = self::from_request();
		if ( ! is_array( $match ) ) {
			return;
		}
		$assistant = (string) $match['assistant'];
		$same      = isset( $_COOKIE[ self::COOKIE ] ) && (string) $_COOKIE[ self::COOKIE ] === $assistant;
		if ( $same ) {
			return;
		}
		RWGC_AI_Referral_Cache::mark_response_private();
		self::write_cookie( $assistant );
	}

	/**
	 * Add the field and its assistant presets to the rule builder context.
	 *
	 * @param mixed $ctx Editor context.
	 * @return mixed
	 */
	public static function add_builder_field( $ctx ) {
		if ( ! is_array( $ctx ) ) {
			return $ctx;
		}
		$extra = isset( $ctx['extra_fields'] ) && is_array( $ctx['extra_fields'] ) ? $ctx['extra_fields'] : array();
		foreach ( $extra as $field ) {
			if ( is_array( $field ) && isset( $field['key'] ) && 'ai_referral' === $field['key'] ) {
				return $ctx;
			}
		}
		$extra[]             = array(
			'key'          => 'ai_referral',
			'portableType' => 'ai_referral',
			'label'        => __( 'AI assistant referral', 'reactwoo-geocore' ),
			'pro'          => false,
			'multi'        => true,
			'choices'      => self::builder_choices(),
		);
		$ctx['extra_fields'] = $extra;
		return $ctx;
	}

	/**
	 * Load the vendored classifier once.
	 *
	 * @return bool
	 */
	public static function load_library() {
		if ( class_exists( Detector::class, false ) ) {
			return true;
		}
		$file = dirname( __DIR__ ) . '/vendor/ai-detect/autoload.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
		return class_exists( Detector::class );
	}

	/**
	 * Reset per-request state (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$request_match = false;
		self::$resolved      = null;
	}

	/**
	 * Classify a referrer and utm_source. Pure apart from loading the library.
	 *
	 * Search engines such as google.com are not AI referrers; the catalogue leaves them out on purpose.
	 *
	 * @param string|null $referrer   Referer header or document.referrer.
	 * @param string|null $utm_source utm_source query value.
	 * @return array{assistant:string,label:string,via:string,matched:string}|null
	 */
	public static function classify( $referrer, $utm_source = null ) {
		if ( ! self::load_library() ) {
			return null;
		}
		$referrer   = is_string( $referrer ) ? $referrer : null;
		$utm_source = is_string( $utm_source ) ? $utm_source : null;
		$match      = Detector::classify_referral( $referrer, $utm_source );
		return null === $match ? null : $match->to_array();
	}

	/**
	 * Classification of this request's own signals.
	 *
	 * @return array{assistant:string,label:string,via:string,matched:string}|null
	 */
	public static function from_request() {
		if ( false !== self::$request_match ) {
			return self::$request_match;
		}
		$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only classification of a public landing URL.
		$utm = isset( $_GET['utm_source'] ) && is_string( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : '';
		if ( '' === $utm ) {
			// The browser mirror of utm_source (see UTM_MIRROR_PARAM). Only used when the server saw no utm_source itself.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only classification of a public landing URL.
			$utm = isset( $_GET[ self::UTM_MIRROR_PARAM ] ) && is_string( $_GET[ self::UTM_MIRROR_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::UTM_MIRROR_PARAM ] ) ) : '';
		}
		self::$request_match = self::classify( '' !== $referrer ? $referrer : null, '' !== $utm ? $utm : null );
		return self::$request_match;
	}

	/**
	 * Whether the site owner opted in to remembering the assistant for the visit.
	 *
	 * @return bool
	 */
	public static function persistence_enabled() {
		$on = class_exists( 'RWGC_Settings', false ) && (int) RWGC_Settings::get( self::SETTING_PERSIST, 0 ) === 1;
		/**
		 * Whether the AI referral may be remembered in the `rwgc_air` session cookie.
		 *
		 * Off by default. A consent plugin can return false to keep it off.
		 *
		 * @param bool $on Opt-in state from Settings.
		 */
		$on = (bool) apply_filters( 'rwgc_ai_referral_persist', $on );
		if ( $on && ! (bool) apply_filters( 'rwgc_context_attribution_should_persist', true ) ) {
			$on = false;
		}
		if ( $on && isset( $_SERVER['HTTP_SEC_GPC'] ) && '1' === trim( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_SEC_GPC'] ) ) ) ) {
			$on = false;
		}
		return $on;
	}

	/**
	 * Assistant key for this request: the request's own signal, else (opt-in only) the remembered one.
	 *
	 * @return string Empty when the visit did not come from an AI assistant.
	 */
	public static function assistant() {
		if ( null !== self::$resolved ) {
			return self::$resolved;
		}
		$match = self::from_request();
		if ( is_array( $match ) ) {
			self::$resolved = (string) $match['assistant'];
			if ( self::persistence_enabled() ) {
				self::write_cookie( self::$resolved );
			}
			return self::$resolved;
		}
		self::$resolved = '';
		if ( self::persistence_enabled() && isset( $_COOKIE[ self::COOKIE ] ) ) {
			$stored = sanitize_key( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) );
			if ( self::is_known_assistant( $stored ) ) {
				self::$resolved = $stored;
			}
		}
		return self::$resolved;
	}

	/**
	 * How the current request was classified: utm_source, referrer, app, or empty.
	 *
	 * @return string
	 */
	public static function via() {
		$match = self::from_request();
		return is_array( $match ) ? (string) $match['via'] : '';
	}

	/**
	 * Whether a key is an assistant the catalogue can produce for a referral.
	 *
	 * @param string $key Assistant key.
	 * @return bool
	 */
	public static function is_known_assistant( $key ) {
		return '' !== $key && isset( self::assistant_labels()[ $key ] );
	}

	/**
	 * Assistant key => label, limited to assistants that can arrive as a referral.
	 *
	 * @return array<string, string>
	 */
	public static function assistant_labels() {
		if ( ! self::load_library() ) {
			return array();
		}
		$referrers = Catalogue::referrers();
		$keys      = array();
		foreach ( array( 'hosts', 'apps', 'utm_sources', 'paths' ) as $group ) {
			foreach ( isset( $referrers[ $group ] ) && is_array( $referrers[ $group ] ) ? $referrers[ $group ] : array() as $assistant ) {
				$keys[ (string) $assistant ] = true;
			}
		}
		$out = array();
		foreach ( array_keys( $keys ) as $key ) {
			$out[ $key ] = Catalogue::assistant_label( $key );
		}
		asort( $out );
		return $out;
	}

	/**
	 * Choices for the rule builder: "Any AI assistant" first, then one per assistant.
	 *
	 * @return array<int, array{v:string,l:string}>
	 */
	public static function builder_choices() {
		$rows = array(
			array(
				'v' => 'any',
				'l' => __( 'Any AI assistant', 'reactwoo-geocore' ),
			),
		);
		foreach ( self::assistant_labels() as $key => $label ) {
			$rows[] = array(
				'v' => $key,
				'l' => $label,
			);
		}
		return $rows;
	}

	/**
	 * Compact catalogue for the browser classifier (fragment mode).
	 *
	 * @return array<string, mixed>
	 */
	public static function client_catalogue() {
		if ( ! self::load_library() ) {
			return array(
				'hosts'       => (object) array(),
				'apps'        => (object) array(),
				'utm_sources' => (object) array(),
				'paths'       => (object) array(),
			);
		}
		$referrers = Catalogue::referrers();
		return array(
			'hosts'       => (object) ( isset( $referrers['hosts'] ) ? $referrers['hosts'] : array() ),
			'apps'        => (object) ( isset( $referrers['apps'] ) ? $referrers['apps'] : array() ),
			'utm_sources' => (object) ( isset( $referrers['utm_sources'] ) ? $referrers['utm_sources'] : array() ),
			'paths'       => (object) ( isset( $referrers['paths'] ) ? $referrers['paths'] : array() ),
		);
	}

	/**
	 * Evaluate a stored rule value against an assistant key. Pure.
	 *
	 * An empty list, or `any`, means "any AI assistant". Negative operators invert the result.
	 *
	 * @param string $actual   Assistant key for the visitor, or ''.
	 * @param string $operator Operator slug.
	 * @param mixed  $expected Stored value: list of assistant keys, a single key, or empty.
	 * @return bool
	 */
	public static function matches( $actual, $operator, $expected ) {
		$list = array();
		foreach ( is_array( $expected ) ? $expected : ( is_scalar( $expected ) ? array( $expected ) : array() ) as $item ) {
			$item = sanitize_key( (string) $item );
			if ( '' !== $item ) {
				$list[] = $item;
			}
		}
		$actual = sanitize_key( (string) $actual );
		$any    = array() === $list || in_array( 'any', $list, true );
		$hit    = '' !== $actual && ( $any || in_array( $actual, $list, true ) );
		return in_array( (string) $operator, array( 'not_in', 'is_not', 'not_contains' ), true ) ? ! $hit : $hit;
	}

	/**
	 * Write the opt-in session cookie. Carries one assistant key; never a URL, IP or identifier.
	 *
	 * @param string $assistant Assistant key.
	 * @return void
	 */
	private static function write_cookie( $assistant ) {
		if ( ! self::is_known_assistant( $assistant ) ) {
			return;
		}
		if ( isset( $_COOKIE[ self::COOKIE ] ) && (string) $_COOKIE[ self::COOKIE ] === $assistant ) {
			return;
		}
		$args = array(
			'name'     => self::COOKIE,
			'value'    => $assistant,
			'expires'  => 0,
			'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '',
			'secure'   => function_exists( 'is_ssl' ) ? (bool) is_ssl() : false,
			'httponly' => true,
			'samesite' => 'Lax',
		);
		/**
		 * Short-circuit the cookie write (consent managers, tests). Return true when handled.
		 *
		 * @param bool                 $handled Default false.
		 * @param array<string, mixed> $args    Cookie attributes.
		 */
		if ( (bool) apply_filters( 'rwgc_ai_referral_write_cookie', false, $args ) ) {
			return;
		}
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$args['name'],
			$args['value'],
			array(
				'expires'  => $args['expires'],
				'path'     => $args['path'],
				'domain'   => $args['domain'],
				'secure'   => $args['secure'],
				'httponly' => $args['httponly'],
				'samesite' => $args['samesite'],
			)
		);
		$_COOKIE[ self::COOKIE ] = $assistant;
	}
}
