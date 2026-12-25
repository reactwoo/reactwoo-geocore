<?php
/**
 * RG-102: registry of agent write capabilities (shared by every satellite).
 *
 * Satellites register write *capabilities* here; Core turns them into
 * WordPress Abilities (MCP) and runs every call through one policy, one audit
 * store and one set of rate limits. Satellites never register write abilities
 * themselves.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agent write capability registry.
 */
final class RWGC_Agent_Write_Registry {

	/**
	 * Write groups. Each has an entitlement key, a dedicated WordPress
	 * capability and its own kill switch.
	 */
	const GROUPS = array( 'targeting', 'page_versions', 'experiments', 'commerce' );

	/**
	 * Areas no v1 agent write may touch (approved commerce scope). Compared
	 * after normalising case, spacing, punctuation and plurals.
	 */
	const FORBIDDEN_AREAS = array( 'prices', 'discounts', 'coupons', 'checkout', 'payments', 'shipping', 'tax', 'orders', 'inventory' );

	/** Normalised forms (and synonyms) of the forbidden areas. */
	const FORBIDDEN_TOKENS = array( 'price', 'pricing', 'discount', 'sale', 'coupon', 'checkout', 'payment', 'gateway', 'shipping', 'tax', 'taxation', 'order', 'inventory', 'stock' );

	/**
	 * Only first-party, reviewed ReactWoo plugins may register agent writes.
	 */
	const PROVIDERS = array( 'reactwoo-geocore', 'reactwoo-geocore-pro', 'reactwoo-geo-commerce', 'reactwoo-geo-optimise' );

	/** @var array<string, array<string, mixed>> */
	private static $writes = array();

	/** Constant holding each provider's plugin folder. */
	const PROVIDER_PATHS = array(
		'reactwoo-geocore'      => 'RWGC_PATH',
		'reactwoo-geocore-pro'  => 'RWGCP_PATH',
		'reactwoo-geo-commerce' => 'RWGCM_PATH',
		'reactwoo-geo-optimise' => 'RWGO_PATH',
	);

	/** @var array<string, string> Overrides, for tests. */
	private static $provider_dirs = array();

	/**
	 * For tests: the folder a provider's code must live in.
	 *
	 * @param string      $provider Provider.
	 * @param string|null $dir      Folder, null to clear.
	 * @return void
	 */
	public static function set_provider_dir( $provider, $dir ) {
		if ( null === $dir ) {
			unset( self::$provider_dirs[ (string) $provider ] );
			return;
		}
		self::$provider_dirs[ (string) $provider ] = (string) $dir;
	}

	/**
	 * The loaded plugin folder of a provider ('' when not loaded).
	 *
	 * @param string $provider Provider.
	 * @return string
	 */
	public static function provider_dir( $provider ) {
		$provider = (string) $provider;
		if ( isset( self::$provider_dirs[ $provider ] ) ) {
			return self::$provider_dirs[ $provider ];
		}
		$const = self::PROVIDER_PATHS[ $provider ] ?? '';
		return ( '' !== $const && defined( $const ) ) ? (string) constant( $const ) : '';
	}

	/**
	 * Whether a callable's code is declared in a file inside a folder.
	 *
	 * @param mixed  $callable Callable.
	 * @param string $dir      Folder.
	 * @return bool
	 */
	public static function defined_in( $callable, $dir ) {
		try {
			$file = ( new ReflectionFunction( Closure::fromCallable( $callable ) ) )->getFileName();
		} catch ( \Throwable $e ) {
			return false;
		}
		$file = is_string( $file ) ? realpath( $file ) : false;
		$root = realpath( (string) $dir );
		if ( false === $file || false === $root ) {
			return false;
		}
		$root = rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		return 0 === strpos( $file, $root );
	}

	/**
	 * Register a write capability.
	 *
	 * Capabilities never write. They describe a draft; Core writes it.
	 *
	 * Required:
	 * - id (dotted), group, label, description, provider;
	 * - input_schema (object schema);
	 * - post_types: non-empty list of post types this capability may write;
	 * - meta_keys: list of meta keys it may write (may be empty);
	 * - prepare: callable( array $input, array $context ) returning a draft
	 *   spec {title?, content?, excerpt?, meta?, post_type?} or WP_Error.
	 *   It must not write anything itself;
	 * - authorize_object: callable( array $input, int $user_id ) => bool, for
	 *   ownership rules beyond post type and WordPress capabilities.
	 * Optional: destructive (bool), touches (list of areas).
	 *
	 * @param array<string, mixed> $def Definition.
	 * @return true|WP_Error
	 */
	public static function register( array $def ) {
		$error = self::validate( $def );
		if ( null !== $error ) {
			return self::error( 'rwgc_agent_write_invalid', $error );
		}
		$id = (string) $def['id'];
		if ( isset( self::$writes[ $id ] ) && self::$writes[ $id ]['provider'] !== (string) $def['provider'] ) {
			return self::error( 'rwgc_agent_write_collision', sprintf( 'Write capability "%s" is already registered by "%s".', $id, self::$writes[ $id ]['provider'] ) );
		}
		$types               = array_values( array_map( 'strval', $def['post_types'] ) );
		self::$writes[ $id ] = array(
			'id'               => $id,
			'group'            => (string) $def['group'],
			'label'            => (string) $def['label'],
			'description'      => (string) $def['description'],
			'provider'         => (string) $def['provider'],
			'object_type'      => $types[0],
			'post_types'       => $types,
			'meta_keys'        => array_values( array_map( 'strval', $def['meta_keys'] ) ),
			'input_schema'     => $def['input_schema'],
			'destructive'      => ! empty( $def['destructive'] ),
			'touches'          => isset( $def['touches'] ) ? array_values( (array) $def['touches'] ) : array(),
			'prepare'          => $def['prepare'],
			'authorize_object' => $def['authorize_object'],
		);
		return true;
	}

