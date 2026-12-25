<?php
/**
 * RG-102: the single policy every agent write passes through.
 *
 * decide() is pure: it takes a facts array and returns a reason code. facts()
 * gathers those facts from WordPress, so the order of checks and every refusal
 * can be tested without WordPress.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agent write policy.
 */
final class RWGC_Agent_Write_Policy {

	/** Global kill switch (default off). */
	const OPTION_ENABLED = 'reactwoo_agent_writes_enabled';

	/** Per-group switches: array<group, bool> (default all off). */
	const OPTION_GROUPS = 'reactwoo_agent_write_groups';

	/** Maximum entitlement snapshot age for any agent write, seconds. */
	const MAX_SNAPSHOT_AGE = 900;

	/** Site-wide writes per minute. */
	const LIMIT_SITE_PER_MINUTE = 10;

	/** Writes per agent per site per UTC day. */
	const LIMIT_AGENT_PER_DAY = 100;

	/**
	 * Reasons, in the order they are checked. Every refusal carries exactly
	 * one of these. 'allowed' is the only success.
	 */
	const REASONS = array(
		'writes_disabled',
		'group_disabled',
		'unknown_capability',
		'agent_unauthenticated',
		'idempotency_key_required',
		'capability_missing',
		'cloud_managed',
		'not_entitled',
		'entitlement_stale',
		'draft_only',
		'confirmation_required',
		'object_forbidden',
		'object_not_draft',
		'revision_required',
		'revision_conflict',
		'rate_limited_site',
		'rate_limited_agent',
		'audit_unavailable',
	);

