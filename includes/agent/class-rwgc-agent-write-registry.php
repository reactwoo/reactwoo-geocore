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

	/**
	 * Register a write capability.
	 *
	 * Capabilities never write. They describe a draft; Core writes it.
	 *
	 * Decision 433: capabilities are declarative data, executed by Core's
	 * fixed draft handler (RWGC_Agent_Declarative). No callbacks.
	 *
	 * Required:
	 * - id (dotted), group, label, description, provider;
	 * - post_types: non-empty list of post types this capability may write
	 *   (the first is used when creating);
	 * - fields and/or meta declarations (see RWGC_Agent_Declarative).
	 * Optional: destructive (bool), touches (list of areas).
	 * Core derives the input schema and the meta keys from the declarations.
	 * Object permission is Core's: create needs the post type's create
	 * capability; update needs edit_post, the provider's ownership and an
	 * allowed post type.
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
			'meta_keys'        => array_values( array_map( 'strval', array_keys( isset( $def['meta'] ) ? (array) $def['meta'] : array() ) ) ),
			'fields'           => isset( $def['fields'] ) ? (array) $def['fields'] : array(),
			'meta'             => isset( $def['meta'] ) ? (array) $def['meta'] : array(),
			'scope'            => ( isset( $def['scope'] ) && 'any_draft' === $def['scope'] ) ? 'any_draft' : 'own_drafts',
			'destructive'      => ! empty( $def['destructive'] ),
			'touches'          => isset( $def['touches'] ) ? array_values( (array) $def['touches'] ) : array(),
		);
		self::$writes[ $id ]['input_schema'] = RWGC_Agent_Declarative::schema( self::$writes[ $id ] );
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
		// Decision 433: data only. No callbacks, objects or own schema.
		// input_schema and meta_keys, if given, are ignored: Core derives both.
		foreach ( array( 'prepare', 'authorize_object', 'execute', 'callback' ) as $k ) {
			if ( array_key_exists( $k, $def ) ) {
				return "\"{$k}\" is not accepted: capabilities are declarative (fields, meta) and Core's own handler writes the draft.";
			}
		}
		$has_object = static function ( $v ) use ( &$has_object ) {
			if ( is_object( $v ) ) {
				return true;
			}
			if ( is_array( $v ) ) {
				foreach ( $v as $x ) {
					if ( $has_object( $x ) ) {
						return true;
					}
				}
			}
			return false;
		};
		if ( $has_object( $def ) ) {
			return 'Capability definitions are data only (no objects or callbacks).';
		}
		if ( empty( $def['post_types'] ) || ! is_array( $def['post_types'] ) ) {
			return 'Declare the post_types this capability may write.';
		}
		foreach ( $def['post_types'] as $t ) {
			if ( ! is_string( $t ) || ! preg_match( '/^[a-z0-9_\-]{1,20}$/', $t ) || in_array( $t, array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'user_request', 'wp_global_styles', 'wp_template', 'wp_template_part', 'wp_navigation', 'product', 'product_variation', 'shop_order', 'shop_coupon', 'shop_order_refund' ), true ) ) {
				return 'Post type not allowed for agent writes.';
			}
		}
		if ( isset( $def['scope'] ) && ! in_array( $def['scope'], array( 'own_drafts', 'any_draft' ), true ) ) {
			return 'scope must be own_drafts or any_draft.';
		}
		$declared = RWGC_Agent_Declarative::invalid( $def );
		if ( null !== $declared ) {
			return $declared;
		}
		foreach ( array_keys( isset( $def['meta'] ) ? (array) $def['meta'] : array() ) as $m ) {
			if ( ! is_string( $m ) || '' === $m || self::is_forbidden_area( $m ) || preg_match( '/^_(edit_|wp_|thumbnail_id$|rwgc_agent)/', $m ) ) {
				return 'Meta key not allowed for agent writes.';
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
