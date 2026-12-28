<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\ActivityLog\ListTable;
use Nova\Core\ActivityLog\Store;
use Nova\Core\Support\RateLimiter;
use Nova\Core\Support\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site activity log (replaces Simple History).
 *
 * Other modules log with do_action( 'nova_core_log', $event, $context, $level ).
 * Optional context keys with special meaning: summary, object_type, object_id, user_id, key, system.
 * Never stores raw IPs (Request::ip_hash() only).
 */
final class ActivityLog {
	public const PAGE_SLUG         = 'nova-activity';
	public const RETENTION_OPTION  = 'nova_activity_retention';
	public const PURGE_HOOK        = 'nova_activity_purge';
	public const FLUSH_HOOK        = 'nova_activity_flush';
	/** Daily cap for public (anonymous-triggerable) events. */
	public const DAILY_CAP         = 1500;
	public const PUBLIC_DAILY_CAP  = 1500;
	/** Safety valve only: privileged events are effectively never dropped. */
	public const PRIVILEGED_DAILY_CAP = 50000;
	public const DEFAULT_RETENTION = 180;

	private const LEVELS      = [ 'debug', 'info', 'notice', 'warning', 'error', 'critical' ];
	private const AGGREGATED  = [ 'csp_violation', 'login_failed', 'login_blocked', 'password_reset_limited', 'form_spam_blocked' ];
	private const ONCE_PER_REQUEST = [ 'login_success', 'login_failed' ];
	private const EXTRA_TYPES = [ 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation' ];
	private const OPTION_ALLOW = [
		'blogname',
		'blogdescription',
		'siteurl',
		'home',
		'admin_email',
		'users_can_register',
		'default_role',
		'permalink_structure',
		'show_on_front',
		'page_on_front',
		'blog_public',
		'active_plugins',
		'nova_company',
	];
	/** Options that start with nova_ but change on their own (counters, versions, caches). */
	private const OPTION_NOISE = '/(_version|_db_|_cache|_last|_stats|_counter|_cron|_transient|_schema|_seen)/';
	private const AGG_INDEX    = 'nova_al_agg_index';

	/** @var array<string, bool> */
	private static array $request_events = [];
	/** @var array<int, bool> */
	private static array $role_logged = [];
	/** @var array<string, bool> */
	private static array $option_logged = [];

	public function register(): void {
		add_action( 'nova_core_log', [ $this, 'on_core_log' ], 10, 3 );

		add_action( 'admin_init', [ Store::class, 'maybe_install' ] );
		add_action( 'admin_init', [ $this, 'handle_export' ] );
		add_action( 'admin_menu', [ $this, 'add_menu' ] );
		add_action( 'admin_post_nova_activity_retention', [ $this, 'save_retention' ] );

		add_action( 'init', [ $this, 'schedule_cron' ] );
		add_action( self::PURGE_HOOK, [ $this, 'purge' ] );
		add_action( self::FLUSH_HOOK, [ $this, 'flush_aggregates' ] );

		add_action( 'wp_login', [ $this, 'on_login' ], 10, 2 );
		add_action( 'wp_logout', [ $this, 'on_logout' ] );
		// Record the account hash before LoginGuard reports the same event.
		add_action( 'wp_login_failed', [ $this, 'on_login_failed' ], 9 );
		add_action( 'user_register', [ $this, 'on_user_register' ] );
		add_action( 'delete_user', [ $this, 'on_delete_user' ] );
		add_action( 'set_user_role', [ $this, 'on_set_user_role' ], 10, 3 );
		add_action( 'profile_update', [ $this, 'on_profile_update' ], 10, 2 );
		add_action( 'transition_post_status', [ $this, 'on_transition_post_status' ], 10, 3 );
		add_action( 'deleted_post', [ $this, 'on_deleted_post' ], 10, 2 );
		add_action( 'activated_plugin', [ $this, 'on_activated_plugin' ] );
		add_action( 'deactivated_plugin', [ $this, 'on_deactivated_plugin' ] );
		add_action( 'deleted_plugin', [ $this, 'on_deleted_plugin' ], 10, 2 );
		add_action( 'upgrader_process_complete', [ $this, 'on_upgrade' ], 10, 2 );
		add_action( 'switch_theme', [ $this, 'on_switch_theme' ], 10, 2 );
		add_action( 'updated_option', [ $this, 'on_updated_option' ], 10, 3 );
		add_action( 'export_wp', [ $this, 'on_export_wp' ] );
	}

	/* ------------------------------------------------------------------ core logger */

	/**
	 * Handler for the cross-module contract.
	 *
	 * @param mixed $context
	 */
	public function on_core_log( string $event, $context = [], string $level = 'info' ): void {
		$this->log( $event, is_array( $context ) ? $context : [], $level );
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function log( string $event, array $context = [], string $level = 'info' ): void {
		$event = substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $event ) ) ?? '', 0, 64 );
		if ( '' === $event ) {
			return;
		}
		$level = in_array( $level, self::LEVELS, true ) ? $level : 'info';

