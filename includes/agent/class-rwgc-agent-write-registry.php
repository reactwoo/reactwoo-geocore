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
	 * Base WordPress capability each group also needs, so a role downgrade
	 * removes agent access even if the dedicated capability was granted to the
	 * user directly.
	 */
	const BASE_CAPABILITIES = array(
		'targeting'     => 'manage_options',
		'page_versions' => 'edit_pages',
		'experiments'   => 'manage_options',
		'commerce'      => 'manage_woocommerce',
	);

	/** @var array<string, array<string, mixed>> */
	private static $writes = array();

	/**
	 * Register a write capability.
	 *
	 * Required: id (dotted), group, label, description, provider, object_type,
	 * input_schema (object), execute (callable: array $input, array $context
	 * => array|WP_Error; must create or change drafts only), authorize_object
	 * (callable: array $input, int $user_id => bool), current_revision
	 * (callable: array $input => string|null; null when creating).
	 * object_status (callable: string $object_id => string; the object's stored
 * status, normalised so 'draft' means not live), force_draft (callable:
 * string $object_id => bool; puts the stored object back to draft).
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
		self::$writes[ $id ] = array(
			'id'               => $id,
			'group'            => (string) $def['group'],
			'label'            => (string) $def['label'],
			'description'      => (string) $def['description'],
			'provider'         => (string) $def['provider'],
			'object_type'      => (string) $def['object_type'],
			'input_schema'     => $def['input_schema'],
			'destructive'      => ! empty( $def['destructive'] ),
			'touches'          => isset( $def['touches'] ) ? array_values( (array) $def['touches'] ) : array(),
			'execute'          => $def['execute'],
			'authorize_object' => $def['authorize_object'],
			'current_revision' => $def['current_revision'],
			'object_status'    => $def['object_status'],
			'force_draft'      => $def['force_draft'],
		);
		return true;
	}

	/**
	 * @param array<string, mixed> $def Definition.
	 * @return string|null Error text, null when valid.
	 */
	public static function validate( array $def ) {
		foreach ( array( 'id', 'group', 'label', 'description', 'provider', 'object_type' ) as $k ) {
			if ( empty( $def[ $k ] ) || ! is_string( $def[ $k ] ) ) {
				return "Missing or invalid \"{$k}\".";
			}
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
		foreach ( array( 'execute', 'authorize_object', 'current_revision', 'object_status', 'force_draft' ) as $k ) {
			if ( ! isset( $def[ $k ] ) || ! is_callable( $def[ $k ] ) ) {
				return "Missing callable \"{$k}\".";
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
	 * @param string $group Group.
	 * @return string
	 */
	public static function base_capability( $group ) {
		return self::BASE_CAPABILITIES[ (string) $group ] ?? 'manage_options';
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
