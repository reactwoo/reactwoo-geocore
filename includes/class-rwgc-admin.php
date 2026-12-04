<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI controller for ReactWoo Geo Core.
 */
class RWGC_Admin {

	/**
	 * Per-user dismissal of the Dashboard / Plugins database setup notice.
	 */
	const MAXMIND_DB_NOTICE_META = 'rwgc_dismissed_maxmind_db_notice';

	/**
	 * Init hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'rwgc_platform_admin_notices', array( __CLASS__, 'maybe_show_admin_notices' ) );
		add_action( 'admin_post_rwgc_upload_mmdb', array( __CLASS__, 'handle_upload_mmdb' ) );
		add_action( 'admin_post_rwgc_save_maxmind_settings', array( __CLASS__, 'handle_save_maxmind_settings' ) );
		// Before any output, so the shell notices and the page see the result of the action.
		add_action( 'admin_init', array( __CLASS__, 'handle_maxmind_maintenance_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_show_page_version_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_show_maxmind_database_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_maxmind_database_notice_script' ) );
		add_action( 'admin_post_rwgc_dismiss_maxmind_db_notice', array( __CLASS__, 'handle_dismiss_maxmind_db_notice' ) );
		add_action( 'wp_ajax_rwgc_dismiss_maxmind_db_notice', array( __CLASS__, 'ajax_dismiss_maxmind_db_notice' ) );
	}

	/**
	 * Menu capability: administrators, and WooCommerce shop managers when they cannot manage options.
	 *
	 * @return string
	 */
	public static function required_capability() {
		$default_cap = 'manage_options';
		if ( ! current_user_can( 'manage_options' ) && current_user_can( 'manage_woocommerce' ) ) {
			$default_cap = 'manage_woocommerce';
		}
		$capability = apply_filters( 'rwgc_required_capability', $default_cap );
		if ( ! is_string( $capability ) || '' === $capability ) {
			$capability = $default_cap;
		}
		if ( ! current_user_can( $capability ) && current_user_can( 'manage_options' ) ) {
			$capability = 'manage_options';
		}
		return $capability;
	}

