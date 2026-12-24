<?php
/**
 * RG-102: how recently the grant behind an agent write was confirmed.
 *
 * - Cloud grants come from the entitlement snapshot that Core stores only
 *   from an authenticated Cloud response (site credentials); its age is the
 *   time since that response.
 * - Standalone grants (Pro licence) report their last successful licence
 *   check through the `rwgc_standalone_entitlements_confirmed_at` filter
 *   (Unix time). Pro supplies it; without it the grant counts as unconfirmed.
 *
 * Unknown or future times count as stale (fail closed).
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Entitlement freshness for agent writes.
 */
final class RWGC_Agent_Entitlement_Snapshot {

	/**
	 * Seconds since the grant for $key was last confirmed, or null.
	 *
	 * @param string $key Entitlement key.
	 * @param int    $now Unix time.
	 * @return int|null
	 */
	public static function age_for( $key, $now ) {
		$key = (string) $key;
		$at  = null;
		if ( class_exists( 'RWGC_Standalone_License_Provider', false ) ) {
			$standalone = new RWGC_Standalone_License_Provider();
			if ( $standalone->allows( $key ) ) {
				$at = self::standalone_confirmed_at();
			}
		}
		if ( null === $at && class_exists( 'RWGC_Cloud_Entitlement_Store', false ) && RWGC_Cloud_Entitlement_Store::is_commercially_active() ) {
			$at = self::cloud_confirmed_at();
		}
		return self::age( $at, (int) $now );
	}

	/**
	 * @param int|null $at  Confirmation time.
	 * @param int      $now Now.
	 * @return int|null
	 */
	public static function age( $at, $now ) {
		if ( ! is_int( $at ) || $at <= 0 || $at > $now + 60 ) {
			return null;
		}
		return max( 0, $now - $at );
	}

	/**
	 * @return int|null
	 */
	public static function cloud_confirmed_at() {
		$snap = RWGC_Cloud_Entitlement_Store::get();
		if ( ! is_array( $snap ) || empty( $snap['updated_at'] ) ) {
			return null;
		}
		$t = strtotime( (string) $snap['updated_at'] );
		return false === $t ? null : (int) $t;
	}

	/**
	 * @return int|null
	 */
	public static function standalone_confirmed_at() {
		$t = function_exists( 'apply_filters' ) ? apply_filters( 'rwgc_standalone_entitlements_confirmed_at', null ) : null;
		return is_int( $t ) ? $t : null;
	}
}
