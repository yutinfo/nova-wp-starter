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
	 *
	 * An IPv6 address is reduced to its /64 first: one subscriber normally controls a whole /64,
	 * so hashing the full address would hand them 2^64 separate rate-limit identities.
	 */
	public static function ip_hash( ?string $ip = null ): string {
		return substr( hash_hmac( 'sha256', self::subject( $ip ?? self::ip() ), wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * True when $ip equals $range (a single address) or lies inside it (CIDR, prefix length 1 or more).
	 * Addresses are compared in binary form, so different spellings of one IPv6 address match.
	 * A malformed range, a /0, or a mix of IPv4 and IPv6 never matches.
	 */
	public static function ip_in_range( string $ip, string $range ): bool {
		$bits = null;
		if ( str_contains( $range, '/' ) ) {
			[ $range, $bits ] = explode( '/', $range, 2 );
		}

		$ip_bin    = self::pack( $ip );
		$range_bin = self::pack( $range );
		if ( null === $ip_bin || null === $range_bin || strlen( $ip_bin ) !== strlen( $range_bin ) ) {
			return false;
		}
		if ( null === $bits ) {
			return $ip_bin === $range_bin;
		}

		// Reject malformed prefixes instead of casting them to 0 (which would match everything).
		$bits = self::prefix_length( $bits, 8 * strlen( $ip_bin ) );
		if ( null === $bits ) {
			return false;
		}

		$bytes = intdiv( $bits, 8 );
		$rest  = $bits % 8;

		if ( strncmp( $ip_bin, $range_bin, $bytes ) !== 0 ) {
			return false;
		}
		if ( 0 === $rest ) {
			return true;
		}

		$mask = chr( ( 0xFF << ( 8 - $rest ) ) & 0xFF );

		return ( $ip_bin[ $bytes ] & $mask ) === ( $range_bin[ $bytes ] & $mask );
	}

	/**
	 * True for a single IP address or a CIDR range that ip_in_range() can match (so not for a /0).
	 */
	public static function is_valid_range( string $range ): bool {
		$bits = null;
		if ( str_contains( $range, '/' ) ) {
			[ $range, $bits ] = explode( '/', $range, 2 );
		}

		$bin = self::pack( $range );
		if ( null === $bin ) {
			return false;
		}

		return null === $bits || null !== self::prefix_length( $bits, 8 * strlen( $bin ) );
	}

	/**
	 * A CIDR prefix length written as plain digits, from 1 to $max; null for anything else.
	 */
	private static function prefix_length( string $bits, int $max ): ?int {
		if ( 1 !== preg_match( '/^[0-9]{1,3}$/', $bits ) ) {
			return null;
		}

		$bits = (int) $bits;

		return $bits >= 1 && $bits <= $max ? $bits : null;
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
			if ( self::ip_in_range( $ip, $range ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Binary form of an address: 4 bytes for IPv4 (also when written as ::ffff:a.b.c.d), 16 for IPv6.
	 */
	private static function pack( string $ip ): ?string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return null;
		}

		$bin = inet_pton( $ip );
		if ( false === $bin ) {
			return null;
		}
		if ( 16 === strlen( $bin ) && str_starts_with( $bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff" ) ) {
			return substr( $bin, 12 );
		}

		return $bin;
	}

	/**
	 * What a rate limit counts as one client: the IPv4 address, or the /64 of an IPv6 address.
	 */
	private static function subject( string $ip ): string {
		$bin = self::pack( $ip );
		if ( null === $bin ) {
			return $ip;
		}
		if ( 4 === strlen( $bin ) ) {
			return (string) inet_ntop( $bin );
		}

		return inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}
}
