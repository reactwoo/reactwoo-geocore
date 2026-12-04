<?php
/**
 * Register built-in Geo Core platform capabilities.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seeds Core conditions/context providers; fires extension hook.
 */
final class RWGC_Platform_Capabilities_Bootstrap {

	/**
	 * @var bool
	 */
	private static $done = false;

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_all' ), 5 );
	}

	/**
	 * @return void
	 */
	public static function register_all() {
		if ( self::$done ) {
			return;
		}
		self::$done = true;

		RWGC_Contracts::load();

		$core = array(
			'geo.country'       => __( 'Country', 'reactwoo-geocore' ),
			'geo.country_group' => __( 'Country group', 'reactwoo-geocore' ),
			'traffic.ai_referral' => __( 'AI assistant referral', 'reactwoo-geocore' ),
		);

		foreach ( $core as $id => $label ) {
			// One ID per capability; conditions are also the context keys they evaluate.
			reactwoo_register_condition(
				$id,
				array(
					'label'       => $label,
					'description' => $label,
					'provider'    => 'reactwoo-geocore',
					'version'     => '1',
				)
			);
		}

		if ( function_exists( 'reactwoo_register_action' ) ) {
			reactwoo_register_action(
				'geo.country_visibility',
				array(
					'label'       => __( 'Country visibility', 'reactwoo-geocore' ),
					'description' => __( 'Show or hide content by visitor country.', 'reactwoo-geocore' ),
					'provider'    => 'reactwoo-geocore',
					'version'     => '1',
				)
			);
		}

		/**
		 * Register extension capabilities (Pro, Commerce, Optimise, …).
		 *
		 * Use reactwoo_register_condition / reactwoo_register_action / etc.
		 */
		do_action( 'reactwoo_register_capabilities' );
	}
}
