<?php
/**
 * RG-102 (Decision 433): fixed, declarative draft-write handlers.
 *
 * A capability no longer supplies PHP code. It declares, as data, which
 * input properties become the draft's title, content and excerpt, and which
 * become which meta keys, with type and size limits. Core derives the input
 * schema, validates and sanitises the input, and builds the draft itself.
 * No extension callback runs inside the guarded write, so there is nothing
 * to sandbox; execution stays 100% local to the site.
 *
 * Declaration:
 *   'fields' => array(
 *     'title'   => array( 'input' => 'title', 'max' => 200, 'required' => true ),
 *     'content' => array( 'input' => 'body', 'max' => 50000, 'format' => 'html' ), // text|html
 *     'excerpt' => array( 'input' => 'summary', 'max' => 500 ),
 *   ),
 *   'meta' => array(
 *     'rwgc_rule_json' => array( 'input' => 'rules', 'type' => 'json', 'max' => 20000 ),
 *     'rwgc_mode'      => array( 'input' => 'mode', 'type' => 'string', 'enum' => array( 'show', 'hide' ) ),
 *     'rwgc_priority'  => array( 'input' => 'priority', 'type' => 'integer', 'min' => 0, 'max' => 100 ),
 *   ),
 *
 * Types: string (max length, enum, pattern), integer (min, max), boolean,
 * json (an object or array, at most max bytes once encoded). Every property
 * may carry 'description'. Unknown input properties are refused.
 *
 * @package ReactWoo_Geo_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declarative handler.
 */
final class RWGC_Agent_Declarative {

	/** Draft fields a capability may map. */
	const FIELDS = array( 'title', 'content', 'excerpt' );

	/** Meta value types. */
	const TYPES = array( 'string', 'integer', 'boolean', 'json' );

	/** Input names Core reserves. */
	const RESERVED = array( 'object_id', 'expected_revision', 'idempotency_key' );

	/** Hard limits. */
	const MAX_STRING = 200000;
	const MAX_JSON   = 200000;

	/**
	 * Why a declaration is invalid, or null.
	 *
	 * @param array<string, mixed> $def Definition.
	 * @return string|null
	 */
	public static function invalid( array $def ) {
		$fields = isset( $def['fields'] ) ? $def['fields'] : array();
		$meta   = isset( $def['meta'] ) ? $def['meta'] : array();
		if ( ! is_array( $fields ) || ! is_array( $meta ) ) {
			return 'Declare fields and meta as arrays.';
		}
		if ( array() === $fields && array() === $meta ) {
			return 'Declare at least one field or meta value.';
		}
		$inputs = array();
		foreach ( $fields as $name => $spec ) {
			if ( ! in_array( $name, self::FIELDS, true ) ) {
				return "Unknown draft field \"{$name}\".";
			}
			$err = self::invalid_property( $spec, 'string' );
			if ( null !== $err ) {
				return "Field \"{$name}\": {$err}";
			}
			if ( isset( $spec['format'] ) && ! in_array( $spec['format'], array( 'text', 'html' ), true ) ) {
				return "Field \"{$name}\": format must be text or html.";
			}
			$inputs[] = $spec['input'];
		}
		foreach ( $meta as $key => $spec ) {
			if ( ! is_string( $key ) || '' === $key ) {
				return 'Meta keys must be strings.';
			}
			$type = is_array( $spec ) && isset( $spec['type'] ) ? $spec['type'] : '';
			if ( ! in_array( $type, self::TYPES, true ) ) {
				return "Meta \"{$key}\": type must be one of " . implode( ', ', self::TYPES ) . '.';
			}
			$err = self::invalid_property( $spec, $type );
			if ( null !== $err ) {
				return "Meta \"{$key}\": {$err}";
			}
			$inputs[] = $spec['input'];
		}
		if ( count( $inputs ) !== count( array_unique( $inputs ) ) ) {
			return 'Each input property may be mapped once.';
		}
		if ( array() !== array_intersect( $inputs, self::RESERVED ) ) {
			return 'Input names object_id, expected_revision and idempotency_key are reserved.';
		}
		return null;
	}

