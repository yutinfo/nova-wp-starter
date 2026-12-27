<?php
declare(strict_types=1);

namespace Nova\Core\ActivityLog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database access for the activity log. Every query with input goes through $wpdb->prepare().
 */
final class Store {
	public const DB_VERSION_OPT = 'nova_activity_db_version';
	public const DB_VERSION     = '1';

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'nova_activity';
	}

	public static function maybe_install(): void {
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPT ) ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  ip_hash char(32) NOT NULL DEFAULT '',
  event varchar(64) NOT NULL,
  level varchar(10) NOT NULL DEFAULT 'info',
  object_type varchar(32) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned DEFAULT NULL,
  summary varchar(255) NOT NULL DEFAULT '',
  context longtext,
  PRIMARY KEY  (id),
  KEY event_time (event,created_at),
  KEY created_at (created_at)
) {$charset};";

		dbDelta( $sql );
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			error_log( 'Nova Core could not install table ' . $table );
			return;
		}

		update_option( self::DB_VERSION_OPT, self::DB_VERSION, false );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function insert( array $row ): int {
		global $wpdb;

		$data = [
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'user_id'     => isset( $row['user_id'] ) && (int) $row['user_id'] > 0 ? (int) $row['user_id'] : null,
			'ip_hash'     => (string) ( $row['ip_hash'] ?? '' ),
			'event'       => substr( (string) $row['event'], 0, 64 ),
			'level'       => (string) ( $row['level'] ?? 'info' ),
			'object_type' => substr( (string) ( $row['object_type'] ?? '' ), 0, 32 ),
			'object_id'   => isset( $row['object_id'] ) && (int) $row['object_id'] > 0 ? (int) $row['object_id'] : null,
			'summary'     => mb_substr( (string) ( $row['summary'] ?? '' ), 0, 255 ),
			'context'     => (string) ( $row['context'] ?? '' ),
		];

		$ok = $wpdb->insert( self::table(), $data, [ '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ] );

		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	public static function update_context( int $id, string $context ): void {
		global $wpdb;

		$wpdb->update( self::table(), [ 'context' => $context ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
	}

	/**
	 * Delete rows older than $days, in batches of 1,000.
	 */
	public static function purge( int $days ): void {
		global $wpdb;

		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );

		for ( $i = 0; $i < 100; $i++ ) {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT 1000", $cutoff ) );
			if ( ! is_int( $deleted ) || $deleted < 1000 ) {
				break;
			}
		}
	}

	/**
	 * Build WHERE clause and args from sanitized filters.
	 *
	 * @param array<string, string> $filters
	 * @return array{0:string,1:list<mixed>}
	 */
	private static function where( array $filters ): array {
		global $wpdb;

		$clauses = [];
		$args    = [];

		if ( '' !== ( $filters['event'] ?? '' ) ) {
			$clauses[] = 'event = %s';
			$args[]    = $filters['event'];
		}
		if ( '' !== ( $filters['level'] ?? '' ) ) {
			$clauses[] = 'level = %s';
			$args[]    = $filters['level'];
		}
		if ( (int) ( $filters['user'] ?? 0 ) > 0 ) {
			$clauses[] = 'user_id = %d';
			$args[]    = (int) $filters['user'];
		}
		if ( '' !== ( $filters['from'] ?? '' ) ) {
			$clauses[] = 'created_at >= %s';
			$args[]    = get_gmt_from_date( $filters['from'] . ' 00:00:00' );
		}
		if ( '' !== ( $filters['to'] ?? '' ) ) {
			$clauses[] = 'created_at <= %s';
			$args[]    = get_gmt_from_date( $filters['to'] . ' 23:59:59' );
		}
		if ( '' !== ( $filters['s'] ?? '' ) ) {
			$clauses[] = 'summary LIKE %s';
			$args[]    = '%' . $wpdb->esc_like( $filters['s'] ) . '%';
		}

		return [ [] === $clauses ? '' : ' WHERE ' . implode( ' AND ', $clauses ), $args ];
	}

	/**
	 * @param array<string, string> $filters
	 * @return list<array<string, mixed>>
	 */
	public static function query( array $filters, int $limit, int $offset ): array {
		global $wpdb;

		$table                = self::table();
		[ $where, $args ]     = self::where( $filters );
		$args[]               = max( 1, $limit );
		$args[]               = max( 0, $offset );
		$sql                  = "SELECT * FROM {$table}{$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d";
		$rows                 = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	public static function max_id(): int {
		global $wpdb;

		$table = self::table();
		return (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no input.
	}

	/**
	 * @param array<string, string> $filters
	 * @return list<array<string, mixed>>
	 */
	public static function query_export_batch( array $filters, int $start_id, ?int $last_seen, int $limit ): array {
		global $wpdb;

		$table = self::table();
		[ $where, $args ] = self::where( $filters );
		$where .= '' === $where ? ' WHERE id <= %d' : ' AND id <= %d';
		$args[] = $start_id;
		if ( null !== $last_seen ) {
			$where .= ' AND id < %d';
			$args[] = $last_seen;
		}
		$args[] = max( 1, $limit );

		$sql  = "SELECT * FROM {$table}{$where} ORDER BY id DESC LIMIT %d";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	/**
	 * @param array<string, string> $filters
	 */
	public static function count( array $filters ): int {
		global $wpdb;

		$table            = self::table();
		[ $where, $args ] = self::where( $filters );
		$sql              = "SELECT COUNT(*) FROM {$table}{$where}";

		if ( [] === $args ) {
			return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no input.
		}

		return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );
	}

	/**
	 * @return list<string>
	 */
	public static function distinct_events(): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_col( "SELECT DISTINCT event FROM {$table} ORDER BY event ASC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no input.

		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : [];
	}

	/**
	 * @return list<int>
	 */
	public static function distinct_users(): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_col( "SELECT DISTINCT user_id FROM {$table} WHERE user_id IS NOT NULL ORDER BY user_id ASC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no input.

		return is_array( $rows ) ? array_values( array_map( 'intval', $rows ) ) : [];
	}
}
