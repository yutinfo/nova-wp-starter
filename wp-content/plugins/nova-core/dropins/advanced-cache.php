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
	private const GENERATION_FLOOR_KEY = 'nova:pc:gen:floor';

	public static function database(): int {
		return defined( 'NOVA_PAGE_CACHE_DB' ) ? (int) NOVA_PAGE_CACHE_DB : 1;
	}

	public static function connect(): ?\Redis {
		$socket = defined( 'WP_REDIS_PATH' ) ? (string) WP_REDIS_PATH : '';
		if ( ! class_exists( 'Redis', false ) || ( '' === $socket && ! defined( 'WP_REDIS_HOST' ) ) ) {
			return null;
		}

		$redis = new \Redis();
		$host  = '' !== $socket ? $socket : (string) WP_REDIS_HOST;
		$port  = '' !== $socket ? 0 : ( defined( 'WP_REDIS_PORT' ) ? (int) WP_REDIS_PORT : 6379 );
		if ( ! $redis->connect( $host, $port, 0.2, null, 0, 0.5 ) ) {
			return null;
		}

		if ( defined( 'WP_REDIS_PASSWORD' ) && '' !== WP_REDIS_PASSWORD && ! $redis->auth( WP_REDIS_PASSWORD ) ) {
			return null;
		}

		return $redis->select( self::database() ) ? $redis : null;
	}

	public static function generation( \Redis $redis ): ?int {
		$value = $redis->get( self::GENERATION_KEY );
		return false === $value ? self::write_generation( $redis, false ) : self::parse_generation( $value );
	}

	public static function advance( \Redis $redis ): ?int {
		return self::write_generation( $redis, true );
	}

	private static function write_generation( \Redis $redis, bool $advance ): ?int {
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			if ( ! $redis->watch( self::GENERATION_KEY, self::GENERATION_FLOOR_KEY ) ) {
				return null;
			}
			$current = self::parse_generation( $redis->get( self::GENERATION_KEY ) );
			if ( null !== $current && ! $advance ) {
				$redis->unwatch();
				return $current;
			}

			$floor = self::parse_generation( $redis->get( self::GENERATION_FLOOR_KEY ) );
			if ( null === $current && null === $floor ) {
				// Recover generations still referenced by cached pages or in-flight renders.
				$floor = self::highest_cached_generation( $redis );
			}
			$previous = max( $current ?? 0, $floor ?? 0 );
			if ( PHP_INT_MAX === $previous ) {
				$redis->unwatch();
				return null;
			}
			$next = max( $previous + 1, (int) floor( microtime( true ) * 1000 ) );
			$transaction = $redis->multi();
			if ( ! $transaction ) {
				return null;
			}
			$transaction->set( self::GENERATION_FLOOR_KEY, (string) $next );
			$transaction->set( self::GENERATION_KEY, (string) $next );
			$result = $transaction->exec();
			if ( [ true, true ] === $result ) {
				return $next;
			}
		}
		return null;
	}

	private static function highest_cached_generation( \Redis $redis ): int {
		$cursor = null;
		$highest = 0;
		do {
			$keys = $redis->scan( $cursor, 'nova:pc:[0-9]*:*', 1000 );
			foreach ( $keys ?: [] as $key ) {
				$parts = explode( ':', $key, 4 );
				$highest = max( $highest, self::parse_generation( $parts[2] ) ?? 0 );
			}
		} while ( $cursor > 0 );
		return $highest;
	}

	private static function parse_generation( mixed $value ): ?int {
		$generation = filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
		return false === $generation ? null : $generation;
	}

	/** Redis failures must leave the normal WordPress response available. */
	public static function quietly( callable $operation ): mixed {
		set_error_handler( static function ( int $level, string $message ): bool {
			if ( 0 === ( error_reporting() & $level ) ) {
				return false;
			}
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
	public const COOKIE_PREFIXES = [ 'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'comment_author_', 'woocommerce_' ];
	private const TRACKING_PARAMS = [ 'gclid', 'fbclid', 'mc_cid', 'mc_eid' ];
	private const CSP_HEADERS = [ 'content-security-policy', 'content-security-policy-report-only' ];
	private const RESPONSE_HEADERS = [
		'content-type', ...self::CSP_HEADERS,
		'reporting-endpoints', 'x-robots-tag', 'content-language',
	];
	private const LOCK_TTL_MS = 8000;
	private const MAX_BODY_BYTES = 2 * 1024 * 1024;

	public static function start(): void {
		if ( headers_sent() ) {
			return;
		}

		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		$host   = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
		$uri    = explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 2 );
		$path   = $uri[0];
		$scheme = self::scheme();
		if ( ! self::eligible( $method, $host, $path, $uri[1] ?? '' ) ) {
			header( 'X-Nova-Cache: BYPASS' );
			return;
		}

		$encodings = self::accepted_encodings( (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' ) );
		$lookup = RedisStore::quietly(
			static function () use ( $scheme, $host, $path, $encodings ): ?array {
				$redis = RedisStore::connect();
				$gen   = $redis ? RedisStore::generation( $redis ) : null;
				if ( null === $gen ) {
					return null;
				}

				$key = 'nova:pc:' . $gen . ':' . hash( 'sha256', $scheme . '://' . $host . $path );
				$entry = self::read_entry( $redis, $key, $encodings );
				if ( null !== $entry && (string) $gen !== $redis->get( RedisStore::GENERATION_KEY ) ) {
					return null;
				}
				return [ $redis, $gen, $key, $entry ];
			}
		);

		if ( null === $lookup ) {
			header( 'X-Nova-Cache: BYPASS' );
			return;
		}

		[ $redis, $generation, $key, $entry ] = $lookup;
		if ( null !== $entry ) {
			self::serve( $entry, 'HEAD' === $method );
			exit;
		}

		// Ensure all renders of this key see the same request, including requests that lose the lock.
		$_SERVER['REQUEST_URI'] = $path;
		$_SERVER['QUERY_STRING'] = '';
		foreach ( array_keys( $_GET ) as $name ) {
			unset( $_GET[$name], $_REQUEST[$name] );
		}
		foreach ( array_keys( $_REQUEST ) as $name ) {
			if ( self::is_tracking_param( (string) $name ) ) {
				unset( $_REQUEST[$name] );
			}
		}

		$lock_deadline = hrtime( true ) + self::LOCK_TTL_MS * 1_000_000;
		$lock_key      = $key . ':lock';
		$lock_token    = 'GET' === $method ? RedisStore::quietly(
			static function () use ( $redis, $lock_key ): ?string {
				$token = bin2hex( random_bytes( 16 ) );
				return $redis->set( $lock_key, $token, [ 'nx', 'px' => self::LOCK_TTL_MS ] ) ? $token : null;
			}
		) : null;
		if ( null === $lock_token ) {
			$entry = self::wait_for_entry( $redis, $generation, $key, $lock_key, $encodings );
			if ( null !== $entry ) {
				self::serve( $entry, 'HEAD' === $method );
				exit;
			}
		}

		define( 'NOVA_PAGE_CACHE_CANDIDATE', true );
		header( 'X-Nova-Cache: MISS' );
		if ( null === $lock_token ) {
			return;
		}

		$complete = true;
		ob_start(
			static function ( string $body, int $phase ) use ( $redis, $generation, $key, $host, $scheme, $lock_token, $lock_deadline, &$complete ): string {
				if ( ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) || ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
					$complete = false;
				}
				if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
					return $body;
				}

				$stored = $complete && hrtime( true ) < $lock_deadline
					&& self::store( $redis, $generation, $key, $lock_token, $host, $scheme, $body );
				if ( ! $stored ) {
					// Nothing to wait for (a 404, a private page, ...): let the next request render at once.
					self::release( $redis, $key . ':lock', $lock_token );
				}
				return $body;
			}
		);
	}

	/** @param array{br: bool, gzip: bool} $encodings */
	private static function wait_for_entry( \Redis $redis, int $generation, string $key, string $lock_key, array $encodings ): ?array {
		return RedisStore::quietly(
			static function () use ( $redis, $generation, $key, $lock_key, $encodings ): ?array {
				$deadline = hrtime( true ) + 300_000_000;
				if ( ! $redis->setOption( \Redis::OPT_READ_TIMEOUT, 0.025 ) ) {
					return null;
				}
				do {
					$entry = self::read_entry( $redis, $key, $encodings );
					if ( (string) $generation !== $redis->get( RedisStore::GENERATION_KEY ) ) {
						return null;
					}
					if ( null !== $entry ) {
						return $entry;
					}
					if ( ! $redis->exists( $lock_key ) || hrtime( true ) >= $deadline ) {
						return null;
					}
					usleep( 20_000 );
				} while ( hrtime( true ) < $deadline );
				return null;
			}
		);
	}

	/** @return array{br: bool, gzip: bool} */
	private static function accepted_encodings( string $header ): array {
		$pattern = '/\A[ \t]*([!#$%&\x27*+.^_\x60|~0-9a-z-]+)'
			. '(?:[ \t]*;[ \t]*q[ \t]*=[ \t]*(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?))?[ \t]*\z/i';
		$weights = [];
		foreach ( explode( ',', $header ) as $part ) {
			if ( ! preg_match( $pattern, $part, $match ) ) {
				return [ 'br' => false, 'gzip' => false ];
			}
			$name = strtolower( $match[1] );
			$weights[$name] = max( $weights[$name] ?? 0.0, (float) ( $match[2] ?? '1' ) );
		}

		$wildcard = $weights['*'] ?? 0.0;
		$gzip = isset( $weights['gzip'] ) || isset( $weights['x-gzip'] )
			? max( $weights['gzip'] ?? 0.0, $weights['x-gzip'] ?? 0.0 ) : $wildcard;
		return [ 'br' => ( $weights['br'] ?? $wildcard ) > 0, 'gzip' => $gzip > 0 ];
	}

	/**
	 * @param array{br: bool, gzip: bool} $encodings
	 * @return array{time: int, headers: list<mixed>, etag: string, encoding: string, body: string}|null
	 */
	private static function read_entry( \Redis $redis, string $key, array $encodings ): ?array {
		try {
			$encoding = 'gz';
			if ( $encodings['br'] ) {
				// Keep the optional Brotli fallback in the same Redis round trip.
				$script = <<<'LUA'
				local entry = redis.call('HMGET', KEYS[1], 'meta', 'br')
				if entry[1] and not entry[2] then
					entry[2] = redis.call('HGET', KEYS[1], 'gz')
					return {entry[1], entry[2], 'gz'}
				end
				return {entry[1], entry[2], 'br'}
				LUA;
				$reply = $redis->eval( $script, [ $key ], 1 );
				if ( ! is_array( $reply ) || 3 !== count( $reply ) ) {
					return null;
				}
				[ $meta_json, $body, $encoding ] = $reply;
			} else {
				$reply = $redis->hMGet( $key, [ 'meta', 'gz' ] );
				if ( ! is_array( $reply ) ) {
					return null;
				}
				$meta_json = $reply['meta'] ?? null;
				$body = $reply['gz'] ?? null;
			}
		} catch ( \RedisException | \ErrorException $error ) {
			// Entries from before precompression were stored as plain Redis strings.
			if ( str_contains( $error->getMessage(), 'WRONGTYPE' ) ) {
				return null;
			}
			throw $error;
		}
		if ( ! is_string( $meta_json ) || ! is_string( $body ) || '' === $body ) {
			return null;
		}

		$meta = json_decode( $meta_json, true );
		if ( ! is_array( $meta ) || 200 !== ( $meta['status'] ?? null )
			|| ! is_int( $meta['time'] ?? null ) || $meta['time'] < 0
			|| ! is_array( $meta['headers'] ?? null ) || ! array_is_list( $meta['headers'] )
			|| ! is_string( $meta['etag'] ?? null ) || ! preg_match( '/\A[a-f0-9]{16}\z/', $meta['etag'] )
			|| ! is_int( $meta['length'] ?? null ) || $meta['length'] < 1 || $meta['length'] > self::MAX_BODY_BYTES ) {
			return null;
		}
		if ( 'gz' === $encoding && ! $encodings['gzip'] ) {
			$body = RedisStore::quietly( static fn (): string|false => gzdecode( $body, $meta['length'] ) );
			if ( ! is_string( $body ) || strlen( $body ) !== $meta['length'] ) {
				return null;
			}
			$encoding = 'identity';
		}

		return [ 'time' => $meta['time'], 'headers' => $meta['headers'], 'etag' => $meta['etag'], 'encoding' => $encoding, 'body' => $body ];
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
			if ( ! self::is_tracking_param( $name ) ) {
				return false;
			}
		}
		foreach ( array_keys( $_GET ) as $name ) {
			if ( ! self::is_tracking_param( (string) $name ) ) {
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

	private static function is_tracking_param( string $name ): bool {
		return 1 === preg_match( '/\Autm_[a-z0-9_-]*\z/i', $name ) || in_array( $name, self::TRACKING_PARAMS, true );
	}

	private static function scheme(): string {
		if ( in_array( strtolower( (string) ( $_SERVER['HTTPS'] ?? '' ) ), [ 'on', '1' ], true ) ) {
			return 'https';
		}

		$forwarded = explode( ',', (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ), 2 )[0];
		if ( ! defined( 'NOVA_TRUSTED_PROXIES' ) || 'https' !== strtolower( trim( $forwarded ) ) ) {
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
				$_SERVER['HTTPS'] = 'on';
				return 'https';
			}
		}

		return 'http';
	}

	/** @param array{time: int, headers: list<mixed>, etag: string, encoding: string, body: string} $entry */
	private static function serve( array $entry, bool $head ): void {
		$encoding = $entry['encoding'];
		$etag = '"' . $entry['etag'] . ( 'identity' === $encoding ? '' : '-' . $encoding ) . '"';
		$not_modified = self::etag_matches( (string) ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ), $etag );

		// The selected representation, including identity, must reach the client unchanged.
		if ( function_exists( 'apache_setenv' ) ) {
			apache_setenv( 'no-gzip', '1' );
			apache_setenv( 'no-brotli', '1' );
		}

		http_response_code( $not_modified ? 304 : 200 );
		$allowed_headers = $not_modified ? self::CSP_HEADERS : self::RESPONSE_HEADERS;
		foreach ( $entry['headers'] as $header ) {
			if ( ! is_string( $header ) || strpbrk( $header, "\r\n\0" ) !== false ) {
				continue;
			}
			[ $name, $value ] = array_pad( explode( ':', $header, 2 ), 2, '' );
			$name = strtolower( $name );
			if ( in_array( $name, $allowed_headers, true ) ) {
				header( $header, false );
			} elseif ( ! $not_modified && 'link' === $name ) {
				foreach ( self::preload_links( $value ) as $link ) {
					header( 'Link: ' . $link, false );
				}
			}
		}
		header( 'X-Nova-Cache: HIT' );
		header( 'Age: ' . max( 0, time() - $entry['time'] ) );
		header( 'Vary: Accept-Encoding' );
		header( 'ETag: ' . $etag );
		header( 'Cache-Control: no-cache' );
		if ( $not_modified ) {
			return;
		}
		if ( 'identity' !== $encoding ) {
			header( 'Content-Encoding: ' . ( 'gz' === $encoding ? 'gzip' : $encoding ) );
		}
		header( 'Content-Length: ' . strlen( $entry['body'] ) );
		if ( ! $head ) {
			echo $entry['body']; // The selected representation of already rendered WordPress HTML.
		}
	}

	private static function etag_matches( string $header, string $etag ): bool {
		if ( '*' === trim( $header, " \t" ) ) {
			return true;
		}
		foreach ( preg_split( '/"[^"]*"(*SKIP)(*F)|,/', $header ) ?: [] as $tag ) {
			$tag = trim( $tag, " \t" );
			if ( $etag === $tag || 'W/' . $etag === $tag ) {
				return true;
			}
		}
		return false;
	}

	private static function store( \Redis $redis, int $generation, string $key, string $lock_token, string $host, string $scheme, string $body ): bool {
		if ( headers_sent() || 200 !== http_response_code() || false === stripos( $body, '</html>' )
			|| defined( 'DONOTCACHEPAGE' ) || ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'home_url' )
			|| did_action( 'nova_page_cache_bypass' ) || ! apply_filters( 'nova_page_cache_enabled', false )
			|| is_user_logged_in() || is_search() || is_preview() || is_404() || is_feed()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}

		$post = get_queried_object();
		if ( is_singular() && $post instanceof \WP_Post && ( 'publish' !== $post->post_status || '' !== $post->post_password ) ) {
			return false;
		}

		$home = parse_url( home_url() );
		if ( strtolower( $home['scheme'] ?? '' ) !== $scheme || empty( $home['host'] )
			|| strtolower( $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) ) !== $host ) {
			return false;
		}

		$headers = self::response_headers();
		$ttl = (int) apply_filters( 'nova_page_cache_ttl', 36000 );
		if ( null === $headers || $ttl < 1 ) {
			return false;
		}

		$length = strlen( $body );
		if ( $length > self::MAX_BODY_BYTES ) {
			return false;
		}
		$gz = RedisStore::quietly( static fn (): string|false => gzencode( $body, 6 ) );
		if ( ! is_string( $gz ) ) {
			return false;
		}
		$meta = json_encode( [
			'status'  => 200,
			'time'    => time(),
			'headers' => $headers,
			'etag'    => substr( hash( 'sha256', $body ), 0, 16 ),
			'length'  => $length,
		] );
		if ( false === $meta ) {
			return false;
		}

		$args = [ RedisStore::GENERATION_KEY, $key . ':lock', $key, (string) $generation, $lock_token, (string) $ttl, 'meta', $meta, 'gz', $gz ];
		if ( function_exists( 'brotli_compress' ) ) {
			$quality = defined( 'NOVA_PAGE_CACHE_BR_QUALITY' ) ? max( 0, min( 11, (int) NOVA_PAGE_CACHE_BR_QUALITY ) ) : 9;
			$br = RedisStore::quietly( static fn (): string|false => brotli_compress( $body, $quality, BROTLI_TEXT ) );
			if ( is_string( $br ) && '' !== $br ) {
				$args[] = 'br';
				$args[] = $br;
			}
		}

		$script = <<<'LUA'
		if redis.call('GET', KEYS[1]) ~= ARGV[1] or redis.call('GET', KEYS[2]) ~= ARGV[2] then
			return 0
		end
		redis.call('DEL', KEYS[3])
		redis.call('HSET', KEYS[3], unpack(ARGV, 4))
		redis.call('EXPIRE', KEYS[3], ARGV[3])
		return 1
		LUA;
		return 1 === RedisStore::quietly( static fn (): mixed => $redis->eval( $script, $args, 3 ) );
	}

	/** Give the render lock back, but only if this request still holds it. */
	private static function release( \Redis $redis, string $lock_key, string $lock_token ): void {
		$script = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0";
		RedisStore::quietly( static fn (): mixed => $redis->eval( $script, [ $lock_key, $lock_token ], 1 ) );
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

/**
 * What a request does when Redis cannot be reached.
 *
 * Redis Object Cache (3.1 and newer) then stops every request with an error page, and no longer
 * honours WP_REDIS_GRACEFUL: a request that carries on with an empty cache can change the database
 * while Redis still holds the old values, and those are read again once Redis is back. So everything
 * made for writing (sign-in, wp-admin, forms, REST, cron) answers 503 until Redis returns, and only
 * anonymous visitors keep getting pages (rendered every time, slower). Such a page view rarely writes;
 * when it does change an option (WordPress storing a lookup, a plugin finishing an update), that is
 * remembered in a file and the object cache is emptied as soon as Redis answers again.
 */
final class RedisOutage {
	private const FILTER      = 'redis_cache_danger_continue_without_redis_and_corrupt_data';
	private const RETRY_AFTER = 30;

	public static function register(): void {
		if ( ! function_exists( 'add_filter' ) ) {
			return;
		}
		add_filter( self::FILTER, [ self::class, 'decide' ] );
		self::recover();
	}

	/** Filter callback: true lets this request continue with a cache that lives for the request only. */
	public static function decide( mixed $continue ): bool {
		if ( 'cli' === PHP_SAPI ) {
			return (bool) $continue; // WP-CLI and cron fail with the plugin's own message.
		}
		if ( self::reads_only() ) {
			foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
				add_action( $hook, [ self::class, 'remember_write' ] );
			}
			return true;
		}
		self::unavailable();
	}

	/** A page view that went on without Redis changed an option: Redis may still hold the old one. */
	public static function remember_write(): void {
		RedisStore::quietly( static fn (): bool => touch( self::marker() ) );
	}

	/** In wp-content, so the web, cron and WP-CLI containers all see it; Apache does not serve dotfiles. */
	private static function marker(): string {
		return WP_CONTENT_DIR . '/.nova-redis-outage';
	}

	/**
	 * Redis answers again after such a write: empty the object cache, the database is the truth.
	 * Runs at the start of every web request; WP-CLI, which skips this drop-in, calls it from PageCache.
	 *
	 * @return bool True when the object cache was emptied.
	 */
	public static function recover(): bool {
		if ( ! is_file( self::marker() ) ) {
			return false;
		}
		return true === RedisStore::quietly(
			static function (): bool {
				$redis = RedisStore::connect();
				if ( null === $redis || ! $redis->select( defined( 'WP_REDIS_DATABASE' ) ? (int) WP_REDIS_DATABASE : 0 ) || ! $redis->flushDb() ) {
					return false;
				}
				unlink( self::marker() );
				return true;
			}
		);
	}

	private static function reads_only(): bool {
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true )
			|| ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] )
			|| ! empty( $_SERVER['PHP_AUTH_USER'] ) || isset( $_GET['rest_route'] )
			|| ( defined( 'WP_ADMIN' ) && WP_ADMIN ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return false;
		}
		$path = rawurldecode( explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 2 )[0] );
		// Any script addressed directly (wp-login.php, wp-cron.php, xmlrpc.php, …), wp-admin and the REST API.
		if ( preg_match( '~(?:^|/)(?:wp-admin|wp-json)(?:/|$)|\.php(?:[;/]|$)~i', $path ) ) {
			return false;
		}
		foreach ( array_keys( $_COOKIE ) as $cookie ) {
			foreach ( DropIn::COOKIE_PREFIXES as $prefix ) {
				if ( str_starts_with( (string) $cookie, $prefix ) ) {
					return false;
				}
			}
		}
		return true;
	}

	private static function unavailable(): never {
		if ( ! headers_sent() ) {
			http_response_code( 503 );
			header( 'Retry-After: ' . self::RETRY_AFTER );
			header( 'Cache-Control: no-store' );
			$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
			if ( isset( $_GET['rest_route'] ) || preg_match( '~/wp-json(?:/|$)|/admin-ajax\.php~', $uri ) ) {
				header( 'Content-Type: application/json; charset=utf-8' );
				echo '{"code":"temporarily_unavailable","message":"The site is temporarily unavailable. Please try again in a moment.","data":{"status":503}}';
			} else {
				header( 'Content-Type: text/html; charset=utf-8' );
				echo '<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
					. '<meta name="robots" content="noindex"><title>503</title></head><body>'
					. '<h1>ระบบไม่พร้อมให้บริการชั่วคราว</h1><p>กรุณาลองใหม่อีกครั้งในอีกสักครู่</p>'
					. '<p lang="en">The site is temporarily unavailable. Please try again in a moment.</p></body></html>';
			}
		}
		exit;
	}
}

// WordPress loads the installed copy before plugins. The source copy also supplies RedisStore to WP-CLI.
if ( defined( 'WP_CONTENT_DIR' ) && realpath( WP_CONTENT_DIR ) === __DIR__ ) {
	RedisOutage::register();
	DropIn::start();
}
