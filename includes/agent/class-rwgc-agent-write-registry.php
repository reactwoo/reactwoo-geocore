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
	 * Areas no v1 agent write may touch (approved commerce scope).
	 */
	const FORBIDDEN_AREAS = array( 'prices', 'coupons', 'checkout', 'payments', 'shipping', 'tax', 'orders', 'inventory' );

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
		foreach ( array( 'execute', 'authorize_object', 'current_revision' ) as $k ) {
			if ( ! isset( $def[ $k ] ) || ! is_callable( $def[ $k ] ) ) {
				return "Missing callable \"{$k}\".";
			}
		}
		$touches = isset( $def['touches'] ) ? (array) $def['touches'] : array();
		$bad     = array_values( array_intersect( array_map( 'strval', $touches ), self::FORBIDDEN_AREAS ) );
		if ( array() !== $bad ) {
			return 'Agent writes may not touch: ' . implode( ', ', $bad ) . '.';
		}
		return null;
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