		if ( in_array( $event, self::ONCE_PER_REQUEST, true ) ) {
			if ( isset( self::$request_events[ $event ] ) ) {
				return;
			}
			self::$request_events[ $event ] = true;
		}

		$summary     = isset( $context['summary'] ) ? (string) $context['summary'] : '';
		$object_type = isset( $context['object_type'] ) ? sanitize_key( (string) $context['object_type'] ) : '';
		$object_id   = isset( $context['object_id'] ) ? absint( $context['object_id'] ) : 0;
		$actor_id    = get_current_user_id();
		$user_id     = isset( $context['user_id'] ) ? absint( $context['user_id'] ) : $actor_id;
		$is_public   = 0 === $actor_id && true !== ( $context['system'] ?? false );
		$key         = (string) ( $context['key'] ?? $context['directive'] ?? $context['username_hash'] ?? $context['username'] ?? $context['reason'] ?? '' );
		unset( $context['summary'], $context['object_type'], $context['object_id'], $context['user_id'] );

		if ( '' === trim( $summary ) ) {
			$summary = ucfirst( str_replace( '_', ' ', $event ) );
		}

		$context = $this->sanitize_context( $context );
		$row     = [
			'ip_hash'     => Request::ip_hash(),
			'event'       => $event,
			'level'       => $level,
			'user_id'     => $user_id,
			'object_type' => $object_type,
			'object_id'   => $object_id,
			'summary'     => wp_strip_all_tags( $summary ),
		];

		if ( in_array( $event, self::AGGREGATED, true ) ) {
			$scope = $is_public ? 'public' : 'privileged';
			$this->log_aggregated( $row, $context, md5( $scope . '|' . $event . '|' . $key ), $is_public );

			return;
		}

