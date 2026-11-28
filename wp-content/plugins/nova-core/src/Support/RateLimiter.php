<?php
declare(strict_types=1);

namespace Nova\Core\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fixed-window counters that are atomic when a persistent object cache is present (Redis INCR).
 * Without one they fall back to transients (best effort, not atomic).
 *
 *   $count = RateLimiter::hit( 'login:' . Request::ip_hash(), 15 * MINUTE_IN_SECONDS );
 *   if ( $count > 5 ) { ... }
 */
final class RateLimiter {
	private const GROUP = 'nova_rl';

	/**
	 * Increment the counter for $key and return the new value (1 on first hit in the window).
	 */
	public static function hit( string $key, int $window ): int {
		$key = self::key( $key );

		if ( wp_using_ext_object_cache() ) {
			// add() only succeeds for the first request of the window; it sets the TTL.
			wp_cache_add( $key, 0, self::GROUP, $window );
			$value = wp_cache_incr( $key, 1, self::GROUP );
			if ( false !== $value ) {
				return (int) $value;
			}
		}

		$value = (int) get_transient( 'nova_rl_' . $key ) + 1;
		set_transient( 'nova_rl_' . $key, $value, $window );

		return $value;
	}

	/**
	 * Current value without incrementing.
	 */
	public static function count( string $key ): int {
		$key = self::key( $key );

		if ( wp_using_ext_object_cache() ) {
			$value = wp_cache_get( $key, self::GROUP );
			return false === $value ? 0 : (int) $value;
		}

		return (int) get_transient( 'nova_rl_' . $key );
	}

	public static function reset( string $key ): void {
		$key = self::key( $key );
		wp_cache_delete( $key, self::GROUP );
		delete_transient( 'nova_rl_' . $key );
	}

	/**
	 * Atomically claim a one-time flag for $ttl seconds (true only for the first caller).
	 * Useful for "send this alert at most once per hour".
	 */
	public static function once( string $key, int $ttl ): bool {
		$key = self::key( 'once:' . $key );

		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $key, 1, self::GROUP, $ttl );
		}

		if ( false !== get_transient( 'nova_rl_' . $key ) ) {
			return false;
		}
		set_transient( 'nova_rl_' . $key, 1, $ttl );

		return true;
	}

	private static function key( string $key ): string {
		return strlen( $key ) > 120 ? substr( $key, 0, 60 ) . md5( $key ) : $key;
	}
}
