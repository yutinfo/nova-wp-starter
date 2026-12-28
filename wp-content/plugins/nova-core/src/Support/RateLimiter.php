<?php
declare(strict_types=1);

namespace Nova\Core\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fixed-window counters, one-time flags and timed holds, kept in their own database table.
 *
 * They live in MariaDB, not in the object cache, on purpose: a cache flush, an eviction under
 * memory pressure or a Redis outage must not silently switch off sign-in lockouts and form limits.
 * Every write is a single atomic statement, so concurrent requests cannot lose a count.
 *
 *   $count = RateLimiter::hit( 'login:' . Request::ip_hash(), 15 * MINUTE_IN_SECONDS );
 *   if ( $count > 5 ) { ... }
 *
 * If the table cannot be read or written, hit() answers PHP_INT_MAX (over every limit) and
 * available() turns false, so callers refuse the action instead of letting it through uncounted.
 */
final class RateLimiter {
	public const PURGE_HOOK = 'nova_limits_purge';

	private const TABLE     = 'nova_limits';
	private const MAX_KEY   = 96;
	private const PURGE_MAX     = 5000;
	private const PURGE_BATCHES = 20;

	private static bool $available = true;
	private static bool $healed    = false;

	/**
	 * Increment the counter for $key and return the new value (1 on the first hit of a window).
	 * The window starts at the first hit and is not extended by later ones.
	 */
	public static function hit( string $key, int $window ): int {
		global $wpdb;

		$key   = self::key( $key );
		$now   = time();
		$table = self::table();

		// "n" is assigned before "expires", so both IF()s still see the old expiry.
		$written = self::run(
			$wpdb->prepare(
				"INSERT INTO {$table} (k, n, expires) VALUES (%s, 1, %d)
				ON DUPLICATE KEY UPDATE n = IF(expires <= %d, 1, n + 1), expires = IF(expires <= %d, VALUES(expires), expires)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed internal table name.
				$key,
				$now + max( 1, $window ),
				$now,
				$now
			)
		);
		if ( ! $written ) {
			return PHP_INT_MAX;
		}

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT n FROM {$table} WHERE k = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// The row can only be missing if another request reset it in between: this hit is then the first.
		return null === $value ? 1 : max( 1, (int) $value );
	}

	/**
	 * Current value without incrementing (0 when the window has ended).
	 */
	public static function count( string $key ): int {
		$row = self::read( self::key( $key ) );

		return null === $row ? 0 : $row['n'];
	}

