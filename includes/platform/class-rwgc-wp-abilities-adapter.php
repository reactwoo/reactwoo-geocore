<?php
/**
 * Optional bridge from ReactWoo capabilities → WordPress Abilities API (WP 6.9+).
 *
 * Internal registry remains authoritative. Three read-only admin tools are
 * registered with the WordPress Abilities API and flagged mcp.public so the
 * WordPress MCP Adapter default server can list them. Conditions and actions
 * stay on the Decision Runtime.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers ReactWoo discovery tools as WP Abilities when the API exists.
 */
final class RWGC_WP_Abilities_Adapter {

	const TOOL_LIST     = 'reactwoo/list-capabilities';
	const TOOL_DESCRIBE = 'reactwoo/describe-capability';
	const TOOL_SITE     = 'reactwoo/site-context';

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! self::is_supported() ) {
			return;
		}

		// Categories must be registered on this hook (WP 6.9+).
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		// Abilities must be registered on this hook — never on plain `init`.
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		// R2-5: an application-password user is only known once the REST
		// request is authenticated, after abilities are registered. Remove the
		// write abilities this user may not use before the request is served,
		// and filter any listing that still contains them.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'prune_write_abilities' ), 0, 1 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'filter_write_abilities_response' ), PHP_INT_MAX, 1 );
	}

	/**
	 * Names of write abilities the current user may not use.
	 *
	 * @return list<string>
	 */
	public static function hidden_write_abilities() {
		if ( ! class_exists( 'RWGC_Agent_Write_Registry', false ) || ! class_exists( 'RWGC_Agent_Write_Policy', false ) ) {
			return array();
		}
		$out = array();
		foreach ( RWGC_Agent_Write_Registry::all() as $id => $cap ) {
			if ( ! RWGC_Agent_Write_Policy::user_can_group( $cap['group'] ) ) {
				$name = self::ability_name( $id );
				if ( '' !== $name ) {
					$out[] = $name;
				}
			}
		}
		return $out;
	}

	/**
	 * rest_pre_dispatch: unregister write abilities this user may not use, so
	 * no REST or MCP listing or lookup in this request can show them.
	 *
	 * @param mixed $result Pre-dispatch result (passed through).
	 * @return mixed
	 */
	public static function prune_write_abilities( $result ) {
		if ( function_exists( 'wp_unregister_ability' ) && function_exists( 'wp_has_ability' ) ) {
			foreach ( self::hidden_write_abilities() as $name ) {
				if ( wp_has_ability( $name ) ) {
					wp_unregister_ability( $name );
				}
			}
		}
		return $result;
	}

	/**
	 * rest_post_dispatch fallback: drop hidden write abilities from listings,
	 * and answer "not found" for a single one.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public static function filter_write_abilities_response( $response ) {
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) {
			return $response;
		}
		$hidden = self::hidden_write_abilities();
		$data   = $response->get_data();
		if ( array() === $hidden || ! is_array( $data ) ) {
			return $response;
		}
		if ( isset( $data['name'] ) && is_string( $data['name'] ) ) {
			if ( in_array( $data['name'], $hidden, true ) ) {
				$response->set_data( array( 'code' => 'rest_ability_not_found', 'message' => __( 'Ability not found.', 'reactwoo-geocore' ), 'data' => array( 'status' => 404 ) ) );
				if ( method_exists( $response, 'set_status' ) ) {
					$response->set_status( 404 );
				}
			}
			return $response;
		}
		$kept    = array();
		$changed = false;
		foreach ( $data as $k => $item ) {
			if ( is_array( $item ) && isset( $item['name'] ) && in_array( $item['name'], $hidden, true ) ) {
				$changed = true;
				continue;
			}
			$kept[ $k ] = $item;
		}
		if ( $changed ) {
			$response->set_data( array_keys( $data ) === range( 0, count( $data ) - 1 ) ? array_values( $kept ) : $kept );
		}
		return $response;
	}

	/**
	 * @return bool
	 */
	public static function is_supported() {
		return function_exists( 'wp_register_ability' )
			&& function_exists( 'wp_register_ability_category' );
	}

	/**
	 * Tool ids exposed to MCP. Individual capability ids are not tools.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function tools() {
		return array(
			self::TOOL_LIST     => array(
				'label'       => __( 'List ReactWoo capabilities', 'reactwoo-geocore' ),
				'description' => __( 'List installed ReactWoo capabilities (id, type, provider, entitlement, availability). Does not run them.', 'reactwoo-geocore' ),
			),
			self::TOOL_DESCRIBE => array(
				'label'       => __( 'Describe a ReactWoo capability', 'reactwoo-geocore' ),
				'description' => __( 'Describe one installed capability, including its input and output schema. Does not run it.', 'reactwoo-geocore' ),
			),
			self::TOOL_SITE     => array(
				'label'       => __( 'ReactWoo site context', 'reactwoo-geocore' ),
				'description' => __( 'Read whether Geo is ready, which satellites are licensed, and which experiences are active.', 'reactwoo-geocore' ),
			),
		);
	}

	/**
	 * @return void
	 */
	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		if ( ! apply_filters( 'reactwoo_bridge_wp_abilities', true ) ) {
			return;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WP core API.
		wp_register_ability_category(
			'reactwoo',
			array(
				'label'       => __( 'ReactWoo', 'reactwoo-geocore' ),
				'description' => __( 'ReactWoo platform discovery for administrators.', 'reactwoo-geocore' ),
			)
		);
	}

	/**
	 * @return void
	 */
	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		if ( ! apply_filters( 'reactwoo_bridge_wp_abilities', true ) ) {
			return;
		}

		foreach ( self::tools() as $name => $tool ) {
			$args = array(
				'label'               => $tool['label'],
				'description'         => $tool['description'],
				'category'            => 'reactwoo',
				'input_schema'        => self::input_schema( $name ),
				'output_schema'       => self::output_schema(),
				'execute_callback'    => static function ( $input = null ) use ( $name ) {
					return self::execute( $name, $input );
				},
				'permission_callback' => static function ( $input = null ) {
					unset( $input );
					return self::permission_check();
				},
				'meta'                => self::ability_meta(),
			);

			/**
			 * Filter ability args before registration.
			 *
			 * @param array<string, mixed>|null $args Null to skip.
			 * @param string                    $name Tool name.
			 */
			$args = apply_filters( 'reactwoo_wp_ability_args', $args, $name, array() );
			if ( ! is_array( $args ) ) {
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WP core API when present.
			wp_register_ability( $name, $args );
		}
		self::register_write_abilities();
	}

	/**
	 * RG-102: register agent write capabilities as abilities. Listed only when
	 * writes for their group are switched on and the site is managed locally
	 * (on a Cloud-managed site they are not listed at all). Every call still
	 * goes through RWGC_Agent_Writes, which re-checks everything.
	 *
	 * @return void
	 */
	public static function register_write_abilities() {
		if ( ! class_exists( 'RWGC_Agent_Write_Registry', false ) || 'local' !== RWGC_Agent_Write_Policy::management_mode() ) {
			return;
		}
		foreach ( RWGC_Agent_Write_Registry::all() as $id => $cap ) {
			if ( ! RWGC_Agent_Write_Policy::group_switched_on( $cap['group'] ) ) {
				continue;
			}
			// RG102-5: hide from a known user who could not use it. An
			// application-password user may not be resolved yet at this point;
			// prune_write_abilities() removes it once the request is
			// authenticated (R2-5). Every call is also refused by
			// permission_callback and the policy.
			if ( function_exists( 'get_current_user_id' ) && get_current_user_id() > 0 && ! RWGC_Agent_Write_Policy::user_can_group( $cap['group'] ) ) {
				continue;
			}
			$name = self::ability_name( $id );
			if ( '' === $name ) {
				continue;
			}
			$group = $cap['group'];
			$args  = array(
				'label'               => $cap['label'],
				'description'         => $cap['description'] . ' ' . __( 'Creates or changes a draft only; a person publishes it.', 'reactwoo-geocore' ),
				'category'            => 'reactwoo',
				'input_schema'        => self::write_input_schema( $cap ),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'object_id', 'revision', 'status', 'audit_id' ),
					'properties' => array(
						'object_id' => array( 'type' => 'string' ),
						'revision'  => array( 'type' => 'string' ),
						'status'    => array( 'type' => 'string', 'enum' => array( 'draft' ) ),
						'audit_id'  => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => static function ( $input = null ) use ( $id ) {
					return RWGC_Agent_Writes::run( $id, $input );
				},
				'permission_callback' => static function ( $input = null ) use ( $group ) {
					unset( $input );
					return RWGC_Agent_Write_Policy::user_can_group( $group );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => (bool) $cap['destructive'],
						'idempotent'  => false,
					),
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			);
			$args = apply_filters( 'reactwoo_wp_ability_args', $args, $name, $cap );
			if ( is_array( $args ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WP core API when present.
				wp_register_ability( $name, $args );
			}
		}
	}

	/**
	 * The capability's schema plus the fields every write takes.
	 *
	 * @param array<string, mixed> $cap Registry row.
	 * @return array<string, mixed>
	 */
	public static function write_input_schema( array $cap ) {
		$schema                         = $cap['input_schema'];
		$schema['properties']           = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		$schema['properties']['object_id']         = array(
			'type'        => 'string',
			'description' => 'Existing object to change. Omit to create a new draft.',
		);
		$schema['properties']['expected_revision'] = array(
			'type'        => 'string',
			'description' => 'Revision you read. Required when object_id is set; a mismatch is refused.',
		);
		$schema['properties']['idempotency_key']   = array(
			'type'        => 'string',
			'pattern'     => '^[A-Za-z0-9_\\-]{16,64}$',
			'description' => 'Unique per change. A retry with the same key returns the first result and never changes anything twice.',
		);
		$schema['required']                        = array_values( array_unique( array_merge( isset( $schema['required'] ) && is_array( $schema['required'] ) ? $schema['required'] : array(), array( 'idempotency_key' ) ) ) );
		$schema['properties']['status']            = array(
			'type' => 'string',
			'enum' => array( 'draft' ),
		);
		if ( ! empty( $cap['destructive'] ) ) {
			$schema['properties']['confirm'] = array(
				'type'        => 'boolean',
				'description' => 'Must be true for this change.',
			);
		}
		return $schema;
	}

	/**
	 * Shared ability meta for the three discovery tools.
	 *
	 * `mcp.public` is the flag the WordPress MCP Adapter's default server uses
	 * to list an ability. `show_in_rest` remains so the same tools are available
	 * at the Abilities REST route. Permission is unchanged (`manage_options`).
	 *
	 * @return array<string, mixed>
	 */
	public static function ability_meta() {
		return array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
			),
		);
	}

	/**
	 * Map a dotted capability ID to a WP 6.9+ ability name.
	 *
	 * Kept for callers and tests. Capability ids are not registered as tools.
	 *
	 * @param string $capability_id Capability ID.
	 * @return string Empty when the ID cannot be mapped safely.
	 */
	public static function ability_name( $capability_id ) {
		$slug = strtolower( (string) $capability_id );
		$slug = str_replace( array( '.', '_' ), '-', $slug );
		$slug = preg_replace( '/[^a-z0-9-]+/', '-', $slug );
		$slug = preg_replace( '/-+/', '-', (string) $slug );
		$slug = trim( (string) $slug, '-' );
		if ( '' === $slug ) {
			return '';
		}
		$name = 'reactwoo/' . $slug;
		if ( ! preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name ) ) {
			return '';
		}
		return $name;
	}

	/**
	 * JSON Schema for one tool.
	 *
	 * List and site context are valid with no arguments. WordPress passes null
	 * when a readonly ability is called without `input`, then rejects null
	 * against `type: object` unless the schema has an object default. That is
	 * the same default core uses for `core/get-site-info`. Describe still
	 * requires `id`, so it has no default.
	 *
	 * @param string $name Tool name.
	 * @return array<string, mixed>
	 */
	public static function input_schema( $name ) {
		if ( self::TOOL_LIST === $name ) {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
				'properties'           => array(
					'type' => array(
						'type'        => 'string',
						'description' => 'Optional filter: condition, action, context, or goal.',
						'enum'        => array( 'condition', 'action', 'context', 'goal' ),
					),
				),
			);
		}
		if ( self::TOOL_DESCRIBE === $name ) {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'id' ),
				'properties'           => array(
					'id' => array(
						'type'        => 'string',
						'description' => 'Dotted capability id, for example geo.country.',
					),
				),
			);
		}
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'default'              => array(),
			'properties'           => array(),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function output_schema() {
		return array(
			'type'                 => 'object',
			'additionalProperties' => true,
		);
	}

	/**
	 * @return bool
	 */
	public static function permission_check() {
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	/**
	 * @param string $name  Tool name.
	 * @param mixed  $input Validated input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function execute( $name, $input = null ) {
		if ( ! self::permission_check() ) {
			return new \WP_Error(
				'reactwoo_ability_forbidden',
				__( 'You do not have permission to inspect ReactWoo.', 'reactwoo-geocore' ),
				array( 'status' => 403 )
			);
		}
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		if ( self::TOOL_LIST === $name ) {
			$type = isset( $input['type'] ) ? strtolower( (string) $input['type'] ) : '';
			$type = preg_replace( '/[^a-z_]/', '', $type );
			$allowed = array( 'condition', 'action', 'context', 'goal' );
			if ( '' !== $type && ! in_array( $type, $allowed, true ) ) {
				return new \WP_Error(
					'reactwoo_ability_bad_type',
					__( 'Unknown capability type.', 'reactwoo-geocore' ),
					array( 'status' => 400 )
				);
			}
			return array(
				'capabilities' => self::list_capabilities( '' === $type ? null : $type ),
			);
		}

		if ( self::TOOL_DESCRIBE === $name ) {
			$id = isset( $input['id'] ) ? trim( (string) $input['id'] ) : '';
			return self::describe_capability( $id );
		}

		if ( self::TOOL_SITE === $name ) {
			return self::site_context();
		}

		return new \WP_Error(
			'reactwoo_ability_unknown',
			__( 'Unknown ReactWoo tool.', 'reactwoo-geocore' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * @param string|null $type Optional type filter.
	 * @return list<array<string, mixed>>
	 */
	public static function list_capabilities( $type = null ) {
		if ( ! class_exists( 'RWGC_Platform_Capability_Registry', false ) ) {
			return array();
		}
		$out = array();
		foreach ( RWGC_Platform_Capability_Registry::all( $type ) as $id => $row ) {
			if ( ! is_string( $id ) || ! is_array( $row ) ) {
				continue;
			}
			$out[] = array(
				'id'          => $id,
				'type'        => isset( $row['type'] ) ? (string) $row['type'] : '',
				'label'       => isset( $row['label'] ) ? (string) $row['label'] : '',
				'provider'    => isset( $row['provider'] ) ? (string) $row['provider'] : '',
				'entitlement' => isset( $row['entitlement'] ) ? (string) $row['entitlement'] : '',
				'available'   => RWGC_Platform_Capability_Registry::is_available( $id ),
			);
		}
		return $out;
	}

	/**
	 * @param string $id Capability id.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function describe_capability( $id ) {
		if ( ! class_exists( 'RWGC_Platform_Capability_Registry', false ) ) {
			return new \WP_Error(
				'reactwoo_ability_missing',
				__( 'Unknown ReactWoo capability.', 'reactwoo-geocore' ),
				array( 'status' => 404 )
			);
		}
		$row = RWGC_Platform_Capability_Registry::get( (string) $id );
		if ( ! is_array( $row ) ) {
			return new \WP_Error(
				'reactwoo_ability_missing',
				__( 'Unknown ReactWoo capability.', 'reactwoo-geocore' ),
				array( 'status' => 404 )
			);
		}
		$resolved = isset( $row['id'] ) ? (string) $row['id'] : (string) $id;
		return array(
			'id'            => $resolved,
			'type'          => isset( $row['type'] ) ? (string) $row['type'] : '',
			'label'         => isset( $row['label'] ) ? (string) $row['label'] : '',
			'description'   => isset( $row['description'] ) ? (string) $row['description'] : '',
			'provider'      => isset( $row['provider'] ) ? (string) $row['provider'] : '',
			'version'       => isset( $row['version'] ) ? (string) $row['version'] : '',
			'entitlement'   => isset( $row['entitlement'] ) ? (string) $row['entitlement'] : '',
			'available'     => RWGC_Platform_Capability_Registry::is_available( $resolved ),
			'input_schema'  => isset( $row['input_schema'] ) && is_array( $row['input_schema'] ) ? $row['input_schema'] : array(),
			'output_schema' => isset( $row['output_schema'] ) && is_array( $row['output_schema'] ) ? $row['output_schema'] : array(),
		);
	}

	/**
	 * Safe admin snapshot. No licence secrets and no visitor payload.
	 *
	 * @return array<string, mixed>
	 */
	public static function site_context() {
		$map = function_exists( 'rwgc_get_suite_capability_map' ) ? rwgc_get_suite_capability_map() : array();
		if ( ! is_array( $map ) ) {
			$map = array();
		}

		$keys = array(
			'geocore_version',
			'geocore_pro_active',
			'geocore_pro_licensed',
			'geo_optimise_active',
			'geo_optimise_licensed',
			'geo_commerce_active',
			'geo_commerce_licensed',
			'woocommerce_active',
		);
		$satellites = array();
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $map ) ) {
				$satellites[ $key ] = $map[ $key ];
			}
		}

		return array(
			'geo_ready'          => function_exists( 'rwgc_is_ready' ) ? (bool) rwgc_is_ready() : false,
			'satellites'         => $satellites,
			'active_experiences' => self::active_experiences(),
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function active_experiences() {
		if ( ! class_exists( 'RWGC_Cloud_Manifest_Store', false ) ) {
			return array();
		}
		$manifest = RWGC_Cloud_Manifest_Store::current();
		if ( ! is_object( $manifest ) || ! method_exists( $manifest, 'experiences' ) ) {
			return array();
		}
		$out = array();
		foreach ( $manifest->experiences() as $experience ) {
			if ( ! is_object( $experience ) || ! method_exists( $experience, 'status' ) ) {
				continue;
			}
			if ( 'active' !== (string) $experience->status() ) {
				continue;
			}
			$out[] = array(
				'id'      => method_exists( $experience, 'id' ) ? (string) $experience->id() : '',
				'name'    => method_exists( $experience, 'name' ) ? (string) $experience->name() : '',
				'status'  => 'active',
				'slot_id' => method_exists( $experience, 'slot_id' ) ? (string) $experience->slot_id() : '',
			);
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return $out;
	}
}