	/**
	 * @param mixed  $spec Property declaration.
	 * @param string $type Value type.
	 * @return string|null
	 */
	private static function invalid_property( $spec, $type ) {
		if ( ! is_array( $spec ) ) {
			return 'declaration must be an array.';
		}
		foreach ( $spec as $v ) {
			if ( is_object( $v ) ) {
				return 'declarations are data only (no objects or callbacks).';
			}
		}
		$allowed = array( 'input', 'description', 'required', 'max', 'min', 'enum', 'pattern', 'format', 'type' );
		$extra   = array_diff( array_keys( $spec ), $allowed );
		if ( array() !== $extra ) {
			return 'unknown option "' . implode( '", "', $extra ) . '".';
		}
		if ( empty( $spec['input'] ) || ! is_string( $spec['input'] ) || ! preg_match( '/^[a-z][a-z0-9_]{0,40}$/', $spec['input'] ) ) {
			return 'input must be a lowercase property name.';
		}
		if ( isset( $spec['max'] ) && ( ! is_int( $spec['max'] ) || $spec['max'] < ( 'integer' === $type ? PHP_INT_MIN : 1 ) ) ) {
			return 'max must be an integer.';
		}
		if ( isset( $spec['min'] ) && ( 'integer' !== $type || ! is_int( $spec['min'] ) ) ) {
			return 'min is for integers.';
		}
		if ( isset( $spec['enum'] ) && ( 'string' !== $type || ! is_array( $spec['enum'] ) || array() === $spec['enum'] || array() !== array_filter( $spec['enum'], static function ( $e ) { return ! is_string( $e ); } ) ) ) {
			return 'enum is a non-empty list of strings.';
		}
		if ( isset( $spec['pattern'] ) ) {
			if ( 'string' !== $type || ! is_string( $spec['pattern'] ) || false === @preg_match( '/' . str_replace( '/', '\/', $spec['pattern'] ) . '/u', '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- validating a pattern.
				return 'pattern must be a valid regular expression for a string.';
			}
		}
		return null;
	}

	/**
	 * The input schema Core publishes for a capability.
	 *
	 * @param array<string, mixed> $cap Normalised capability.
	 * @return array<string, mixed>
	 */
	public static function schema( array $cap ) {
		$props    = array();
		$required = array();
		foreach ( (array) $cap['fields'] as $name => $spec ) {
			$p = array( 'type' => 'string', 'maxLength' => (int) ( $spec['max'] ?? self::MAX_STRING ) );
			if ( isset( $spec['description'] ) ) {
				$p['description'] = (string) $spec['description'];
			}
			$props[ $spec['input'] ] = $p;
			if ( ! empty( $spec['required'] ) ) {
				$required[] = $spec['input'];
			}
		}
		foreach ( (array) $cap['meta'] as $key => $spec ) {
			switch ( $spec['type'] ) {
				case 'integer':
					$p = array( 'type' => 'integer' );
					if ( isset( $spec['min'] ) ) {
						$p['minimum'] = (int) $spec['min'];
					}
					if ( isset( $spec['max'] ) ) {
						$p['maximum'] = (int) $spec['max'];
					}
					break;
				case 'boolean':
					$p = array( 'type' => 'boolean' );
					break;
				case 'json':
					$p = array( 'type' => array( 'object', 'array' ) );
					break;
				default:
					$p = array( 'type' => 'string', 'maxLength' => (int) ( $spec['max'] ?? self::MAX_STRING ) );
					if ( isset( $spec['enum'] ) ) {
						$p['enum'] = array_values( $spec['enum'] );
					}
					if ( isset( $spec['pattern'] ) ) {
						$p['pattern'] = (string) $spec['pattern'];
					}
			}
			if ( isset( $spec['description'] ) ) {
				$p['description'] = (string) $spec['description'];
			}
			$props[ $spec['input'] ] = $p;
			if ( ! empty( $spec['required'] ) ) {
				$required[] = $spec['input'];
			}
		}
		$schema = array(
			'type'                 => 'object',
			'properties'           => $props,
			'additionalProperties' => false,
		);
		if ( array() !== $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/**
	 * Validate input and build the draft spec. Pure: reads nothing, writes
	 * nothing, calls no extension code.
	 *
	 * @param array<string, mixed> $cap     Normalised capability.
	 * @param array<string, mixed> $input   Input (without Core's reserved names).
	 * @param bool                 $updating Whether an existing draft is updated (required fields may then be omitted).
	 * @return array{ok:bool, spec?:array<string,mixed>, error?:string, field?:string}
	 */
	public static function build( array $cap, array $input, $updating = false ) {
		$known = array();
		foreach ( (array) $cap['fields'] as $spec ) {
			$known[] = $spec['input'];
		}
		foreach ( (array) $cap['meta'] as $spec ) {
			$known[] = $spec['input'];
		}
		foreach ( array_keys( $input ) as $k ) {
			if ( ! in_array( (string) $k, $known, true ) && ! in_array( (string) $k, self::RESERVED, true ) ) {
				return array( 'ok' => false, 'error' => 'unknown_property', 'field' => (string) $k );
			}
		}
		$out = array();
		foreach ( (array) $cap['fields'] as $name => $spec ) {
			$in = $spec['input'];
			if ( ! array_key_exists( $in, $input ) ) {
				if ( ! empty( $spec['required'] ) && ! $updating ) {
					return array( 'ok' => false, 'error' => 'missing_property', 'field' => $in );
				}
				continue;
			}
			$v = self::string_value( $input[ $in ], $spec );
			if ( null === $v ) {
				return array( 'ok' => false, 'error' => 'invalid_property', 'field' => $in );
			}
			if ( 'html' === ( $spec['format'] ?? 'text' ) ) {
				$v = function_exists( 'wp_kses_post' ) ? wp_kses_post( $v ) : $v;
			} else {
				$v = function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( $v ) : trim( strip_tags( $v ) );
			}
			$out[ $name ] = $v;
		}
		$meta = array();
		foreach ( (array) $cap['meta'] as $key => $spec ) {
			$in = $spec['input'];
			if ( ! array_key_exists( $in, $input ) ) {
				if ( ! empty( $spec['required'] ) && ! $updating ) {
					return array( 'ok' => false, 'error' => 'missing_property', 'field' => $in );
				}
				continue;
			}
			$v = self::meta_value( $input[ $in ], $spec );
			if ( null === $v ) {
				return array( 'ok' => false, 'error' => 'invalid_property', 'field' => $in );
			}
			$meta[ (string) $key ] = $v;
		}
		if ( array() !== $meta ) {
			$out['meta'] = $meta;
		}
		if ( array() === $out ) {
			return array( 'ok' => false, 'error' => 'nothing_to_write', 'field' => '' );
		}
		return array( 'ok' => true, 'spec' => $out );
	}

	/**
	 * @param mixed               $v    Value.
	 * @param array<string,mixed> $spec Declaration.
	 * @return string|null
	 */
	private static function string_value( $v, array $spec ) {
		if ( ! is_string( $v ) ) {
			return null;
		}
		$max = (int) ( $spec['max'] ?? self::MAX_STRING );
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $v, 'UTF-8' ) : strlen( $v );
		if ( $len > min( $max, self::MAX_STRING ) ) {
			return null;
		}
		if ( isset( $spec['enum'] ) && ! in_array( $v, $spec['enum'], true ) ) {
			return null;
		}
		if ( isset( $spec['pattern'] ) && 1 !== preg_match( '/' . str_replace( '/', '\/', $spec['pattern'] ) . '/u', $v ) ) {
			return null;
		}
		return $v;
	}

	/**
	 * Typed meta value as stored (strings; integers and booleans as their
	 * canonical text; JSON re-encoded canonically).
	 *
	 * @param mixed               $v    Value.
	 * @param array<string,mixed> $spec Declaration.
	 * @return string|null
	 */
	private static function meta_value( $v, array $spec ) {
		switch ( $spec['type'] ) {
			case 'integer':
				if ( ! is_int( $v ) || ( isset( $spec['min'] ) && $v < $spec['min'] ) || ( isset( $spec['max'] ) && $v > $spec['max'] ) ) {
					return null;
				}
				return (string) $v;
			case 'boolean':
				return is_bool( $v ) ? ( $v ? '1' : '0' ) : null;
			case 'json':
				if ( ! is_array( $v ) ) {
					return null;
				}
				$enc = function_exists( 'wp_json_encode' ) ? wp_json_encode( $v ) : json_encode( $v );
				if ( ! is_string( $enc ) || strlen( $enc ) > min( (int) ( $spec['max'] ?? self::MAX_JSON ), self::MAX_JSON ) ) {
					return null;
				}
				return $enc;
			default:
				$s = self::string_value( $v, $spec );
				return null === $s ? null : ( function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( $s ) : $s );
		}
	}
}
