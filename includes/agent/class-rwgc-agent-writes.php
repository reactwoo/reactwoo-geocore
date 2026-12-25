<?php
/**
 * RG-102: runs one agent write through lock, policy, audit and the
 * capability's executor.
 *
 * Order: lock -> gather facts -> decide -> (refusal: audit denial, return
 * error) -> store pending audit row (fail closed) -> execute -> verify the
 * result is a draft -> close the audit row -> unlock.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agent write runner.
 */
final class RWGC_Agent_Writes {

	/** HTTP status per refusal. */
	const STATUS = array(
		'unknown_capability'    => 404,
		'agent_unauthenticated' => 401,
		'revision_required'     => 409,
		'revision_conflict'     => 409,
		'rate_limited_site'     => 429,
		'rate_limited_agent'    => 429,
		'audit_unavailable'     => 503,
		'entitlement_stale'     => 503,
		'busy'                  => 503,
		'draft_only'            => 422,
		'confirmation_required' => 422,
		'invalid_result'        => 500,
		'execution_failed'      => 500,
		'object_not_draft'      => 409,
		'publish_blocked'       => 500,
		'audit_incomplete'      => 503,
	);

	/** Whether an agent write is running in this request. */
	private static $in_flight = false;

	/**
	 * Defence in depth for post-based objects: while an agent write runs, no
	 * post can be saved as published, scheduled or private.
	 *
	 * @param array<string, mixed> $data Post data.
	 * @return array<string, mixed>
	 */
	public static function guard_post_status( $data ) {
		if ( self::$in_flight && is_array( $data ) && isset( $data['post_status'] ) && in_array( $data['post_status'], array( 'publish', 'future', 'private' ), true ) ) {
			$data['post_status'] = 'draft';
		}
		return $data;
	}

	/**
	 * @return bool
	 */
	public static function in_flight() {
		return self::$in_flight;
	}

	/**
	 * Run from a WordPress Ability call.
	 *
	 * @param string               $capability_id Capability id.
	 * @param array<string, mixed> $input         Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run( $capability_id, $input ) {
		return self::execute(
			(string) $capability_id,
			is_array( $input ) ? $input : array(),
			self::agent_id(),
			RWGC_Agent_Audit::store(),
			array( 'RWGC_Agent_Write_Policy', 'facts' )
		);
	}

	/**
	 * Testable core.
	 *
	 * @param string                 $capability_id Capability id.
	 * @param array<string, mixed>   $input         Input.
	 * @param string                 $agent_id      Authenticated agent.
	 * @param RWGC_Agent_Audit_Store $store         Audit store.
	 * @param callable               $facts         fn( ?array $cap, array $input, string $agent, store ) => facts.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute( $capability_id, array $input, $agent_id, RWGC_Agent_Audit_Store $store, $facts ) {
		$cap     = RWGC_Agent_Write_Registry::get( $capability_id );
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$row     = RWGC_Agent_Audit::row( $capability_id, is_array( $cap ) ? $cap['group'] : '', $agent_id, $user_id, $input, is_array( $cap ) ? $cap['object_type'] : '' );

		if ( ! $store->lock() ) {
			return self::error( 'busy', __( 'Another agent change is in progress. Try again shortly.', 'reactwoo-geocore' ) );
		}
		try {
			$decision = RWGC_Agent_Write_Policy::decide( call_user_func( $facts, $cap, $input, (string) $agent_id, $store ) );
			if ( ! $decision['allowed'] ) {
				$row['reason'] = $decision['reason'];
				$store->deny( $row );
				self::emit( $row );
				return self::error( $decision['reason'], RWGC_Agent_Write_Policy::message( $decision['reason'] ) );
			}

			$audit_id = $store->begin( $row );
			if ( $audit_id <= 0 ) {
				// Fail closed: no durable evidence, no change.
				return self::error( 'audit_unavailable', RWGC_Agent_Write_Policy::message( 'audit_unavailable' ) );
			}

			$payload = $input;
			unset( $payload['confirm'], $payload['expected_revision'] );
			$payload['status'] = 'draft';
			self::$in_flight = true;
			try {
				$result = call_user_func(
					$cap['execute'],
					$payload,
					array(
						'agent_id' => (string) $agent_id,
						'user_id'  => $user_id,
						'audit_id' => $audit_id,
					)
				);
			} catch ( \Throwable $e ) {
				$result = null;
				$thrown = true;
			} finally {
				self::$in_flight = false;
			}

			// RG102-1: never trust the executor's word. Check what is stored,
			// for the object it names and the object the call targeted.
			$targets = array();
			foreach ( array( is_array( $result ) ? ( $result['object_id'] ?? '' ) : '', $input['object_id'] ?? '' ) as $oid ) {
				if ( is_scalar( $oid ) && '' !== (string) $oid ) {
					$targets[ (string) $oid ] = true;
				}
			}
			$live = array();
			foreach ( array_map( 'strval', array_keys( $targets ) ) as $oid ) {
				if ( 'draft' !== self::stored_status( $cap, $oid ) ) {
					$live[] = $oid;
				}
			}
			if ( array() !== $live ) {
				$reverted = true;
				foreach ( $live as $oid ) {
					try {
						call_user_func( $cap['force_draft'], $oid );
					} catch ( \Throwable $e ) {
						unset( $e );
					}
					$reverted = $reverted && 'draft' === self::stored_status( $cap, $oid );
				}
				self::trip_group( $cap['group'], $capability_id );
				$store->finish( $audit_id, 'failed', array( 'reason' => $reverted ? 'publish_reverted' : 'publish_revert_failed', 'object_id' => $live[0] ) );
				return self::error( 'publish_blocked', $reverted
					? __( 'The change tried to make something live. It was put back to draft and agent changes of this kind were switched off.', 'reactwoo-geocore' )
					: __( 'The change made something live and it could not be put back to draft. Agent changes of this kind were switched off. Check this item now.', 'reactwoo-geocore' ) );
			}

			if ( ! empty( $thrown ) ) {
				$store->finish( $audit_id, 'failed', array( 'reason' => 'exception' ) );
				return self::error( 'execution_failed', __( 'The change could not be made.', 'reactwoo-geocore' ) );
			}

			if ( class_exists( 'WP_Error' ) && $result instanceof WP_Error ) {
				$store->finish( $audit_id, 'failed', array( 'reason' => substr( (string) $result->get_error_code(), 0, 64 ) ) );
				return $result;
			}
			if ( ! is_array( $result ) || 'draft' !== ( $result['status'] ?? null ) || empty( $result['object_id'] ) || empty( $result['revision'] ) ) {
				// Contract breach by the executor: recorded, reported, never silent.
				$store->finish( $audit_id, 'failed', array( 'reason' => 'invalid_result' ) );
				return self::error( 'invalid_result', __( 'The change did not return a draft with a revision.', 'reactwoo-geocore' ) );
			}

			$closing = array(
				'object_id'      => (string) $result['object_id'],
				'revision_after' => (string) $result['revision'],
			);
			if ( ! $store->finish( $audit_id, 'applied', $closing ) && ! $store->finish( $audit_id, 'applied', $closing ) ) {
				// RG102-3: the change is a draft (checked above) but its audit row
				// could not be closed. Do not report success; the pending row
				// stays as evidence and is reconciled later.
				return new WP_Error(
					'reactwoo_agent_audit_incomplete',
					__( 'A draft was saved but its audit record could not be completed. An administrator should review the agent audit log.', 'reactwoo-geocore' ),
					array( 'status' => 503, 'reason' => 'audit_incomplete', 'object_id' => (string) $result['object_id'], 'audit_id' => $audit_id )
				);
			}
			$row = array_merge( $row, array( 'outcome' => 'applied', 'object_id' => (string) $result['object_id'], 'revision_after' => (string) $result['revision'] ) );
			self::emit( $row );
			return array(
				'object_id' => (string) $result['object_id'],
				'revision'  => (string) $result['revision'],
				'status'    => 'draft',
				'audit_id'  => $audit_id,
			);
		} finally {
			$store->unlock();
		}
	}

	/**
	 * Stored status as reported by the capability; anything unreadable is
	 * treated as live.
	 *
	 * @param array<string, mixed> $cap Capability.
	 * @param string               $oid Object id.
	 * @return string
	 */
	private static function stored_status( array $cap, $oid ) {
		try {
			$status = call_user_func( $cap['object_status'], (string) $oid );
		} catch ( \Throwable $e ) {
			return 'unknown';
		}
		return is_string( $status ) ? $status : 'unknown';
	}

