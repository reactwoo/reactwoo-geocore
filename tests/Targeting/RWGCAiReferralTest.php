<?php
/**
 * AI assistant referral: classification, no cookie unless opted in, provider, and the targeting rule.
 *
 * @covers RWGC_AI_Referral
 * @covers RWGC_Target_Provider_AI_Referral
 */

use PHPUnit\Framework\TestCase;

$rwgc_root = dirname( __DIR__, 2 );
require_once $rwgc_root . '/includes/targeting/class-rwgc-context-snapshot.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-target-operators.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-targeting-rule-set-schema.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-rule-evaluator.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-target-registry.php';
require_once $rwgc_root . '/includes/targeting/interface-rwgc-target-provider.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-ai-referral.php';
require_once $rwgc_root . '/includes/targeting/class-rwgc-ai-referral-cache.php';
require_once $rwgc_root . '/includes/targeting/providers/class-rwgc-target-provider-ai-referral.php';

final class RWGCAiReferralTest extends TestCase {

	/** @var array<int, array<string, mixed>> */
	private $cookie_writes = array();

	protected function setUp(): void {
		parent::setUp();
		$_SERVER = array_diff_key( $_SERVER, array_flip( array( 'HTTP_REFERER', 'HTTP_SEC_GPC' ) ) );
		$_GET    = array();
		$_COOKIE = array();
		$this->cookie_writes = array();
		$GLOBALS['rwgc_test_filters'] = array(
			'rwgc_ai_referral_write_cookie' => function ( $handled, $args ) {
				$this->cookie_writes[] = $args;
				return true;
			},
		);
		RWGC_AI_Referral::reset();
		RWGC_AI_Referral_Cache::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['rwgc_test_filters'] = array();
		$_SERVER = array_diff_key( $_SERVER, array_flip( array( 'HTTP_REFERER', 'HTTP_SEC_GPC' ) ) );
		$_GET    = array();
		$_COOKIE = array();
		RWGC_AI_Referral::reset();
		parent::tearDown();
	}

