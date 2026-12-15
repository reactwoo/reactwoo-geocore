<?php
/**
 * Conservative, read-only evidence of real published Geo Core usage.
 * No visitor observations, content rendering, or product analytics.
 *
 * @package ReactWooGeoCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RWGC_Review_Usage {
	const MAX_POSTS = 20;
	const MAX_SCAN_OFFSET = 2000;
	const CURSOR_OPTION = 'rwgc_review_scan_offset_v1';
	const MAX_BYTES = 262144;
	const MAX_NODES = 1000;
	const MAX_DEPTH = 32;

	/**
	 * Bounded discovery on the administrator's dashboard. A negative result
	 * is not proof of non-use. Rotate through up to 2,020 recent items,
	 * ordered by stable ID; only one bounded batch per dashboard scan.
	 */
	public static function discover(): bool {
		$offset = min( self::MAX_SCAN_OFFSET, max( 0, (int) get_option( self::CURSOR_OPTION, 0 ) ) );
		$ids = get_posts(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => self::MAX_POSTS,
				'orderby'                => 'ID',
				'offset'                 => $offset,
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( self::qualifies( $post ) ) {
				delete_option( self::CURSOR_OPTION );
				return true;
			}
		}
		update_option( self::CURSOR_OPTION, self::next_offset( $offset, count( $ids ) ), false );
		return false;
	}

	public static function next_offset( int $offset, int $found ): int {
		return $found < self::MAX_POSTS || $offset >= self::MAX_SCAN_OFFSET ? 0 : $offset + self::MAX_POSTS;
	}

	/** Only public, non-password-protected content; no drafts or templates. */
	public static function qualifies( $post ): bool {
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true )
			|| 'publish' !== $post->post_status || '' !== $post->post_password
			|| ! is_post_publicly_viewable( $post ) || strlen( $post->post_content ) > self::MAX_BYTES ) {
			return false;
		}

		// Country-based evidence needs a usable database, unlike free A/B tests.
		$geo_ready = class_exists( 'RWGC_MaxMind', false ) && RWGC_MaxMind::has_usable_database();
		if ( $geo_ready && self::country_surface( RWGC_Surface_Settings::from_post_meta( $post->ID ) ) ) {
			return true;
		}
		$budget = self::MAX_NODES;
		if ( self::blocks( parse_blocks( $post->post_content ), (int) $post->ID, $geo_ready, $budget ) ) {
			return true;
		}

		// Elementor data may remain after deactivation or switching editors.
		// Only inspect actual Elementor-built documents while Elementor is loaded.
		if ( did_action( 'elementor/loaded' ) && 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			$page_settings = get_post_meta( $post->ID, '_elementor_page_settings', true );
			if ( $geo_ready && is_array( $page_settings ) && self::country_surface( RWGC_Surface_Settings::normalize( $page_settings ) ) ) {
				return true;
			}
			$raw = get_post_meta( $post->ID, '_elementor_data', true );
			if ( is_string( $raw ) && strlen( $raw ) <= self::MAX_BYTES ) {
				$nodes = json_decode( $raw, true, self::MAX_DEPTH );
				$budget = self::MAX_NODES;
				if ( is_array( $nodes ) && self::elements( $nodes, (int) $post->ID, $geo_ready, $budget ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Strictly recognise nonempty country criteria. Do not count pro-only,
	 * unsupported, empty or disabled rules as usage.
	 */
	public static function country_surface( array $settings ): bool {
		if ( RWGC_Targeting_Surface_Evaluator::is_country_targeting_enabled( $settings )
			&& self::has_country( RWGC_Targeting_Surface_Evaluator::parse_countries( $settings ) ) ) {
			return true;
		}
		if ( ! RWGC_Targeting_Surface_Evaluator::is_visibility_rules_enabled( $settings ) ) {
			return false;
		}
		// Reuse the same registry resolution used by the targeting evaluator.
		$set = null;
		$id = absint( $settings['rwgc_visibility_rule_library'] ?? 0 );
		if ( ! $id ) {
			$id = absint( $settings['rwgc_applied_visibility_rule_id'] ?? 0 );
		}
		if ( $id ) {
			$post = RWGC_Visibility_Rule_Repository::get_post( $id );
			if ( ! $post || 'publish' !== $post->post_status ) {
				return false;
			}
			if ( class_exists( 'RWGC_Variant_Rule_Applications', false ) && ! RWGC_Variant_Rule_Applications::is_rule_active_for_frontend( $id ) ) {
				return false;
			}
			$set = RWGC_Visibility_Rule_Repository::get_rule_set( $id );
		} else {
			$raw = $settings['rwgc_portable_geo_targeting'] ?? $settings['egp_portable_geo_targeting'] ?? '';
			if ( is_string( $raw ) && strlen( $raw ) <= self::MAX_BYTES ) {
				$set = RWGC_Targeting_Rule_Set_Schema::sanitize( $raw );
			}
		}
		return is_array( $set ) && self::country_rule( $set );
	}

	/** Only nonempty country and country-group conditions qualify. */
	public static function country_rule( array $set ): bool {
		if ( empty( $set['enabled'] ) || empty( $set['rules'] ) || ! is_array( $set['rules'] ) ) {
			return false;
		}
		foreach ( $set['rules'] as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['conditions'] ) || ! is_array( $rule['conditions'] ) ) {
				return false;
			}
			foreach ( $rule['conditions'] as $condition ) {
				if ( ! is_array( $condition ) || ! self::country_condition( $condition ) ) {
					return false;
				}
			}
		}
		return true;
	}

	private static function country_condition( array $condition ): bool {
		$type = $condition['type'] ?? '';
		$value = $condition['value'] ?? array();
		if ( 'country' === $type ) {
			return self::has_country( $value );
		}
		return 'country_group' === $type && self::has_group( $value );
	}

	private static function has_group( $value ): bool {
		$groups = is_array( $value ) ? $value : ( is_string( $value ) ? explode( ',', $value ) : array() );
		$groups = array_filter( $groups, 'is_string' );
		return ! empty( $groups ) && class_exists( 'RWGC_Country_Groups', false )
			&& self::has_country( RWGC_Country_Groups::expand_groups_to_countries( $groups ) );
	}

	private static function has_country( $value ): bool {
		$values = is_array( $value ) ? $value : ( is_string( $value ) ? explode( ',', $value ) : array() );
		$options = RWGC_Countries::get_options();
		foreach ( $values as $country ) {
			if ( is_string( $country ) && preg_match( '/^[A-Z]{2}$/D', strtoupper( trim( $country ) ) )
				&& isset( $options[ strtoupper( trim( $country ) ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function blocks( array $blocks, int $post_id, bool $geo_ready, int &$budget, int $depth = 0 ): bool {
		if ( $depth >= self::MAX_DEPTH ) {
			return false;
		}
		foreach ( $blocks as $block ) {
			if ( --$budget < 0 ) {
				return false;
			}
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name = $block['blockName'] ?? null;
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( $geo_ready && 'reactwoo-geocore/geo-content' === $name && ! empty( $inner )
				&& self::country_surface( RWGC_Surface_Settings::from_block_attributes( $attrs ) ) ) {
				return true;
			}
			if ( 'reactwoo-geocore/ab-test' === $name && self::has_two_arms( $inner ) ) {
				$id = absint( $attrs['testId'] ?? 0 );
				$test = $id ? RWGC_AB_Tests::get( $id ) : null;
				if ( is_array( $test ) && 'publish' === ( $test['status'] ?? '' )
					&& $post_id === (int) ( $test['config']['source_post_id'] ?? 0 )
					&& count( $test['config']['variants'] ?? array() ) >= 2 ) {
					return true;
				}
			}
			if ( in_array( $name, array( 'core/shortcode', null ), true ) && self::shortcode( (string) ( $block['innerHTML'] ?? '' ), $post_id, $geo_ready ) ) {
				return true;
			}
			if ( self::blocks( $inner, $post_id, $geo_ready, $budget, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Only dedicated shortcode blocks or classic content with enclosed content qualify.
	 * Do not execute shortcodes or scan code samples in other block types.
	 */
	private static function shortcode( string $content, int $post_id, bool $geo_ready ): bool {
		if ( strlen( $content ) > self::MAX_BYTES ) {
			return false;
		}
		// Exclude literal examples, comments and code before parsing shortcode syntax.
		$content = preg_replace( '~<!--.*?-->|<(pre|code|script|style)\b[^>]*>.*?</\1\s*>~is', '', $content );
		if ( ! is_string( $content ) || ! preg_match_all( '/' . get_shortcode_regex( array( 'rwgc_if', 'rwgc_ab' ) ) . '/s', $content, $matches, PREG_SET_ORDER ) ) {
			return false;
		}
		foreach ( $matches as $match ) {
			if ( ! empty( $match[1] ) || ! empty( $match[6] ) || '' === trim( (string) ( $match[5] ?? '' ) ) ) {
				continue;
			}
			$attrs = shortcode_parse_atts( $match[3] ?? '' );
			if ( ! is_array( $attrs ) ) {
				continue;
			}
			if ( $geo_ready && 'rwgc_if' === $match[2] ) {
				// Simple country/group include/exclude only; advanced combinations
				// are intentionally left to a later evidence adapter.
				if ( array_diff( array_keys( $attrs ), array( 'country', 'exclude', 'groups', 'groups_exclude' ) ) ) {
					continue;
				}
				if ( self::has_country( $attrs['country'] ?? '' ) || self::has_country( $attrs['exclude'] ?? '' )
					|| self::has_group( $attrs['groups'] ?? '' ) || self::has_group( $attrs['groups_exclude'] ?? '' ) ) {
					return true;
				}
			}
			if ( 'rwgc_ab' === $match[2] ) {
				$id = absint( $attrs['id'] ?? 0 );
				$test = $id ? RWGC_AB_Tests::get( $id ) : null;
				if ( ! is_array( $test ) || 'publish' !== ( $test['status'] ?? '' )
					|| count( $test['config']['variants'] ?? array() ) < 2
					|| $post_id !== (int) get_post_meta( $id, RWGC_Shortcodes::AB_SOURCE_META, true ) ) {
					continue;
				}
				$arms = RWGC_Shortcodes::variant_arms( $match[5] );
				if ( '' !== trim( $arms['a'] ) && '' !== trim( $arms['b'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function has_two_arms( array $blocks ): bool {
		$arms = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 'reactwoo-geocore/ab-variant' !== ( $block['blockName'] ?? '' )
				|| empty( $block['innerBlocks'] ) || ! is_array( $block['innerBlocks'] ) ) {
				continue;
			}
			$variant = $block['attrs']['variant'] ?? 'a';
			if ( in_array( $variant, array( 'a', 'b' ), true ) ) {
				$arms[ $variant ] = true;
			}
		}
		return isset( $arms['a'], $arms['b'] );
	}

	private static function elements( array $nodes, int $post_id, bool $geo_ready, int &$budget, int $depth = 0, bool $nested_ab = false ): bool {
		if ( $depth >= self::MAX_DEPTH ) {
			return false;
		}
		if ( ! $nested_ab && self::elementor_pair( $nodes, $post_id, $budget, array( 'RWGC_AB_Tests', 'get' ) ) ) {
			return true;
		}
		foreach ( $nodes as $node ) {
			if ( --$budget < 0 ) {
				return false;
			}
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( $geo_ready && ! empty( $node['id'] ) && ! empty( $node['elType'] ) && is_array( $node['settings'] ?? null )
				&& self::country_surface( RWGC_Surface_Settings::normalize( $node['settings'] ) ) ) {
				return true;
			}
			if ( is_array( $node['elements'] ?? null ) && self::elements( $node['elements'], $post_id, $geo_ready, $budget, $depth + 1, $nested_ab || '' !== self::elementor_role( $node['settings'] ?? array() ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Match only two saved, paired sibling elements to their own running test. */
	public static function elementor_pair( array $nodes, int $post_id, int &$budget, callable $get_test ): bool {
		$pairs = array();
		foreach ( $nodes as $node ) {
			if ( --$budget < 0 ) {
				return false;
			}
			if ( ! is_array( $node ) || empty( $node['id'] ) || empty( $node['elType'] ) || ! is_array( $node['settings'] ?? null ) ) {
				continue;
			}
			$s = $node['settings'];
			$role = self::elementor_role( $s );
			$id = absint( self::elementor_value( $s, 'rwgc_ab_test' ) );
			if ( '' === $role || ! $id || 'yes' !== self::elementor_value( $s, 'rwgc_ab_pair_ok' ) ) {
				continue;
			}
			$pairs[ $id ][ $role ][] = (string) $node['id'];
		}
		foreach ( $pairs as $id => $arms ) {
			if ( empty( $arms['a'] ) || empty( $arms['b'] ) ) {
				continue;
			}
			$row = $get_test( $id );
			$config = is_array( $row ) && is_array( $row['config'] ?? null ) ? $row['config'] : array();
			if ( 'publish' === ( $row['status'] ?? '' ) && 'elementor' === ( $config['adapter'] ?? '' )
				&& $post_id === (int) ( $config['source_post_id'] ?? 0 )
				&& count( $config['variants'] ?? array() ) >= 2
				&& in_array( $config['element_a'] ?? '', $arms['a'], true )
				&& in_array( $config['element_b'] ?? '', $arms['b'], true )
				&& $config['element_a'] !== $config['element_b'] ) {
				return true;
			}
		}
		return false;
	}

	private static function elementor_role( $settings ): string {
		$role = self::elementor_value( $settings, 'rwgc_ab_role' );
		return in_array( $role, array( 'a', 'variant_a' ), true ) ? 'a' : ( in_array( $role, array( 'b', 'variant_b' ), true ) ? 'b' : '' );
	}

	private static function elementor_value( $settings, string $key ): string {
		$value = is_array( $settings ) ? ( $settings[ $key ] ?? '' ) : '';
		if ( is_array( $value ) ) {
			$value = $value['value'] ?? '';
		}
		return is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
	}

}
