<?php
/**
 * Pure local review invitation policy. Persistence and admin UI belong in
 * a separate adapter; this class never reads WordPress storage or the network.
 *
 * @package ReactWooGeoCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RWGC_Review_Policy {
	const MIN_AGE = 14 * 86400;
	const COOLDOWN = 30 * 86400;
	const MAX_PROMPTS = 2;
	const SCHEMA_VERSION = 1;

	public static function initial_site( int $now ): array {
		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'first_seen_at' => max( 0, $now ),
			'first_use_at' => 0,
			'last_prompt_at' => 0,
		);
	}

	public static function initial_user(): array {
		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'dismissed' => false,
			'snooze_until' => 0,
			'prompt_count' => 0,
			'last_prompt_at' => 0,
			'response_pending' => false,
		);
	}

	private static function valid_site( array $site, int $now ): bool {
		if ( self::SCHEMA_VERSION !== ( $site['schema_version'] ?? null ) ) {
			return false;
		}
		foreach ( array( 'first_seen_at', 'first_use_at', 'last_prompt_at' ) as $key ) {
			if ( ! isset( $site[ $key ] ) || ! is_int( $site[ $key ] ) || $site[ $key ] < 0 || $site[ $key ] > $now ) {
				return false;
			}
		}
		return $site['first_seen_at'] > 0
			&& ( 0 === $site['first_use_at'] || $site['first_use_at'] >= $site['first_seen_at'] )
			&& ( 0 === $site['last_prompt_at'] || ( $site['first_use_at'] > 0 && $site['last_prompt_at'] >= $site['first_use_at'] ) );
	}

	private static function valid_user( array $user, int $now ): bool {
		if ( self::SCHEMA_VERSION !== ( $user['schema_version'] ?? null )
			|| ! is_bool( $user['dismissed'] ?? null )
			|| ! is_bool( $user['response_pending'] ?? null ) ) {
			return false;
		}
		foreach ( array( 'snooze_until', 'prompt_count', 'last_prompt_at' ) as $key ) {
			if ( ! isset( $user[ $key ] ) || ! is_int( $user[ $key ] ) || $user[ $key ] < 0 ) {
				return false;
			}
		}
		return $user['prompt_count'] <= self::MAX_PROMPTS
			&& $user['last_prompt_at'] <= $now
			&& ( ( 0 === $user['prompt_count'] ) === ( 0 === $user['last_prompt_at'] ) )
			&& ( ! $user['response_pending'] || ( $user['prompt_count'] > 0 && ! $user['dismissed'] ) );
	}

	/**
	 * Only call after the adapter confirms meaningful product use.
	 * Never pass user satisfaction or visitor data.
	 */
	public static function mark_first_use( array $site, int $now ): array {
		if ( self::valid_site( $site, $now ) && 0 === $site['first_use_at'] ) {
			$site['first_use_at'] = $now;
		}
		return $site;
	}

	/**
	 * Screen and permission checks are explicit adapter responsibilities.
	 * Unknown or malformed persisted state fails closed.
	 */
	public static function eligible( array $site, array $user, int $now, bool $allowed_screen ): bool {
		if ( ! $allowed_screen || ! self::valid_site( $site, $now ) || ! self::valid_user( $user, $now ) ) {
			return false;
		}
		return $site['first_use_at'] > 0
			&& $now - $site['first_seen_at'] >= self::MIN_AGE
			&& ! $user['dismissed']
			&& $user['prompt_count'] < self::MAX_PROMPTS
			&& $user['snooze_until'] <= $now
			&& ( 0 === $user['last_prompt_at'] || $now - $user['last_prompt_at'] >= self::COOLDOWN )
			&& ( 0 === $site['last_prompt_at'] || $now - $site['last_prompt_at'] >= self::COOLDOWN );
	}

	/**
	 * Return both next states, or null if ineligible. Adapter must commit the
	 * two states under a site-scoped lock / compare-and-swap before showing
	 * an invitation, so concurrent administrators cannot both claim it.
	 */
	public static function record_prompt( array $site, array $user, int $now, bool $allowed_screen ): ?array {
		if ( ! self::eligible( $site, $user, $now, $allowed_screen ) ) {
			return null;
		}
		$site['last_prompt_at'] = $now;
		$user['last_prompt_at'] = $now;
		$user['prompt_count']++;
		$user['response_pending'] = true;
		return array( 'site' => $site, 'user' => $user );
	}

	/**
	 * A response applies to the exact rendered invitation only. An obsolete
	 * or repeated POST is a no-op. The adapter must authenticate and validate
	 * nonce, capability, site identity and request method before calling.
	 */
	public static function respond( array $user, string $action, int $prompt_at, int $now ): array {
		if ( ! self::valid_user( $user, $now ) || ! $user['response_pending']
			|| $prompt_at !== $user['last_prompt_at']
			|| ! in_array( $action, array( 'review', 'snooze', 'dismiss' ), true ) ) {
			return $user;
		}
		$user['response_pending'] = false;
		if ( 'snooze' === $action ) {
			$user['snooze_until'] = $now + self::COOLDOWN;
		} else {
			// A click is not proof that a review has been submitted.
			$user['dismissed'] = true;
			$user['snooze_until'] = 0;
		}
		return $user;
	}
}
