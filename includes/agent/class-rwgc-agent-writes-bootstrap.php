<?php
/**
 * RG-102: loads the agent write foundation, keeps the audit table current and
 * runs the 12-month retention purge.
 *
 * Nothing here enables writes: the global and per-group switches default off,
 * and the dedicated capabilities are granted to no role.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agent write bootstrap.
 */
final class RWGC_Agent_Writes_Bootstrap {

	/**
	 * @return void
	 */
	public static function load() {
		$dir = dirname( __FILE__ ) . '/';
		require_once $dir . 'class-rwgc-agent-write-registry.php';
		require_once $dir . 'class-rwgc-agent-declarative.php';
		require_once $dir . 'class-rwgc-agent-draft-store.php';
		require_once $dir . 'class-rwgc-agent-write-guard.php';
		require_once $dir . 'class-rwgc-agent-request-check.php';
		require_once $dir . 'class-rwgc-agent-entitlement-snapshot.php';
		require_once $dir . 'class-rwgc-agent-audit.php';
		require_once $dir . 'class-rwgc-agent-write-policy.php';
		require_once $dir . 'class-rwgc-agent-writes.php';
	}

	/**
	 * @return void
	 */
	public static function init() {
		self::load();
		add_action( 'admin_init', array( 'RWGC_Agent_Audit', 'install' ) );
		add_action( RWGC_Agent_Audit::PURGE_HOOK, array( 'RWGC_Agent_Audit', 'purge' ) );
		add_action( RWGC_Agent_Audit::PURGE_HOOK, array( 'RWGC_Agent_Audit', 'reconcile' ) );
		// RG102-1: no post can be saved as live while an agent write runs.
		add_filter( 'wp_insert_post_data', array( 'RWGC_Agent_Writes', 'guard_post_status' ), PHP_INT_MAX, 2 );
		add_action( 'save_post', array( 'RWGC_Agent_Writes', 'note_saved_post' ), PHP_INT_MIN, 1 );
		// R2-1/R2-2/R2-3: stop publication before the state changes, on every
		// path ($wpdb SQL, wp_publish_post(), wp_insert_post()), with no
		// publication listener running.
		add_filter( 'query', array( 'RWGC_Agent_Write_Guard', 'filter_query' ), PHP_INT_MAX );
		add_action( 'transition_post_status', array( 'RWGC_Agent_Write_Guard', 'on_transition' ), PHP_INT_MIN, 3 );
		// R3-5: no mail or outbound HTTP while an agent write runs.
		add_filter( 'pre_wp_mail', array( 'RWGC_Agent_Write_Guard', 'block_mail' ), PHP_INT_MAX, 1 );
		add_filter( 'pre_http_request', array( 'RWGC_Agent_Write_Guard', 'block_http' ), PHP_INT_MAX, 1 );
		// R4-1: no new cron work during or after an agent write in this request.
		add_filter( 'pre_schedule_event', array( 'RWGC_Agent_Write_Guard', 'block_cron' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_reschedule_event', array( 'RWGC_Agent_Write_Guard', 'block_cron' ), PHP_INT_MAX, 2 );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		// R6-1/R6-2/R6-3: verify the previous agent request early in the next one.
		add_action( 'init', array( 'RWGC_Agent_Request_Check', 'verify_if_pending' ), -100 );
		// R8-1: a person's own save is not taken for a late agent change.
		add_action( 'wp_after_insert_post', array( 'RWGC_Agent_Request_Check', 'note_editor_change' ), PHP_INT_MAX, 1 );
		/**
		 * Satellites register agent write capabilities here.
		 *
		 * @param string $registry Registry class name.
		 */
		add_action(
			'init',
			static function () {
				do_action( 'reactwoo_register_agent_writes', 'RWGC_Agent_Write_Registry' );
			},
			5
		);
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( RWGC_Agent_Audit::PURGE_HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', RWGC_Agent_Audit::PURGE_HOOK );
		}
	}
}
