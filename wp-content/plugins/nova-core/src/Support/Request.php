<?php
declare(strict_types=1);

namespace Nova\Core\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Request helpers shared by security modules.
 */
final class Request {
	/**
	 * Client IP. Uses REMOTE_ADDR only. When the site runs behind a reverse proxy,
	 * define NOVA_TRUSTED_PROXIES (comma-separated IPs/CIDRs); X-Forwarded-For is then
	 * read right-to-left and the first address that is not a trusted proxy wins.
	 */
	public static function ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '0.0.0.0';
		}

		$trusted = self::trusted_proxies();
		if ( [] === $trusted || ! self::in_ranges( $remote, $trusted ) ) {
			return $remote;
		}

		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? (string) $_SERVER['HTTP_X_FORWARDED_FOR'] : '';
		$chain     = array_reverse( array_map( 'trim', explode( ',', $forwarded ) ) );
		foreach ( $chain as $candidate ) {
			if ( ! filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				break;
			}
			if ( ! self::in_ranges( $candidate, $trusted ) ) {
				return $candidate;
			}
		}

		return $remote;
	}

	/**
	 * Stable, non-reversible identifier for an IP (for logs and rate-limit keys).
	 */
	public static function ip_hash( ?string $ip = null ): string {
		return substr( hash_hmac( 'sha256', $ip ?? self::ip(), wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * @return list<string>
	 */
	private static function trusted_proxies(): array {
		if ( ! defined( 'NOVA_TRUSTED_PROXIES' ) ) {
			return [];
		}

		return array_values( array_filter( array_map( 'trim', explode( ',', (string) NOVA_TRUSTED_PROXIES ) ) ) );
	}

	/**
	 * @param list<string> $ranges
	 */
	private static function in_ranges( string $ip, array $ranges ): bool {
		foreach ( $ranges as $range ) {
			if ( self::in_range( $ip, $range ) ) {
				return true;
			}
		}

		return false;
	}

	private static function in_range( string $ip, string $range ): bool {
		if ( ! str_contains( $range, '/' ) ) {
			return $ip === $range;
		}

		[ $subnet, $bits ] = explode( '/', $range, 2 );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) || ! filter_var( $subnet, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$ip_bin     = inet_pton( $ip );
		$subnet_bin = inet_pton( $subnet );

		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}

		// Reject malformed prefixes instead of casting them to 0 (which would trust everything).
		$max_bits = 8 * strlen( $ip_bin );
		$bits     = filter_var( $bits, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1, 'max_range' => $max_bits ] ] );
		if ( false === $bits ) {
			return false;
		}

		$bytes = intdiv( $bits, 8 );
		$rest  = $bits % 8;

		if ( strncmp( $ip_bin, $subnet_bin, $bytes ) !== 0 ) {
			return false;
		}
		if ( 0 === $rest ) {
			return true;
		}

		$mask = chr( ( 0xFF << ( 8 - $rest ) ) & 0xFF );

		return ( $ip_bin[ $bytes ] & $mask ) === ( $subnet_bin[ $bytes ] & $mask );
	}
}