	/**
	 * @param array<string, mixed> $def Definition.
	 * @return string|null Error text, null when valid.
	 */
	public static function validate( array $def ) {
		foreach ( array( 'id', 'group', 'label', 'description', 'provider' ) as $k ) {
			if ( empty( $def[ $k ] ) || ! is_string( $def[ $k ] ) ) {
				return "Missing or invalid \"{$k}\".";
			}
		}
		if ( ! in_array( $def['provider'], self::PROVIDERS, true ) ) {
			return 'Only ReactWoo Geo plugins may register agent writes.';
		}
		if ( ! preg_match( '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $def['id'] ) ) {
			return 'The id must be dotted lowercase, for example geo.rule.save_draft.';
		}
		if ( ! in_array( $def['group'], self::GROUPS, true ) ) {
			return 'Unknown group.';
		}
		if ( ! isset( $def['input_schema'] ) || ! is_array( $def['input_schema'] ) || ( $def['input_schema']['type'] ?? '' ) !== 'object' ) {
			return 'The input_schema must be an object schema.';
		}
		if ( empty( $def['post_types'] ) || ! is_array( $def['post_types'] ) ) {
			return 'Declare the post_types this capability may write.';
		}
		foreach ( $def['post_types'] as $t ) {
			if ( ! is_string( $t ) || ! preg_match( '/^[a-z0-9_\-]{1,20}$/', $t ) || in_array( $t, array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'user_request', 'wp_global_styles', 'wp_template', 'wp_template_part', 'wp_navigation', 'product', 'product_variation', 'shop_order', 'shop_coupon', 'shop_order_refund' ), true ) ) {
				return 'Post type not allowed for agent writes.';
			}
		}
		if ( ! isset( $def['meta_keys'] ) || ! is_array( $def['meta_keys'] ) ) {
			return 'Declare meta_keys (may be empty).';
		}
		foreach ( $def['meta_keys'] as $m ) {
			if ( ! is_string( $m ) || '' === $m || self::is_forbidden_area( $m ) || preg_match( '/^_(edit_|wp_|thumbnail_id$)/', $m ) ) {
				return 'Meta key not allowed for agent writes.';
			}
		}
		foreach ( array( 'prepare', 'authorize_object' ) as $k ) {
			if ( ! isset( $def[ $k ] ) || ! is_callable( $def[ $k ] ) ) {
				return "Missing callable \"{$k}\".";
			}
		}
		if ( isset( $def['execute'] ) ) {
			return 'Capabilities do not write: provide prepare(), not execute().';
		}
		// The provider name alone proves nothing: the code itself must live in
		// that plugin's own folder.
		$dir = self::provider_dir( $def['provider'] );
		foreach ( array( 'prepare', 'authorize_object' ) as $k ) {
			if ( '' === $dir || ! self::defined_in( $def[ $k ], $dir ) ) {
				return "The \"{$k}\" code must be part of the {$def['provider']} plugin.";
			}
		}
		$touches = isset( $def['touches'] ) ? (array) $def['touches'] : array();
		$bad     = array();
		foreach ( $touches as $area ) {
			if ( ! is_string( $area ) || self::is_forbidden_area( $area ) ) {
				$bad[] = is_string( $area ) ? trim( $area ) : '(invalid)';
			}
		}
		if ( array() !== $bad ) {
			return 'Agent writes may not touch: ' . implode( ', ', $bad ) . '.';
		}
		return null;
	}

	/**
	 * Whether an area name falls in the forbidden scope, ignoring case,
	 * spacing, punctuation and plural endings.
	 *
	 * @param string $area Area.
	 * @return bool
	 */
	public static function is_forbidden_area( $area ) {
		$words = preg_split( '/[^a-z]+/', strtolower( (string) $area ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( (array) $words as $w ) {
			foreach ( array( $w, preg_replace( '/(es|s)$/', '', $w ), preg_replace( '/s$/', '', $w ) ) as $form ) {
				if ( in_array( $form, self::FORBIDDEN_TOKENS, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @param string $id Id.
	 * @return array<string, mixed>|null
	 */
	public static function get( $id ) {
		$id = (string) $id;
		return isset( self::$writes[ $id ] ) ? self::$writes[ $id ] : null;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function all() {
		return self::$writes;
	}

	/**
	 * Entitlement key for a group.
	 *
	 * @param string $group Group.
	 * @return string
	 */
	public static function entitlement_key( $group ) {
		return 'mcp.write.' . (string) $group;
	}

	/**
	 * Dedicated WordPress capability for a group (granted by an admin; no role
	 * has it by default).
	 *
	 * @param string $group Group.
	 * @return string
	 */
	public static function wp_capability( $group ) {
		return 'reactwoo_agent_write_' . (string) $group;
	}

	/**
	 * For tests.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$writes = array();
	}

	/**
	 * @param string $code Code.
	 * @param string $msg  Message.
	 * @return WP_Error|true
	 */
	private static function error( $code, $msg ) {
		if ( class_exists( 'WP_Error' ) ) {
			return new WP_Error( $code, $msg );
		}
		throw new InvalidArgumentException( $msg );
	}
}
