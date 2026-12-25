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
		'idempotency_key_required' => 422,
		'idempotency_conflict'  => 409,
		'idempotency_unresolved' => 409,
		'invalid_spec'          => 422,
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
		if ( ! self::$in_flight || ! is_array( $data ) ) {
			return $data;
		}
		$id = isset( $data['ID'] ) ? (int) $data['ID'] : 0;
		if ( $id > 0 ) {
			$current = RWGC_Agent_Draft_Store::status( $id );
			if ( in_array( $current, RWGC_Agent_Write_Guard::LIVE, true ) ) {
				RWGC_Agent_Write_Guard::note( 'live_post_write' );
				throw new RWGC_Agent_Publish_Prevented( 'A live item cannot be changed during an agent write.' );
			}
		}
		if ( isset( $data['post_status'] ) && in_array( $data['post_status'], array( 'publish', 'future', 'private' ), true ) ) {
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

	/** @var array<int, true> Posts saved while an agent write ran. */
	private static $touched = array();

	/**
	 * save_post listener: remember every post saved during an agent write, so
	 * all of them are checked afterwards, not only the intended target.
	 *
	 * @param int $post_id Post.
	 * @return void
	 */
	public static function note_saved_post( $post_id ) {
		if ( self::$in_flight && (int) $post_id > 0 ) {
			self::$touched[ (int) $post_id ] = true;
		}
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

			// Idempotency: a key already used by this agent is never executed
			// again. A matching applied write is replayed (no mutation), so the
			// revision and rate-limit checks, which a replay cannot affect, are
			// waived for it; every other check still applies.
			$key   = is_string( $input['idempotency_key'] ?? null ) ? $input['idempotency_key'] : '';
			$prior = ( '' !== $key && '' !== (string) $agent_id ) ? $store->find_by_idempotency( (string) $agent_id, $key ) : null;
			if ( null !== $prior ) {
				$waivable = in_array( $decision['reason'], array( 'allowed', 'revision_conflict', 'rate_limited_site', 'rate_limited_agent' ), true );
				if ( ! $waivable ) {
					return self::error( $decision['reason'], RWGC_Agent_Write_Policy::message( $decision['reason'] ) );
				}
				if ( 'applied' === ( $prior['outcome'] ?? '' ) && ( $prior['input_digest'] ?? '' ) === $row['input_digest'] ) {
					return array(
						'object_id' => (string) $prior['object_id'],
						'revision'  => (string) $prior['revision_after'],
						'status'    => 'draft',
						'audit_id'  => (int) $prior['id'],
						'replayed'  => true,
					);
				}
				if ( 'applied' === ( $prior['outcome'] ?? '' ) ) {
					return self::error( 'idempotency_conflict', __( 'This idempotency_key was already used for a different change. Use a new key for a new change.', 'reactwoo-geocore' ) );
				}
				return self::error( 'idempotency_unresolved', __( 'An earlier attempt with this idempotency_key did not finish cleanly, so it will not be run again. An administrator should check the agent audit log.', 'reactwoo-geocore' ) );
			}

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

			$target = empty( $input['object_id'] ) ? 0 : (int) $input['object_id'];
			$ctx    = array(
				'agent_id'  => (string) $agent_id,
				'user_id'   => $user_id,
				'audit_id'  => $audit_id,
				'object_id' => $target,
			);
			$payload = $input;
			unset( $payload['confirm'], $payload['expected_revision'], $payload['idempotency_key'], $payload['status'] );

			// 1. The capability describes the change. It must not write; if it
			// does, the publish guard is already on and the post is checked below.
			$live_before     = RWGC_Agent_Draft_Store::live_snapshot();
			self::$touched   = array();
			self::$in_flight = true;
			RWGC_Agent_Write_Guard::begin( 'prepare', $live_before );
			try {
				$spec = call_user_func( $cap['prepare'], $payload, $ctx );
			} catch ( \Throwable $e ) {
				$spec = null;
			} finally {
				self::$in_flight = false;
				RWGC_Agent_Write_Guard::end();
			}
			$stray   = array_values( array_unique( array_merge( array_keys( self::$touched ), RWGC_Agent_Write_Guard::seen() ) ) );
			$refused = RWGC_Agent_Write_Guard::blocked();
			$drift   = RWGC_Agent_Draft_Store::live_drift( $live_before );
			$hooks   = RWGC_Agent_Write_Guard::hooks_changed() || ! RWGC_Agent_Write_Guard::query_guard_intact();
			if ( $hooks ) {
				RWGC_Agent_Write_Guard::note( 'prepare_hooks' );
				$refused = RWGC_Agent_Write_Guard::blocked();
			}
			if ( array() !== $stray || array() !== $refused || array() !== $drift ) {
				// Contract breach: prepare() wrote something. Restore live
				// posts, record it and switch the group off.
				if ( array() !== $drift ) {
					RWGC_Agent_Draft_Store::restore_live( $live_before, $drift );
				}
				foreach ( $stray as $oid ) {
					if ( isset( $live_before[ $oid ] ) ) {
						continue;
					}
					if ( 'draft' !== RWGC_Agent_Draft_Store::status( $oid ) && '' !== RWGC_Agent_Draft_Store::status( $oid ) ) {
						RWGC_Agent_Draft_Store::port()->force_draft( $oid );
					}
				}
				self::trip_group( $cap['group'], $capability_id );
				$store->finish( $audit_id, 'failed', array( 'reason' => 'prepare_wrote', 'object_id' => array() === $stray ? ( array() === $drift ? '' : (string) $drift[0] ) : (string) $stray[0] ) );
				return self::error( 'invalid_spec', __( 'The change tried to write directly instead of describing a draft. It was stopped and agent changes of this kind were switched off.', 'reactwoo-geocore' ) );
			}
			if ( class_exists( 'WP_Error' ) && $spec instanceof WP_Error ) {
				$store->finish( $audit_id, 'failed', array( 'reason' => substr( (string) $spec->get_error_code(), 0, 64 ) ) );
				return $spec;
			}
			$bad = RWGC_Agent_Draft_Store::invalid( $cap, $spec );
			if ( null !== $bad ) {
				$store->finish( $audit_id, 'failed', array( 'reason' => $bad ) );
				return self::error( 'invalid_spec', __( 'The change asked for something agents may not set.', 'reactwoo-geocore' ) );
			}

			// 2. Core writes it, as a draft, before any live state can exist.
			// The guard refuses any SQL or transition that would make a post
			// live while this runs, including from other plugins' hooks.
			$live_before     = RWGC_Agent_Draft_Store::live_snapshot();
			self::$touched   = array();
			self::$in_flight = true;
			RWGC_Agent_Write_Guard::begin( 'apply', $live_before );
			try {
				$applied = RWGC_Agent_Draft_Store::apply( $cap, $spec, $target );
			} catch ( \Throwable $e ) {
				$applied = array( 'ok' => false, 'error' => 'exception', 'object_id' => 0 );
			} finally {
				self::$in_flight = false;
				RWGC_Agent_Write_Guard::end();
			}
			$involved = array_values( array_unique( array_filter( array_merge( array( (int) $applied['object_id'], $target ), array_keys( self::$touched ), RWGC_Agent_Write_Guard::seen() ) ) ) );
			$first    = array() === $involved ? '' : (string) $involved[0];
			$drift    = RWGC_Agent_Draft_Store::live_drift( $live_before );
			if ( ! RWGC_Agent_Write_Guard::query_guard_intact() ) {
				RWGC_Agent_Write_Guard::note( 'guard_removed' );
			}
			if ( RWGC_Agent_Write_Guard::shutdown_changed() ) {
				RWGC_Agent_Write_Guard::note( 'shutdown_hook' );
			}

			// 3. Something tried to publish or change a live item during the
			// write. The guard stopped it before the state changed; switch the
			// group off and fail.
			if ( array() !== RWGC_Agent_Write_Guard::blocked() || array() !== $drift ) {
				$reverted = true;
				if ( array() !== $drift ) {
					$reverted = RWGC_Agent_Draft_Store::restore_live( $live_before, $drift );
				}
				foreach ( $involved as $oid ) {
					if ( isset( $live_before[ $oid ] ) ) {
						continue;
					}
					$status = RWGC_Agent_Draft_Store::status( $oid );
					if ( in_array( $status, RWGC_Agent_Write_Guard::LIVE, true ) ) {
						RWGC_Agent_Draft_Store::port()->force_draft( $oid );
						$reverted = $reverted && 'draft' === RWGC_Agent_Draft_Store::status( $oid );
					}
				}
				self::trip_group( $cap['group'], $capability_id );
				$reason = ( array() !== $drift && ! $reverted ) ? 'publish_revert_failed' : 'publish_prevented';
				$store->finish( $audit_id, 'failed', array( 'reason' => $reason, 'object_id' => array() === $drift ? $first : (string) $drift[0] ) );
				return self::error( 'publish_blocked', __( 'Something tried to make an item live during the change. It was stopped before anything went live, and agent changes of this kind were switched off.', 'reactwoo-geocore' ) );
			}

			// 4. Defence in depth: a newly written object must still be a draft.
			// Revisions (`inherit`) and other non-live statuses are left alone.
			// Previously live posts are restored to their snapshot, never forced
			// to draft.
			$live = array();
			foreach ( $involved as $oid ) {
				if ( isset( $live_before[ $oid ] ) ) {
					continue;
				}
				$status = RWGC_Agent_Draft_Store::status( $oid );
				if ( in_array( $status, RWGC_Agent_Write_Guard::LIVE, true ) ) {
					$live[] = (int) $oid;
				}
			}
			if ( array() !== $live ) {
				$reverted = true;
				foreach ( $live as $oid ) {
					RWGC_Agent_Draft_Store::port()->force_draft( $oid );
					$reverted = $reverted && 'draft' === RWGC_Agent_Draft_Store::status( $oid );
				}
				self::trip_group( $cap['group'], $capability_id );
				$store->finish( $audit_id, 'failed', array( 'reason' => $reverted ? 'publish_reverted' : 'publish_revert_failed', 'object_id' => (string) $live[0] ) );
				return self::error( 'publish_blocked', $reverted
					? __( 'Something made the item live during the change. It was put back to draft and agent changes of this kind were switched off.', 'reactwoo-geocore' )
					: __( 'Something made the item live during the change and it could not be put back to draft. Agent changes of this kind were switched off. Check this item now.', 'reactwoo-geocore' ) );
			}

			if ( ! $applied['ok'] ) {
				$store->finish( $audit_id, 'failed', array( 'reason' => (string) $applied['error'], 'object_id' => $first ) );
				return self::error( 'object_not_draft' === $applied['error'] ? 'object_not_draft' : 'execution_failed', 'object_not_draft' === $applied['error'] ? RWGC_Agent_Write_Policy::message( 'object_not_draft' ) : __( 'The change could not be made.', 'reactwoo-geocore' ) );
			}

			$oid      = (int) $applied['object_id'];
			$revision = RWGC_Agent_Draft_Store::revision( $oid, $cap['meta_keys'] );
			$closing  = array(
				'object_id'      => (string) $oid,
				'revision_after' => $revision,
			);
			if ( ! $store->finish( $audit_id, 'applied', $closing ) && ! $store->finish( $audit_id, 'applied', $closing ) ) {
				// RG102-3: the change is a draft (checked above) but its audit row
				// could not be closed. Do not report success; the pending row
				// stays as evidence and is reconciled later. A retry with the same
				// key is refused (idempotency_unresolved), never re-run.
				return new WP_Error(
					'reactwoo_agent_audit_incomplete',
					__( 'A draft was saved but its audit record could not be completed. An administrator should review the agent audit log.', 'reactwoo-geocore' ),
					array( 'status' => 503, 'reason' => 'audit_incomplete', 'object_id' => (string) $oid, 'audit_id' => $audit_id )
				);
			}
			$row = array_merge( $row, array( 'outcome' => 'applied', 'object_id' => (string) $oid, 'revision_after' => $revision ) );
			self::emit( $row );
			return array(
				'object_id' => (string) $oid,
				'revision'  => $revision,
				'status'    => 'draft',
				'audit_id'  => $audit_id,
			);
		} finally {
			$store->unlock();
		}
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