	/**
	 * Whether the current user may use Geo Core wp-admin screens.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( self::required_capability() );
	}

	/**
	 * Register a Core admin screen in the unified ReactWoo Geo app.
	 *
	 * @param array<string, mixed> $args route, menu_slug, label, callback; optional section, order, page_title.
	 * @return string|false
	 */
	private static function register_app_route( array $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'module'     => 'core',
				'capability' => self::required_capability(),
			)
		);
		if ( empty( $args['page_title'] ) && ! empty( $args['label'] ) ) {
			$args['page_title'] = (string) $args['label'];
		}
		if ( empty( $args['menu_title'] ) && ! empty( $args['label'] ) ) {
			$args['menu_title'] = (string) $args['label'];
		}
		if ( function_exists( 'rwgc_register_app_route' ) ) {
			return rwgc_register_app_route( $args );
		}
		if ( function_exists( 'rwgc_register_admin_submenu' ) ) {
			return rwgc_register_admin_submenu( $args );
		}
		$parent = class_exists( 'RWGC_Admin_Platform', false ) ? RWGC_Admin_Platform::menu_parent() : 'rwgc-dashboard';
		$slug   = isset( $args['menu_slug'] ) ? sanitize_key( (string) $args['menu_slug'] ) : '';
		if ( '' === $slug || empty( $args['callback'] ) || ! is_callable( $args['callback'] ) ) {
			return false;
		}
		return add_submenu_page(
			$parent,
			(string) $args['page_title'],
			(string) $args['menu_title'],
			(string) $args['capability'],
			$slug,
			$args['callback']
		);
	}

	/**
	 * Register top-level menu and submenus.
	 *
	 * @return void
	 */
	public static function register_menu() {
		$cap = self::required_capability();

		$menu_label = class_exists( 'RWGC_Admin_Platform', false )
			? RWGC_Admin_Platform::menu_label()
			: __( 'Geo Core', 'reactwoo-geocore' );

		add_menu_page(
			__( 'ReactWoo Geo', 'reactwoo-geocore' ),
			$menu_label,
			$cap,
			class_exists( 'RWGC_Admin_Platform', false ) ? RWGC_Admin_Platform::menu_parent() : 'rwgc-dashboard',
			array( __CLASS__, 'render_dashboard' ),
			'dashicons-location-alt',
			58
		);

		if ( class_exists( 'RWGC_Suite_Admin', false ) ) {
			self::register_app_route(
				array(
					'section'   => 'overview',
					'route'     => 'setup',
					'menu_slug' => 'rwgc-getting-started',
					'label'     => __( 'Setup wizard', 'reactwoo-geocore' ),
					'order'     => 5,
					'callback'  => array( 'RWGC_Suite_Admin', 'render_getting_started' ),
				)
			);
			self::register_app_route(
				array(
					'section'   => 'overview',
					'route'     => 'suite-home',
					'menu_slug' => 'rwgc-suite-home',
					'label'     => __( 'Suite home', 'reactwoo-geocore' ),
					'order'     => 15,
					'callback'  => array( 'RWGC_Suite_Admin', 'render_suite_home' ),
				)
			);
		}

		self::register_app_route(
			array(
				'section'   => 'overview',
				'route'     => 'dashboard',
				'menu_slug' => 'rwgc-dashboard',
				'label'     => __( 'Overview', 'reactwoo-geocore' ),
				'order'     => 10,
				'callback'  => array( __CLASS__, 'render_dashboard' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'commerce',
				'route'     => 'commerce-home',
				'menu_slug' => 'rwgc-commerce-hub',
				'label'     => __( 'Overview', 'reactwoo-geocore' ),
				'order'     => 5,
				'callback'  => array( 'RWGC_Admin_Section_Hubs', 'render_commerce_hub' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'targeting',
				'route'     => 'targeting-home',
				'menu_slug' => 'rwgc-targeting-hub',
				'label'     => __( 'Assistant', 'reactwoo-geocore' ),
				'order'     => 5,
				'callback'  => array( 'RWGC_Admin_Section_Hubs', 'render_targeting_hub' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'targeting',
				'route'     => 'advanced',
				'menu_slug' => 'rwgc-targeting-advanced',
				'label'     => __( 'Advanced', 'reactwoo-geocore' ),
				'order'     => 35,
				'callback'  => array( 'RWGC_Admin_Section_Hubs', 'render_targeting_advanced' ),
			)
		);

		if ( class_exists( 'RWGO_Plugin', false ) ) {
			self::register_app_route(
				array(
					'section'   => 'experiences',
					'route'     => 'experiences-home',
					'menu_slug' => 'rwgc-experiences-hub',
					'label'     => __( 'Overview', 'reactwoo-geocore' ),
					'order'     => 5,
					'callback'  => array( 'RWGC_Admin_Section_Hubs', 'render_experiences_hub' ),
				)
			);
		}

		self::register_app_route(
			array(
				'section'   => 'targeting',
				'route'     => 'rules',
				'menu_slug' => 'rwgc-visibility-rules',
				'label'     => __( 'Rules', 'reactwoo-geocore' ),
				'order'     => 10,
				'callback'  => array( 'RWGC_Admin_Visibility_Rules', 'render' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'targeting',
				'route'     => 'geo-conditions',
				'menu_slug' => 'rwgc-target-types',
				'label'     => __( 'Geo conditions', 'reactwoo-geocore' ),
				'order'     => 30,
				'callback'  => array( __CLASS__, 'render_target_types' ),
			)
		);
		if ( function_exists( 'rwgc_is_pro_enabled' ) && rwgc_is_pro_enabled() ) {
			self::register_app_route(
				array(
					'section'   => 'targeting',
					'route'     => 'audiences',
					'menu_slug' => 'rwgc-targeting-audiences',
					'label'     => __( 'Audiences', 'reactwoo-geocore' ),
					'order'     => 20,
					'callback'  => array( __CLASS__, 'render_targeting_audiences' ),
				)
			);
			self::register_app_route(
				array(
					'section'   => 'targeting',
					'route'     => 'campaigns',
					'menu_slug' => 'rwgc-targeting-campaigns',
					'label'     => __( 'Campaigns', 'reactwoo-geocore' ),
					'order'     => 25,
					'callback'  => array( __CLASS__, 'render_targeting_campaigns' ),
				)
			);
		}

		self::register_app_route(
			array(
				'section'   => 'insights',
				'route'     => 'insights-home',
				'menu_slug' => 'rwgc-insights-hub',
				'label'     => __( 'Capability map', 'reactwoo-geocore' ),
				'order'     => 5,
				'callback'  => array( 'RWGC_Admin_Section_Hubs', 'render_insights_hub' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'insights',
				'route'     => 'insights-readiness',
				'menu_slug' => 'rwgc-insights-readiness',
				'label'     => __( 'Setup & readiness', 'reactwoo-geocore' ),
				'order'     => 8,
				'callback'  => array( 'RWGC_Insights', 'render_readiness_page' ),
			)
		);

		if ( function_exists( 'rwgc_is_geo_ai_active' ) && rwgc_is_geo_ai_active() ) {
			self::register_app_route(
				array(
					'section'   => 'insights',
					'route'     => 'ai-opportunities',
					'menu_slug' => 'rwgc-insights-ai',
					'label'     => __( 'AI UX Reviewer', 'reactwoo-geocore' ),
					'order'     => 10,
					'callback'  => array( 'RWGC_Insights', 'render_ai_opportunities_page' ),
				)
			);
		}

		self::register_app_route(
			array(
				'section'   => 'insights',
				'route'     => 'provider-detail',
				'menu_slug' => 'rwgc-insights-provider-detail',
				'label'     => __( 'Product details', 'reactwoo-geocore' ),
				'order'     => 99,
				'callback'  => array( 'RWGC_Insights', 'render_provider_detail' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'insights',
				'route'     => 'geo-reports',
				'menu_slug' => 'rwgc-usage',
				'label'     => __( 'Geo insights', 'reactwoo-geocore' ),
				'order'     => 15,
				'callback'  => array( __CLASS__, 'render_usage' ),
			)
		);
		if ( function_exists( 'rwgc_is_pro_enabled' ) && rwgc_is_pro_enabled() ) {
			self::register_app_route(
				array(
					'section'   => 'insights',
					'route'     => 'audience-insights',
					'menu_slug' => 'rwgc-usage-audience',
					'label'     => __( 'Audience insights', 'reactwoo-geocore' ),
					'order'     => 20,
					'callback'  => array( __CLASS__, 'render_usage' ),
				)
			);
			self::register_app_route(
				array(
					'section'   => 'insights',
					'route'     => 'campaign-insights',
					'menu_slug' => 'rwgc-usage-campaign',
					'label'     => __( 'Campaign insights', 'reactwoo-geocore' ),
					'order'     => 25,
					'callback'  => array( __CLASS__, 'render_usage' ),
				)
			);
		}
		if ( class_exists( 'RWGO_Plugin', false ) ) {
			self::register_app_route(
				array(
					'section'   => 'insights',
					'route'     => 'experience-performance',
					'menu_slug' => 'rwgc-insights-experiments',
					'label'     => __( 'Experience performance', 'reactwoo-geocore' ),
					'order'     => 30,
					'callback'  => array( __CLASS__, 'render_insights_experience_performance' ),
				)
			);
		}

		self::register_app_route(
			array(
				'section'   => 'integrations',
				'route'     => 'integrations-home',
				'menu_slug' => 'rwgc-integrations-hub',
				'label'     => __( 'Overview', 'reactwoo-geocore' ),
				'order'     => 5,
				'callback'  => array( 'RWGC_Admin_Section_Hubs', 'render_integrations_hub' ),
			)
		);
		self::register_app_route(
			array(
				'section'              => 'integrations',
				'integration_category' => 'content_builders',
				'route'                => 'gutenberg',
				'menu_slug'            => 'rwgc-integrations-gutenberg',
				'label'                => __( 'Gutenberg', 'reactwoo-geocore' ),
				'order'                => 20,
				'callback'             => array( __CLASS__, 'render_integrations_gutenberg' ),
			)
		);
		self::register_app_route(
			array(
				'section'              => 'integrations',
				'integration_category' => 'ecommerce',
				'route'                => 'woocommerce',
				'menu_slug'            => 'rwgc-integrations-woocommerce',
				'label'                => __( 'WooCommerce', 'reactwoo-geocore' ),
				'order'                => 10,
				'callback'             => array( __CLASS__, 'render_integrations_woocommerce' ),
			)
		);
		self::register_app_route(
			array(
				'section'              => 'integrations',
				'integration_category' => 'system_services',
				'route'                => 'maxmind',
				'menu_slug'            => 'rwgc-integrations-maxmind',
				'label'                => __( 'MaxMind (GeoLite2)', 'reactwoo-geocore' ),
				'order'                => 5,
				'callback'             => array( __CLASS__, 'render_integrations_maxmind' ),
			)
		);
		if ( class_exists( 'RWGC_Cloud_Admin', false ) ) {
			self::register_app_route(
				array(
					'section'              => 'integrations',
					'integration_category' => 'system_services',
					'route'                => 'cloud',
					'menu_slug'            => RWGC_Cloud_Admin::PAGE,
					'label'                => __( 'ReactWoo Cloud', 'reactwoo-geocore' ),
					'order'                => 8,
					'callback'             => array( 'RWGC_Cloud_Admin', 'render' ),
				)
			);
		}

		self::register_app_route(
			array(
				'section'   => 'settings',
				'route'     => 'settings-home',
				'menu_slug' => 'rwgc-settings-hub',
				'label'     => __( 'Overview', 'reactwoo-geocore' ),
				'order'     => 5,
				'callback'  => array( 'RWGC_Admin_Section_Hubs', 'render_settings_hub' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'settings',
				'route'     => 'settings',
				'menu_slug' => 'rwgc-settings',
				'label'     => __( 'General', 'reactwoo-geocore' ),
				'order'     => 10,
				'callback'  => array( __CLASS__, 'render_settings' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'settings',
				'route'     => 'tools',
				'menu_slug' => 'rwgc-tools',
				'label'     => __( 'Tools', 'reactwoo-geocore' ),
				'order'     => 20,
				'callback'  => array( __CLASS__, 'render_tools' ),
			)
		);

		self::register_app_route(
			array(
				'section'   => 'settings',
				'route'     => 'ai-snapshot',
				'menu_slug' => 'rwgc-settings-ai-snapshot',
				'label'     => __( 'AI Data Snapshot', 'reactwoo-geocore' ),
				'order'     => 25,
				'callback'  => array( __CLASS__, 'render_ai_snapshot_preview' ),
			)
		);

		if ( class_exists( 'RWGC_Upsells', false ) && RWGC_Upsells::get_addons() ) {
			self::register_app_route(
				array(
					'section'   => 'settings',
					'route'     => 'addons',
					'menu_slug' => 'rwgc-addons',
					'label'     => __( 'Add-ons', 'reactwoo-geocore' ),
					'order'     => 30,
					'callback'  => array( __CLASS__, 'render_addons' ),
				)
			);
		}
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( $hook ) {
		$is_hub = class_exists( 'RWGC_Admin_Platform', false ) && RWGC_Admin_Platform::is_hub_screen( $hook );
		if ( ! $is_hub && strpos( $hook, 'rwgc-' ) === false ) {
			return;
		}
		wp_enqueue_style(
			'rwgc-design-system',
			RWGC_URL . 'admin/css/rwgc-design-system.css',
			array(),
			RWGC_VERSION
		);
		wp_enqueue_style(
			'rwgc-admin',
			RWGC_URL . 'admin/css/admin.css',
			array( 'rwgc-design-system' ),
			RWGC_VERSION
		);
		wp_enqueue_style(
			'rwgc-suite',
			RWGC_URL . 'admin/css/rwgc-suite.css',
			array( 'rwgc-design-system', 'rwgc-admin' ),
			RWGC_VERSION
		);
		if ( preg_match( '/(rwgc-insights|rwgc-usage|rwgcm-attribution)/', $hook ) ) {
			wp_enqueue_style(
				'rwgc-insights',
				RWGC_URL . 'admin/css/rwgc-insights.css',
				array( 'rwgc-suite' ),
				RWGC_VERSION
			);
		}
		if ( preg_match( '/(rwgc-targeting|rwgc-suite-variants|rwgc-workflow-variant|rwgc-visibility-rules)/', $hook ) ) {
			wp_enqueue_style(
				'rwgc-platform-ui',
				RWGC_URL . 'admin/css/rwgc-platform-ui.css',
				array( 'rwgc-suite' ),
				RWGC_VERSION
			);
			wp_enqueue_style(
				'rwgc-targeting',
				RWGC_URL . 'admin/css/rwgc-targeting.css',
				array( 'rwgc-platform-ui' ),
				RWGC_VERSION
			);
		}
		if ( preg_match( '/(rwgc-insights|rwgc-usage|rwgcm-attribution|rwgc-experiences)/', $hook ) ) {
			wp_enqueue_style(
				'rwgc-platform-ui',
				RWGC_URL . 'admin/css/rwgc-platform-ui.css',
				array( 'rwgc-suite' ),
				RWGC_VERSION
			);
		}
		if ( false !== strpos( $hook, 'rwgc-targeting-hub' ) ) {
			$pages     = class_exists( 'RWGC_Page_Version', false ) ? RWGC_Page_Version::get_page_choices( 80 ) : array();
			$popups    = array();
			if ( class_exists( 'RWGC_Assistant_Target_Service', false ) ) {
				$popup_search = RWGC_Assistant_Target_Service::search_popups( '', 80 );
				if ( ! is_wp_error( $popup_search ) && ! empty( $popup_search['results'] ) && is_array( $popup_search['results'] ) ) {
					foreach ( $popup_search['results'] as $popup_row ) {
						$popup_id = isset( $popup_row['id'] ) ? (int) $popup_row['id'] : 0;
						if ( $popup_id <= 0 ) {
							continue;
						}
						$popup_status = isset( $popup_row['status'] ) ? (string) $popup_row['status'] : '';
						if ( 'private' === $popup_status && ! current_user_can( 'edit_post', $popup_id ) ) {
							continue;
						}
						$popups[] = array(
							'id'    => $popup_id,
							'title' => (string) ( $popup_row['label'] ?? '' ),
						);
					}
				}
			} elseif ( post_type_exists( 'elementor_library' ) ) {
				$popup_posts = get_posts(
					array(
						'post_type'      => 'elementor_library',
						'post_status'    => array( 'publish', 'draft', 'private' ),
						'posts_per_page' => 80,
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- These rows are linked by post meta.
							array(
								'key'   => '_elementor_template_type',
								'value' => 'popup',
							),
						),
					)
				);
				foreach ( $popup_posts as $popup_post ) {
					if ( ! $popup_post instanceof WP_Post ) {
						continue;
					}
					$popups[] = array(
						'id'    => (int) $popup_post->ID,
						'title' => (string) get_the_title( $popup_post ),
					);
				}
			}
			$countries = array();
			if ( class_exists( 'RWGC_Countries', false ) ) {
				foreach ( RWGC_Countries::get_options() as $code => $name ) {
					$countries[] = array(
						'code' => (string) $code,
						'name' => (string) $name,
					);
				}
			}
			wp_enqueue_style( 'dashicons' );
			wp_enqueue_script(
				'rwgc-targeting-assistant',
				RWGC_URL . 'admin/js/rwgc-targeting-assistant.js',
				array( 'jquery' ),
				RWGC_VERSION,
				true
			);
			$bundle_status = class_exists( 'RWGA_Intelligence_Sync_Service', false )
				? RWGA_Intelligence_Sync_Service::get_status()
				: array();
			wp_localize_script(
				'rwgc-targeting-assistant',
				'rwgcTargetingAssistant',
				array(
					'previewUrl'      => esc_url_raw( rest_url( 'geo-ai/v1/interpret/preview' ) ),
					'interpretUrl'    => esc_url_raw( rest_url( 'geo-ai/v1/interpret' ) ),
					'confirmSplitUrl' => esc_url_raw( rest_url( 'geo-ai/v1/interpret/confirm-split' ) ),
					'confirmInterpretationUrl' => esc_url_raw( rest_url( 'geo-ai/v1/interpret/confirm-interpretation' ) ),
					'executeUrl'      => esc_url_raw( rest_url( 'geo-ai/v1/interpret/execute' ) ),
					'learningEventUrl' => esc_url_raw( rest_url( 'geo-ai/v1/intelligence/command/learning-event' ) ),
					'bundleUrl'       => esc_url_raw( rest_url( 'geo-ai/v1/intelligence/command/bundle' ) ),
					'targetSearchUrl' => esc_url_raw( rest_url( 'reactwoo-geocore/v1/targets/search' ) ),
					'targetCreateUrl' => esc_url_raw( rest_url( 'reactwoo-geocore/v1/targets/create' ) ),
					'restNonce'       => wp_create_nonce( 'wp_rest' ),
					'previewDebounce' => 600,
					'geoAiAvailable'  => did_action( 'rwga_loaded' ) > 0,
					'bundleStatus'    => $bundle_status,
					'capabilities'    => class_exists( 'RWGC_Capability_Registry', false )
						? RWGC_Capability_Registry::export_for_assistant()
						: array(),
					'pages'           => $pages,
					'popups'          => $popups,
					'countries'       => $countries,
					'keywordHints'      => self::get_assistant_keyword_hints(),
					'i18n'              => array(
						'assistantName'   => __( 'Geo Assistant', 'reactwoo-geocore' ),
						'opening'         => __( 'Tell me what you want to target. Geo Core covers countries and country groups. Device, language, time, and campaign rules come with Geo Core Pro.', 'reactwoo-geocore' ),
						'detectedLabel'   => __( 'Detected:', 'reactwoo-geocore' ),
						'livePreview'     => __( 'Likely intent', 'reactwoo-geocore' ),
						'checking'        => __( 'Checking what Geo Core can build…', 'reactwoo-geocore' ),
						'createSetup'     => __( 'Create setup', 'reactwoo-geocore' ),
						'editSetup'       => __( 'Edit setup', 'reactwoo-geocore' ),
						'useSplit'        => __( 'Yes, use this split', 'reactwoo-geocore' ),
						'editSplit'       => __( 'Edit split', 'reactwoo-geocore' ),
						'askAiCheck'      => __( 'Ask AI to check', 'reactwoo-geocore' ),
						'askAi'           => __( 'Ask AI', 'reactwoo-geocore' ),
						'chooseSplit'     => __( 'Choose split', 'reactwoo-geocore' ),
						'editManually'    => __( 'Edit manually', 'reactwoo-geocore' ),
						'thinkYouMean'    => __( 'I think you mean:', 'reactwoo-geocore' ),
						'intelligenceThinks' => __( 'The intelligence layer thinks you mean:', 'reactwoo-geocore' ),
						'whyAsking'       => __( 'Why I’m asking:', 'reactwoo-geocore' ),
						'isInterpretationCorrect' => __( 'Is this interpretation correct?', 'reactwoo-geocore' ),
						'useInterpretation' => __( 'This looks correct', 'reactwoo-geocore' ),
						'chooseLocationAudience' => __( 'Choose location/audience', 'reactwoo-geocore' ),
						'askAiAgain'      => __( 'Ask AI again', 'reactwoo-geocore' ),
						'editInterpretation' => __( 'Edit interpretation', 'reactwoo-geocore' ),
						'applyInterpretation' => __( 'Apply interpretation', 'reactwoo-geocore' ),
						'applyChanges'    => __( 'Apply changes', 'reactwoo-geocore' ),
						'editSetupHint'   => __( 'Adjust detected values before confirming.', 'reactwoo-geocore' ),
						'editInterpretationHint' => __( 'Choose the right location or audience for each action below.', 'reactwoo-geocore' ),
						'editingFor'      => __( 'You are editing:', 'reactwoo-geocore' ),
						'choosingFor'     => __( 'Choosing for:', 'reactwoo-geocore' ),
						'forScope'        => __( 'for', 'reactwoo-geocore' ),
						'removeCondition' => __( 'Remove condition', 'reactwoo-geocore' ),
						'locationLabel'   => __( 'Location', 'reactwoo-geocore' ),
						'audienceLabel'   => __( 'Audience', 'reactwoo-geocore' ),
						'campaignLabel'   => __( 'Campaign', 'reactwoo-geocore' ),
						'actionWord'      => __( 'Action', 'reactwoo-geocore' ),
						'weatherLabel'    => __( 'Weather', 'reactwoo-geocore' ),
						'logicLabel'      => __( 'Logic', 'reactwoo-geocore' ),
						'matchAll'        => __( 'Match all conditions', 'reactwoo-geocore' ),
						'matchAny'        => __( 'Match any condition', 'reactwoo-geocore' ),
						'detectedPrefix'  => __( 'Detected:', 'reactwoo-geocore' ),
						'isCorrect'       => __( 'Is this correct?', 'reactwoo-geocore' ),
						'showDebug'       => __( 'Show debug', 'reactwoo-geocore' ),
						'cancel'          => __( 'Cancel', 'reactwoo-geocore' ),
						'choosePage'      => __( 'Choose a page…', 'reactwoo-geocore' ),
						'pageLabel'       => __( 'Page', 'reactwoo-geocore' ),
						'variantLabel'    => __( 'Variant', 'reactwoo-geocore' ),
						'setupPlan'       => __( 'Targeting plan', 'reactwoo-geocore' ),
						'setupHeading'    => __( 'Setup', 'reactwoo-geocore' ),
						'actionDetected'  => __( 'action detected', 'reactwoo-geocore' ),
						'actionsDetected' => __( 'actions detected', 'reactwoo-geocore' ),
						'fieldNeedsAttention'  => __( 'field needs attention', 'reactwoo-geocore' ),
						'fieldsNeedAttention'  => __( 'fields need attention', 'reactwoo-geocore' ),
						'allResolved'     => __( 'All fields resolved', 'reactwoo-geocore' ),
						'continueAfter'   => __( 'Resolve', 'reactwoo-geocore' ),
						'itemWord'        => __( 'item', 'reactwoo-geocore' ),
						'itemsWord'       => __( 'items', 'reactwoo-geocore' ),
						'cardActionWord'  => __( 'Action', 'reactwoo-geocore' ),
						'cardNeedsResolution' => __( 'Needs resolution', 'reactwoo-geocore' ),
						'cardReady'       => __( 'Ready to create', 'reactwoo-geocore' ),
						'actionReview'    => __( 'Action Review', 'reactwoo-geocore' ),
						'needsWord'       => __( 'Needs', 'reactwoo-geocore' ),
						'fieldTarget'     => __( 'target', 'reactwoo-geocore' ),
						'fieldCampaign'   => __( 'campaign', 'reactwoo-geocore' ),
						'fieldAudience'   => __( 'audience', 'reactwoo-geocore' ),
						'fieldLocation'   => __( 'location', 'reactwoo-geocore' ),
						'includeConditions' => __( 'Conditions', 'reactwoo-geocore' ),
						'logicLabel'      => __( 'Logic', 'reactwoo-geocore' ),
						'matchAll'        => __( 'Match all conditions', 'reactwoo-geocore' ),
						'matchAny'        => __( 'Match any condition', 'reactwoo-geocore' ),
						'statusValid'     => __( 'Valid', 'reactwoo-geocore' ),
						'statusNeedsAttention' => __( 'Needs attention', 'reactwoo-geocore' ),
						'anyAudience'     => __( 'Any audience', 'reactwoo-geocore' ),
						'reviewAction'    => __( 'Review action', 'reactwoo-geocore' ),
						'conditionsDetected' => __( 'Conditions detected', 'reactwoo-geocore' ),
						'needConfirmationFor' => __( 'I need confirmation for:', 'reactwoo-geocore' ),
						'sourceLocal'     => __( 'Local smart action', 'reactwoo-geocore' ),
						'sourceLearned'   => __( 'Learned interpretation', 'reactwoo-geocore' ),
						'sourceAi'        => __( 'AI-assisted interpretation', 'reactwoo-geocore' ),
						'sourceClarify'   => __( 'Needs clarification', 'reactwoo-geocore' ),
						/* translators: %s/{n} is the action number that owns the shared target. */
						'blockedByTarget' => __( 'Blocked by target from Action {n}', 'reactwoo-geocore' ),
						'blockedTargetGeneric' => __( 'Blocked until target is resolved', 'reactwoo-geocore' ),
						'sharedTargetTitle' => __( 'Shared Target', 'reactwoo-geocore' ),
						'usedByActions'   => __( 'This target will be used by:', 'reactwoo-geocore' ),
						'waitingSharedTarget' => __( 'Waiting for shared target', 'reactwoo-geocore' ),
						'resolveSharedTarget' => __( 'Resolve shared target', 'reactwoo-geocore' ),
						'createNActions'  => __( 'Create {n} actions', 'reactwoo-geocore' ),
						'createRule'      => __( 'Create rule', 'reactwoo-geocore' ),
						'editRule'          => __( 'Edit rule', 'reactwoo-geocore' ),
						'resolveItems'      => __( 'Resolve', 'reactwoo-geocore' ),
						'actionReady'       => __( 'action ready', 'reactwoo-geocore' ),
						'actionsReady'      => __( 'actions ready', 'reactwoo-geocore' ),
						'hubNeeds'          => __( 'Needs', 'reactwoo-geocore' ),
						'hubNeedsResolution' => __( 'Needs resolution', 'reactwoo-geocore' ),
						'hubReady'          => __( 'Ready', 'reactwoo-geocore' ),
						'hubRule'           => __( 'Rule', 'reactwoo-geocore' ),
						'hubNeedTarget'     => __( 'Target page', 'reactwoo-geocore' ),
						'hubNeedPopup'      => __( 'Popup target', 'reactwoo-geocore' ),
						'hubNeedAudience'   => __( 'Audience segments', 'reactwoo-geocore' ),
						'hubNeedCampaign'   => __( 'Campaign', 'reactwoo-geocore' ),
						'hubNeedLocation'   => __( 'Location', 'reactwoo-geocore' ),
						'hubNeedTraffic'    => __( 'Google Ads mapping', 'reactwoo-geocore' ),
						'invalidCreateRuleSplit' => __( 'This was split into multiple actions, but it looks like one rule. Ask AI to re-check?', 'reactwoo-geocore' ),
						'possibleMatchesFound' => __( 'Possible matches found', 'reactwoo-geocore' ),
						'resolutionHub'   => __( 'Resolution Hub', 'reactwoo-geocore' ),
						'cardActionRemoved' => __( 'Removed', 'reactwoo-geocore' ),
						'cardRestore'     => __( 'Restore action', 'reactwoo-geocore' ),
						'cardTargetLabel' => __( 'Target', 'reactwoo-geocore' ),
						'cardInclude'     => __( 'Include', 'reactwoo-geocore' ),
						'cardExclude'     => __( 'Exclude', 'reactwoo-geocore' ),
						'cardCountries'   => __( 'Countries', 'reactwoo-geocore' ),
						'cardRegions'     => __( 'Regions', 'reactwoo-geocore' ),
						'cardDevices'     => __( 'Devices', 'reactwoo-geocore' ),
						'cardWeather'     => __( 'Weather', 'reactwoo-geocore' ),
						'cardVisitor'     => __( 'Visitor', 'reactwoo-geocore' ),
						'cardNotFound'    => __( 'Not found', 'reactwoo-geocore' ),
						'cardAmbiguous'   => __( 'Possible matches found', 'reactwoo-geocore' ),
						'cardInheritedUnresolved' => __( 'Inherited target is not defined', 'reactwoo-geocore' ),
						'cardUnverified'  => __( 'Could not be verified automatically', 'reactwoo-geocore' ),
						'cardSyncUnavailable' => __( 'No synced list available yet', 'reactwoo-geocore' ),
						'cardMatched'     => __( 'Matched', 'reactwoo-geocore' ),
						'cardIgnored'     => __( 'Ignored', 'reactwoo-geocore' ),
						'cardSetTo'       => __( 'Set to', 'reactwoo-geocore' ),
						'cardChangePopup' => __( 'Change popup', 'reactwoo-geocore' ),
						'cardUndo'        => __( 'Undo', 'reactwoo-geocore' ),
						'cardSameAs'      => __( 'Same as', 'reactwoo-geocore' ),
						'cardChooseCampaign' => __( 'Choose campaign', 'reactwoo-geocore' ),
						'cardChooseAudience' => __( 'Choose audience', 'reactwoo-geocore' ),
						'cardChooseTarget' => __( 'Choose page/category', 'reactwoo-geocore' ),
						'cardChoosePopup'  => __( 'Choose popup', 'reactwoo-geocore' ),
						'cardSearchPopups' => __( 'Search popups', 'reactwoo-geocore' ),
						'cardSearchTargets' => __( 'Search', 'reactwoo-geocore' ),
						'cardIgnore'      => __( 'Ignore', 'reactwoo-geocore' ),
						'cardRefresh'     => __( 'Refresh synced', 'reactwoo-geocore' ),
						'cardRemoveAction' => __( 'Remove action', 'reactwoo-geocore' ),
						'cardUse'         => __( 'Use', 'reactwoo-geocore' ),
						'cardPickerPlaceholder' => __( 'Select a page or category…', 'reactwoo-geocore' ),
						'cardPopupPickerPlaceholder' => __( 'Select a popup…', 'reactwoo-geocore' ),
						'cardEnterExact'  => __( 'Enter the exact name to use:', 'reactwoo-geocore' ),
						'cardTypeUpdateCampaign' => __( 'Update campaign targeting', 'reactwoo-geocore' ),
						'cardTypeUpdateOriginal' => __( 'Update targeting', 'reactwoo-geocore' ),
						'cardTypeCreateVariant'  => __( 'Create variant', 'reactwoo-geocore' ),
						'cardTypeUpdateVariant'  => __( 'Update variant', 'reactwoo-geocore' ),
						'cardTypeCreateRule'     => __( 'Create rule', 'reactwoo-geocore' ),
						'cardTypeUpdateRule'     => __( 'Update rule', 'reactwoo-geocore' ),
						'cardTypeHide'    => __( 'Hide', 'reactwoo-geocore' ),
						'cardTypeShow'    => __( 'Show', 'reactwoo-geocore' ),
						'cardTypeTest'    => __( 'Preview / test', 'reactwoo-geocore' ),
						'foundActionsPrefix' => __( 'I found', 'reactwoo-geocore' ),
						'foundRulePrefix'  => __( 'I found', 'reactwoo-geocore' ),
						'ruleWord'         => __( 'rule', 'reactwoo-geocore' ),
						'rulesWord'        => __( 'rules', 'reactwoo-geocore' ),
						'toCreateWord'     => __( 'to create', 'reactwoo-geocore' ),
						'actionWord2'     => __( 'action', 'reactwoo-geocore' ),
						'actionsWord2'    => __( 'actions', 'reactwoo-geocore' ),
						'beforeCreate'    => __( 'before this can be created.', 'reactwoo-geocore' ),
						'allResolvedReady' => __( 'Everything is resolved — you can create the setup.', 'reactwoo-geocore' ),
						'reviewInPanel'   => __( 'Review and resolve each action in the setup panel on the right.', 'reactwoo-geocore' ),
						'statusPending'   => __( 'Pending confirmation', 'reactwoo-geocore' ),
						'statusReadyManual' => __( 'Ready to create — manual confirmation required', 'reactwoo-geocore' ),
						'statusNeedsConfirmation' => __( 'Needs confirmation', 'reactwoo-geocore' ),
						'statusConfirmed' => __( 'Confirmed', 'reactwoo-geocore' ),
						'statusNeedsResolution' => __( 'Needs resolution', 'reactwoo-geocore' ),
						'statusNeedsMapping'    => __( 'Needs mapping', 'reactwoo-geocore' ),
						'confirmationLabel'     => __( 'Confirmation', 'reactwoo-geocore' ),
						'confirmationDetail'  => __( 'Manual confirmation required before execution.', 'reactwoo-geocore' ),
						'trafficSourceLabel'    => __( 'Google Ads traffic', 'reactwoo-geocore' ),
						'resolveGoogleAds'      => __( 'Resolve Google Ads mapping', 'reactwoo-geocore' ),
						'resolvePopupTarget'    => __( 'Resolve popup target', 'reactwoo-geocore' ),
						'popupTargetStartExplanation' =>
							/* translators: %s: popup name that was not found. */
							__( 'I could not find an exact popup called "%s". You can create it now, choose an existing popup, or remove this action.', 'reactwoo-geocore' ),
						'popupCreateNew'        => __( 'Create new popup', 'reactwoo-geocore' ),
						'popupChooseExisting'   => __( 'Choose existing popup', 'reactwoo-geocore' ),
						'popupCreateTitle'      => __( 'Create popup', 'reactwoo-geocore' ),
						'popupNameLabel'        => __( 'Name', 'reactwoo-geocore' ),
						'popupStatusLabel'      => __( 'Status', 'reactwoo-geocore' ),
						'popupStatusDraft'      => __( 'Draft', 'reactwoo-geocore' ),
						'popupAttachAction'     =>
							/* translators: %d: action number. */
							__( 'Use this popup as the target for Action %d', 'reactwoo-geocore' ),
						'popupCreateButton'     => __( 'Create popup', 'reactwoo-geocore' ),
						'popupChooseTitle'      => __( 'Choose existing popup', 'reactwoo-geocore' ),
						'popupSearchPlaceholder' => __( 'Search popups…', 'reactwoo-geocore' ),
						'popupUseSelected'      => __( 'Use selected popup', 'reactwoo-geocore' ),
						'popupSearchLoading'    => __( 'Searching popups…', 'reactwoo-geocore' ),
						'popupSearchEmpty'      => __( 'No matching popups found.', 'reactwoo-geocore' ),
						'popupCreateFromEmpty'  =>
							/* translators: %s: popup name to create. */
							__( 'Create new popup: %s', 'reactwoo-geocore' ),
						'popupRemoveConfirmTitle' => __( 'Remove action?', 'reactwoo-geocore' ),
						'popupRemoveConfirmBody' =>
							/* translators: %s: action name being removed. */
							__( 'This will remove the rule setup for %s.', 'reactwoo-geocore' ),
						'popupCreateFailed'     => __( 'Could not create the popup. Try again or choose an existing popup.', 'reactwoo-geocore' ),
						'popupCreateErrorTitle' => __( 'Could not create popup', 'reactwoo-geocore' ),
						'popupCreateErrorReason' => __( 'Reason:', 'reactwoo-geocore' ),
						'popupTryAgain'         => __( 'Try again', 'reactwoo-geocore' ),
						'popupCreateEndpointMissing' => __( 'Popup create endpoint is not configured on this site.', 'reactwoo-geocore' ),
						'popupCreatedSelected'  => __( 'Popup created and selected as the target.', 'reactwoo-geocore' ),
						'popupOpenEditor'       => __( 'Open popup editor', 'reactwoo-geocore' ),
						'popupContinueSetup'    => __( 'Continue setup', 'reactwoo-geocore' ),
						'popupSearchLabel'      => __( 'Search', 'reactwoo-geocore' ),
						'popupDuplicateTitle'   => __( 'Similar popup found', 'reactwoo-geocore' ),
						'popupDuplicateMessage' => __( 'A similar popup already exists.', 'reactwoo-geocore' ),
						'popupUseExisting'      => __( 'Use existing', 'reactwoo-geocore' ),
						'popupCreateAnyway'     => __( 'Create new anyway', 'reactwoo-geocore' ),
						'popupBack'             => __( 'Back', 'reactwoo-geocore' ),
						'resolvePopup'          => __( 'Resolve popup', 'reactwoo-geocore' ),
						'useCurrentPopup'       => __( 'Use current popup', 'reactwoo-geocore' ),
						'ruleCreated'           => __( 'Rule created.', 'reactwoo-geocore' ),
						'viewRule'              => __( 'View rule', 'reactwoo-geocore' ),
						'openTarget'            => __( 'Open target', 'reactwoo-geocore' ),
						'createAnotherRule'     => __( 'Create another rule', 'reactwoo-geocore' ),
						'createdConditions'     => __( 'Created conditions:', 'reactwoo-geocore' ),
						'actionCreated'         => __( 'action created', 'reactwoo-geocore' ),
						'resolveField'          => __( 'Resolve', 'reactwoo-geocore' ),
						'drawerDetected'        => __( 'Detected', 'reactwoo-geocore' ),
						'drawerWhy'             => __( 'Why this needs resolution', 'reactwoo-geocore' ),
						'drawerRecommended'     => __( 'Recommended', 'reactwoo-geocore' ),
						'drawerApply'           => __( 'Apply mapping', 'reactwoo-geocore' ),
						'popupTargetHint'       => __( 'This looks like a popup target. Choose the matching popup before creating the rule.', 'reactwoo-geocore' ),
						'googleAdsWhy'          => __( 'Geo Core needs to know how to recognise visitors from Google Ads.', 'reactwoo-geocore' ),
						'drawerExplanation'     => __( 'Explanation', 'reactwoo-geocore' ),
						'drawerRecommendedOption' => __( 'Recommended option', 'reactwoo-geocore' ),
						'mappingOptionsLabel'   => __( 'Options', 'reactwoo-geocore' ),
						'recommendedBadge'      => __( 'Recommended', 'reactwoo-geocore' ),
						'googleAdsOptStandard'  => __( 'Standard Google Ads UTM tracking', 'reactwoo-geocore' ),
						'googleAdsOptStandardDesc' => __( 'Matches utm_source=google AND utm_medium=cpc', 'reactwoo-geocore' ),
						'googleAdsShortStandard' => __( 'Standard UTM tracking', 'reactwoo-geocore' ),
						'googleAdsOptSource'    => __( 'Google source only', 'reactwoo-geocore' ),
						'googleAdsOptSourceDesc' => __( 'Matches utm_source=google', 'reactwoo-geocore' ),
						'googleAdsShortSource'  => __( 'Google source only', 'reactwoo-geocore' ),
						'googleAdsOptMedium'    => __( 'Paid click medium only', 'reactwoo-geocore' ),
						'googleAdsOptMediumDesc' => __( 'Matches utm_medium=cpc', 'reactwoo-geocore' ),
						'googleAdsShortMedium'    => __( 'Paid click medium only', 'reactwoo-geocore' ),
						'googleAdsOptGclid'     => __( 'Google click ID', 'reactwoo-geocore' ),
						'googleAdsOptGclidDesc' => __( 'Matches when gclid exists', 'reactwoo-geocore' ),
						'googleAdsShortGclid'   => __( 'Google click ID (gclid)', 'reactwoo-geocore' ),
						'googleAdsOptCustom'    => __( 'Custom mapping', 'reactwoo-geocore' ),
						'googleAdsOptCustomDesc' => __( 'Use this if your Google Ads links use non-standard tracking parameters.', 'reactwoo-geocore' ),
						'googleAdsShortCustom'  => __( 'Custom mapping', 'reactwoo-geocore' ),
						'googleAdsCustomMappingLabel' => __( 'Custom mapping', 'reactwoo-geocore' ),
						'googleAdsCustomMappingPlaceholder' => __( 'Example: utm_source=google-ads, source=adwords, or custom query rule', 'reactwoo-geocore' ),
						'googleAdsAdvancedLabel' => __( 'Advanced', 'reactwoo-geocore' ),
						'alsoDetectedLabel'     => __( 'Also detected', 'reactwoo-geocore' ),
						'alsoValidStatusLabel'  => __( 'Status', 'reactwoo-geocore' ),
						'urlExamplesLabel'      => __( 'Examples matched', 'reactwoo-geocore' ),
						'editUrlMatch'          => __( 'Edit URL match', 'reactwoo-geocore' ),
						'editUrlMatchTitle'     => __( 'Edit URL match', 'reactwoo-geocore' ),
						'urlMatchTypeLabel'     => __( 'Match type', 'reactwoo-geocore' ),
						'urlMatchValueLabel'    => __( 'Detected value', 'reactwoo-geocore' ),
						'urlMatchContains'      => __( 'Contains', 'reactwoo-geocore' ),
						'urlMatchStartsWith'    => __( 'Path starts with', 'reactwoo-geocore' ),
						'urlMatchExact'         => __( 'Exact path', 'reactwoo-geocore' ),
						'urlMatchWildcard'      => __( 'Wildcard', 'reactwoo-geocore' ),
						'urlMatchContainsHint'  =>
							/* translators: %s: URL fragment that must appear. */
							__( 'This matches any URL where %s appears.', 'reactwoo-geocore' ),
						'urlMatchWildcardHint'  => __( 'This matches child paths under the path but may not match parent segments like /shop/winter-sale.', 'reactwoo-geocore' ),
						'urlMatchApply'         => __( 'Apply URL match', 'reactwoo-geocore' ),
						'removeGoogleAdsCondition' => __( 'Remove Google Ads condition', 'reactwoo-geocore' ),
						'googleAdsChildLabel'   => __( 'Google Ads', 'reactwoo-geocore' ),
						'urlChildLabel'         => __( 'URL', 'reactwoo-geocore' ),
						'conditionGroupLabel'   => __( 'Condition group', 'reactwoo-geocore' ),
						'googleAdsNeedsMappingShort' => __( 'Google Ads needs mapping.', 'reactwoo-geocore' ),
						'childStatusValid'      => __( 'valid', 'reactwoo-geocore' ),
						'childNeedsMapping'     => __( 'needs mapping', 'reactwoo-geocore' ),
						'childNeedsAttention'   => __( 'needs attention', 'reactwoo-geocore' ),
						'pageTypeLabel'         => __( 'Page type', 'reactwoo-geocore' ),
						'cardResolveRemaining' => __( 'Some fields still need resolving before this setup can be created.', 'reactwoo-geocore' ),
						'couldNotCreateRule'   => __( 'Could not create rule', 'reactwoo-geocore' ),
						'executeStillNeeds'    => __( 'This still needs:', 'reactwoo-geocore' ),
						'stateMismatchWarning' => __( 'State mismatch: visible action is ready but execute payload still has unresolved fields.', 'reactwoo-geocore' ),
						'stateMismatchTitle'   => __( 'State mismatch', 'reactwoo-geocore' ),
						'stateMismatchPopupBody' => __( 'The popup target is selected in the UI but missing from the execute payload.', 'reactwoo-geocore' ),
						'selectedTargetLabel'  => __( 'Selected target:', 'reactwoo-geocore' ),
						'missingExecuteResolution' => __( 'Missing execute resolution:', 'reactwoo-geocore' ),
						'executeServerError'   => __( 'The server could not create this rule. Check the site error log and try again.', 'reactwoo-geocore' ),
						'executeHttpStatus'    => __( 'HTTP status', 'reactwoo-geocore' ),
						'ruleLinkVerifyFailed' => __( 'The server returned a rule link, but the rule could not be opened or verified.', 'reactwoo-geocore' ),
						'ruleVerifyDetailsLabel' => __( 'Details:', 'reactwoo-geocore' ),
						'ruleVerifyReturnedPostId' => __( 'Returned post ID', 'reactwoo-geocore' ),
						'ruleVerifyReturnedUrl' => __( 'Returned URL', 'reactwoo-geocore' ),
						'ruleVerifyNotEditable' => __( 'Status: not editable / wrong object', 'reactwoo-geocore' ),
						'retryCreateRule'      => __( 'Retry create', 'reactwoo-geocore' ),
						'cardPreviewSkipped' => __( 'preview only, nothing created', 'reactwoo-geocore' ),
						'setupConfirmed'  => __( 'Setup confirmed. Continue in the workflow.', 'reactwoo-geocore' ),
						'geoAiRequired'   => __( 'Natural-language commands require ReactWoo Geo AI.', 'reactwoo-geocore' ),
						'lowConfidence'   => __( 'Could not interpret that command.', 'reactwoo-geocore' ),
					),
				)
			);
		}
		if ( preg_match( '/(rwgc-suite-home|rwgc-getting-started|rwgc-workflow-variant|rwgc-suite-variants|rwgc-integrations-maxmind)/', $hook ) ) {
			wp_enqueue_style(
				'rwgc-suite-shell',
				RWGC_URL . 'admin/css/suite-admin.css',
				array( 'rwgc-suite' ),
				RWGC_VERSION
			);
		}
		if ( false !== strpos( $hook, 'rwgc-workflow-variant' ) ) {
			wp_enqueue_script(
				'rwgc-experience-workflow',
				RWGC_URL . 'admin/js/rwgc-experience-workflow.js',
				array( 'jquery' ),
				RWGC_VERSION,
				true
			);
		}
		wp_enqueue_script(
			'rwgc-admin',
			RWGC_URL . 'admin/js/admin.js',
			array( 'jquery' ),
			RWGC_VERSION,
			true
		);

		// Rule builder + playground: RWGC_Targeting_Rule_Builder_Assets::enqueue_targeting_admin().
	}

	/**
	 * Keyword/capability hint groups for the targeting assistant cloud.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_assistant_keyword_hints() {
		return array(
			array(
				'label' => __( 'Actions', 'reactwoo-geocore' ),
				'items' => array(
					array( 'label' => __( 'create variant', 'reactwoo-geocore' ), 'insert' => __( 'Create a variant of this page for ', 'reactwoo-geocore' ) ),
					array( 'label' => __( 'show', 'reactwoo-geocore' ), 'insert' => __( 'Show this only in ', 'reactwoo-geocore' ) ),
					array( 'label' => __( 'hide', 'reactwoo-geocore' ), 'insert' => __( 'Hide this from ', 'reactwoo-geocore' ) ),
					array( 'label' => __( 'diagnose', 'reactwoo-geocore' ), 'insert' => __( 'Why is this not showing?', 'reactwoo-geocore' ) ),
				),
			),
			array(
				'label' => __( 'Conditions', 'reactwoo-geocore' ),
				'items' => array(
					array( 'label' => __( 'country', 'reactwoo-geocore' ), 'insert' => 'Australia' ),
					array( 'label' => __( 'device', 'reactwoo-geocore' ), 'insert' => 'mobile' ),
					array( 'label' => __( 'weather', 'reactwoo-geocore' ), 'insert' => __( 'when the weather is raining', 'reactwoo-geocore' ) ),
					array( 'label' => __( 'campaign', 'reactwoo-geocore' ), 'insert' => 'utm_source ' ),
				),
			),
			array(
				'label' => __( 'Examples', 'reactwoo-geocore' ),
				'items' => array(
					array( 'label' => 'Australia', 'insert' => 'Australia' ),
					array( 'label' => 'France', 'insert' => 'France' ),
					array( 'label' => 'Germany', 'insert' => 'Germany' ),
					array( 'label' => 'homepage', 'insert' => 'homepage' ),
				),
			),
		);
	}

	/**
	 * Render dashboard page.
	 *
	 * @return void
	 */
	public static function render_dashboard() {
		if ( ! self::can_manage() ) {
			return;
		}
		$settings = RWGC_Settings::get_settings();
		$status   = RWGC_MaxMind::get_status();
		$data     = RWGC_API::get_visitor_data();

		$rwgc_data = isset( $data ) ? $data : null;
		$rwgc_settings = isset( $settings ) ? $settings : null;
		$rwgc_status = isset( $status ) ? $status : null;
		include RWGC_PATH . 'admin/views/dashboard-page.php';
	}

	/**
	 * Render settings page.
	 *
	 * @return void
	 */
	public static function render_settings() {
		if ( ! self::can_manage() ) {
			return;
		}
		$settings = RWGC_Settings::get_settings();
		$rwgc_settings = isset( $settings ) ? $settings : null;
		include RWGC_PATH . 'admin/views/settings-page.php';
	}

	/**
	 * Render tools page.
	 *
	 * @return void
	 */
	public static function render_tools() {
		if ( ! self::can_manage() ) {
			return;
		}
		$settings = RWGC_Settings::get_settings();
		$status   = RWGC_MaxMind::get_status();
		$data     = RWGC_API::get_visitor_data();
		include RWGC_PATH . 'admin/views/tools-page.php';
	}

	/**
	 * Render usage page.
	 *
	 * @return void
	 */
	public static function render_usage() {
		if ( ! self::can_manage() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : 'rwgc-usage'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$mode = 'geo';
		if ( 'rwgc-usage-audience' === $page ) {
			$mode = 'audience';
		} elseif ( 'rwgc-usage-campaign' === $page ) {
			$mode = 'campaign';
		}
		$status                = RWGC_MaxMind::get_status();
		$rwgc_rest_enabled     = (bool) RWGC_Settings::get( 'rest_enabled', 1 );
		$rwgc_location_url     = function_exists( 'rwgc_get_rest_location_url' ) ? rwgc_get_rest_location_url() : '';
		$rwgc_capabilities_url = function_exists( 'rwgc_get_rest_capabilities_url' ) ? rwgc_get_rest_capabilities_url() : '';
		$rwgc_insights_mode    = $mode;
		include RWGC_PATH . 'admin/views/usage-page.php';
	}

	/**
	 * Insights > Experience performance entry (Geo Optimise reports when installed).
	 *
	 * @return void
	 */
	public static function render_insights_experience_performance() {
		if ( ! self::can_manage() ) {
			return;
		}
		include RWGC_PATH . 'admin/views/insights-experience-performance-page.php';
	}

	/**
	 * Allow a .mmdb upload through wp_handle_upload().
	 *
	 * @param array<string, string> $mimes Mime map.
	 * @return array<string, string>
	 */
	public static function allow_mmdb_upload_mime( $mimes ) {
		$mimes['mmdb'] = 'application/octet-stream';
		return $mimes;
	}

	/**
	 * WordPress rejects unknown binary types even when the mime is allow-listed.
	 *
	 * @param array<string, string> $data     File type data.
	 * @param string                $file     Path.
	 * @param string                $filename Name.
	 * @param array<string, string> $mimes    Mimes.
	 * @param string|false          $real_mime Detected mime.
	 * @return array<string, string>
	 */
	public static function allow_mmdb_filetype( $data, $file, $filename, $mimes, $real_mime = false ) {
		unset( $file, $mimes, $real_mime );
		$ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
		if ( 'mmdb' === $ext ) {
			$data['ext']             = 'mmdb';
			$data['type']            = 'application/octet-stream';
			$data['proper_filename'] = sanitize_file_name( (string) $filename );
		}
		return $data;
	}

	/**
	 * MaxMind DB files end with a metadata marker.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	private static function is_maxmind_database_file( $path ) {
		if ( ! is_readable( $path ) ) {
			return false;
		}
		$size = filesize( $path );
		if ( false === $size || $size < 128 ) {
			return false;
		}
		$tail  = (int) min( $size, 131072 );
		$chunk = file_get_contents( $path, false, null, $size - $tail, $tail ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local upload validation, not a remote request.
		return is_string( $chunk ) && false !== strpos( $chunk, 'MaxMind.com' );
	}

	/**
	 * Copy a handled upload into the MaxMind storage directory.
	 *
	 * @param string $source Source path.
	 * @param string $dest   Destination path.
	 * @return bool
	 */
	private static function copy_uploaded_database( $source, $dest ) {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( WP_Filesystem() && $wp_filesystem ) {
			return (bool) $wp_filesystem->copy( $source, $dest, true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Fallback when the WP filesystem is unavailable.
		$copied = copy( $source, $dest );
		return (bool) $copied;
	}

	/**
	 * Handle manual .mmdb upload from Integrations → MaxMind.
	 *
	 * @return void
	 */
	public static function handle_upload_mmdb() {
		if ( ! self::can_manage() ) {
			wp_die( -1 );
		}
		check_admin_referer( 'rwgc_upload_mmdb' );

		if ( ! isset( $_FILES['rwgc_mmdb']['name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
			add_settings_error( 'rwgc_maxmind', 'rwgc_upload_missing', __( 'No file uploaded or upload failed.', 'reactwoo-geocore' ), 'error' );
			self::redirect_maxmind_with_notice();
		}

		$file     = $_FILES['rwgc_mmdb']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_handle_upload() validates the upload.
		$filename = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( (string) $file['name'] ) ) : '';
		$ext      = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$size     = isset( $file['size'] ) ? absint( $file['size'] ) : 0;
		$max_size = 100 * MB_IN_BYTES;

		if ( 'mmdb' !== $ext || $size <= 0 || $size > $max_size ) {
			add_settings_error( 'rwgc_maxmind', 'rwgc_upload_ext', __( 'Invalid file. Upload a GeoLite2 Country .mmdb database (100 MB or smaller).', 'reactwoo-geocore' ), 'error' );
			self::redirect_maxmind_with_notice();
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		add_filter( 'upload_mimes', array( __CLASS__, 'allow_mmdb_upload_mime' ) );
		add_filter( 'wp_check_filetype_and_ext', array( __CLASS__, 'allow_mmdb_filetype' ), 10, 5 );
		$upload = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => array(
					'mmdb' => 'application/octet-stream',
				),
			)
		);
		remove_filter( 'upload_mimes', array( __CLASS__, 'allow_mmdb_upload_mime' ) );
		remove_filter( 'wp_check_filetype_and_ext', array( __CLASS__, 'allow_mmdb_filetype' ), 10 );

		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			$message = ( is_array( $upload ) && ! empty( $upload['error'] ) ) ? (string) $upload['error'] : __( 'Failed to store the uploaded database.', 'reactwoo-geocore' );
			add_settings_error( 'rwgc_maxmind', 'rwgc_upload_move', $message, 'error' );
			self::redirect_maxmind_with_notice();
		}

		$uploaded_path = $upload['file'];
		if ( ! self::is_maxmind_database_file( $uploaded_path ) ) {
			wp_delete_file( $uploaded_path );
			add_settings_error( 'rwgc_maxmind', 'rwgc_upload_ext', __( 'That file is not a MaxMind database.', 'reactwoo-geocore' ), 'error' );
			self::redirect_maxmind_with_notice();
		}

		RWGC_MaxMind::ensure_storage_dir();
		$dest_dir  = RWGC_MaxMind::get_storage_dir();
		$dest_path = trailingslashit( $dest_dir ) . 'GeoLite2-Country.mmdb';
		if ( ! self::copy_uploaded_database( $uploaded_path, $dest_path ) ) {
			wp_delete_file( $uploaded_path );
			add_settings_error( 'rwgc_maxmind', 'rwgc_upload_move', __( 'Failed to store the uploaded database.', 'reactwoo-geocore' ), 'error' );
			self::redirect_maxmind_with_notice();
		}
		if ( $uploaded_path !== $dest_path ) {
			wp_delete_file( $uploaded_path );
		}

		RWGC_MaxMind::record_manual_upload( $dest_path );

		add_settings_error( 'rwgc_maxmind', 'rwgc_upload_success', __( 'MaxMind database uploaded successfully.', 'reactwoo-geocore' ), 'updated' );
		self::redirect_maxmind_with_notice();
	}

	/**
	 * Send the admin back to the MaxMind screen with a settings notice.
	 *
	 * settings_errors() only reads the stored transient when the URL includes
	 * settings-updated, so a failure redirect without that query arg shows nothing.
	 *
	 * @param string $url Optional target. Empty uses the MaxMind admin URL.
	 * @return void
	 */
	private static function redirect_maxmind_with_notice( $url = '' ) {
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		if ( '' === (string) $url ) {
			$url = function_exists( 'rwgc_get_maxmind_admin_url' ) ? rwgc_get_maxmind_admin_url() : admin_url( 'admin.php?page=rwgc-integrations-maxmind' );
		}
		wp_safe_redirect( RWGC_MaxMind::credentials_saved_redirect( $url ) );
		exit;
	}

	/**
	 * Suite targeting: registered target types.
	 *
	 * @return void
	 */
	public static function render_target_types() {
		if ( ! self::can_manage() ) {
			return;
		}
		if ( ! class_exists( 'RWGC_Target_Registry', false ) ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Geo Core targeting API is not loaded.', 'reactwoo-geocore' ) . '</p></div>';
			return;
		}
		RWGC_Target_Registry::init();
		$rwgc_target_types = function_exists( 'rwgc_get_target_types' ) ? rwgc_get_target_types() : array();
		$rwgc_provider_rows = array();
		$classes            = apply_filters(
			'rwgc_target_provider_classes',
			array(
				'RWGC_Target_Provider_Geo',
				'RWGC_Target_Provider_AI_Referral',
			)
		);
		foreach ( $classes as $class ) {
			if ( ! is_string( $class ) || ! class_exists( $class ) ) {
				continue;
			}
			$obj = new $class();
			if ( ! $obj instanceof RWGC_Target_Provider_Interface ) {
				continue;
			}
			$rwgc_provider_rows[] = array_merge(
				array( 'key' => $obj->get_provider_key() ),
				$obj->get_admin_status()
			);
		}
		$rwgc_pro_enabled          = function_exists( 'rwgc_is_pro_enabled' ) && rwgc_is_pro_enabled();
		$rwgc_portable_ctx         = function_exists( 'rwgc_get_portable_targeting_editor_context' ) ? rwgc_get_portable_targeting_editor_context() : array();
		$rwgc_use_platform_shell   = class_exists( 'RWGC_Admin_App_Shell', false ) && RWGC_Admin_App_Shell::should_render();
		include RWGC_PATH . 'admin/views/target-types-page.php';
	}

	/**
	 * Render Targeting > Audiences entry screen.
	 *
	 * @return void
	 */
	public static function render_targeting_audiences() {
		if ( ! self::can_manage() ) {
			return;
		}
		include RWGC_PATH . 'admin/views/targeting-audiences-page.php';
	}

	/**
	 * Render Targeting > Campaigns entry screen.
	 *
	 * @return void
	 */
	public static function render_targeting_campaigns() {
		if ( ! self::can_manage() ) {
			return;
		}
		include RWGC_PATH . 'admin/views/targeting-campaigns-page.php';
	}

	/**
	 * Render Integrations > Gutenberg entry screen.
	 *
	 * @return void
	 */
	public static function render_integrations_gutenberg() {
		if ( ! self::can_manage() ) {
			return;
		}
		include RWGC_PATH . 'admin/views/integrations-gutenberg-page.php';
	}

	/**
	 * Render Integrations > WooCommerce entry screen.
	 *
	 * @return void
	 */
	/**
	 * Integrations → MaxMind (credentials + country database).
	 *
	 * @return void
	 */
	public static function render_integrations_maxmind() {
		if ( ! self::can_manage() ) {
			return;
		}
		$settings = RWGC_Settings::get_settings();
		$status   = RWGC_MaxMind::get_status();
		$data     = RWGC_API::get_visitor_data();
		$rwgc_data = isset( $data ) ? $data : null;
		$rwgc_settings = isset( $settings ) ? $settings : null;
		$rwgc_status = isset( $status ) ? $status : null;
		include RWGC_PATH . 'admin/views/integrations-maxmind-page.php';
	}

	/**
	 * Run "Download / refresh database" or "Clear geo cache" before the page renders,
	 * then redirect (post/redirect/get).
	 *
	 * 1.9.13 ran the download inside the page view, after the app shell had already
	 * printed the stored 401 notice, so the old error and the new success showed together.
	 *
	 * @return void
	 */
	public static function handle_maxmind_maintenance_action() {
		if ( ! isset( $_GET['rwgc_action'], $_GET['_wpnonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['rwgc_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		if ( ! in_array( $action, array( 'clear_cache', 'update_db' ), true ) || ! self::can_manage() ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'rwgc_maxmind_action_' . $action ) ) {
			return;
		}
		$result = RWGC_MaxMind::run_maintenance_action( $action );
		$target = remove_query_arg( array( 'rwgc_action', '_wpnonce', 'settings-updated' ) );
		if ( '' !== (string) $result['message'] ) {
			add_settings_error(
				'rwgc_maxmind',
				$result['code'],
				$result['message'],
				'updated' === $result['type'] ? 'updated' : 'error'
			);
			self::redirect_maxmind_with_notice( $target );
		}
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Save MaxMind credentials from the integrations screen (merge with existing settings).
	 *
	 * @return void
	 */
	public static function handle_save_maxmind_settings() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'reactwoo-geocore' ), 403 );
		}
		check_admin_referer( 'rwgc_save_maxmind_settings' );

		$posted_account = null;
		$posted_key     = null;
		if ( isset( $_POST['maxmind_account_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
			$posted_account = RWGC_Settings::sanitize_credential( wp_unslash( $_POST['maxmind_account_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_admin_referer() above; sanitize_credential() runs sanitize_text_field().
		}
		if ( isset( $_POST['maxmind_license_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
			$posted_key = RWGC_Settings::sanitize_credential( wp_unslash( $_POST['maxmind_license_key'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_admin_referer() above; sanitize_credential() runs sanitize_text_field().
		}
		// No request to MaxMind here. The first download is the only credential check.
		$settings = RWGC_MaxMind::apply_credentials_save(
			RWGC_Settings::get_settings(),
			$posted_account,
			$posted_key,
			isset( $_POST['auto_update_db'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
		);
		RWGC_Settings::update( $settings );
		RWGC_MaxMind::sync_schedule();

		add_settings_error( 'rwgc_maxmind', 'rwgc_maxmind_saved', __( 'MaxMind credentials saved.', 'reactwoo-geocore' ), 'updated' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		$rwgc_redirect = function_exists( 'rwgc_get_maxmind_admin_url' ) ? rwgc_get_maxmind_admin_url() : admin_url( 'admin.php?page=rwgc-integrations-maxmind' );
		wp_safe_redirect( RWGC_MaxMind::credentials_saved_redirect( $rwgc_redirect ) );
		exit;
	}

	public static function render_integrations_woocommerce() {
		if ( ! self::can_manage() ) {
			return;
		}
		include RWGC_PATH . 'admin/views/integrations-woocommerce-page.php';
	}

	/**
	 * Settings → AI Data Snapshot preview (compact site intelligence for Geo AI).
	 *
	 * @return void
	 */
	public static function render_ai_snapshot_preview() {
		if ( ! self::can_manage() ) {
			return;
		}
		$rwgc_ai_snapshot    = function_exists( 'rwgc_build_ai_snapshot' ) ? rwgc_build_ai_snapshot() : array();
		$rwgc_ai_sync_status = class_exists( 'RWGC_AI_Snapshot_Sync_Status', false )
			? RWGC_AI_Snapshot_Sync_Status::get_status()
			: array();
		include RWGC_PATH . 'admin/views/ai-snapshot-preview-page.php';
	}

	/**
	 * Suite targeting: simulate context values.
	 *
	 * @return void
	 */
	public static function render_context_preview() {
		if ( ! self::can_manage() ) {
			return;
		}
		$overrides = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview fields.
		if ( isset( $_GET['rwgc_preview'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['rwgc_preview'] ) ) ) {
			$keys = array( 'country', 'language', 'locale', 'device_type', 'time_of_day', 'day_of_week', 'currency', 'weather_facet' );
			foreach ( $keys as $k ) {
				if ( isset( $_GET[ 'rwgc_' . $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display parameter.
					$overrides[ $k ] = sanitize_text_field( wp_unslash( (string) $_GET[ 'rwgc_' . $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display parameter.
				}
			}
			if ( isset( $_GET['rwgc_weather_facet'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$facet_raw = map_deep( wp_unslash( $_GET['rwgc_weather_facet'] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$parts     = array_map( 'sanitize_key', (array) $facet_raw );
				$overrides['weather_facet'] = implode( ',', array_filter( $parts ) );
			}
		}
		$rwgc_preview_snapshot = function_exists( 'rwgc_resolve_preview_context' )
			? rwgc_resolve_preview_context( $overrides )
			: array();
		include RWGC_PATH . 'admin/views/context-preview-page.php';
	}

	/**
	 * Suite targeting: provider status.
	 *
	 * @return void
	 */
	public static function render_target_providers() {
		if ( ! self::can_manage() ) {
			return;
		}
		if ( ! interface_exists( 'RWGC_Target_Provider_Interface', false ) ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Geo Core targeting API is not loaded.', 'reactwoo-geocore' ) . '</p></div>';
			return;
		}
		RWGC_Target_Registry::init();
		$rwgc_provider_rows = array();
		$classes            = apply_filters(
			'rwgc_target_provider_classes',
			array(
				'RWGC_Target_Provider_Geo',
				'RWGC_Target_Provider_AI_Referral',
			)
		);
		foreach ( $classes as $class ) {
			if ( ! is_string( $class ) || ! class_exists( $class ) ) {
				continue;
			}
			$obj = new $class();
			if ( ! $obj instanceof RWGC_Target_Provider_Interface ) {
				continue;
			}
			$rwgc_provider_rows[] = array_merge(
				array( 'key' => $obj->get_provider_key() ),
				$obj->get_admin_status()
			);
		}
		include RWGC_PATH . 'admin/views/target-providers-page.php';
	}

	/**
	 * Render add-ons page.
	 *
	 * @return void
	 */
	public static function render_addons() {
		if ( ! self::can_manage() ) {
			return;
		}
		$addons = RWGC_Upsells::get_addons();
		$rwgc_addons = isset( $addons ) ? $addons : null;
		include RWGC_PATH . 'admin/views/addons-page.php';
	}

	/**
	 * Render an inner navigation row for Geo Core pages.
	 *
	 * @param string $current Current page slug.
	 * @return void
	 */
	public static function render_inner_nav( $current ) {
		if ( function_exists( 'rwgc_uses_platform_shell' ) && rwgc_uses_platform_shell() ) {
			if ( 'rwgc-dashboard' === (string) $current ) {
				self::render_geocore_pro_status_card( (string) $current );
			}
			return;
		}

		$items = array(
			'rwgc-dashboard'      => __( 'Overview', 'reactwoo-geocore' ),
			'rwgc-target-types'   => __( 'Rule builder', 'reactwoo-geocore' ),
			'rwgc-usage'          => __( 'Geo reports', 'reactwoo-geocore' ),
			'rwgc-tools'          => __( 'Tools', 'reactwoo-geocore' ),
			'rwgc-settings'       => __( 'Settings', 'reactwoo-geocore' ),
			'rwgc-addons'         => __( 'Add-ons', 'reactwoo-geocore' ),
		);

		if ( class_exists( 'RWGC_Admin_UI', false ) ) {
			RWGC_Admin_UI::render_inner_nav(
				$items,
				(string) $current,
				array(
					'filter'     => 'rwgc_inner_nav_items',
					'aria_label' => __( 'Geo Core section navigation', 'reactwoo-geocore' ),
				)
			);
		}

		self::render_geocore_pro_status_card( (string) $current );
	}

	/**
	 * GeoCore Pro status and link to license / cloud settings (when Pro is active or relevant).
	 *
	 * @param string $current Current Geo Core admin page slug.
	 * @return void
	 */
	public static function render_geocore_pro_status_card( $current = '' ) {
		if ( ! self::can_manage() ) {
			return;
		}

		/**
		 * Replace the default GeoCore Pro status card HTML (return non-empty string to skip default output).
		 *
		 * @param string $html    Empty string by default; non-empty replaces entire card.
		 * @param string $current Current Geo Core admin page slug.
		 */
		$custom = apply_filters( 'rwgc_geocore_pro_status_card_html', '', $current );
		if ( is_string( $custom ) && '' !== $custom ) {
			echo wp_kses_post( $custom );
			return;
		}

		$pro_main_file = trailingslashit( WP_PLUGIN_DIR ) . 'reactwoo-geocore-pro/reactwoo-geocore-pro.php';
		$pro_installed = is_readable( $pro_main_file );
		$pro_on        = function_exists( 'rwgc_is_pro_enabled' ) && rwgc_is_pro_enabled();
		unset( $current );

		if ( $pro_on ) {
			$license_key = (string) get_option( 'rwgcp_license_key', '' );
			$token       = (string) get_option( 'rwgcp_access_token', '' );
			$expires_at  = (int) get_option( 'rwgcp_token_expires_at', 0 );
			$profiles    = get_option( 'rwgcp_profiles_cache', array() );
			$profile_n   = is_array( $profiles ) ? count( $profiles ) : 0;

			$masked = '';
			if ( strlen( $license_key ) > 8 ) {
				$masked = str_repeat( '•', max( 0, strlen( $license_key ) - 4 ) ) . substr( $license_key, -4 );
			} elseif ( '' !== $license_key ) {
				$masked = str_repeat( '•', min( 8, strlen( $license_key ) ) );
			}

			$cloud = ( '' !== $token );
			if ( $cloud && $expires_at > 0 && $expires_at < time() ) {
				$cloud = false;
			}

			$matched_id = '';
			if ( function_exists( 'rwgc_get_context_snapshot' ) ) {
				$snap = rwgc_get_context_snapshot();
				if ( is_array( $snap ) && isset( $snap['matched_profile'] ) && is_array( $snap['matched_profile'] ) && ! empty( $snap['matched_profile']['profile_id'] ) ) {
					$matched_id = (string) $snap['matched_profile']['profile_id'];
				}
			}

			echo '<div class="rwgc-pro-status rwgc-pro-status--active" role="region" aria-label="' . esc_attr__( 'GeoCore Pro status', 'reactwoo-geocore' ) . '">';
			echo '<div class="rwgc-pro-status__head">';
			echo '<strong class="rwgc-pro-status__title">' . esc_html__( 'GeoCore Pro', 'reactwoo-geocore' ) . '</strong>';
			echo '<span class="rwgc-pro-status__badge">' . esc_html__( 'Active', 'reactwoo-geocore' ) . '</span>';
			echo '</div>';
			echo '<ul class="rwgc-pro-status__list">';
			echo '<li>' . esc_html__( 'Campaign, attribution, and experience profile targeting from the active GeoCore Pro plugin.', 'reactwoo-geocore' ) . '</li>';
			echo '<li><strong>' . esc_html__( 'License key', 'reactwoo-geocore' ) . ':</strong> ';
			if ( '' !== $license_key ) {
				echo '<code>' . esc_html( $masked ) . '</code>';
			} else {
				echo esc_html__( 'Not saved yet', 'reactwoo-geocore' );
			}
			echo '</li>';
			echo '<li><strong>' . esc_html__( 'Cloud', 'reactwoo-geocore' ) . ':</strong> ';
			echo $cloud ? esc_html__( 'Connected', 'reactwoo-geocore' ) : esc_html__( 'Not connected — add your licence in GeoCore Pro', 'reactwoo-geocore' );
			echo '</li>';
			echo '<li><strong>' . esc_html__( 'Cached experience profiles', 'reactwoo-geocore' ) . ':</strong> ' . esc_html( (string) (int) $profile_n ) . '</li>';
			if ( '' !== $matched_id ) {
				echo '<li><strong>' . esc_html__( 'Current context profile (admin preview)', 'reactwoo-geocore' ) . ':</strong> <code>' . esc_html( $matched_id ) . '</code></li>';
			}
			echo '</ul>';
			if ( current_user_can( 'manage_options' ) ) {
				$url = admin_url( 'admin.php?page=rwgcp-geocore-pro' );
				echo '<p class="rwgc-pro-status__actions"><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Open GeoCore Pro', 'reactwoo-geocore' ) . '</a></p>';
			} else {
				echo '<p class="description">' . esc_html__( 'Ask a site administrator to enter the GeoCore Pro license under Settings → GeoCore Pro.', 'reactwoo-geocore' ) . '</p>';
			}
			echo '</div>';
			return;
		}

		if ( $pro_installed ) {
			echo '<div class="rwgc-pro-status rwgc-pro-status--inactive" role="region" aria-label="' . esc_attr__( 'GeoCore Pro status', 'reactwoo-geocore' ) . '">';
			echo '<p><strong>' . esc_html__( 'GeoCore Pro is installed but not active', 'reactwoo-geocore' ) . '</strong> ';
			echo esc_html__( 'Activate it on the Plugins screen to load its features.', 'reactwoo-geocore' ) . '</p>';
			if ( current_user_can( 'activate_plugins' ) ) {
				$url = admin_url( 'plugins.php' );
				echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Open Plugins', 'reactwoo-geocore' ) . '</a></p>';
			}
			echo '</div>';
			return;
		}

	}

	/**
	 * Show admin notices for missing license/DB/etc.
	 *
	 * @return void
	 */
	public static function maybe_show_admin_notices() {
		if ( ! self::can_manage() ) {
			return;
		}

		if ( class_exists( 'RWGC_Admin_Platform', false ) && RWGC_Admin_Platform::is_hub_screen() ) {
			// Platform shell renders notices in rwgc_platform_admin_notices.
		} elseif ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( ! $screen || strpos( (string) $screen->id, 'rwgc-' ) === false ) {
				return;
			}
		}

		$status = RWGC_MaxMind::get_status();

		$maxmind_url = function_exists( 'rwgc_get_maxmind_admin_url' ) ? rwgc_get_maxmind_admin_url() : admin_url( 'admin.php?page=rwgc-integrations-maxmind' );
		$notice_code = RWGC_MaxMind::admin_notice_code(
			! empty( $status['usable'] ),
			! empty( $status['has_license'] ),
			! empty( $status['is_stale'] )
		);

		// auto_update_hint is shown on the MaxMind screen, not as a warning on every Geo page.
		$rwgc_fallback_note = class_exists( 'RWGC_Settings', false ) ? RWGC_Settings::fallback_visitor_sentence() : '';
		if ( 'no_database' === $notice_code ) {
			printf(
				'<div class="notice notice-warning rwgc-notice"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: sentence naming the fallback country. */
						__( 'ReactWoo Geo Core: No country database is on this site, and no MaxMind license key is saved to download one. %s', 'reactwoo-geocore' ),
						$rwgc_fallback_note
					)
				),
				esc_url( $maxmind_url ),
				esc_html__( 'Open MaxMind integration', 'reactwoo-geocore' )
			);
		} elseif ( 'missing_file' === $notice_code ) {
			if ( ! empty( $status['last_error'] ) ) {
				printf(
					'<div class="notice notice-warning rwgc-notice"><p>%1$s <a href="%2$s">%3$s</a></p><p><code>%4$s</code></p></div>',
					esc_html(
						sprintf(
							/* translators: %s: sentence naming the fallback country. */
							__( 'ReactWoo Geo Core: MaxMind country database not found. %s Last error:', 'reactwoo-geocore' ),
							$rwgc_fallback_note
						)
					),
					esc_url( $maxmind_url ),
					esc_html__( 'Download or upload the database', 'reactwoo-geocore' ),
					esc_html( $status['last_error'] )
				);
			} else {
				printf(
					'<div class="notice notice-warning rwgc-notice"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
					esc_html(
						sprintf(
							/* translators: %s: sentence naming the fallback country. */
							__( 'ReactWoo Geo Core: MaxMind country database not found. %s', 'reactwoo-geocore' ),
							$rwgc_fallback_note
						)
					),
					esc_url( $maxmind_url ),
					esc_html__( 'Download or upload the database', 'reactwoo-geocore' )
				);
			}
		} elseif ( 'stale' === $notice_code ) {
			printf(
				'<div class="notice notice-info rwgc-notice"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'ReactWoo Geo Core: MaxMind database may be stale.', 'reactwoo-geocore' ),
				esc_url( $maxmind_url ),
				esc_html__( 'Refresh the database', 'reactwoo-geocore' )
			);
		}
	}

	/**
	 * One setup notice on the Dashboard and Plugins screens while no usable database exists.
	 *
	 * Dismissal is stored per user and is not shown again.
	 *
	 * @return void
	 */
	public static function maybe_show_maxmind_database_notice() {
		if ( ! self::should_show_maxmind_database_notice() ) {
			return;
		}
		$maxmind_url = function_exists( 'rwgc_get_maxmind_admin_url' ) ? rwgc_get_maxmind_admin_url() : admin_url( 'admin.php?page=rwgc-integrations-maxmind' );
		$dismiss_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=rwgc_dismiss_maxmind_db_notice' ),
			'rwgc_dismiss_maxmind_db_notice'
		);
		$fallback    = class_exists( 'RWGC_Settings', false ) ? RWGC_Settings::fallback_visitor_sentence() : '';
		// One complete fragment. admin_notices runs before index.php prints
		// #dashboard-widgets-wrap, so a partial echo would swallow that markup.
		$html  = '<div class="notice notice-warning is-dismissible rwgc-notice rwgc-maxmind-db-notice">';
		$html .= '<p>' . esc_html(
			sprintf(
				/* translators: %s: sentence naming the fallback country. */
				__( 'ReactWoo Geo Core has no country database yet. %s', 'reactwoo-geocore' ),
				$fallback
			)
		) . '</p>';
		$html .= '<p><a class="button button-primary" href="' . esc_url( $maxmind_url ) . '">' . esc_html__( 'Add the database', 'reactwoo-geocore' ) . '</a> ';
		$html .= '<a class="button" href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Dismiss', 'reactwoo-geocore' ) . '</a></p>';
		$html .= '</div>';
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	}

	/**
	 * Persist the Dashboard / Plugins notice when its dismiss button is used.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function enqueue_maxmind_database_notice_script( $hook ) {
		unset( $hook );
		if ( ! self::should_show_maxmind_database_notice() ) {
			return;
		}
		wp_enqueue_script(
			'rwgc-maxmind-db-notice',
			RWGC_URL . 'admin/js/rwgc-maxmind-db-notice.js',
			array(),
			RWGC_VERSION,
			true
		);
		wp_localize_script(
			'rwgc-maxmind-db-notice',
			'rwgcMaxmindDbNotice',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'rwgc_dismiss_maxmind_db_notice' ),
			)
		);
	}

	/**
	 * Dismiss the database setup notice from the Dismiss link.
	 *
	 * @return void
	 */
	public static function handle_dismiss_maxmind_db_notice() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'reactwoo-geocore' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'rwgc_dismiss_maxmind_db_notice' );
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::MAXMIND_DB_NOTICE_META, '1' );
		}
		$redirect = wp_get_referer();
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url( 'index.php' );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Dismiss the database setup notice from the notice dismiss button.
	 *
	 * @return void
	 */
	public static function ajax_dismiss_maxmind_db_notice() {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized', 'reactwoo-geocore' ) ), 403 );
		}
		check_ajax_referer( 'rwgc_dismiss_maxmind_db_notice' );
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::MAXMIND_DB_NOTICE_META, '1' );
		}
		wp_send_json_success();
	}

	/**
	 * Whether the one-time database setup notice should render.
	 *
	 * @return bool
	 */
	private static function should_show_maxmind_database_notice() {
		if ( ! is_admin() || ! self::can_manage() ) {
			return false;
		}
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 || get_user_meta( $user_id, self::MAXMIND_DB_NOTICE_META, true ) ) {
			return false;
		}
		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		$base    = '';
		$id      = '';
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen ) {
				$base = isset( $screen->base ) ? (string) $screen->base : '';
				$id   = isset( $screen->id ) ? (string) $screen->id : '';
			}
		}
		if ( ! self::is_maxmind_setup_notice_screen( $pagenow, $base, $id ) ) {
			return false;
		}
		// Read-only. db_is_usable() with no path adopts a legacy file and writes settings.
		return class_exists( 'RWGC_MaxMind', false ) && ! RWGC_MaxMind::has_usable_database();
	}

	/**
	 * Dashboard (index.php) and Plugins screens. Not the Geo hub page.
	 *
	 * The WordPress Dashboard screen id is "dashboard". The Geo hub id contains
	 * "rwgc-dashboard" and must not match.
	 *
	 * @param string $pagenow     $GLOBALS['pagenow'].
	 * @param string $screen_base WP_Screen::base.
	 * @param string $screen_id   WP_Screen::id.
	 * @return bool
	 */
	public static function is_maxmind_setup_notice_screen( $pagenow, $screen_base = '', $screen_id = '' ) {
		if ( in_array( (string) $pagenow, array( 'index.php', 'plugins.php' ), true ) ) {
			return true;
		}
		if ( in_array( (string) $screen_base, array( 'dashboard', 'plugins' ), true ) ) {
			return true;
		}
		return in_array( (string) $screen_id, array( 'dashboard', 'plugins' ), true );
	}

	/**
	 * Tell editors that stored page versions are untouched when Pro is not entitled.
	 *
	 * @return void
	 */
	public static function maybe_show_page_version_notice() {
		if ( ! is_admin() || ! current_user_can( 'edit_pages' ) ) {
			return;
		}
		if ( function_exists( 'rwgc_page_variants_available' ) && rwgc_page_variants_available() ) {
			return;
		}
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'page' !== $screen->base && 'page' !== $screen->id ) {
			return;
		}
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $post_id <= 0 || '1' !== (string) get_post_meta( $post_id, '_rwgc_route_enabled', true ) ) {
			return;
		}

		$message = __( 'This page still has country-routing settings stored. This plugin does not change, delete, or apply them.', 'reactwoo-geocore' );

		echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Output a prepopulated country &lt;select&gt; (no free-typed ISO2).
	 *
	 * @param string       $name     Input name.
	 * @param string       $selected Current ISO2 (uppercase).
	 * @param array<string, mixed> $args {
	 *   @type string $id               Element id (default: $name).
	 *   @type string $class            CSS classes.
	 *   @type string $show_option_none Label for empty option; empty string to omit.
	 *   @type string $option_none_value Value for empty option.
	 * }
	 * @return void
	 */
	public static function render_country_select( $name, $selected, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'id'                 => $name,
				'class'              => 'rwgc-select-country regular-text',
				'show_option_none'   => __( '-- Select country --', 'reactwoo-geocore' ),
				'option_none_value'  => '',
			)
		);
		$countries = RWGC_Countries::get_options();
		$selected  = strtoupper( substr( (string) $selected, 0, 2 ) );
		printf(
			'<select name="%1$s" id="%2$s" class="%3$s">',
			esc_attr( $name ),
			esc_attr( $args['id'] ),
			esc_attr( $args['class'] )
		);
		if ( '' !== $args['show_option_none'] ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( (string) $args['option_none_value'] ),
				selected( $selected, (string) $args['option_none_value'], false ),
				esc_html( $args['show_option_none'] )
			);
		}
		foreach ( $countries as $code => $label ) {
			$code = strtoupper( (string) $code );
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $code ),
				selected( $selected, $code, false ),
				esc_html( class_exists( 'RWGC_Settings', false ) ? RWGC_Settings::format_country_label( (string) $label, $code ) : (string) $label . ' (' . $code . ')' )
			);
		}
		echo '</select>';
	}

	/**
	 * Output a prepopulated currency &lt;select&gt; (ISO3).
	 *
	 * @param string               $name     Input name.
	 * @param string               $selected Current ISO3.
	 * @param array<string, mixed> $args     Same shape as {@see render_country_select()}.
	 * @return void
	 */
	/**
	 * Output a prepopulated multi-select of countries.
	 *
	 * @param string               $name     Input name. Stored as an array.
	 * @param array<int, string>   $selected Selected ISO2 codes.
	 * @param array<string, mixed> $args     id, class, size.
	 * @return void
	 */
	public static function render_country_multi_select( $name, array $selected, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'id'    => $name,
				'class' => 'rwgc-select-country widefat',
				'size'  => 8,
			)
		);
		$selected_map = array();
		foreach ( $selected as $code ) {
			$iso = strtoupper( substr( sanitize_text_field( (string) $code ), 0, 2 ) );
			if ( preg_match( '/^[A-Z]{2}$/', $iso ) ) {
				$selected_map[ $iso ] = true;
			}
		}
		$countries = class_exists( 'RWGC_Countries', false ) ? RWGC_Countries::get_options() : array();
		printf(
			'<select name="%1$s[]" id="%2$s" class="%3$s" multiple size="%4$d">',
			esc_attr( $name ),
			esc_attr( (string) $args['id'] ),
			esc_attr( (string) $args['class'] ),
			(int) $args['size']
		);
		foreach ( $countries as $code => $label ) {
			$code = strtoupper( (string) $code );
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $code ),
				isset( $selected_map[ $code ] ) ? ' selected="selected"' : '',
				esc_html( class_exists( 'RWGC_Settings', false ) ? RWGC_Settings::format_country_label( (string) $label, $code ) : (string) $label . ' (' . $code . ')' )
			);
		}
		echo '</select>';
	}

	public static function render_currency_select( $name, $selected, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'id'                => $name,
				'class'             => 'rwgc-select-currency regular-text',
				'show_option_none'  => '',
				'option_none_value' => '',
			)
		);
		$currencies = RWGC_Countries::get_currency_options();
		$selected   = strtoupper( substr( (string) $selected, 0, 3 ) );
		printf(
			'<select name="%1$s" id="%2$s" class="%3$s">',
			esc_attr( $name ),
			esc_attr( $args['id'] ),
			esc_attr( $args['class'] )
		);
		if ( '' !== $args['show_option_none'] ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( (string) $args['option_none_value'] ),
				selected( $selected, (string) $args['option_none_value'], false ),
				esc_html( $args['show_option_none'] )
			);
		}
		foreach ( $currencies as $code => $label ) {
			$code = strtoupper( substr( (string) $code, 0, 3 ) );
			$lab  = is_string( $label ) ? wp_strip_all_tags( $label ) : $code;
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $code ),
				selected( $selected, $code, false ),
				esc_html( $lab )
			);
		}
		echo '</select>';
	}
}

