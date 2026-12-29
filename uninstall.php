<?php

/**
 * Uninstall handler for ReactWoo Geo Core.
 *
 * Removes settings and cache. Leaves downloaded DB by default.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'rwgc_settings' );
delete_option( 'rwgc_cache_version' );
delete_option( 'rwgc_maxmind_schedule_version' );

require_once __DIR__ . '/includes/class-rwgc-cache.php';
delete_option( RWGC_Cache::PURGE_OPTION );
delete_option( RWGC_Cache::PURGE_CURSOR );

/**
 * Remove Geo Core A/B tests and review invitation state on each site.
 *
 * Drops only `{prefix}rwgc_ab_daily` and deletes `rwgc_ab_test` posts and their meta.
 * No other plugin table is queried or dropped.
 *
 * @return void
 */
function rwgc_uninstall_ab_tests() {
	if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		if ( is_array( $site_ids ) && ! empty( $site_ids ) ) {
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				rwgc_uninstall_ab_tests_for_site();
				rwgc_uninstall_agent_data_for_site();
				restore_current_blog();
			}
			return;
		}
	}

	rwgc_uninstall_ab_tests_for_site();
	rwgc_uninstall_agent_data_for_site();
}

/**
 * RG-102 (N9-2): remove agent write state for the current site.
 *
 * Deletes Core's `_rwgc_agent_*` post meta (provenance and editor marks), the
 * post-request check record, its flag and refusal counter, the agent write
 * switches (so a reinstall starts dormant) and the scheduled audit purge.
 * The agent audit table is kept on purpose: it is the 12-month evidence of
 * what agents changed.
 *
 * @return void
 */
function rwgc_uninstall_agent_data_for_site() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup of Core's own meta keys.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_rwgc_agent_' ) . '%' ) );
	foreach ( array( 'rwgc_agent_request_check', 'rwgc_agent_request_check_pending', 'rwgc_agent_hold_refusals', 'rwgc_agent_write_lock', 'reactwoo_agent_writes_enabled', 'reactwoo_agent_write_groups' ) as $option ) {
		delete_option( $option );
	}
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( 'rwgc_agent_audit_purge' );
	}
	if ( function_exists( 'wp_cache_flush' ) ) {
		wp_cache_flush();
	}
}

/**
 * Remove Geo Core A/B tests and local review invitation state for the current site.
 *
 * @return void
 */
function rwgc_uninstall_ab_tests_for_site() {
	global $wpdb;

	require_once __DIR__ . '/includes/ab/class-rwgc-ab-db.php';
	require_once __DIR__ . '/includes/ab/class-rwgc-ab-tests.php';

	$table = RWGC_AB_DB::table_name();
	if ( preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Core table name, checked above.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
	delete_option( RWGC_AB_DB::OPTION );
	delete_option( 'rwgc_review_state_v1' );
	delete_option( 'rwgc_review_scan_offset_v1' );
	delete_transient( 'rwgc_review_usage_scan_v1' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$post_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s",
			RWGC_AB_Tests::POST_TYPE
		)
	);
	if ( ! is_array( $post_ids ) ) {
		return;
	}
	foreach ( $post_ids as $post_id ) {
		wp_delete_post( (int) $post_id, true );
	}
}

rwgc_uninstall_ab_tests();

