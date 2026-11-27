<?php
/**
 * Plugin Name: Nova page cache
 * Description: Early Redis page cache for Nova Core.
 */
declare(strict_types=1);

namespace Nova\Core\PageCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RedisStore {
	public const GENERATION_KEY = 'nova:pc:gen';

	public static function database(): int {
		return defined( 'NOVA_PAGE_CACHE_DB' ) ? (int) NOVA_PAGE_CACHE_DB : 1;
	}

	public static function connect(): ?\Redis {
		if ( ! class_exists( 'Redis', false ) || ! defined( 'WP_REDIS_HOST' ) ) {
			return null;
		}

		$redis = new \Redis();
		$port  = defined( 'WP_REDIS_PORT' ) ? (int) WP_REDIS_PORT : 6379;
		if ( ! $redis->connect( (string) WP_REDIS_HOST, $port, 0.2, null, 0, 0.5 ) ) {
			return null;
		}

		if ( defined( 'WP_REDIS_PASSWORD' ) && '' !== WP_REDIS_PASSWORD && ! $redis->auth( WP_REDIS_PASSWORD ) ) {
			return null;
		}

		return $redis->select( self::database() ) ? $redis : null;
	}

	public static function generation( \Redis $redis ): ?int {
		$value = $redis->get( self::GENERATION_KEY );
		if ( false === $value ) {
			$size = $redis->dbSize();
			if ( false === $size ) {
				return null;
			}

			// A new cache starts at 1. If Redis evicted just the generation, skip old pages.
			$initial = 0 === $size ? 1 : random_int( 1_000_000_000, PHP_INT_MAX - 1_000_000 );
			if ( $redis->set( self::GENERATION_KEY, (string) $initial, [ 'nx' ] ) ) {
				return $initial;
			}
			$value = $redis->get( self::GENERATION_KEY );
		}

		$generation = filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
		return false === $generation ? null : $generation;
	}

	public static function advance( \Redis $redis ): ?int {
		// An evicted counter must be restored before incrementing, without reusing generation 1.
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			if ( null === self::generation( $redis ) || ! $redis->watch( self::GENERATION_KEY ) ) {
				return null;
			}
			if ( false === $redis->get( self::GENERATION_KEY ) ) {
				$redis->unwatch();
				continue;
			}
			$transaction = $redis->multi();
			if ( ! $transaction ) {
				return null;
			}
			$transaction->incr( self::GENERATION_KEY );
			$result = $transaction->exec();
			if ( is_int( $result[0] ?? null ) ) {
				return $result[0];
			}
		}
		return null;
	}

	/** Redis failures must leave the normal WordPress response available. */
	public static function quietly( callable $operation ): mixed {
		set_error_handler( static function ( int $level, string $message ): never {
			throw new \ErrorException( $message, 0, $level );
		} );
		try {
			return $operation();
		} catch ( \Throwable ) {
			return null;
		} finally {
			restore_error_handler();
		}
	}
}