	/**
	 * Switch a group off after a contract breach (turning off is always safe).
	 *
	 * @param string $group         Group.
	 * @param string $capability_id Capability.
	 * @return void
	 */
	private static function trip_group( $group, $capability_id ) {
		if ( function_exists( 'get_option' ) && function_exists( 'update_option' ) ) {
			$groups = get_option( RWGC_Agent_Write_Policy::OPTION_GROUPS, array() );
			$groups = is_array( $groups ) ? $groups : array();
			$groups[ (string) $group ] = false;
			update_option( RWGC_Agent_Write_Policy::OPTION_GROUPS, $groups, false );
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'reactwoo_agent_write_contract_breach', (string) $group, (string) $capability_id );
		}
	}

	/**
	 * Agent identity: an application password is required (a revocable,
	 * per-agent credential). A browser session is not an agent.
	 *
	 * @return string '' when not authenticated as an agent.
	 */
	public static function agent_id() {
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) || ! function_exists( 'get_current_user_id' ) ) {
			return '';
		}
		$uuid = rest_get_authenticated_app_password();
		$user = (int) get_current_user_id();
		if ( ! is_string( $uuid ) || '' === $uuid || $user <= 0 ) {
			return '';
		}
		return 'user:' . $user . ':app:' . $uuid;
	}

	/**
	 * Local hook for each audited outcome (no secrets in $row). Decision Cloud
	 * forwarding attaches here once its contract is agreed.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return void
	 */
	private static function emit( array $row ) {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'reactwoo_agent_write_audited', $row );
		}
	}

	/**
	 * @param string $reason Reason.
	 * @param string $msg    Message.
	 * @return WP_Error
	 */
	private static function error( $reason, $msg ) {
		return new WP_Error( 'reactwoo_agent_' . $reason, $msg, array( 'status' => self::STATUS[ $reason ] ?? 403, 'reason' => $reason ) );
	}
}