	private function opt_in(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_persist'] = static function () {
			return true;
		};
	}

	/**
	 * @return array<string, array{0: string|null, 1: string|null, 2: string}>
	 */
	public static function positives(): array {
		return array(
			'chatgpt referrer'         => array( 'https://chatgpt.com/c/abc', null, 'chatgpt' ),
			'old chatgpt host'         => array( 'https://chat.openai.com/', null, 'chatgpt' ),
			'claude referrer'          => array( 'https://claude.ai/chat/1', null, 'claude' ),
			'perplexity subdomain'     => array( 'https://www.perplexity.ai/search?q=x', null, 'perplexity' ),
			'gemini'                   => array( 'https://gemini.google.com/app', null, 'gemini' ),
			'copilot'                  => array( 'https://copilot.microsoft.com/', null, 'copilot' ),
			'utm chatgpt.com'          => array( null, 'chatgpt.com', 'chatgpt' ),
			'utm perplexity'           => array( null, 'perplexity.ai', 'perplexity' ),
			'utm upper case and www'   => array( null, 'WWW.ChatGPT.com', 'chatgpt' ),
			'utm wins over referrer'   => array( 'https://claude.ai/', 'chatgpt.com', 'chatgpt' ),
			'unknown utm falls through' => array( 'https://claude.ai/', 'newsletter', 'claude' ),
			'grok.com'                  => array( 'https://grok.com/', null, 'grok' ),
			'grok on x.com'             => array( 'https://x.com/i/grok', null, 'grok' ),
			'grok on www.x.com deeper'  => array( 'https://www.x.com/i/grok/share/abc', null, 'grok' ),
			'utm grok'                  => array( null, 'grok', 'grok' ),
			'deepseek chat'             => array( 'https://chat.deepseek.com/a/chat', null, 'deepseek' ),
			'utm deepseek'              => array( null, 'deepseek', 'deepseek' ),
		);
	}

	/**
	 * @dataProvider positives
	 */
	public function test_classifies_ai_referrals( ?string $referrer, ?string $utm, string $assistant ): void {
		$r = RWGC_AI_Referral::classify( $referrer, $utm );
		$this->assertIsArray( $r );
		$this->assertSame( $assistant, $r['assistant'] );
	}

	/**
	 * @return array<string, array{0: string|null, 1: string|null}>
	 */
	public static function negatives(): array {
		return array(
			'google search'               => array( 'https://www.google.com/search?q=hotels', null ),
			'google search mentioning ai' => array( 'https://www.google.com/search?q=chatgpt.com', null ),
			'bing'                        => array( 'https://www.bing.com/', null ),
			'duckduckgo'                  => array( 'https://duckduckgo.com/?q=x', null ),
			'facebook'                    => array( 'https://l.facebook.com/l.php?u=https://chatgpt.com', null ),
			'lookalike suffix'            => array( 'https://chatgpt.com.evil.example/', null ),
			'lookalike prefix'            => array( 'https://notchatgpt.com/', null ),
			'plain x.com is not Grok'     => array( 'https://x.com/', null ),
			'x.com home is not Grok'      => array( 'https://x.com/home', null ),
			'x.com grokbot is not Grok'   => array( 'https://x.com/i/grokbot', null ),
			'deepseek.com company site'   => array( 'https://deepseek.com/', null ),
			'utm x.com is not Grok'       => array( null, 'x.com' ),
			'utm xai is not documented'   => array( null, 'xai' ),
			'path only'                   => array( 'https://example.org/chatgpt.com', null ),
			'plain newsletter utm'        => array( null, 'newsletter' ),
			'google utm'                  => array( null, 'google' ),
			'campaign utm'                => array( 'https://www.google.com/', 'spring_sale' ),
			'empty'                       => array( '', '' ),
			'null'                        => array( null, null ),
			'not a url'                   => array( 'chatgpt.com', null ),
			'javascript scheme'           => array( 'javascript://chatgpt.com/', null ),
			'oversized utm'               => array( null, str_repeat( 'a', 500 ) . 'chatgpt.com' ),
		);
	}

	/**
	 * @dataProvider negatives
	 */
	public function test_rejects_false_positives( ?string $referrer, ?string $utm ): void {
		$this->assertNull( RWGC_AI_Referral::classify( $referrer, $utm ) );
	}

	public function test_request_classification_reads_referer_and_utm(): void {
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/chat/9';
		$this->assertSame( 'claude', RWGC_AI_Referral::assistant() );
		$this->assertSame( 'referrer', RWGC_AI_Referral::via() );

		RWGC_AI_Referral::reset();
		unset( $_SERVER['HTTP_REFERER'] );
		$_GET['utm_source'] = 'chatgpt.com';
		$this->assertSame( 'chatgpt', RWGC_AI_Referral::assistant() );
		$this->assertSame( 'utm_source', RWGC_AI_Referral::via() );
	}

	public function test_no_signal_is_not_an_ai_visit(): void {
		$this->assertSame( '', RWGC_AI_Referral::assistant() );
		$this->assertSame( '', RWGC_AI_Referral::via() );
	}

	public function test_attribution_cookies_are_never_read(): void {
		$touch = rawurlencode( wp_json_encode( array( 'source' => 'chatgpt.com', 'medium' => 'referral', 'campaign' => 'chatgpt' ) ) );
		$_COOKIE['rwgc_st'] = $touch;
		$_COOKIE['rwgc_ft'] = $touch;
		$this->opt_in();
		$this->assertSame( '', RWGC_AI_Referral::assistant(), 'a campaign from a previous visit is not an AI visit today' );
	}

	public function test_attribution_cookies_do_not_leak_even_through_utm_in_cookie_only(): void {
		$_COOKIE['rwgc_st'] = rawurlencode( wp_json_encode( array( 'source' => 'perplexity.ai' ) ) );
		$this->assertSame( '', RWGC_AI_Referral::assistant() );
		$this->assertSame( array(), $this->cookie_writes );
	}

	public function test_no_cookie_is_written_by_default(): void {
		$_SERVER['HTTP_REFERER'] = 'https://chatgpt.com/';
		$this->assertSame( 'chatgpt', RWGC_AI_Referral::assistant() );
		$this->assertSame( array(), $this->cookie_writes );
	}

	public function test_opt_in_writes_only_the_assistant_key_in_a_session_cookie(): void {
		$this->opt_in();
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		RWGC_AI_Referral::assistant();
		$this->assertCount( 1, $this->cookie_writes );
		$w = $this->cookie_writes[0];
		$this->assertSame( 'rwgc_air', $w['name'] );
		$this->assertSame( 'claude', $w['value'] );
		$this->assertSame( 0, $w['expires'], 'session cookie' );
		$this->assertTrue( $w['httponly'] );
		$this->assertSame( 'Lax', $w['samesite'] );
	}

	public function test_opt_in_does_not_write_for_a_non_ai_visit(): void {
		$this->opt_in();
		$_SERVER['HTTP_REFERER'] = 'https://www.google.com/';
		RWGC_AI_Referral::assistant();
		$this->assertSame( array(), $this->cookie_writes );
	}

	public function test_opt_in_reads_the_remembered_assistant_on_a_later_page(): void {
		$this->opt_in();
		$_COOKIE['rwgc_air'] = 'perplexity';
		$this->assertSame( 'perplexity', RWGC_AI_Referral::assistant() );
		$this->assertSame( '', RWGC_AI_Referral::via(), 'remembered, not classified from this request' );
	}

	public function test_without_opt_in_the_cookie_is_ignored(): void {
		$_COOKIE['rwgc_air'] = 'perplexity';
		$this->assertSame( '', RWGC_AI_Referral::assistant() );
	}

	public function test_remembered_value_must_be_a_known_assistant(): void {
		$this->opt_in();
		foreach ( array( 'evil', '<script>', 'any', '../x', str_repeat( 'a', 300 ), 'google' ) as $bad ) {
			RWGC_AI_Referral::reset();
			$_COOKIE['rwgc_air'] = $bad;
			$this->assertSame( '', RWGC_AI_Referral::assistant(), 'value: ' . $bad );
		}
	}

	public function test_current_signal_beats_the_remembered_one(): void {
		$this->opt_in();
		$_COOKIE['rwgc_air']     = 'perplexity';
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		$this->assertSame( 'claude', RWGC_AI_Referral::assistant() );
		$this->assertSame( 'claude', $this->cookie_writes[0]['value'] );
	}

	public function test_global_privacy_control_turns_persistence_off(): void {
		$this->opt_in();
		$_SERVER['HTTP_SEC_GPC'] = '1';
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		$this->assertSame( 'claude', RWGC_AI_Referral::assistant(), 'the request itself still classifies' );
		$this->assertSame( array(), $this->cookie_writes );

		RWGC_AI_Referral::reset();
		$_SERVER['HTTP_REFERER'] = '';
		$_COOKIE['rwgc_air']     = 'claude';
		$this->assertSame( '', RWGC_AI_Referral::assistant() );
	}

	public function test_attribution_consent_filter_turns_persistence_off(): void {
		$this->opt_in();
		$GLOBALS['rwgc_test_filters']['rwgc_context_attribution_should_persist'] = static function () {
			return false;
		};
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		RWGC_AI_Referral::assistant();
		$this->assertSame( array(), $this->cookie_writes );
	}

	/* ---- utm_source mirror: cache layers that drop utm_* before PHP runs ---- */

	public function test_mirror_parameter_is_read_like_utm_source_when_the_server_saw_none(): void {
		$_GET['rwgc_air_utm'] = 'chatgpt.com';
		$this->assertSame( 'chatgpt', RWGC_AI_Referral::assistant() );
		$this->assertSame( 'utm_source', RWGC_AI_Referral::via() );
	}

	public function test_mirror_parameter_name_does_not_start_with_utm(): void {
		$this->assertSame( 'rwgc_air_utm', RWGC_AI_Referral::UTM_MIRROR_PARAM );
		$this->assertStringStartsNotWith( 'utm', RWGC_AI_Referral::UTM_MIRROR_PARAM, 'a "drop utm*" cache setting must not strip it' );
	}

	public function test_a_real_utm_source_wins_over_the_mirror(): void {
		$_GET['utm_source']   = 'perplexity.ai';
		$_GET['rwgc_air_utm'] = 'chatgpt.com';
		$this->assertSame( 'perplexity', RWGC_AI_Referral::assistant() );
	}

	public function test_mirror_does_not_override_a_real_but_unknown_utm_source(): void {
		$_GET['utm_source']      = 'newsletter';
		$_GET['rwgc_air_utm']    = 'chatgpt.com';
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		$this->assertSame( 'claude', RWGC_AI_Referral::assistant(), 'the referrer decides, as for any unknown utm_source' );
	}

	public function test_mirror_beats_a_referrer_like_utm_source_does(): void {
		$_GET['rwgc_air_utm']    = 'chatgpt.com';
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		$this->assertSame( 'chatgpt', RWGC_AI_Referral::assistant() );
	}

	public function test_mirror_values_that_are_not_known_assistants_are_not_ai(): void {
		foreach ( array( 'newsletter', 'google', 'constructor', '<script>', str_repeat( 'a', 300 ), 'chatgpt.com.evil.example' ) as $bad ) {
			RWGC_AI_Referral::reset();
			$_GET['rwgc_air_utm'] = $bad;
			$this->assertSame( '', RWGC_AI_Referral::assistant(), 'value: ' . $bad );
		}
		RWGC_AI_Referral::reset();
		$_GET['rwgc_air_utm'] = array( 'chatgpt.com' );
		$this->assertSame( '', RWGC_AI_Referral::assistant(), 'an array is ignored' );
	}

	public function test_mirror_describes_this_request_only(): void {
		$_GET['rwgc_air_utm'] = 'chatgpt.com';
		$this->assertSame( 'chatgpt', RWGC_AI_Referral::assistant() );
		RWGC_AI_Referral::reset();
		$_GET = array();
		$this->assertSame( '', RWGC_AI_Referral::assistant(), 'the next page view, without the parameter, is not an AI visit' );
		$this->assertSame( array(), $this->cookie_writes );
	}

	public function test_mirror_writes_no_cookie_unless_opted_in(): void {
		$_GET['rwgc_air_utm'] = 'chatgpt.com';
		RWGC_AI_Referral::assistant();
		$this->assertSame( array(), $this->cookie_writes );
	}

	public function test_mirror_with_opt_in_writes_only_the_assistant_key(): void {
		$this->opt_in();
		$_GET['rwgc_air_utm'] = 'chatgpt.com';
		RWGC_AI_Referral::assistant();
		$this->assertCount( 1, $this->cookie_writes );
		$this->assertSame( 'rwgc_air', $this->cookie_writes[0]['name'] );
		$this->assertSame( 'chatgpt', $this->cookie_writes[0]['value'] );
		$this->assertSame( 0, $this->cookie_writes[0]['expires'] );
	}

	public function test_mirror_respects_global_privacy_control_and_the_consent_filter(): void {
		$this->opt_in();
		$_SERVER['HTTP_SEC_GPC'] = '1';
		$_GET['rwgc_air_utm']    = 'chatgpt.com';
		$this->assertSame( 'chatgpt', RWGC_AI_Referral::assistant(), 'the request itself still classifies' );
		$this->assertSame( array(), $this->cookie_writes, 'GPC: never persisted' );

		unset( $_SERVER['HTTP_SEC_GPC'] );
		RWGC_AI_Referral::reset();
		$GLOBALS['rwgc_test_filters']['rwgc_context_attribution_should_persist'] = static function () {
			return false;
		};
		RWGC_AI_Referral::assistant();
		$this->assertSame( array(), $this->cookie_writes, 'consent filter: never persisted' );
	}

	public function test_matches_semantics(): void {
		$this->assertTrue( RWGC_AI_Referral::matches( 'chatgpt', 'in', array( 'chatgpt', 'claude' ) ) );
		$this->assertFalse( RWGC_AI_Referral::matches( 'gemini', 'in', array( 'chatgpt', 'claude' ) ) );
		$this->assertTrue( RWGC_AI_Referral::matches( 'gemini', 'in', array( 'any' ) ) );
		$this->assertTrue( RWGC_AI_Referral::matches( 'gemini', 'in', array() ), 'empty list means any AI assistant' );
		$this->assertFalse( RWGC_AI_Referral::matches( '', 'in', array() ), 'a non-AI visit never matches' );
		$this->assertFalse( RWGC_AI_Referral::matches( '', 'in', array( 'any' ) ) );
		$this->assertTrue( RWGC_AI_Referral::matches( '', 'not_in', array( 'any' ) ) );
		$this->assertTrue( RWGC_AI_Referral::matches( 'gemini', 'not_in', array( 'chatgpt' ) ) );
		$this->assertFalse( RWGC_AI_Referral::matches( 'chatgpt', 'not_in', array( 'chatgpt' ) ) );
		$this->assertTrue( RWGC_AI_Referral::matches( 'chatgpt', 'is', 'chatgpt' ) );
		$this->assertTrue( RWGC_AI_Referral::matches( 'claude', 'is_not', 'chatgpt' ) );
		$this->assertTrue( RWGC_AI_Referral::matches( 'ChatGPT', 'in', array( 'CHATGPT' ) ), 'keys are normalised' );
		$this->assertTrue( RWGC_AI_Referral::matches( 'chatgpt', 'in', new stdClass() ), 'an unusable stored value behaves like an empty list' );
		$this->assertFalse( RWGC_AI_Referral::matches( '', 'in', new stdClass() ) );
	}

	public function test_builder_choices_lead_with_any_and_cover_main_assistants(): void {
		$choices = RWGC_AI_Referral::builder_choices();
		$this->assertSame( 'any', $choices[0]['v'] );
		$keys = array_column( $choices, 'v' );
		foreach ( array( 'chatgpt', 'claude', 'perplexity', 'gemini', 'copilot', 'grok', 'deepseek' ) as $k ) {
			$this->assertContains( $k, $keys );
		}
		$this->assertNotContains( 'google', $keys, 'google search is not an AI assistant referral' );
		foreach ( $choices as $row ) {
			$this->assertArrayHasKey( 'l', $row );
			$this->assertNotSame( '', $row['l'] );
		}
	}

	public function test_builder_field_is_added_once_and_is_free(): void {
		$ctx = RWGC_AI_Referral::add_builder_field( array( 'pro' => false ) );
		$this->assertCount( 1, $ctx['extra_fields'] );
		$field = $ctx['extra_fields'][0];
		$this->assertSame( 'ai_referral', $field['key'] );
		$this->assertSame( 'ai_referral', $field['portableType'] );
		$this->assertFalse( $field['pro'] );
		$this->assertTrue( $field['multi'] );
		$again = RWGC_AI_Referral::add_builder_field( $ctx );
		$this->assertCount( 1, $again['extra_fields'], 'idempotent' );
		$this->assertSame( 'x', RWGC_AI_Referral::add_builder_field( 'x' ) );
	}

	public function test_provider_values_server_mode(): void {
		$_SERVER['HTTP_REFERER'] = 'https://perplexity.ai/';
		$p = new RWGC_Target_Provider_AI_Referral();
		$this->assertTrue( $p->is_available() );
		$this->assertSame( 'ai_referral', $p->get_provider_key() );
		$v = $p->resolve_context_values();
		$this->assertSame( 'perplexity', $v['ai_referral'] );
		$this->assertSame( 'referrer', $v['ai_referral_via'] );
	}

	public function test_provider_values_are_empty_in_fragment_mode(): void {
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'fragment';
		};
		$_SERVER['HTTP_REFERER'] = 'https://perplexity.ai/';
		$v = ( new RWGC_Target_Provider_AI_Referral() )->resolve_context_values();
		$this->assertSame( '', $v['ai_referral'], 'a cacheable render must not carry a per-visitor value' );
		$this->assertSame( '', $v['ai_referral_via'] );
	}

	public function test_provider_registers_targets(): void {
		$registry = RWGC_Target_Registry::instance();
		( new RWGC_Target_Provider_AI_Referral() )->register_targets( $registry );
		$def = $registry->get_target_type( 'ai_referral' );
		$this->assertIsArray( $def );
		$this->assertSame( 'multi', $def['value_mode'] );
		$this->assertContains( 'not_in', $def['operators'] );
		$this->assertSame( 'ai_referral', $def['provider'] );
		$this->assertIsArray( $registry->get_target_type( 'ai_referral_via' ) );
	}

	public function test_provider_status_names_the_cache_mode(): void {
		$p = new RWGC_Target_Provider_AI_Referral();
		$this->assertStringContainsString( 'Server cache mode', $p->get_admin_status()['detail'] );
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'fragment';
		};
		$this->assertStringContainsString( 'Fragment cache mode', $p->get_admin_status()['detail'] );
	}

	private function snapshot( string $assistant ): RWGC_Context_Snapshot {
		return new RWGC_Context_Snapshot( array( 'ai_referral' => $assistant ) );
	}

	public function test_targeting_rule_matches_selected_assistants(): void {
		$cond = array( 'type' => 'ai_referral', 'operator' => 'in', 'value' => array( 'chatgpt', 'claude' ) );
		$this->assertTrue( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( 'chatgpt' ) ) );
		$this->assertTrue( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( 'claude' ) ) );
		$this->assertFalse( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( 'perplexity' ) ) );
		$this->assertFalse( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( '' ) ) );
	}

	public function test_targeting_rule_any_assistant_preset(): void {
		$cond = array( 'type' => 'ai_referral', 'operator' => 'in', 'value' => array( 'any' ) );
		$this->assertTrue( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( 'gemini' ) ) );
		$this->assertFalse( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( '' ) ) );
	}

	public function test_targeting_rule_excludes(): void {
		$cond = array( 'type' => 'ai_referral', 'operator' => 'not_in', 'value' => array( 'chatgpt' ) );
		$this->assertFalse( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( 'chatgpt' ) ) );
		$this->assertTrue( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( 'claude' ) ) );
		$this->assertTrue( RWGC_Rule_Evaluator::matches_condition( $cond, $this->snapshot( '' ) ) );
	}

	public function test_targeting_rule_is_evaluated_by_core_not_inert(): void {
		$this->assertContains( 'ai_referral', RWGC_Targeting_Rule_Set_Schema::FREE_CONDITION_TYPES );
		$this->assertFalse( RWGC_Targeting_Rule_Set_Schema::is_pro_gated_condition_type( 'ai_referral' ) );
		$this->assertArrayHasKey( 'ai_referral', RWGC_Rule_Evaluator::get_condition_resolvers() );
		$defs = RWGC_Targeting_Rule_Set_Schema::get_rule_target_type_definitions();
		$this->assertFalse( $defs['ai_referral']['pro'] );
	}

	public function test_rule_set_with_ai_referral_through_the_full_evaluator(): void {
		$set = array(
			'enabled' => true,
			'mode'    => 'show_if',
			'match'   => 'any',
			'rules'   => array(
				array(
					'match'      => 'all',
					'conditions' => array(
						array( 'type' => 'ai_referral', 'operator' => 'in', 'value' => array( 'perplexity' ) ),
					),
				),
			),
		);
		$this->assertTrue( RWGC_Rule_Evaluator::matches( $set, $this->snapshot( 'perplexity' ) ) );
		$this->assertFalse( RWGC_Rule_Evaluator::matches( $set, $this->snapshot( 'claude' ) ) );
		$this->assertFalse( RWGC_Rule_Evaluator::matches( $set, $this->snapshot( '' ) ) );
	}

	public function test_opt_in_cookie_is_written_before_the_template_on_a_landing(): void {
		$this->opt_in();
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/chat/1';
		$this->assertSame( array(), $this->cookie_writes, 'the body has not rendered, so nothing has called assistant() yet' );
		RWGC_AI_Referral::prepare_frontend_response();
		$this->assertCount( 1, $this->cookie_writes );
		$this->assertSame( 'rwgc_air', $this->cookie_writes[0]['name'] );
		$this->assertSame( 'claude', $this->cookie_writes[0]['value'] );
		$this->assertSame( 0, $this->cookie_writes[0]['expires'] );
	}

	public function test_early_cookie_respects_opt_in_fragment_mode_gpc_and_a_missing_signal(): void {
		$_SERVER['HTTP_REFERER'] = 'https://claude.ai/';
		RWGC_AI_Referral::prepare_frontend_response();
		$this->assertSame( array(), $this->cookie_writes, 'off by default' );

		$this->opt_in();
		$GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] = static function () {
			return 'fragment';
		};
		RWGC_AI_Referral::prepare_frontend_response();
		$this->assertSame( array(), $this->cookie_writes, 'fragment mode keeps the page cacheable; the script writes the cookie' );
		unset( $GLOBALS['rwgc_test_filters']['rwgc_ai_referral_cache_mode'] );

		$_SERVER['HTTP_SEC_GPC'] = '1';
		RWGC_AI_Referral::prepare_frontend_response();
		$this->assertSame( array(), $this->cookie_writes, 'Global Privacy Control' );
		unset( $_SERVER['HTTP_SEC_GPC'] );

		$_SERVER['HTTP_REFERER'] = '';
		RWGC_AI_Referral::prepare_frontend_response();
		$this->assertSame( array(), $this->cookie_writes, 'a later page view has no signal of its own' );
	}

	public function test_early_cookie_is_not_sent_again_when_the_browser_already_has_it(): void {
		$this->opt_in();
		$_SERVER['HTTP_REFERER'] = 'https://chatgpt.com/c/1';
		$_COOKIE['rwgc_air']     = 'chatgpt';
		RWGC_AI_Referral::prepare_frontend_response();
		$this->assertSame( array(), $this->cookie_writes );
	}

	public function test_prepare_frontend_response_runs_before_the_template(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/targeting/class-rwgc-ai-referral.php' );
		$this->assertMatchesRegularExpression(
			"/add_action\\(\\s*'template_redirect'\\s*,\\s*array\\(\\s*__CLASS__\\s*,\\s*'prepare_frontend_response'\\s*\\)\\s*,\\s*0\\s*\\)/",
			$src
		);
	}

	public function test_core_vocabulary_unchanged_for_other_condition_types(): void {
		$resolvers = RWGC_Rule_Evaluator::get_condition_resolvers();
		foreach ( array( 'device', 'utm_source', 'language', 'returning_visitor' ) as $pro_type ) {
			$this->assertArrayNotHasKey( $pro_type, $resolvers );
		}
	}
}