	/**
	 * Decide. Facts keys (all required; missing facts fail closed):
	 * enabled, group_enabled, capability_known, agent_id, idempotency_key, user_can,
	 * management_mode, entitled, snapshot_age (int|null), requested_status,
	 * destructive, confirm, object_allowed, creating, object_is_draft, expected_revision,
	 * current_revision, site_writes_last_minute, agent_writes_today,
	 * audit_available.
	 *
	 * @param array<string, mixed> $f Facts.
	 * @return array{allowed:bool, reason:string}
	 */
	public static function decide( array $f ) {
		$deny = static function ( $reason ) {
			return array( 'allowed' => false, 'reason' => $reason );
		};
		if ( true !== ( $f['enabled'] ?? null ) ) {
			return $deny( 'writes_disabled' );
		}
		if ( true !== ( $f['group_enabled'] ?? null ) ) {
			return $deny( 'group_disabled' );
		}
		if ( true !== ( $f['capability_known'] ?? null ) ) {
			return $deny( 'unknown_capability' );
		}
		if ( ! is_string( $f['agent_id'] ?? null ) || '' === $f['agent_id'] ) {
			return $deny( 'agent_unauthenticated' );
		}
		if ( ! is_string( $f['idempotency_key'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_\-]{16,64}$/', $f['idempotency_key'] ) ) {
			return $deny( 'idempotency_key_required' );
		}
		if ( true !== ( $f['user_can'] ?? null ) ) {
			return $deny( 'capability_missing' );
		}
		if ( 'local' !== ( $f['management_mode'] ?? null ) ) {
			return $deny( 'cloud_managed' );
		}
		if ( true !== ( $f['entitled'] ?? null ) ) {
			return $deny( 'not_entitled' );
		}
		$age = $f['snapshot_age'] ?? null;
		if ( ! is_int( $age ) || $age < 0 || $age > self::MAX_SNAPSHOT_AGE ) {
			return $deny( 'entitlement_stale' );
		}
		if ( 'draft' !== ( $f['requested_status'] ?? null ) ) {
			return $deny( 'draft_only' );
		}
		if ( true === ( $f['destructive'] ?? true ) && true !== ( $f['confirm'] ?? null ) ) {
			return $deny( 'confirmation_required' );
		}
		if ( true !== ( $f['object_allowed'] ?? null ) ) {
			return $deny( 'object_forbidden' );
		}
		if ( true !== ( $f['creating'] ?? null ) && true !== ( $f['object_is_draft'] ?? null ) ) {
			// Agents never edit a live object; they make a new draft instead.
			return $deny( 'object_not_draft' );
		}
		if ( true !== ( $f['creating'] ?? null ) ) {
			$expected = $f['expected_revision'] ?? null;
			if ( ! is_string( $expected ) || '' === $expected ) {
				return $deny( 'revision_required' );
			}
			$current = $f['current_revision'] ?? null;
			if ( ! is_string( $current ) || ! hash_equals( $current, $expected ) ) {
				return $deny( 'revision_conflict' );
			}
		}
		if ( ! is_int( $f['site_writes_last_minute'] ?? null ) || $f['site_writes_last_minute'] >= self::LIMIT_SITE_PER_MINUTE ) {
			return $deny( 'rate_limited_site' );
		}
		if ( ! is_int( $f['agent_writes_today'] ?? null ) || $f['agent_writes_today'] >= self::LIMIT_AGENT_PER_DAY ) {
			return $deny( 'rate_limited_agent' );
		}
		if ( true !== ( $f['audit_available'] ?? null ) ) {
			return $deny( 'audit_unavailable' );
		}
		return array( 'allowed' => true, 'reason' => 'allowed' );
	}

	/**
	 * Whether writes for a group are switched on (no user checks). Used to
	 * decide whether to list write abilities at all.
	 *
	 * @param string $group Group.
	 * @return bool
	 */
	public static function group_switched_on( $group ) {
		if ( true !== self::bool_option( self::OPTION_ENABLED ) ) {
			return false;
		}
		$groups = function_exists( 'get_option' ) ? get_option( self::OPTION_GROUPS, array() ) : array();
		return is_array( $groups ) && true === ( $groups[ (string) $group ] ?? false );
	}

	/**
	 * Gather facts from WordPress for one call.
	 *
	 * @param array<string, mixed>|null $cap      Registry row (null if unknown).
	 * @param array<string, mixed>      $input    Ability input.
	 * @param string                    $agent_id Authenticated agent id ('' if none).
	 * @param RWGC_Agent_Audit_Store    $audit    Audit store.
	 * @return array<string, mixed>
	 */
	public static function facts( $cap, array $input, $agent_id, RWGC_Agent_Audit_Store $audit ) {
		$group    = is_array( $cap ) ? (string) $cap['group'] : '';
		$user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$creating = is_array( $cap ) && empty( $input['object_id'] );
		$of  = self::object_facts( $cap, $input, $user_id );
		$now = time();
		return array(
			'enabled'                 => true === self::bool_option( self::OPTION_ENABLED ),
			'group_enabled'           => '' !== $group && self::group_switched_on( $group ),
			'capability_known'        => is_array( $cap ),
			'agent_id'                => (string) $agent_id,
			'user_can'                => '' !== $group && self::user_can_group( $group ) && $of['object_capability'],
			'idempotency_key'         => isset( $input['idempotency_key'] ) && is_string( $input['idempotency_key'] ) ? $input['idempotency_key'] : '',
			'management_mode'         => self::management_mode(),
			'entitled'                => '' !== $group && class_exists( 'RWGC_Entitlements', false ) && RWGC_Entitlements::allows( RWGC_Agent_Write_Registry::entitlement_key( $group ) ),
			'snapshot_age'            => '' === $group ? null : RWGC_Agent_Entitlement_Snapshot::age_for( RWGC_Agent_Write_Registry::entitlement_key( $group ), $now ),
			'requested_status'        => isset( $input['status'] ) ? (string) $input['status'] : 'draft',
			'destructive'             => is_array( $cap ) ? (bool) $cap['destructive'] : true,
			'confirm'                 => true === ( $input['confirm'] ?? null ),
			'object_allowed'          => $of['object_allowed'],
			'creating'                => $creating,
			'object_is_draft'         => $of['object_is_draft'],
			'expected_revision'       => isset( $input['expected_revision'] ) ? (string) $input['expected_revision'] : null,
			'current_revision'        => $of['current_revision'],
			'site_writes_last_minute' => $audit->count_applied_since( $now - 60, null ),
			'agent_writes_today'      => $audit->count_applied_since( (int) strtotime( gmdate( 'Y-m-d 00:00:00', $now ) . ' UTC' ), (string) $agent_id ),
			'audit_available'         => $audit->available(),
		);
	}

	/**
	 * The dedicated group capability. Per call, the policy also requires
	 * WordPress's own capability for the object (create posts of the type, or
	 * edit this post), so a role downgrade removes access without requiring
	 * broad rights such as manage_options.
	 *
	 * @param string $group Group.
	 * @return bool
	 */
	public static function user_can_group( $group ) {
		return function_exists( 'current_user_can' )
			&& current_user_can( RWGC_Agent_Write_Registry::wp_capability( $group ) );
	}

	/**
	 * Facts about the target object, read from Core's draft store only:
	 * WordPress's own capability for it, ownership (post type + the
	 * capability's rule), stored status and Core-computed revision.
	 *
	 * @param array<string, mixed>|null $cap     Capability.
	 * @param array<string, mixed>      $input   Input.
	 * @param int                       $user_id User.
	 * @return array{object_capability:bool, object_allowed:bool, object_is_draft:bool, current_revision:string|null}
	 */
	public static function object_facts( $cap, array $input, $user_id ) {
		$out = array( 'object_capability' => false, 'object_allowed' => false, 'object_is_draft' => false, 'current_revision' => null );
		if ( ! is_array( $cap ) ) {
			return $out;
		}
		$port = RWGC_Agent_Draft_Store::port();
		if ( empty( $input['object_id'] ) ) {
			// Least privilege: WordPress's own "create posts of this type".
			$out['object_capability'] = $port->can_create( $cap['post_types'][0] );
			$out['object_allowed']    = (bool) call_user_func( $cap['authorize_object'], $input, (int) $user_id );
			return $out;
		}
		$id                       = (int) $input['object_id'];
		$out['object_capability'] = $port->can_edit( $id );
		$out['object_allowed']    = RWGC_Agent_Draft_Store::owns( $cap, $id ) && (bool) call_user_func( $cap['authorize_object'], $input, (int) $user_id );
		if ( $out['object_allowed'] ) {
			// Core reads status and revision itself; capabilities don't report them.
			$out['object_is_draft']  = 'draft' === RWGC_Agent_Draft_Store::status( $id );
			$out['current_revision'] = RWGC_Agent_Draft_Store::revision( $id, $cap['meta_keys'] );
		}
		return $out;
	}

	/**
	 * 'local' or 'cloud'. Anything unreadable counts as cloud (fail closed).
	 *
	 * @return string
	 */
	public static function management_mode() {
		if ( ! class_exists( 'RWGC_Cloud_Connection', false ) ) {
			return 'local';
		}
		if ( function_exists( 'get_option' ) ) {
			$raw = get_option( RWGC_Cloud_Connection::OPTION, false );
			if ( false !== $raw && ! is_array( $raw ) ) {
				return 'cloud';
			}
		}
		// R2-6: only an exact 'local' is local. A stored null, empty or other
		// value counts as Cloud. (A record without the key gets the default.)
		$conn = RWGC_Cloud_Connection::get();
		return is_array( $conn ) && array_key_exists( 'management_mode', $conn ) && 'local' === $conn['management_mode'] ? 'local' : 'cloud';
	}

	/**
	 * Customer-facing text for a reason.
	 *
	 * @param string $reason Reason.
	 * @return string
	 */
	public static function message( $reason ) {
		$t = static function ( $s ) {
			return function_exists( '__' ) ? __( $s, 'reactwoo-geocore' ) : $s; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		};
		switch ( $reason ) {
			case 'writes_disabled':
			case 'group_disabled':
				return $t( 'Agent changes are switched off on this site. An administrator can switch them on in ReactWoo settings.' );
			case 'cloud_managed':
				return $t( 'This site is managed in ReactWoo Cloud. Make this change in Cloud.' );
			case 'not_entitled':
				return $t( 'Your ReactWoo plan does not include agent changes of this kind.' );
			case 'entitlement_stale':
				return $t( 'Your ReactWoo plan could not be confirmed recently. Try again in a few minutes.' );
			case 'draft_only':
				return $t( 'Agents can create drafts only. A person must review and publish them.' );
			case 'confirmation_required':
				return $t( 'This change removes something. Send confirm: true to go ahead.' );
			case 'idempotency_key_required':
				return $t( 'Send an idempotency_key (16 to 64 letters, digits, - or _) that is unique to this change, so a retry can never make it twice.' );
			case 'object_not_draft':
				return $t( 'Agents can only change drafts. Create a new draft instead of changing the live version.' );
			case 'revision_required':
			case 'revision_conflict':
				return $t( 'This item changed since it was read. Read it again and retry with its current revision.' );
			case 'rate_limited_site':
			case 'rate_limited_agent':
				return $t( 'Too many agent changes. Try again later.' );
			case 'audit_unavailable':
				return $t( 'The change could not be recorded in the audit log, so it was not made.' );
		}
		return $t( 'You do not have permission to make this change.' );
	}

	/**
	 * @param string $name Option.
	 * @return bool|null
	 */
	private static function bool_option( $name ) {
		if ( ! function_exists( 'get_option' ) ) {
			return null;
		}
		$v = get_option( $name, false );
		return true === $v || 1 === $v || '1' === $v;
	}
}