		$this->insert_capped( $row, $context, $is_public );
	}

	/**
	 * Remove secrets, trim long values, make JSON-safe.
	 *
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	private function sanitize_context( array $context, int $depth = 0 ): array {
		$out = [];
		foreach ( $context as $k => $v ) {
			$k = is_string( $k ) ? substr( $k, 0, 40 ) : $k;
			if ( is_string( $k ) && 1 === preg_match( '/pass|pwd|secret|token|nonce|cookie|^ip$|raw_ip|user_agent/i', $k ) ) {
				continue;
			}
			if ( is_array( $v ) ) {
				$out[ $k ] = $depth < 2 ? $this->sanitize_context( $v, $depth + 1 ) : '[...]';
			} elseif ( is_scalar( $v ) || null === $v ) {
				$out[ $k ] = is_string( $v ) ? mb_substr( $v, 0, 500 ) : $v;
			} else {
				$out[ $k ] = '[' . get_debug_type( $v ) . ']';
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $context
	 */
	private function insert_capped( array $row, array $context, bool $is_public ): int {
		$scope     = $is_public ? 'public' : 'privileged';
		$cap       = $is_public ? self::PUBLIC_DAILY_CAP : self::PRIVILEGED_DAILY_CAP;
		$count     = RateLimiter::hit( 'al:' . $scope . ':' . gmdate( 'Ymd' ), 2 * DAY_IN_SECONDS );

		if ( $count > $cap + 1 ) {
			return 0;
		}

		if ( $count === $cap + 1 ) {
			$row     = [
				'ip_hash'     => '',
				'event'       => 'activity_log_throttled',
				'level'       => 'warning',
				'user_id'     => 0,
				'object_type' => '',
				'summary'     => 'Daily ' . $scope . ' activity log limit reached; further ' . $scope . ' events are dropped until tomorrow (UTC)',
			];
			$context = [ 'cap' => $cap, 'scope' => $scope ];
		}

		$row['context'] = (string) wp_json_encode( $context );
		$id             = Store::insert( $row );

		// Piggy-back: flush aggregated counters on the next insert.
		$this->flush_aggregates();

		return $count <= $cap ? $id : 0;
	}

	/**
	 * First occurrence per (event + key) per hour is inserted; repeats only bump a counter.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $context
	 */
	private function log_aggregated( array $row, array $context, string $hash, bool $is_public ): void {
		$state_key = 'nova_al_agg_' . $hash;
		$state     = get_transient( $state_key );
		$now       = time();

		if ( is_array( $state ) && isset( $state['t'], $state['n'] ) && $now - (int) $state['t'] < HOUR_IN_SECONDS ) {
			$state['n'] = (int) $state['n'] + 1;
			set_transient( $state_key, $state, 2 * HOUR_IN_SECONDS );

			return;
		}

		if ( array_key_exists( 'count', $context ) ) {
			$context['source_count'] = $context['count'];
		}
		$context['count'] = 1;
		$id               = $this->insert_capped( $row, $context, $is_public );
		if ( $id <= 0 ) {
			return;
		}

		set_transient(
			$state_key,
			[
				't'   => $now,
				'n'   => 1,
				'f'   => 1,
				'id'  => $id,
				'ctx' => $context,
			],
			2 * HOUR_IN_SECONDS
		);

		$index = get_transient( self::AGG_INDEX );
		$index = is_array( $index ) ? $index : [];
		if ( ! in_array( $hash, $index, true ) ) {
			$index[] = $hash;
			set_transient( self::AGG_INDEX, array_slice( $index, -500 ), 2 * HOUR_IN_SECONDS );
		}
	}

	/**
	 * Write pending counters into context.count of the original row.
	 */
	public function flush_aggregates(): void {
		$index = get_transient( self::AGG_INDEX );
		if ( ! is_array( $index ) || [] === $index ) {
			return;
		}

		$keep = [];
		foreach ( $index as $hash ) {
			$hash  = (string) $hash;
			$key   = 'nova_al_agg_' . $hash;
			$state = get_transient( $key );
			if ( ! is_array( $state ) || ! isset( $state['id'], $state['n'], $state['f'] ) ) {
				continue;
			}
			$keep[] = $hash;

			if ( (int) $state['n'] > (int) $state['f'] ) {
				$ctx          = is_array( $state['ctx'] ?? null ) ? $state['ctx'] : [];
				$ctx['count'] = (int) $state['n'];
				Store::update_context( (int) $state['id'], (string) wp_json_encode( $ctx ) );
				$state['f'] = (int) $state['n'];
				set_transient( $key, $state, 2 * HOUR_IN_SECONDS );
			}
		}

		set_transient( self::AGG_INDEX, $keep, 2 * HOUR_IN_SECONDS );
	}

	/* ------------------------------------------------------------------ cron */

	public function schedule_cron(): void {
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
		if ( ! wp_next_scheduled( self::FLUSH_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::FLUSH_HOOK );
		}
	}

	public function purge(): void {
		Store::purge( $this->retention() );
	}

	private function retention(): int {
		$days = (int) get_option( self::RETENTION_OPTION, self::DEFAULT_RETENTION );

		return $days > 0 ? $days : self::DEFAULT_RETENTION;
	}

	/* ------------------------------------------------------------------ WordPress hooks */

	/**
	 * @param string   $user_login
	 * @param \WP_User $user
	 */
	public function on_login( $user_login, $user ): void {
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$this->log(
			'login_success',
			[
				'system'      => true,
				'user_id'     => $user->ID,
				'object_type' => 'user',
				'object_id'   => $user->ID,
				'summary'     => 'User logged in',
			]
		);
	}

	public function on_logout( int $user_id = 0 ): void {
		$this->log(
			'logout',
			[
				'system'      => $user_id > 0,
				'user_id'     => $user_id,
				'object_type' => 'user',
				'object_id'   => $user_id,
				'summary'     => 'User logged out',
			]
		);
	}

	public function on_login_failed( mixed $username ): void {
		$username_hash = substr( hash_hmac( 'sha256', strtolower( trim( (string) $username ) ), wp_salt( 'nonce' ) ), 0, 32 );
		$this->log(
			'login_failed',
			[
				'user_id'       => 0,
				'summary'       => 'Failed sign-in',
				'username_hash' => $username_hash,
			],
			'warning'
		);
	}

	public function on_user_register( int $user_id ): void {
		$this->log(
			'user_registered',
			[
				'object_type' => 'user',
				'object_id'   => $user_id,
				'summary'     => 'User account created #' . $user_id,
			]
		);
	}

	public function on_delete_user( int $user_id ): void {
		$user = get_userdata( $user_id );
		$this->log(
			'user_deleted',
			[
				'object_type' => 'user',
				'object_id'   => $user_id,
				'summary'     => 'User deleted: ' . ( $user ? $user->user_login : '#' . $user_id ),
			],
			'warning'
		);
	}

	/**
	 * @param array<int, string> $old_roles
	 */
	public function on_set_user_role( int $user_id, string $role, array $old_roles ): void {
		// New accounts get their first role here; user_registered already covers that.
		if ( [] === $old_roles ) {
			return;
		}
		self::$role_logged[ $user_id ] = true;
		$this->log(
			'user_role_changed',
			[
				'object_type' => 'user',
				'object_id'   => $user_id,
				'summary'     => 'User #' . $user_id . ' role: ' . ( [] === $old_roles ? '(none)' : implode( ',', $old_roles ) ) . ' → ' . $role,
				'old_roles'   => array_values( $old_roles ),
				'new_role'    => $role,
			],
			'warning'
		);
	}

	/**
	 * @param \WP_User|mixed $old_user
	 */
	public function on_profile_update( int $user_id, $old_user ): void {
		if ( ! $old_user instanceof \WP_User ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		if ( $old_user->user_email !== $user->user_email ) {
			$this->log(
				'user_email_changed',
				[
					'object_type' => 'user',
					'object_id'   => $user_id,
					'summary'     => 'User #' . $user_id . ' email address changed',
				],
				'notice'
			);
		}

		$old_roles = array_values( (array) $old_user->roles );
		$new_roles = array_values( (array) $user->roles );
		if ( ! isset( self::$role_logged[ $user_id ] ) && $old_roles !== $new_roles ) {
			self::$role_logged[ $user_id ] = true;
			$this->log(
				'user_role_changed',
				[
					'object_type' => 'user',
					'object_id'   => $user_id,
					'summary'     => 'User #' . $user_id . ' role: ' . implode( ',', $old_roles ) . ' → ' . implode( ',', $new_roles ),
				],
				'warning'
			);
		}
	}

	/**
	 * @return list<string>
	 */
	private function tracked_post_types(): array {
		$public = get_post_types( [ 'public' => true ], 'names' );

		return array_values( array_unique( array_merge( array_values( $public ), self::EXTRA_TYPES ) ) );
	}

	/**
	 * @param \WP_Post $post
	 */
	public function on_transition_post_status( string $new_status, string $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || 'attachment' === $post->post_type ) {
			return;
		}
		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, $this->tracked_post_types(), true ) ) {
			return;
		}

		$event = '';
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			$event = 'post_published';
		} elseif ( 'publish' === $new_status && 'publish' === $old_status ) {
			$event = 'post_updated';
		} elseif ( 'trash' === $new_status && 'trash' !== $old_status ) {
			$event = 'post_trashed';
		} elseif ( 'trash' === $old_status && 'trash' !== $new_status ) {
			$event = 'post_untrashed';
		}
		if ( '' === $event ) {
			return;
		}

		$this->log(
			$event,
			[
				'system'      => wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ),
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				'summary'     => ucfirst( str_replace( 'post_', '', $event ) ) . ' ' . $post->post_type . ': ' . mb_substr( wp_strip_all_tags( $post->post_title ), 0, 120 ),
			]
		);
	}

	/**
	 * @param \WP_Post|null $post
	 */
	public function on_deleted_post( int $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, $this->tracked_post_types(), true ) ) {
			return;
		}
		$this->log(
			'post_deleted',
			[
				'object_type' => $post->post_type,
				'object_id'   => $post_id,
				'summary'     => 'Deleted ' . $post->post_type . ': ' . mb_substr( wp_strip_all_tags( $post->post_title ), 0, 120 ),
			],
			'warning'
		);
	}

	public function on_activated_plugin( string $plugin ): void {
		$this->log( 'plugin_activated', [ 'object_type' => 'plugin', 'summary' => 'Plugin activated: ' . $plugin, 'plugin' => $plugin ], 'notice' );
	}

	public function on_deactivated_plugin( string $plugin ): void {
		$this->log( 'plugin_deactivated', [ 'object_type' => 'plugin', 'summary' => 'Plugin deactivated: ' . $plugin, 'plugin' => $plugin ], 'notice' );
	}

	public function on_deleted_plugin( string $plugin, bool $deleted ): void {
		if ( $deleted ) {
			$this->log( 'plugin_deleted', [ 'object_type' => 'plugin', 'summary' => 'Plugin deleted: ' . $plugin, 'plugin' => $plugin ], 'warning' );
		}
	}

	/**
	 * @param mixed                $upgrader
	 * @param array<string, mixed> $options
	 */
	public function on_upgrade( $upgrader, $options ): void {
		if ( ! is_array( $options ) ) {
			return;
		}
		$type   = (string) ( $options['type'] ?? '' );
		$action = (string) ( $options['action'] ?? '' );
		$items  = [];
		if ( isset( $options['plugins'] ) ) {
			$items = (array) $options['plugins'];
		} elseif ( isset( $options['plugin'] ) ) {
			$items = [ (string) $options['plugin'] ];
		} elseif ( isset( $options['themes'] ) ) {
			$items = (array) $options['themes'];
		} elseif ( isset( $options['theme'] ) ) {
			$items = [ (string) $options['theme'] ];
		}
		$items = array_slice( array_map( 'strval', array_values( $items ) ), 0, 20 );

		$this->log(
			'upgrader_complete',
			[
				'system'      => true,
				'object_type' => $type,
				'summary'     => ucfirst( $action ) . ' ' . $type . ( [] === $items ? '' : ': ' . implode( ', ', $items ) ),
				'action'      => $action,
				'type'        => $type,
				'items'       => $items,
			]
		);
	}

	/**
	 * @param string    $new_name
	 * @param \WP_Theme $new_theme
	 */
	public function on_switch_theme( $new_name, $new_theme = null ): void {
		$this->log( 'theme_switched', [ 'object_type' => 'theme', 'summary' => 'Theme switched to ' . (string) $new_name ], 'notice' );
	}

	/**
	 * @param mixed $old
	 * @param mixed $new
	 */
	public function on_updated_option( string $option, $old, $new ): void {
		$tracked = in_array( $option, self::OPTION_ALLOW, true )
			|| ( str_starts_with( $option, 'nova_' ) && 1 !== preg_match( self::OPTION_NOISE, $option ) );
		if ( ! $tracked || $old === $new || isset( self::$option_logged[ $option ] ) ) {
			return;
		}
		if ( str_starts_with( $option, 'nova_al_' ) || str_starts_with( $option, 'nova_activity' ) ) {
			return;
		}
		self::$option_logged[ $option ] = true;

		// Values are never logged: options may hold keys or addresses.
		$this->log(
			'option_updated',
			[
				'object_type' => 'option',
				'summary'     => 'Option changed: ' . $option,
				'option'      => $option,
			],
			'notice'
		);
	}

	public function on_export_wp(): void {
		$this->log( 'export_wp', [ 'summary' => 'WordPress content export started' ], 'notice' );
	}

	/* ------------------------------------------------------------------ admin */

	public function add_menu(): void {
		\Nova\Core\Admin\Menu::add_page( self::PAGE_SLUG, [ $this, 'render_page' ] );
	}

	/**
	 * @return array<string, string>
	 */
	private function filters_from_request(): array {
		// Read-only GET filters; no state change, so no nonce. Everything is sanitized.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$level = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( (string) $_GET['level'] ) ) : '';
		$from  = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['from'] ) ) : '';
		$to    = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['to'] ) ) : '';

		$filters = [
			'event' => isset( $_GET['event'] ) ? substr( sanitize_key( wp_unslash( (string) $_GET['event'] ) ), 0, 64 ) : '',
			'level' => in_array( $level, self::LEVELS, true ) ? $level : '',
			'user'  => isset( $_GET['user'] ) ? (string) absint( wp_unslash( $_GET['user'] ) ) : '',
			'from'  => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : '',
			'to'    => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : '',
			's'     => isset( $_GET['s'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ), 0, 100 ) : '',
		];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '0' === $filters['user'] ) {
			$filters['user'] = '';
		}

		return $filters;
	}

	public function handle_export(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( ! isset( $_GET['page'], $_GET['nova_export'] ) || self::PAGE_SLUG !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nova-core' ), 403 );
		}
		check_admin_referer( 'nova_activity_export' );

		Store::maybe_install();
		$filters  = $this->filters_from_request();
		$start_id = Store::max_id();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="nova-activity-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}
		fputcsv( $out, [ 'id', 'created_at_utc', 'user_id', 'ip_hash', 'event', 'level', 'object_type', 'object_id', 'summary', 'context' ], ',', '"', '' );

		$last_seen = null;
		$batch     = 1000;
		do {
			$rows = Store::query_export_batch( $filters, $start_id, $last_seen, $batch );
			foreach ( $rows as $row ) {
				fputcsv(
					$out,
					[
						$row['id'],
						$row['created_at'],
						$row['user_id'],
						$row['ip_hash'],
						$row['event'],
						$row['level'],
						$row['object_type'],
						$row['object_id'],
						$this->csv_safe( (string) $row['summary'] ),
						$this->csv_safe( (string) $row['context'] ),
					],
					',',
					'"',
					''
				);
				$last_seen = (int) $row['id'];
			}
		} while ( $batch === count( $rows ) );

		fclose( $out );
		exit;
	}

	/** Neutralise spreadsheet formula injection. */
	private function csv_safe( string $value ): string {
		return 1 === preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	public function save_retention(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nova-core' ), 403 );
		}
		check_admin_referer( 'nova_activity_retention' );

		$days = isset( $_POST['retention'] ) ? absint( wp_unslash( $_POST['retention'] ) ) : self::DEFAULT_RETENTION;
		$days = max( 1, min( 3650, $days ) );
		update_option( self::RETENTION_OPTION, $days, false );

		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE_SLUG, 'updated' => '1' ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'nova-core' ), 403 );
		}

		Store::maybe_install();
		$filters = $this->filters_from_request();
		$table   = new ListTable( $filters );
		$table->prepare_items();

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html( get_admin_page_title() ) . '</h1><hr class="wp-header-end">';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Retention saved.', 'nova-core' ) . '</p></div>';
		}

		// Filters.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		echo '<p>';

		echo '<label class="screen-reader-text" for="nova-al-event">' . esc_html__( 'Event', 'nova-core' ) . '</label><select name="event" id="nova-al-event"><option value="">' . esc_html__( 'All events', 'nova-core' ) . '</option>';
		foreach ( Store::distinct_events() as $event ) {
			echo '<option value="' . esc_attr( $event ) . '"' . selected( $filters['event'], $event, false ) . '>' . esc_html( $event ) . '</option>';
		}
		echo '</select> ';

		echo '<label class="screen-reader-text" for="nova-al-user">' . esc_html__( 'User', 'nova-core' ) . '</label><select name="user" id="nova-al-user"><option value="">' . esc_html__( 'All users', 'nova-core' ) . '</option>';
		foreach ( Store::distinct_users() as $uid ) {
			$u     = get_userdata( $uid );
			$label = $u ? $u->display_name : '#' . $uid;
			echo '<option value="' . esc_attr( (string) $uid ) . '"' . selected( $filters['user'], (string) $uid, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';

		echo '<label class="screen-reader-text" for="nova-al-level">' . esc_html__( 'Level', 'nova-core' ) . '</label><select name="level" id="nova-al-level"><option value="">' . esc_html__( 'All levels', 'nova-core' ) . '</option>';
		foreach ( self::LEVELS as $lv ) {
			echo '<option value="' . esc_attr( $lv ) . '"' . selected( $filters['level'], $lv, false ) . '>' . esc_html( $lv ) . '</option>';
		}
		echo '</select> ';

		echo '<label for="nova-al-from">' . esc_html__( 'From', 'nova-core' ) . '</label> <input type="date" id="nova-al-from" name="from" value="' . esc_attr( $filters['from'] ) . '"> ';
		echo '<label for="nova-al-to">' . esc_html__( 'To', 'nova-core' ) . '</label> <input type="date" id="nova-al-to" name="to" value="' . esc_attr( $filters['to'] ) . '"> ';
		echo '<label class="screen-reader-text" for="nova-al-s">' . esc_html__( 'Search summary', 'nova-core' ) . '</label><input type="search" id="nova-al-s" name="s" value="' . esc_attr( $filters['s'] ) . '" placeholder="' . esc_attr__( 'Search summary', 'nova-core' ) . '"> ';
		submit_button( __( 'Filter', 'nova-core' ), 'secondary', '', false );

		$export = wp_nonce_url(
			add_query_arg(
				array_merge( array_filter( $filters, static fn( string $v ): bool => '' !== $v ), [ 'page' => self::PAGE_SLUG, 'nova_export' => '1' ] ),
				admin_url( 'admin.php' )
			),
			'nova_activity_export'
		);
		echo ' <a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export CSV', 'nova-core' ) . '</a>';
		echo '</p></form>';

		$table->display();

		// Retention.
		echo '<h2>' . esc_html__( 'Retention', 'nova-core' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="nova_activity_retention">';
		wp_nonce_field( 'nova_activity_retention' );
		echo '<label for="nova-al-retention">' . esc_html__( 'Keep entries for (days)', 'nova-core' ) . '</label> ';
		echo '<input type="number" min="1" max="3650" class="small-text" id="nova-al-retention" name="retention" value="' . esc_attr( (string) $this->retention() ) . '"> ';
		submit_button( __( 'Save', 'nova-core' ), 'secondary', '', false );
		echo '</form></div>';
	}
}
