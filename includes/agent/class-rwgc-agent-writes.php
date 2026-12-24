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
	);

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

			$store->finish(
				$audit_id,
				'applied',
				array(
					'object_id'      => (string) $result['object_id'],
					'revision_after' => (string) $result['revision'],
				)
			);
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
