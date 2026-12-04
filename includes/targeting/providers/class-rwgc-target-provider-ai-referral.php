<?php
/**
 * AI assistant referral target (free): did this visit arrive from an AI assistant?
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contributes `ai_referral` (assistant key or empty) and `ai_referral_via` to the context snapshot.
 *
 * The values describe the current request only. They never come from rwgc_st or rwgc_ft. Remembering the
 * assistant for later page views is opt-in; see {@see RWGC_AI_Referral}.
 *
 * Under the Fragment cache mode the page may be cached and shared, so no per-visitor value may enter the render:
 * the server-side snapshot value is empty and the browser classifies the landing instead. See
 * {@see RWGC_AI_Referral_Cache}.
 */
class RWGC_Target_Provider_AI_Referral implements RWGC_Target_Provider_Interface {

	/**
	 * @inheritDoc
	 */
	public function get_provider_key() {
		return 'ai_referral';
	}

	/**
	 * @inheritDoc
	 */
	public function is_available() {
		return RWGC_AI_Referral::load_library();
	}

	/**
	 * @inheritDoc
	 */
	public function register_targets( RWGC_Target_Registry $registry ) {
		$registry->register_target_type(
			array(
				'key'                  => 'ai_referral',
				'label'                => __( 'AI assistant referral', 'reactwoo-geocore' ),
				'group'                => 'traffic',
				'description'          => __( 'The visit arrived from an AI assistant such as ChatGPT, Claude or Perplexity, judged from this request\'s referrer or utm_source only. Search engines are not AI assistants.', 'reactwoo-geocore' ),
				'operators'            => array( 'in', 'not_in', 'is', 'is_not' ),
				'value_mode'           => 'multi',
				'provider'             => $this->get_provider_key(),
				'supports_simulation'  => true,
				'get_choices_callback' => array( 'RWGC_AI_Referral', 'builder_choices' ),
			)
		);
		$registry->register_target_type(
			array(
				'key'                 => 'ai_referral_via',
				'label'               => __( 'AI referral signal', 'reactwoo-geocore' ),
				'group'               => 'traffic',
				'description'         => __( 'How the AI referral was recognised: utm_source, referrer or app.', 'reactwoo-geocore' ),
				'operators'           => array( 'is', 'is_not' ),
				'value_mode'          => 'single',
				'provider'            => $this->get_provider_key(),
				'supports_simulation' => true,
			)
		);
	}

	/**
	 * @inheritDoc
	 */
	public function resolve_context_values( array $base = array() ) {
		if ( RWGC_AI_Referral_Cache::is_fragment() ) {
			return array(
				'ai_referral'     => '',
				'ai_referral_via' => '',
			);
		}
		return array(
			'ai_referral'     => RWGC_AI_Referral::assistant(),
			'ai_referral_via' => RWGC_AI_Referral::via(),
		);
	}

	/**
	 * @inheritDoc
	 */
	public function get_admin_status() {
		$detail = RWGC_AI_Referral_Cache::is_fragment()
			? __( 'Fragment cache mode: pages stay cacheable and a script on this site classifies the landing in the browser.', 'reactwoo-geocore' )
			: __( 'Server cache mode: a page that uses an AI referral rule is marked not cacheable so one visitor\'s version is never shared. If a cache layer strips utm_* from the URL, a script on this site reads utm_source in the browser and reloads the page once so the rule can match.', 'reactwoo-geocore' );
		return array(
			'label'  => __( 'AI assistant referral', 'reactwoo-geocore' ),
			'state'  => $this->is_available() ? 'ok' : 'unavailable',
			'detail' => $detail,
		);
	}
}
