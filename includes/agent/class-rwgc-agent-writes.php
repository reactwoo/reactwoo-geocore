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
	public static function guard_post_status( $data, $postarr = array() ) {
		if ( ! self::$in_flight || ! is_array( $data ) ) {
			return $data;
		}
		// R3-4: never change a live post during an agent write (that would
		// take it offline or alter it). Refuse the save before it reaches the
		// database instead of downgrading it.
		$id = is_array( $postarr ) && isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( $id > 0 && in_array( RWGC_Agent_Draft_Store::status( $id ), RWGC_Agent_Write_Guard::LIVE, true ) ) {
			RWGC_Agent_Write_Guard::record( 'live_post_write' );
			throw new RWGC_Agent_Publish_Prevented( 'Live posts cannot be changed during an agent write.' );
		}
		if ( isset( $data['post_status'] ) && in_array( $data['post_status'], RWGC_Agent_Write_Guard::LIVE, true ) ) {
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

	/** @var list<array{store:object, audit_id:int, group:string, capability:string}> Writes this request (R4-1 final check). */
	private static $held_writes = array();

	/** @var array{sum:string, ids:array<int,string>}|null Live set when the last write settled. */
	private static $settled = null;

	/** @var int Times the final check has re-queued itself. */
	private static $final_runs = 0;

	/** @var list<string> Groups switched off in this request. */
	private static $tripped = array();

	/**
	 * Groups switched off in this request (for diagnostics and tests).
	 *
	 * @return list<string>
	 */
	public static function tripped() {
		return self::$tripped;
	}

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

			// Safety nets (R3-1/R3-2/R3-3): what is live now, and every hook.
			$port         = RWGC_Agent_Draft_Store::port();
			$live_before  = $port instanceof RWGC_Agent_Live_Port ? $port->live_snapshot() : null;
			$hooks_before = RWGC_Agent_Write_Guard::hooks_snapshot();

			// 1. Core's fixed handler builds the draft from the capability's
			// declaration (Decision 433): no extension code runs here. The guard
			// still runs in its read-only "prepare" mode as defence in depth.
			self::$touched   = array();
			self::$in_flight = true;
			RWGC_Agent_Write_Guard::begin( 'prepare' );
			try {
				// Decision 433: Core's own fixed handler; no extension code runs here.
				$built = RWGC_Agent_Declarative::build( $cap, $payload, $target > 0 );
				$spec  = $built['ok'] ? $built['spec'] : ( class_exists( 'WP_Error' ) ? new WP_Error( 'rwgc_agent_invalid_input', RWGC_Agent_Writes::input_message( $built ), array( 'status' => 400, 'reason' => (string) $built['error'], 'field' => (string) $built['field'] ) ) : null );
			} catch ( \Throwable $e ) {
				$spec = null;
			} finally {
				self::$in_flight = false;
				RWGC_Agent_Write_Guard::end();
			}
			$stray   = array_values( array_unique( array_merge( array_keys( self::$touched ), RWGC_Agent_Write_Guard::seen() ) ) );
			$refused = RWGC_Agent_Write_Guard::blocked();
			// R3-2: prepare() may not register or remove hooks (deferred work
			// such as a shutdown callback, or removing the guard). Undo them.
			$hooked  = RWGC_Agent_Write_Guard::hooks_restore( $hooks_before );
			$changed = self::live_changes( $live_before );
			if ( array() !== $stray || array() !== $refused || array() !== $hooked || null !== $changed ) {
				// Contract breach: prepare() wrote something. Revert anything
				// live, record it and switch the group off.
				self::revert_live( $changed, $stray, $live_before );
				self::trip_group( $cap['group'], $capability_id );
				$store->finish( $audit_id, 'failed', array( 'reason' => 'prepare_wrote', 'object_id' => array() === $stray ? '' : (string) $stray[0] ) );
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
			self::$touched   = array();
			self::$in_flight = true;
			$apply_hooks = RWGC_Agent_Write_Guard::hooks_snapshot();
			RWGC_Agent_Write_Guard::begin( 'apply' );
			RWGC_Agent_Write_Guard::allow( $target ); // Only Core's own draft may change (R3-3).
			try {
				$applied = RWGC_Agent_Draft_Store::apply( $cap, $spec, $target );
			} catch ( \Throwable $e ) {
				$applied = array( 'ok' => false, 'error' => 'exception', 'object_id' => 0 );
			} finally {
				self::$in_flight = false;
				RWGC_Agent_Write_Guard::end();
			}
			$own      = array_values( array_unique( array_filter( array_merge( array( (int) $applied['object_id'], $target ), RWGC_Agent_Write_Guard::allowed() ) ) ) );
			$involved = array_values( array_unique( array_filter( array_merge( $own, array_keys( self::$touched ), RWGC_Agent_Write_Guard::seen() ) ) ) );
			$first    = array() === $own ? ( array() === $involved ? '' : (string) $involved[0] ) : (string) $own[0];
			if ( '' !== $first && method_exists( $store, 'note_object' ) ) {
				$store->note_object( $audit_id, $first ); // R3-6: findable even if close-out fails.
			}
			$changed = self::live_changes( $live_before );
			// R4-1 / R6-5: callbacks other plugins add during the write are kept
			// (their later post writes are refused by the hold, and the final and
			// post-request checks catch the rest); removing one, e.g. the guard,
			// is a breach and is undone.
			foreach ( RWGC_Agent_Write_Guard::hooks_restore( $apply_hooks, false ) as $hc ) {
				if ( 0 === strpos( $hc, 'removed:' ) ) {
					RWGC_Agent_Write_Guard::record_now( 'apply_' . $hc );
				}
			}
			self::$held_writes[] = array( 'store' => $store, 'audit_id' => (int) $audit_id, 'group' => (string) $cap['group'], 'capability' => (string) $capability_id );

			// 3. Something tried to publish or touch other content during the
			// write. The guard stopped it before the state changed (or the
			// live-set check caught it); revert, switch the group off and fail.
			if ( array() !== RWGC_Agent_Write_Guard::blocked() || null !== $changed ) {
				self::revert_live( $changed, $involved, $live_before );
				self::trip_group( $cap['group'], $capability_id );
				$store->finish( $audit_id, 'failed', array( 'reason' => 'publish_prevented', 'object_id' => $first ) );
				return self::error( 'publish_blocked', __( 'Something tried to make an item live during the change. It was stopped before anything went live, and agent changes of this kind were switched off.', 'reactwoo-geocore' ) );
			}

			// 4. Defence in depth: re-read what is stored (another plugin could
			// have changed it during the write). Revert and switch the group off.
			// Live = publish/future/private and not live before; revisions
			// (inherit) and posts that were already live are left alone (R3-4).
			$live = array();
			foreach ( $involved as $oid ) {
				if ( in_array( RWGC_Agent_Draft_Store::status( $oid ), RWGC_Agent_Write_Guard::LIVE, true ) && ! isset( $live_before['ids'][ (int) $oid ] ) ) {
					$live[] = (int) $oid;
				}
			}
			if ( array() !== $live ) {
				$reverted = true;
				foreach ( $live as $oid ) {
					RWGC_Agent_Write_Guard::as_core(
						static function () use ( $oid ) {
							RWGC_Agent_Draft_Store::port()->force_draft( $oid );
						}
					);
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
			try {
				if ( RWGC_Agent_Write_Guard::held() ) {
					$port = RWGC_Agent_Draft_Store::port();
					if ( $port instanceof RWGC_Agent_Live_Port ) {
						self::$settled = $port->live_snapshot();
					}
					self::queue_final_check();
					// R6-1/R6-3: leave a record for the next request to verify.
					// R8-3: written before the lock is released, so a concurrent
					// agent request reads it and carries it instead of overwriting it.
					RWGC_Agent_Request_Check::put(
						array(
							'request'       => self::request_id(),
							'at'            => time(),
							'sum'           => is_array( self::$settled ) ? self::$settled['sum'] : '',
							'ids'           => is_array( self::$settled ) ? self::$settled['ids'] : array(),
							'writes'        => self::held_write_refs(),
							'state'         => 'pending',
							'refusals_seen' => RWGC_Agent_Request_Check::refusals(),
						)
					);
				}
			} finally {
				$store->unlock();
			}
		}
	}

	/**
	 * R4-1: run the final check at the very end of the request.
	 *
	 * @return void
	 */
	private static function queue_final_check() {
		static $queued = false;
		if ( $queued ) {
			return;
		}
		$queued = true;
		if ( function_exists( 'register_shutdown_function' ) && ! defined( 'RWGC_AGENT_NO_SHUTDOWN' ) ) {
			register_shutdown_function( array( __CLASS__, 'final_check' ) );
		}
	}

	/**
	 * R4-1 final check, after every shutdown callback queued before it (it
	 * re-queues itself so it also runs after ones queued later). If anything
	 * was refused while holding, or the live set changed after the write
	 * settled, revert what can be reverted, switch the groups off and mark the
	 * writes failed. Destructors run after this; the hold still refuses their
	 * post writes.
	 *
	 * @param bool $requeue Re-queue once more (false in tests).
	 * @return array{blocked:list<string>, changed:bool}
	 */
	public static function final_check( $requeue = true ) {
		if ( $requeue && self::$final_runs < 3 && function_exists( 'register_shutdown_function' ) ) {
			++self::$final_runs;
			register_shutdown_function( array( __CLASS__, 'final_check' ) );
		}
		$blocked = RWGC_Agent_Write_Guard::hold_blocked();
		$changed = self::live_changes( self::$settled );
		if ( array() === $blocked && null === $changed ) {
			RWGC_Agent_Request_Check::update( array( 'state' => 'final_ok', 'refusals_seen' => RWGC_Agent_Request_Check::refusals() ), self::request_id() );
			return array( 'blocked' => array(), 'changed' => false );
		}
		self::revert_live( $changed, array(), self::$settled );
		$port = RWGC_Agent_Draft_Store::port();
		if ( $port instanceof RWGC_Agent_Live_Port ) {
			self::$settled = $port->live_snapshot();
		}
		foreach ( self::$held_writes as $w ) {
			self::trip_group( $w['group'], $w['capability'] );
			if ( method_exists( $w['store'], 'note_breach' ) ) {
				$w['store']->note_breach( $w['audit_id'], null !== $changed ? 'deferred_changed' : 'deferred_blocked' );
			}
		}
		RWGC_Agent_Write_Guard::clear_hold_blocked();
		RWGC_Agent_Request_Check::update(
			array(
				'state'         => 'final_breach',
				'sum'           => is_array( self::$settled ) ? self::$settled['sum'] : '',
				'ids'           => is_array( self::$settled ) ? self::$settled['ids'] : array(),
				'refusals_seen' => RWGC_Agent_Request_Check::refusals(),
			),
			self::request_id()
		);
		return array( 'blocked' => $blocked, 'changed' => null !== $changed );
	}

	/** @var string|null This request's id. */
	private static $request_id = null;

	/**
	 * This request's id (for merging records of several writes).
	 *
	 * @return string
	 */
	private static function request_id() {
		if ( null === self::$request_id ) {
			self::$request_id = uniqid( 'rq', true );
		}
		return self::$request_id;
	}

	/**
	 * Writes of this request as plain data.
	 *
	 * @return list<array{audit_id:int, group:string, capability:string}>
	 */
	private static function held_write_refs() {
		$out = array();
		foreach ( self::$held_writes as $w ) {
			$out[] = array( 'audit_id' => (int) $w['audit_id'], 'group' => (string) $w['group'], 'capability' => (string) $w['capability'] );
		}
		return $out;
	}

	/**
	 * R6: a later request found that something escaped this write: switch the
	 * groups off and mark the writes failed.
	 *
	 * @param list<array{audit_id:int, group:string, capability:string}> $writes Writes.
	 * @param string                                                     $reason Reason.
	 * @param RWGC_Agent_Audit_Store|null                                $store  Store (default: Core's).
	 * @return void
	 */
	public static function breach_after_request( array $writes, $reason, $store = null ) {
		if ( null === $store && class_exists( 'RWGC_Agent_Audit', false ) && function_exists( 'get_option' ) ) {
			$store = RWGC_Agent_Audit::store();
		}
		foreach ( $writes as $w ) {
			self::trip_group( (string) $w['group'], (string) $w['capability'] );
			if ( is_object( $store ) && method_exists( $store, 'note_breach' ) ) {
				$store->note_breach( (int) $w['audit_id'], (string) $reason );
			}
		}
	}

	/**
	 * For tests.
	 *
	 * @return void
	 */
	public static function reset_hold_state() {
		self::$request_id  = null; // Tests: the next write belongs to a new request.
		self::$held_writes = array();
		self::$settled     = null;
		self::$final_runs  = 0;
		self::$tripped     = array();
		RWGC_Agent_Write_Guard::reset();
	}

	/**
	 * Plain message for an input the declaration refuses.
	 *
	 * @param array<string, mixed> $built RWGC_Agent_Declarative::build() result.
	 * @return string
	 */
	public static function input_message( array $built ) {
		$f = (string) ( $built['field'] ?? '' );
		switch ( (string) ( $built['error'] ?? '' ) ) {
			case 'unknown_property':
				/* translators: %s: property name */
				return sprintf( __( '"%s" is not something this change can set.', 'reactwoo-geocore' ), $f );
			case 'missing_property':
				/* translators: %s: property name */
				return sprintf( __( '"%s" is required.', 'reactwoo-geocore' ), $f );
			case 'nothing_to_write':
				return __( 'Nothing to change was given.', 'reactwoo-geocore' );
			default:
				/* translators: %s: property name */
				return sprintf( __( '"%s" is not valid (wrong type, too long, or not an allowed value).', 'reactwoo-geocore' ), $f );
		}
	}

	/**
	 * Differences in the live set since a snapshot, or null when unchanged
	 * (or when the port can't take snapshots).
	 *
	 * @param array{sum:string, ids:array<int,string>}|null $before Snapshot.
	 * @return array{new:list<int>, lost:array<int,string>, altered:list<int>}|null
	 */
	private static function live_changes( $before ) {
		$port = RWGC_Agent_Draft_Store::port();
		if ( ! is_array( $before ) || ! $port instanceof RWGC_Agent_Live_Port ) {
			return null;
		}
		$after = $port->live_snapshot();
		if ( $after['sum'] === $before['sum'] ) {
			return null;
		}
		$out = array( 'new' => array(), 'lost' => array(), 'altered' => array() );
		foreach ( $after['ids'] as $id => $fp ) {
			if ( ! isset( $before['ids'][ $id ] ) ) {
				$out['new'][] = (int) $id;
			} elseif ( $before['ids'][ $id ] !== $fp ) {
				$out['altered'][] = (int) $id;
			}
		}
		foreach ( $before['ids'] as $id => $fp ) {
			if ( ! isset( $after['ids'][ $id ] ) ) {
				$out['lost'][ (int) $id ] = (string) strtok( $fp, '|' );
			}
		}
		return $out;
	}

	/**
	 * Undo what can be undone after a breach: newly live posts go back to
	 * draft, posts that stopped being live get their earlier status back
	 * (R3-4), and other involved posts that became live go to draft.
	 *
	 * @param array{new:list<int>, lost:array<int,string>, altered:list<int>}|null $changed     Live changes.
	 * @param list<int>                                                           $involved    Posts touched.
	 * @param array{sum:string, ids:array<int,string>}|null                        $live_before Snapshot.
	 * @return void
	 */
	private static function revert_live( $changed, array $involved, $live_before ) {
		RWGC_Agent_Write_Guard::as_core(
			static function () use ( $changed, $involved, $live_before ) {
				self::revert_live_now( $changed, $involved, $live_before );
			}
		);
	}

	/**
	 * @param array{new:list<int>, lost:array<int,string>, altered:list<int>}|null $changed     Live changes.
	 * @param list<int>                                                           $involved    Posts touched.
	 * @param array{sum:string, ids:array<int,string>}|null                        $live_before Snapshot.
	 * @return void
	 */
	private static function revert_live_now( $changed, array $involved, $live_before ) {
		$port = RWGC_Agent_Draft_Store::port();
		if ( is_array( $changed ) ) {
			foreach ( $changed['new'] as $id ) {
				$port->force_draft( $id );
			}
			if ( $port instanceof RWGC_Agent_Live_Port ) {
				foreach ( $changed['lost'] as $id => $status ) {
					$port->restore_status( $id, $status );
				}
			}
		}
		foreach ( $involved as $oid ) {
			if ( in_array( RWGC_Agent_Draft_Store::status( $oid ), RWGC_Agent_Write_Guard::LIVE, true ) && ! isset( $live_before['ids'][ (int) $oid ] ) ) {
				$port->force_draft( $oid );
			}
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
		self::$tripped[] = (string) $group;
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