final class DropIn {
	private const COOKIE_PREFIXES = [ 'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'comment_author_', 'woocommerce_' ];
	private const TRACKING_PARAMS = [ 'gclid', 'fbclid', 'mc_cid', 'mc_eid' ];
	private const RESPONSE_HEADERS = [ 'content-type', 'content-security-policy', 'reporting-endpoints', 'x-robots-tag', 'content-language' ];

	public static function start(): void {
		if ( headers_sent() ) {
			return;
		}

		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		$host   = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
		$uri    = explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 2 );
		$path   = $uri[0];
		if ( ! self::eligible( $method, $host, $path, $uri[1] ?? '' ) ) {
			header( 'X-Nova-Cache: BYPASS' );
			return;
		}

		$scheme = self::scheme();
		$lookup = RedisStore::quietly(
			static function () use ( $scheme, $host, $path ): ?array {
				$redis = RedisStore::connect();
				$gen   = $redis ? RedisStore::generation( $redis ) : null;
				if ( null === $gen ) {
					return null;
				}

				$key = 'nova:pc:' . $gen . ':' . hash( 'sha256', $scheme . '://' . $host . $path );
				$raw = $redis->get( $key );
				return [ $redis, $key, is_string( $raw ) ? json_decode( $raw, true ) : null ];
			}
		);

		if ( null === $lookup ) {
			header( 'X-Nova-Cache: BYPASS' );
			return;
		}

		[ $redis, $key, $entry ] = $lookup;
		if ( is_array( $entry ) && self::serve( $entry, 'HEAD' === $method ) ) {
			exit;
		}

		define( 'NOVA_PAGE_CACHE_CANDIDATE', true );
		header( 'X-Nova-Cache: MISS' );
		$complete = true;
		ob_start(
			static function ( string $body, int $phase ) use ( $redis, $key, $host, $method, &$complete ): string {
				if ( ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) || ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
					$complete = false;
					return $body;
				}

				if ( $complete && 'GET' === $method ) {
					self::store( $redis, $key, $host, $body );
				}
				return $body;
			}
		);
	}

	private static function eligible( string $method, string $host, string $path, string $query ): bool {
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) || defined( 'DONOTCACHEPAGE' )
			// WordPress' .htaccess always sets HTTP_AUTHORIZATION (often to ""), so test for a value.
			|| ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] )
			|| ! empty( $_SERVER['PHP_AUTH_USER'] )
			|| ! preg_match( '/\A(?:[a-z0-9][a-z0-9.-]*|\[[a-f0-9:.]+\])(?::[0-9]{1,5})?\z/', $host )
			|| ! str_starts_with( $path, '/' ) || str_starts_with( $path, '//' ) ) {
			return false;
		}

		$decoded = rawurldecode( $path );
		if ( strpbrk( $decoded, "\\?#\r\n\0" ) !== false
			|| preg_match( '~(?:^|/)(?:wp-admin|wp-json|feed)(?:/|$)|\.php(?:[;/]|$)~i', $decoded ) ) {
			return false;
		}

		$server_query = (string) ( $_SERVER['QUERY_STRING'] ?? $query );
		foreach ( preg_split( '/[&;]/', $query === $server_query ? $query : $query . '&' . $server_query ) ?: [] as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$name = urldecode( explode( '=', $part, 2 )[0] );
			if ( ! preg_match( '/\Autm_[a-z0-9_-]*\z/i', $name ) && ! in_array( $name, self::TRACKING_PARAMS, true ) ) {
				return false;
			}
		}

		foreach ( array_keys( $_COOKIE ) as $cookie ) {
			if ( 'nova_nocache' === $cookie ) {
				return false;
			}
			foreach ( self::COOKIE_PREFIXES as $prefix ) {
				if ( str_starts_with( (string) $cookie, $prefix ) ) {
					return false;
				}
			}
		}

		return true;
	}

	private static function scheme(): string {
		if ( in_array( strtolower( (string) ( $_SERVER['HTTPS'] ?? '' ) ), [ 'on', '1' ], true ) ) {
			return 'https';
		}

		if ( ! defined( 'NOVA_TRUSTED_PROXIES' ) || 'https' !== strtolower( trim( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) ) ) ) {
			return 'http';
		}

		$remote = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return 'http';
		}
		$ip = inet_pton( $remote );
		foreach ( explode( ',', (string) NOVA_TRUSTED_PROXIES ) as $range ) {
			[ $subnet, $prefix ] = array_pad( explode( '/', trim( $range ), 2 ), 2, null );
			if ( ! filter_var( $subnet, FILTER_VALIDATE_IP ) ) {
				continue;
			}
			$network = inet_pton( $subnet );
			if ( false === $ip || false === $network || strlen( $ip ) !== strlen( $network ) ) {
				continue;
			}
			$max_bits = 8 * strlen( $ip );
			$bits = null === $prefix ? $max_bits : filter_var( $prefix, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0, 'max_range' => $max_bits ] ] );
			if ( false === $bits ) {
				continue;
			}
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;
			if ( substr( $ip, 0, $bytes ) === substr( $network, 0, $bytes )
				&& ( 0 === $rest || ( ( ord( $ip[$bytes] ) ^ ord( $network[$bytes] ) ) >> ( 8 - $rest ) ) === 0 ) ) {
				return 'https';
			}
		}

		return 'http';
	}

	/** @param array<string, mixed> $entry */
	private static function serve( array $entry, bool $head ): bool {
		if ( 200 !== ( $entry['status'] ?? null ) || ! is_int( $entry['time'] ?? null )
			|| ! is_array( $entry['headers'] ?? null ) || ! is_string( $entry['body'] ?? null ) ) {
			return false;
		}

		http_response_code( $entry['status'] );
		foreach ( $entry['headers'] as $header ) {
			if ( ! is_string( $header ) || strpbrk( $header, "\r\n\0" ) !== false ) {
				continue;
			}
			[ $name, $value ] = array_pad( explode( ':', $header, 2 ), 2, '' );
			$name = strtolower( $name );
			if ( in_array( $name, self::RESPONSE_HEADERS, true ) ) {
				header( $header, false );
			} elseif ( 'link' === $name ) {
				foreach ( self::preload_links( $value ) as $link ) {
					header( 'Link: ' . $link, false );
				}
			}
		}
		header( 'X-Nova-Cache: HIT' );
		header( 'Age: ' . max( 0, time() - $entry['time'] ) );
		if ( ! $head ) {
			echo $entry['body']; // Cached, already rendered WordPress HTML.
		}
		return true;
	}

	private static function store( \Redis $redis, string $key, string $host, string $body ): void {
		if ( headers_sent() || 200 !== http_response_code() || false === stripos( $body, '</html>' )
			|| defined( 'DONOTCACHEPAGE' ) || ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'home_url' )
			|| did_action( 'nova_page_cache_bypass' ) || ! apply_filters( 'nova_page_cache_enabled', false )
			|| is_user_logged_in() || is_search() || is_preview() || is_404() || is_feed()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$post = get_queried_object();
		if ( $post instanceof \WP_Post && post_password_required( $post ) ) {
			return;
		}

		$home = parse_url( home_url() );
		if ( empty( $home['host'] ) || strtolower( $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) ) !== $host ) {
			return;
		}

		$headers = self::response_headers();
		$ttl = (int) apply_filters( 'nova_page_cache_ttl', 36000 );
		if ( null === $headers || $ttl < 1 ) {
			return;
		}

		$entry = json_encode( [ 'status' => 200, 'time' => time(), 'headers' => $headers, 'body' => $body ] );
		if ( false !== $entry ) {
			// $key includes the generation captured before WordPress started rendering.
			RedisStore::quietly( static fn (): bool => $redis->setEx( $key, $ttl, $entry ) );
		}
	}

	/** @return list<string>|null */
	private static function response_headers(): ?array {
		$headers = [];
		$html    = false;
		foreach ( headers_list() as $header ) {
			[ $name, $value ] = array_pad( explode( ':', $header, 2 ), 2, '' );
			$name  = strtolower( $name );
			$value = trim( $value );
			if ( 'set-cookie' === $name
				|| ( 'cache-control' === $name && preg_match( '/(?:^|,)\s*(?:private|no-store|no-cache)\b/i', $value ) )
				|| ( 'content-encoding' === $name && 'identity' !== strtolower( $value ) )
				|| ( 'vary' === $name && '' !== $value && 'accept-encoding' !== strtolower( $value ) ) ) {
				return null;
			}
			if ( 'content-type' === $name ) {
				$html = (bool) preg_match( '~^text/html(?:\s*;|$)~i', $value );
			}
			if ( in_array( $name, self::RESPONSE_HEADERS, true ) ) {
				$headers[] = $header;
			} elseif ( 'link' === $name ) {
				foreach ( self::preload_links( $value ) as $link ) {
					$headers[] = 'Link: ' . $link;
				}
			}
		}
		return $html ? $headers : null;
	}

	/** @return list<string> */
	private static function preload_links( string $value ): array {
		$links = [];
		foreach ( preg_split( '~<[^<>]*>(*SKIP)(*F)|"[^"]*"(*SKIP)(*F)|,~', $value ) ?: [] as $link ) {
			$link = trim( $link );
			if ( str_starts_with( $link, '<' ) && preg_match(
				'~<[^<>]*>(*SKIP)(*F)|"[^"]*"(*SKIP)(*F)|;\s*rel\s*=\s*(?:"(?:module)?preload"|(?:module)?preload)\s*(?:;|$)~i',
				$link
			) ) {
				$links[] = $link;
			}
		}
		return $links;
	}
}

// WordPress loads the installed copy before plugins. The source copy also supplies RedisStore to WP-CLI.
if ( defined( 'WP_CONTENT_DIR' ) && realpath( WP_CONTENT_DIR ) === __DIR__ ) {
	DropIn::start();
}