	public static function reset( string $key ): void {
		global $wpdb;

		$table = self::table();
		self::run( $wpdb->prepare( "DELETE FROM {$table} WHERE k = %s", self::key( $key ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Claim a one-time flag for $ttl seconds: true only for the first caller in that time.
	 * Useful for "send this alert at most once per hour". False when the store is unavailable.
	 */
	public static function once( string $key, int $ttl ): bool {
		return 1 === self::hit( 'once:' . $key, $ttl );
	}

	/**
	 * Hold $key for $ttl seconds, replacing an earlier hold. $n travels with it
	 * (for example: how many times this subject has been locked out).
	 */
	public static function hold( string $key, int $ttl, int $n = 1 ): bool {
		global $wpdb;

		$table = self::table();

		return self::run(
			$wpdb->prepare(
				"INSERT INTO {$table} (k, n, expires) VALUES (%s, %d, %d)
				ON DUPLICATE KEY UPDATE n = VALUES(n), expires = VALUES(expires)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::key( $key ),
				max( 0, $n ),
				time() + max( 1, $ttl )
			)
		);
	}

	/**
	 * The hold on $key, or null when there is none (or it has ended).
	 * After a null answer check available(): null also means "could not tell".
	 *
	 * @return array{n: int, expires: int}|null
	 */
	public static function held( string $key ): ?array {
		return self::read( self::key( $key ) );
	}

	/**
	 * Unexpired entries whose key starts with $prefix, the longest-lasting first.
	 *
	 * @return list<array{key: string, n: int, expires: int}>
	 */
	public static function active( string $prefix, int $limit = 200 ): array {
		global $wpdb;

		$table = self::table();
		$rows  = self::fetch(
			$wpdb->prepare(
				"SELECT k, n, expires FROM {$table} WHERE k LIKE %s AND expires > %d ORDER BY expires DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->esc_like( $prefix ) . '%',
				time(),
				max( 1, min( 1000, $limit ) )
			)
		);

		$out = [];
		foreach ( $rows ?? [] as $row ) {
			$out[] = [
				'key'     => (string) $row['k'],
				'n'       => (int) $row['n'],
				'expires' => (int) $row['expires'],
			];
		}

		return $out;
	}

	/**
	 * False once a read or write has failed in this request (after one attempt to create the table).
	 */
	public static function available(): bool {
		return self::$available;
	}

	/**
	 * Delete ended entries. Scheduled hourly by Plugin. Short statements, at most 100 000 rows a run:
	 * enough to catch up after a flood of one-off keys, bounded so a run never holds the table for long.
	 */
	public static function purge(): void {
		global $wpdb;

		$table = self::table();
		for ( $batch = 0; $batch < self::PURGE_BATCHES; $batch++ ) {
			$ok = self::run( $wpdb->prepare( "DELETE FROM {$table} WHERE expires <= %d LIMIT %d", time(), self::PURGE_MAX ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $ok || (int) $wpdb->rows_affected < self::PURGE_MAX ) {
				break;
			}
		}
	}

	/**
	 * Create the table when it is missing. Returns whether it exists afterwards.
	 */
	public static function install(): bool {
		global $wpdb;

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		// Keys are ASCII and compared byte for byte; the primary key keeps every write a single-row operation.
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$table} (
				k varchar(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				n int unsigned NOT NULL DEFAULT 0,
				expires int unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (k),
				KEY expires (expires)
			) {$collate}" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed internal names.
		);

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * @return array{n: int, expires: int}|null
	 */
	private static function read( string $key ): ?array {
		global $wpdb;

		$table = self::table();
		$rows  = self::fetch(
			$wpdb->prepare( "SELECT n, expires FROM {$table} WHERE k = %s AND expires > %d", $key, time() ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( null === $rows || [] === $rows ) {
			return null;
		}

		return [
			'n'       => (int) $rows[0]['n'],
			'expires' => (int) $rows[0]['expires'],
		];
	}

	/**
	 * Run a write. On failure create the table once per request and try again.
	 */
	private static function run( string $sql ): bool {
		global $wpdb;

		$quiet = $wpdb->suppress_errors( true );
		$ok    = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller.
		$wpdb->suppress_errors( $quiet );

		if ( ! $ok && self::heal() ) {
			$ok = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		if ( ! $ok ) {
			self::$available = false;
		}

		return $ok;
	}

	/**
	 * Run a read. Null means the store could not be read (available() is then false).
	 *
	 * @return list<array<string, string>>|null
	 */
	private static function fetch( string $sql ): ?array {
		global $wpdb;

		$quiet = $wpdb->suppress_errors( true );
		$rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller.
		$error = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );

		if ( $error && self::heal() ) {
			$rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$error = '' !== $wpdb->last_error;
		}
		if ( $error || ! is_array( $rows ) ) {
			self::$available = false;

			return null;
		}

		return array_values( $rows );
	}

	private static function heal(): bool {
		if ( self::$healed ) {
			return false;
		}
		self::$healed = true;

		return self::install();
	}

	/**
	 * Keys are stored as printable ASCII of bounded length; anything else is replaced by a digest.
	 */
	private static function key( string $key ): string {
		if ( 1 === preg_match( '/^[\x21-\x7e]{1,' . self::MAX_KEY . '}$/', $key ) ) {
			return $key;
		}

		// 31 readable characters + "~" + 64 hex = MAX_KEY.
		$head = substr( (string) preg_replace( '/[^\x21-\x7e]/', '', substr( $key, 0, 64 ) ), 0, 31 );

		return $head . '~' . hash( 'sha256', $key );
	}
}
