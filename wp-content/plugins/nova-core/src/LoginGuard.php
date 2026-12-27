<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\Support\RateLimiter;
use Nova\Core\Support\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * IP-based login rate limiting, password-reset throttling, 2FA enforcement,
 * and Settings -> Nova Security admin page.
 */
final class LoginGuard {
	public const OPTION_NAME  = 'nova_security';
	public const OPTION_GROUP = 'nova_security_group';
	public const PAGE_SLUG    = 'nova-security';

	/**
	 * @var array<string, mixed>
	 */
	public const DEFAULTS = [
		'max_failures'            => 5,
		'window_minutes'          => 15,
		'lockout_minutes'         => 15,
		'max_lockouts_24h'        => 3,
		'long_lockout_hours'      => 24,
		'account_alert_threshold' => 20,
		'lostpassword_limit'      => 3,
		'allowlist'               => '',
		'twofa_mode'              => 'auto',
		'twofa_roles'             => [ 'administrator', 'editor' ],
	];

	/** @var array<string, mixed>|null */
	private static ?array $settings_cache = null;

	private ?\WP_Error $active_lockout_error = null;

	/** @var list<string> */
	private array $suspended_auth_filters = [];

	private bool $unavailable_logged = false;

	private bool $in_cap_filter = false;

	/** @var array<int, bool> */
	private array $twofa_enforce_cache = [];

	public function register(): void {
		add_filter( 'authenticate', [ $this, 'check_lockout' ], 1, 3 );
		add_filter( 'authenticate', [ $this, 'enforce_lockout_final' ], PHP_INT_MAX, 3 );
		add_action( 'wp_login_failed', [ $this, 'on_login_failed' ], 10, 2 );
		add_action( 'wp_login', [ $this, 'on_login_success' ], 10, 2 );
		add_action( 'two_factor_user_authenticated', [ $this, 'on_two_factor_authenticated' ], 10, 2 );
		add_action( 'lostpassword_post', [ $this, 'check_lostpassword_rate' ], 10, 2 );

		add_action( 'update_option_' . self::OPTION_NAME, [ $this, 'clear_settings_cache' ], 10, 0 );
		add_action( 'add_option_' . self::OPTION_NAME, [ $this, 'clear_settings_cache' ], 10, 0 );
		add_action( 'delete_option_' . self::OPTION_NAME, [ $this, 'clear_settings_cache' ], 10, 0 );
		add_action( 'added_user_meta', [ $this, 'clear_user_twofa_cache_from_meta' ], 10, 2 );
		add_action( 'updated_user_meta', [ $this, 'clear_user_twofa_cache_from_meta' ], 10, 2 );
		add_action( 'deleted_user_meta', [ $this, 'clear_user_twofa_cache_from_meta' ], 10, 2 );
		add_action( 'set_user_role', [ $this, 'clear_user_twofa_cache' ], 10, 1 );
		add_action( 'add_user_role', [ $this, 'clear_user_twofa_cache' ], 10, 1 );
		add_action( 'remove_user_role', [ $this, 'clear_user_twofa_cache' ], 10, 1 );

		add_action( 'admin_menu', [ $this, 'add_menu_page' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_post_nova_lg_unlock', [ $this, 'handle_unlock_action' ] );

		add_filter( 'user_has_cap', [ $this, 'restrict_caps_without_two_factor' ], PHP_INT_MAX, 4 );
		add_action( 'admin_init', [ $this, 'enforce_two_factor' ], 20 );
		add_action( 'current_screen', [ $this, 'enforce_two_factor_on_screen' ], 20 );
		add_action( 'admin_notices', [ $this, 'render_two_factor_notice' ] );
		add_filter( 'site_status_tests', [ $this, 'register_twofa_site_health_test' ] );
	}

	/**
	 * Block locked-out IPs (and refuse sign-in if the lock store is unreadable)
	 * at priority 1 before password hashing runs.
	 */
	public function check_lockout( mixed $user, mixed $username = '', mixed $password = '' ): mixed {
		$this->active_lockout_error = null;

		$ip      = Request::ip();
		$ip_hash = Request::ip_hash( $ip );
		$lockout = RateLimiter::held( 'lg_lock:' . $ip_hash );

		if ( ! RateLimiter::available() ) {
			$error = new \WP_Error(
				'nova_unavailable',
				__( 'Sign-in is temporarily unavailable. Please try again in a few minutes.', 'nova-core' )
			);

			$this->active_lockout_error = $error;
			$this->suspend_password_verification();

			if ( $this->is_login_request() && ! headers_sent() ) {
				status_header( 503 );
				nocache_headers();
			}

			if ( ! $this->unavailable_logged ) {
				$this->unavailable_logged = true;
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational error when lockout store fails.
				error_log( 'Nova LoginGuard: rate-limit store unavailable; refusing sign-in.' );
			}

			return $error;
		}

		if ( $this->is_allowlisted( $ip ) ) {
			return $user;
		}

		if ( null === $lockout ) {
			return $user;
		}

		$until = $lockout['expires'];
		$now   = time();
		if ( $until <= $now ) {
			return $user;
		}

		$retry_after = max( 1, $until - $now );
		$minutes     = (int) ceil( $retry_after / MINUTE_IN_SECONDS );
		$error       = new \WP_Error( 'nova_locked', $this->lockout_message( $minutes ) );

		$this->active_lockout_error = $error;
		$this->suspend_password_verification();

		if ( $this->is_login_request() && ! headers_sent() ) {
			status_header( 429 );
			header( 'Retry-After: ' . $retry_after );
			nocache_headers();
		}

		$blocked_count = RateLimiter::hit( 'lg_blocked:' . $ip_hash, 15 * MINUTE_IN_SECONDS );
		if ( RateLimiter::once( 'lg_log_blocked:' . $ip_hash, 15 * MINUTE_IN_SECONDS ) ) {
			do_action(
				'nova_core_log',
				'login_blocked',
				[
					'ip_hash' => $ip_hash,
					'count'   => $blocked_count,
				],
				'warning'
			);
		}

		return $error;
	}

	/**
	 * Temporarily suspend core password verification for this attempt to avoid wasted hashing.
	 */
	private function suspend_password_verification(): void {
		$this->suspended_auth_filters = [];
		foreach ( [ 'wp_authenticate_username_password', 'wp_authenticate_email_password' ] as $callback ) {
			if ( false !== has_filter( 'authenticate', $callback ) ) {
				remove_filter( 'authenticate', $callback, 20 );
				$this->suspended_auth_filters[] = $callback;
			}
		}
	}

	/**
	 * Ensure no downstream authenticate filter overrides an active IP lockout,
	 * and restore any temporarily suspended core filters for re-entrant calls.
	 */
	public function enforce_lockout_final( mixed $user, mixed $username = '', mixed $password = '' ): mixed {
		foreach ( $this->suspended_auth_filters as $callback ) {
			add_filter( 'authenticate', $callback, 20, 3 );
		}
		$this->suspended_auth_filters = [];

		if ( $this->active_lockout_error instanceof \WP_Error ) {
			return $this->active_lockout_error;
		}

		return $user;
	}

	/**
	 * Track per-IP failures (with 24h escalation) and account-wide alerting (never locking the account).
	 */
	public function on_login_failed( string $username, mixed $error = null ): void {
		if ( $error instanceof \WP_Error && [] !== array_intersect( [ 'nova_locked', 'nova_unavailable' ], $error->get_error_codes() ) ) {
			return;
		}

		$settings = self::get_settings();
		$ip       = Request::ip();
		$ip_hash  = Request::ip_hash( $ip );

		$this->track_account_failures( $username, $settings );

		if ( $this->is_allowlisted( $ip ) ) {
			return;
		}

		$window_seconds = (int) $settings['window_minutes'] * MINUTE_IN_SECONDS;
		$failures       = RateLimiter::hit( 'lg_fail:' . $ip_hash, $window_seconds );
		if ( PHP_INT_MAX === $failures ) {
			return;
		}

		do_action(
			'nova_core_log',
			'login_failed',
			[
				'ip_hash'  => $ip_hash,
				'failures' => $failures,
			],
			'info'
		);

		if ( $failures < (int) $settings['max_failures'] ) {
			return;
		}

		$lock_key = 'lg_lock:' . $ip_hash;
		$existing = RateLimiter::held( $lock_key );
		if ( ! RateLimiter::available() || ( null !== $existing && $existing['expires'] > time() ) ) {
			return;
		}

		$escalation_key = 'lg_esc:' . $ip_hash;
		$first          = RateLimiter::once( 'lg-lock:' . $ip_hash, 30 );
		$lockout_count  = $first ? RateLimiter::hit( $escalation_key, DAY_IN_SECONDS ) : max( 1, RateLimiter::count( $escalation_key ) );
		if ( PHP_INT_MAX === $lockout_count || ! RateLimiter::available() ) {
			return;
		}

		$lock_seconds = $lockout_count >= (int) $settings['max_lockouts_24h']
			? (int) $settings['long_lockout_hours'] * HOUR_IN_SECONDS
			: (int) $settings['lockout_minutes'] * MINUTE_IN_SECONDS;

		RateLimiter::hold( $lock_key, $lock_seconds, $lockout_count );
		RateLimiter::reset( 'lg_fail:' . $ip_hash );

		if ( $first ) {
			do_action(
				'nova_core_log',
				'login_lockout',
				[
					'ip_hash'       => $ip_hash,
					'duration'      => $lock_seconds,
					'lockout_count' => $lockout_count,
				],
				'warning'
			);
		}
	}

	/**
	 * Emit audit event on successful sign-in when 2FA is not pending.
	 */
	public function on_login_success( string $user_login, \WP_User $user ): void {
		if ( class_exists( 'Two_Factor_Core' ) && \Two_Factor_Core::is_user_using_two_factor( $user->ID ) ) {
			return;
		}

		$this->log_login_success( $user );
	}

	/**
	 * Emit audit event after the Two Factor plugin completes the second step.
	 */
	public function on_two_factor_authenticated( mixed $user, mixed $provider = null ): void {
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		$this->log_login_success( $user, [ 'two_factor' => true ] );
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private function log_login_success( \WP_User $user, array $extra = [] ): void {
		$ip_hash = Request::ip_hash();
		$roles   = array_values( (array) $user->roles );
		$role    = isset( $roles[0] ) && is_string( $roles[0] ) ? $roles[0] : 'none';

		do_action(
			'nova_core_log',
			'login_success',
			array_merge(
				[
					'user_id' => $user->ID,
					'system'  => true,
					'role'    => $role,
					'ip_hash' => $ip_hash,
				],
				$extra
			),
			'info'
		);
	}

	/**
	 * Throttle password reset requests per IP (default: 3 requests / 15 min).
	 */
	public function check_lostpassword_rate( \WP_Error $errors, mixed $user_data = false ): void {
		$ip = Request::ip();
		if ( $this->is_allowlisted( $ip ) ) {
			return;
		}

		$settings = self::get_settings();
		$limit    = (int) $settings['lostpassword_limit'];
		$window   = 15 * MINUTE_IN_SECONDS;
		$ip_hash  = Request::ip_hash( $ip );

		$count = RateLimiter::hit( 'lg_rp:' . $ip_hash, $window );

		if ( $count > $limit ) {
			$retry_after = $window;
			$minutes     = (int) ceil( $retry_after / MINUTE_IN_SECONDS );

			if ( ! headers_sent() ) {
				status_header( 429 );
				header( 'Retry-After: ' . $retry_after );
				nocache_headers();
			}

			$errors->add( 'nova_locked', $this->lockout_message( $minutes ) );

			if ( RateLimiter::once( 'lg_log_rp:' . $ip_hash, $window ) ) {
				do_action(
					'nova_core_log',
					'password_reset_limited',
					[
						'ip_hash' => $ip_hash,
						'count'   => $count,
					],
					'warning'
				);
			}

			return;
		}
	}

	/**
	 * Enforce 2FA at the capability layer across all entry points (admin, REST, AJAX, admin-post).
	 *
	 * Never calls current_user_can() or user_can() to guarantee no recursion.
	 *
	 * @param array<string, bool> $allcaps
	 * @param array<int, string>  $caps
	 * @param array<int, mixed>   $args
	 * @return array<string, bool>
	 */
	public function restrict_caps_without_two_factor( array $allcaps, array $caps, array $args, mixed $user = null ): array {
		if ( $this->in_cap_filter || ! $user instanceof \WP_User ) {
			return $allcaps;
		}

		$this->in_cap_filter = true;
		try {
			if ( ! $this->should_enforce_two_factor_for_user( $user ) ) {
				return $allcaps;
			}

			$restricted = [
				'read'    => true,
				'level_0' => true,
			];
			if ( ! isset( $allcaps['exist'] ) || (bool) $allcaps['exist'] ) {
				$restricted['exist'] = true;
			}

			return $restricted;
		} finally {
			$this->in_cap_filter = false;
		}
	}

	public function enforce_two_factor(): void {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( ! $this->should_enforce_two_factor( $user_id ) ) {
			return;
		}

		global $pagenow;
		$allowed_pages = [ 'profile.php', 'admin-ajax.php', 'admin-post.php' ];
		if ( is_string( $pagenow ) && in_array( $pagenow, $allowed_pages, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Logout action pass-through.
		if ( isset( $_GET['action'] ) && 'logout' === $_GET['action'] ) {
			return;
		}

		$this->log_twofa_enforced_once( $user_id );
		wp_safe_redirect( admin_url( 'profile.php#two-factor-options' ) );
		exit;
	}

	public function enforce_two_factor_on_screen( \WP_Screen $screen ): void {
		if ( wp_doing_ajax() || headers_sent() ) {
			return;
		}

		if ( 'profile' === $screen->id ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( ! $this->should_enforce_two_factor( $user_id ) ) {
			return;
		}

		$this->log_twofa_enforced_once( $user_id );
		wp_safe_redirect( admin_url( 'profile.php#two-factor-options' ) );
		exit;
	}

	public function render_two_factor_notice(): void {
		if ( ! is_admin() ) {
			return;
		}

		if ( $this->is_twofa_plugin_missing_while_enforced() && current_user_can( 'manage_options' ) ) {
			$plugins_url = admin_url( 'plugins.php' );
			echo '<div class="notice notice-error">';
			echo '<p><strong>' . esc_html__( '2FA cannot be enforced: Two Factor plugin inactive', 'nova-core' ) . '</strong> — ';
			echo esc_html__( 'Two-Factor Authentication enforcement is enabled, but the Two Factor plugin is inactive. Activate it immediately to restore enforcement.', 'nova-core' );
			echo ' <a href="' . esc_url( $plugins_url ) . '">' . esc_html__( 'Manage plugins', 'nova-core' ) . '</a></p>';
			echo '</div>';
		}

		$user_id = get_current_user_id();
		if ( ! $this->should_enforce_two_factor( $user_id ) ) {
			return;
		}

		$profile_url = admin_url( 'profile.php#two-factor-options' );

		echo '<div class="notice notice-warning">';
		echo '<p><strong>' . esc_html__( 'Two-Factor Authentication Required', 'nova-core' ) . '</strong> — ';
		echo esc_html__( 'Your account role requires Two-Factor Authentication before accessing the WordPress admin. Please configure a 2FA method below and save your backup codes.', 'nova-core' );
		echo ' <a href="' . esc_url( $profile_url ) . '">' . esc_html__( 'Go to Two-Factor options', 'nova-core' ) . '</a></p>';
		echo '<p lang="th"><strong>จำเป็นต้องเปิดใช้งานการยืนยันตัวตนสองขั้นตอน (2FA)</strong> — บทบาทบัญชีของคุณจำเป็นต้องตั้งค่า 2FA ก่อนเข้าใช้งานหน้าผู้ดูแลระบบ กรุณาเปิดใช้งานในส่วน Two-Factor Options ด้านล่างและบันทึกรหัสสำรองไว้ให้ปลอดภัย</p>';
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function register_twofa_site_health_test( array $tests ): array {
		$tests['direct']['nova_twofa_enforcement'] = [
			'label' => __( 'Two-Factor Authentication enforcement', 'nova-core' ),
			'test'  => [ $this, 'run_twofa_site_health_test' ],
		];

		return $tests;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function run_twofa_site_health_test(): array {
		if ( $this->is_twofa_plugin_missing_while_enforced() ) {
			return [
				'label'       => __( '2FA cannot be enforced: Two Factor plugin inactive', 'nova-core' ),
				'status'      => 'critical',
				'badge'       => [
					'label' => __( 'Security', 'nova-core' ),
					'color' => 'red',
				],
				'description' => '<p>' . esc_html__( 'Two-Factor Authentication enforcement is enabled, but the Two Factor plugin is inactive. Users are not locked out, so 2FA is currently not enforced. Activate the Two Factor plugin immediately.', 'nova-core' ) . '</p>',
				'actions'     => sprintf(
					'<p><a href="%s">%s</a></p>',
					esc_url( admin_url( 'plugins.php' ) ),
					esc_html__( 'Manage plugins', 'nova-core' )
				),
				'test'        => 'nova_twofa_enforcement',
			];
		}

		return [
			'label'       => __( 'Two-Factor Authentication enforcement is ready', 'nova-core' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Security', 'nova-core' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html__( 'Two-Factor Authentication enforcement configuration is healthy.', 'nova-core' ) . '</p>',
			'actions'     => '',
			'test'        => 'nova_twofa_enforcement',
		];
	}

	public function add_menu_page(): void {
		\Nova\Core\Admin\Menu::add_page( self::PAGE_SLUG, [ $this, 'render_settings_page' ] );
	}

	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			[
				'type'              => 'array',
				'default'           => self::DEFAULTS,
				'sanitize_callback' => [ self::class, 'sanitize_settings' ],
			]
		);

		add_settings_section(
			'nova_security_login_section',
			__( 'Login Rate Limiting', 'nova-core' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Protect login and password-reset endpoints per IP. Accounts are never locked site-wide; sustained attacks on a single username trigger an admin email alert.', 'nova-core' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		$number_fields = [
			'max_failures'            => [
				'label' => __( 'Failures before lockout', 'nova-core' ),
				'min'   => 2,
				'max'   => 50,
				'desc'  => __( 'Failed login attempts from one IP within the counting window before locking that IP (default: 5).', 'nova-core' ),
			],
			'window_minutes'          => [
				'label' => __( 'Failure window (minutes)', 'nova-core' ),
				'min'   => 1,
				'max'   => 1440,
				'desc'  => __( 'Window in minutes for counting failed login attempts (default: 15).', 'nova-core' ),
			],
			'lockout_minutes'         => [
				'label' => __( 'Initial lockout (minutes)', 'nova-core' ),
				'min'   => 1,
				'max'   => 1440,
				'desc'  => __( 'Minutes an IP is locked after reaching the failure threshold (default: 15).', 'nova-core' ),
			],
			'max_lockouts_24h'        => [
				'label' => __( 'Lockouts before 24 h ban', 'nova-core' ),
				'min'   => 1,
				'max'   => 20,
				'desc'  => __( 'Number of lockouts within 24 hours that triggers the extended lockout (default: 3).', 'nova-core' ),
			],
			'long_lockout_hours'      => [
				'label' => __( 'Extended lockout (hours)', 'nova-core' ),
				'min'   => 1,
				'max'   => 168,
				'desc'  => __( 'Hours an IP stays locked after repeated lockouts within 24 hours (default: 24).', 'nova-core' ),
			],
			'account_alert_threshold' => [
				'label' => __( 'Account alert threshold / hour', 'nova-core' ),
				'min'   => 5,
				'max'   => 500,
				'desc'  => __( 'Failures for one username across all IPs within 1 hour before alerting the admin (default: 20).', 'nova-core' ),
			],
			'lostpassword_limit'      => [
				'label' => __( 'Password reset limit / 15 min', 'nova-core' ),
				'min'   => 1,
				'max'   => 20,
				'desc'  => __( 'Maximum lost-password requests per IP per 15 minutes (default: 3).', 'nova-core' ),
			],
		];

		foreach ( $number_fields as $key => $meta ) {
			add_settings_field(
				'nova_security_' . $key,
				$meta['label'],
				[ $this, 'render_number_field' ],
				self::PAGE_SLUG,
				'nova_security_login_section',
				[
					'label_for' => 'nova_security_' . $key,
					'key'       => $key,
					'min'       => $meta['min'],
					'max'       => $meta['max'],
					'desc'      => $meta['desc'],
				]
			);
		}

		add_settings_field(
			'nova_security_allowlist',
			__( 'Allowlisted IPs / CIDRs', 'nova-core' ),
			[ $this, 'render_allowlist_field' ],
			self::PAGE_SLUG,
			'nova_security_login_section',
			[ 'label_for' => 'nova_security_allowlist' ]
		);

		add_settings_section(
			'nova_security_twofa_section',
			__( 'Two-Factor Authentication Enforcement', 'nova-core' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Requires the Two Factor plugin. Users in enforced roles without 2FA enabled are redirected to their profile page until enrolled.', 'nova-core' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_field(
			'nova_security_twofa_mode',
			__( 'Enforcement mode', 'nova-core' ),
			[ $this, 'render_twofa_mode_field' ],
			self::PAGE_SLUG,
			'nova_security_twofa_section',
			[ 'label_for' => 'nova_security_twofa_mode' ]
		);

		add_settings_field(
			'nova_security_twofa_roles',
			__( 'Roles requiring 2FA', 'nova-core' ),
			[ $this, 'render_twofa_roles_field' ],
			self::PAGE_SLUG,
			'nova_security_twofa_section'
		);
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function render_number_field( array $args ): void {
		$settings = self::get_settings();
		$key      = isset( $args['key'] ) && is_string( $args['key'] ) ? $args['key'] : '';
		$min      = isset( $args['min'] ) ? (int) $args['min'] : 1;
		$max      = isset( $args['max'] ) ? (int) $args['max'] : 1000;
		$desc     = isset( $args['desc'] ) && is_string( $args['desc'] ) ? $args['desc'] : '';
		$value    = isset( $settings[ $key ] ) ? (int) $settings[ $key ] : 0;

		printf(
			'<input type="number" id="%1$s" name="%2$s" value="%3$d" min="%4$d" max="%5$d" class="small-text" />',
			esc_attr( 'nova_security_' . $key ),
			esc_attr( self::OPTION_NAME . '[' . $key . ']' ),
			$value,
			$min,
			$max
		);

		if ( '' !== $desc ) {
			echo '<p class="description">' . esc_html( $desc ) . '</p>';
		}
	}

	public function render_allowlist_field(): void {
		$settings = self::get_settings();
		$value    = is_string( $settings['allowlist'] ) ? $settings['allowlist'] : '';

		printf(
			'<textarea id="nova_security_allowlist" name="%1$s" rows="4" class="large-text code" placeholder="127.0.0.1&#10;192.168.1.0/24">%2$s</textarea>',
			esc_attr( self::OPTION_NAME . '[allowlist]' ),
			esc_textarea( $value )
		);
		echo '<p class="description">' . esc_html__( 'One IP address or CIDR range per line. Allowlisted addresses are never locked out.', 'nova-core' ) . '</p>';
	}

	public function render_twofa_mode_field(): void {
		$settings = self::get_settings();
		$mode     = is_string( $settings['twofa_mode'] ) ? $settings['twofa_mode'] : 'auto';
		$options  = [
			'auto' => __( 'Auto — production only (default)', 'nova-core' ),
			'on'   => __( 'On — always enforce', 'nova-core' ),
			'off'  => __( 'Off — disabled', 'nova-core' ),
		];

		echo '<select id="nova_security_twofa_mode" name="' . esc_attr( self::OPTION_NAME . '[twofa_mode]' ) . '">';
		foreach ( $options as $val => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $val ),
				selected( $mode, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		if ( ! class_exists( 'Two_Factor_Core' ) ) {
			echo '<p class="description">' . esc_html__( 'Note: Two Factor plugin is currently inactive.', 'nova-core' ) . '</p>';
		}
	}

	public function render_twofa_roles_field(): void {
		$settings       = self::get_settings();
		$selected_roles = is_array( $settings['twofa_roles'] ) ? $settings['twofa_roles'] : self::DEFAULTS['twofa_roles'];
		$wp_roles       = wp_roles();
		$role_names     = $wp_roles->get_names();

		echo '<fieldset>';
		foreach ( $role_names as $slug => $label ) {
			$checked = in_array( $slug, $selected_roles, true );
			printf(
				'<label style="display:block;margin-bottom:4px;"><input type="checkbox" name="%1$s[]" value="%2$s"%3$s /> %4$s</label>',
				esc_attr( self::OPTION_NAME . '[twofa_roles]' ),
				esc_attr( (string) $slug ),
				checked( $checked, true, false ),
				esc_html( translate_user_role( (string) $label ) )
			);
		}
		echo '</fieldset>';
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'nova-core' ) );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		settings_errors();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Redirect status notice only.
		if ( isset( $_GET['unlocked'] ) && '1' === $_GET['unlocked'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'IP lockout cleared.', 'nova-core' ) . '</p></div>';
		}

		echo '<form method="post" action="options.php">';
		settings_fields( self::OPTION_GROUP );
		do_settings_sections( self::PAGE_SLUG );
		submit_button();
		echo '</form>';

		echo '<hr />';
		$this->render_lockouts_table();

		echo '<hr />';
		$this->render_csp_reports_table();

		echo '</div>';
	}

	public function handle_unlock_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'nova-core' ), esc_html__( 'Forbidden', 'nova-core' ), [ 'response' => 403 ] );
		}

		$hash = isset( $_POST['ip_hash'] ) && is_string( $_POST['ip_hash'] ) ? sanitize_key( (string) wp_unslash( $_POST['ip_hash'] ) ) : '';
		check_admin_referer( 'nova_lg_unlock_' . $hash );

		if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $hash ) ) {
			RateLimiter::reset( 'lg_lock:' . $hash );
			RateLimiter::reset( 'lg_fail:' . $hash );
			RateLimiter::reset( 'lg_esc:' . $hash );
			RateLimiter::reset( 'once:lg-lock:' . $hash );
			RateLimiter::reset( 'lg_rp:' . $hash );
			RateLimiter::reset( 'lg_blocked:' . $hash );

			do_action(
				'nova_core_log',
				'login_unlock',
				[
					'ip_hash' => $hash,
					'user_id' => get_current_user_id(),
				],
				'info'
			);
		}

		wp_safe_redirect( \Nova\Core\Admin\Menu::url( self::PAGE_SLUG, [ 'unlocked' => 1 ] ) );
		exit;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( mixed $input ): array {
		$raw = is_array( $input ) ? $input : [];

		$clamp = static function ( string $key, int $min, int $max ) use ( $raw ): int {
			$default = (int) self::DEFAULTS[ $key ];
			$val     = isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ? (int) $raw[ $key ] : $default;
			return max( $min, min( $max, $val ) );
		};

		$allowlist_raw   = isset( $raw['allowlist'] ) && is_string( $raw['allowlist'] ) ? $raw['allowlist'] : '';
		$allowlist_lines = preg_split( '/\r\n|\r|\n/', $allowlist_raw );
		$clean_allowlist = [];
		if ( is_array( $allowlist_lines ) ) {
			foreach ( $allowlist_lines as $line ) {
				$entry = trim( $line );
				if ( '' !== $entry && Request::is_valid_range( $entry ) ) {
					$clean_allowlist[] = $entry;
				}
			}
		}

		$mode = isset( $raw['twofa_mode'] ) && is_string( $raw['twofa_mode'] ) ? $raw['twofa_mode'] : 'auto';
		if ( ! in_array( $mode, [ 'auto', 'on', 'off' ], true ) ) {
			$mode = 'auto';
		}

		$valid_roles = array_keys( wp_roles()->get_names() );
		$roles_input = isset( $raw['twofa_roles'] ) && is_array( $raw['twofa_roles'] ) ? $raw['twofa_roles'] : [];
		$clean_roles = [];
		foreach ( $roles_input as $role ) {
			if ( is_string( $role ) && in_array( $role, $valid_roles, true ) ) {
				$clean_roles[] = $role;
			}
		}
		$clean_roles = array_values( array_unique( $clean_roles ) );

		$sanitized = [
			'max_failures'            => $clamp( 'max_failures', 2, 50 ),
			'window_minutes'          => $clamp( 'window_minutes', 1, 1440 ),
			'lockout_minutes'         => $clamp( 'lockout_minutes', 1, 1440 ),
			'max_lockouts_24h'        => $clamp( 'max_lockouts_24h', 1, 20 ),
			'long_lockout_hours'      => $clamp( 'long_lockout_hours', 1, 168 ),
			'account_alert_threshold' => $clamp( 'account_alert_threshold', 5, 500 ),
			'lostpassword_limit'      => $clamp( 'lostpassword_limit', 1, 20 ),
			'allowlist'               => implode( "\n", array_values( array_unique( $clean_allowlist ) ) ),
			'twofa_mode'              => $mode,
			'twofa_roles'             => $clean_roles,
		];

		do_action(
			'nova_core_log',
			'settings_saved',
			[
				'option'  => self::OPTION_NAME,
				'user_id' => get_current_user_id(),
			],
			'info'
		);

		return $sanitized;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function get_settings(): array {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}

		$stored = get_option( self::OPTION_NAME, [] );
		if ( ! is_array( $stored ) ) {
			self::$settings_cache = self::DEFAULTS;
			return self::$settings_cache;
		}

		self::$settings_cache = array_merge( self::DEFAULTS, $stored );

		return self::$settings_cache;
	}

	public function clear_settings_cache(): void {
		self::$settings_cache      = null;
		$this->twofa_enforce_cache = [];
	}

	public function clear_user_twofa_cache( mixed $user_id ): void {
		if ( is_numeric( $user_id ) ) {
			unset( $this->twofa_enforce_cache[ (int) $user_id ] );
		}
	}

	public function clear_user_twofa_cache_from_meta( mixed $meta_id, mixed $user_id ): void {
		$this->clear_user_twofa_cache( $user_id );
	}

	private function render_lockouts_table(): void {
		$lockouts = $this->get_active_lockouts();

		echo '<h2>' . esc_html__( 'Active IP Lockouts', 'nova-core' ) . '</h2>';
		if ( [] === $lockouts ) {
			echo '<p>' . esc_html__( 'No IP addresses are currently locked out.', 'nova-core' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'IP Hash', 'nova-core' ) . '</th>';
		echo '<th>' . esc_html__( 'Locked Until', 'nova-core' ) . '</th>';
		echo '<th>' . esc_html__( 'Lockout Count (24h)', 'nova-core' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', 'nova-core' ) . '</th>';
		echo '</tr></thead><tbody>';

		$now = time();
		foreach ( $lockouts as $item ) {
			$hash      = (string) $item['hash'];
			$until     = (int) $item['until'];
			$count     = (int) $item['count'];
			$remaining = max( 1, (int) ceil( ( $until - $now ) / MINUTE_IN_SECONDS ) );

			echo '<tr>';
			echo '<td><code>' . esc_html( $hash ) . '</code></td>';
			echo '<td>' . esc_html( (string) wp_date( 'Y-m-d H:i:s', $until ) ) . ' (' . esc_html(
				sprintf(
					/* translators: %d: minutes remaining */
					__( '%d min left', 'nova-core' ),
					$remaining
				)
			) . ')</td>';
			echo '<td>' . esc_html( (string) $count ) . '</td>';
			echo '<td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
			echo '<input type="hidden" name="action" value="nova_lg_unlock" />';
			echo '<input type="hidden" name="ip_hash" value="' . esc_attr( $hash ) . '" />';
			wp_nonce_field( 'nova_lg_unlock_' . $hash );
			echo '<button type="submit" class="button button-small">' . esc_html__( 'Unlock', 'nova-core' ) . '</button>';
			echo '</form>';
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	private function render_csp_reports_table(): void {
		$reports = class_exists( Csp::class ) ? array_slice( Csp::recent_reports(), 0, 20 ) : [];

		echo '<h2>' . esc_html__( 'Recent CSP Reports (Last 20)', 'nova-core' ) . '</h2>';
		if ( [] === $reports ) {
			echo '<p>' . esc_html__( 'No CSP violation reports recorded.', 'nova-core' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Time', 'nova-core' ) . '</th>';
		echo '<th>' . esc_html__( 'Directive', 'nova-core' ) . '</th>';
		echo '<th>' . esc_html__( 'Blocked URI', 'nova-core' ) . '</th>';
		echo '<th>' . esc_html__( 'Page', 'nova-core' ) . '</th>';
		echo '<th>' . esc_html__( 'Sample', 'nova-core' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $reports as $report ) {
			$time      = isset( $report['time'] ) ? (string) wp_date( 'Y-m-d H:i:s', (int) $report['time'] ) : '';
			$directive = isset( $report['directive'] ) ? (string) $report['directive'] : '';
			$blocked   = isset( $report['blocked'] ) ? (string) $report['blocked'] : '';
			$page      = isset( $report['page'] ) ? (string) $report['page'] : '';
			$sample    = isset( $report['sample'] ) ? (string) $report['sample'] : '';

			echo '<tr>';
			echo '<td>' . esc_html( $time ) . '</td>';
			echo '<td><code>' . esc_html( $directive ) . '</code></td>';
			echo '<td>' . esc_html( $blocked ) . '</td>';
			echo '<td>' . esc_html( $page ) . '</td>';
			echo '<td><code>' . esc_html( $sample ) . '</code></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function track_account_failures( string $username, array $settings ): void {
		$normalized = strtolower( trim( $username ) );
		if ( '' === $normalized ) {
			return;
		}

		$user_hash = substr( hash_hmac( 'sha256', $normalized, wp_salt( 'nonce' ) ), 0, 32 );
		$count     = RateLimiter::hit( 'lg_acct:' . $user_hash, HOUR_IN_SECONDS );
		if ( PHP_INT_MAX === $count ) {
			return;
		}

		$threshold = (int) $settings['account_alert_threshold'];
		if ( $count < $threshold ) {
			return;
		}

		if ( ! RateLimiter::once( 'lg_acct_alert:' . $user_hash, HOUR_IN_SECONDS ) ) {
			return;
		}

		do_action(
			'nova_core_log',
			'login_attack_account',
			[
				'username_hash' => $user_hash,
				'failures'      => $count,
			],
			'warning'
		);

		$identifier = trim( $username );
		$account    = get_user_by( 'login', $identifier );
		if ( ! $account instanceof \WP_User && str_contains( $identifier, '@' ) ) {
			$account = get_user_by( 'email', $identifier );
		}
		if ( ! $account instanceof \WP_User ) {
			return;
		}

		$admin_email = sanitize_email( (string) get_option( 'admin_email', '' ) );
		if ( '' === $admin_email || ! is_email( $admin_email ) ) {
			return;
		}

		if ( RateLimiter::hit( 'lg_acct_alert_all', HOUR_IN_SECONDS ) > 3 ) {
			return;
		}

		$site_name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$subject   = sprintf( '[%s] Login attack alert', $site_name );
		$body      = sprintf(
			"Nova Security detected %d failed login attempts within 1 hour targeting a single account (hash: %s).\n\n" .
			"Individual attacking IPs are locked automatically; the account itself has NOT been locked to avoid blocking legitimate sign-ins.\n\n" .
			"Review lockouts: %s\n",
			$count,
			$user_hash,
			\Nova\Core\Admin\Menu::url( self::PAGE_SLUG )
		);

		wp_mail( $admin_email, $subject, $body );
	}

	/**
	 * @return list<array{hash: string, until: int, count: int}>
	 */
	public function get_active_lockouts(): array {
		$prefix = 'lg_lock:';
		$rows   = RateLimiter::active( $prefix, 200 );
		$active = [];

		foreach ( $rows as $row ) {
			if ( ! str_starts_with( $row['key'], $prefix ) ) {
				continue;
			}
			$hash = substr( $row['key'], strlen( $prefix ) );
			if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $hash ) ) {
				continue;
			}
			$active[] = [
				'hash'  => $hash,
				'until' => $row['expires'],
				'count' => $row['n'],
			];
		}

		return $active;
	}

	private function is_twofa_enforcement_active(): bool {
		$settings = self::get_settings();
		$mode     = is_string( $settings['twofa_mode'] ) ? $settings['twofa_mode'] : 'auto';
		if ( 'off' === $mode ) {
			return false;
		}
		if ( 'auto' === $mode && 'production' !== wp_get_environment_type() ) {
			return false;
		}

		return true;
	}

	private function is_twofa_plugin_missing_while_enforced(): bool {
		return ! class_exists( 'Two_Factor_Core' ) && $this->is_twofa_enforcement_active();
	}

	private function log_twofa_plugin_missing_once(): void {
		if ( ! RateLimiter::once( 'lg_2fa_missing', DAY_IN_SECONDS ) ) {
			return;
		}

		do_action(
			'nova_core_log',
			'twofa_plugin_missing',
			[
				'system'  => true,
				'summary' => '2FA enforcement is active, but the Two Factor plugin is inactive.',
			],
			'critical'
		);
	}

	private function should_enforce_two_factor( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return false;
		}

		return $this->should_enforce_two_factor_for_user( $user );
	}

	/**
	 * Recursion-safe check: inspects $user->roles directly without calling user_can() or current_user_can().
	 */
	private function should_enforce_two_factor_for_user( \WP_User $user ): bool {
		if ( $user->ID <= 0 ) {
			return false;
		}

		$can_cache = did_action( 'plugins_loaded' ) > 0;
		if ( $can_cache && array_key_exists( $user->ID, $this->twofa_enforce_cache ) ) {
			return $this->twofa_enforce_cache[ $user->ID ];
		}

		$enforce = $this->compute_two_factor_enforcement_for_user( $user );
		if ( $can_cache ) {
			$this->twofa_enforce_cache[ $user->ID ] = $enforce;
		}

		return $enforce;
	}

	private function compute_two_factor_enforcement_for_user( \WP_User $user ): bool {
		if (
			( defined( 'WP_CLI' ) && WP_CLI )
			|| wp_doing_cron()
			|| ! $this->is_twofa_enforcement_active()
		) {
			return false;
		}

		if ( ! class_exists( 'Two_Factor_Core' ) ) {
			if ( did_action( 'plugins_loaded' ) > 0 ) {
				$this->log_twofa_plugin_missing_once();
			}
			return false;
		}

		$settings       = self::get_settings();
		$required_roles = is_array( $settings['twofa_roles'] ) ? $settings['twofa_roles'] : self::DEFAULTS['twofa_roles'];
		if ( [] === $required_roles ) {
			return false;
		}

		if ( [] === array_intersect( (array) $user->roles, $required_roles ) ) {
			return false;
		}

		return ! \Two_Factor_Core::is_user_using_two_factor( $user->ID );
	}

	private function log_twofa_enforced_once( int $user_id ): void {
		$token     = function_exists( 'wp_get_session_token' ) ? wp_get_session_token() : '';
		$sess_hash = substr( hash_hmac( 'sha256', '' !== $token ? $token : (string) $user_id, wp_salt( 'nonce' ) ), 0, 24 );

		if ( ! RateLimiter::once( 'lg_2fa_log:' . $user_id . ':' . $sess_hash, DAY_IN_SECONDS ) ) {
			return;
		}

		$user  = get_userdata( $user_id );
		$roles = $user instanceof \WP_User ? array_values( (array) $user->roles ) : [];

		do_action(
			'nova_core_log',
			'twofa_enforced',
			[
				'user_id' => $user_id,
				'role'    => isset( $roles[0] ) && is_string( $roles[0] ) ? $roles[0] : 'none',
			],
			'warning'
		);
	}

	private function is_allowlisted( string $ip ): bool {
		$settings = self::get_settings();
		$raw      = is_string( $settings['allowlist'] ) ? $settings['allowlist'] : '';
		if ( '' === trim( $raw ) ) {
			return false;
		}

		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		if ( ! is_array( $lines ) ) {
			return false;
		}

		foreach ( $lines as $line ) {
			$range = trim( $line );
			if ( '' !== $range && Request::ip_in_range( $ip, $range ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_login_request(): bool {
		global $pagenow;
		if ( 'wp-login.php' === $pagenow ) {
			return true;
		}

		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? (string) $_SERVER['SCRIPT_NAME'] : '';
		return str_ends_with( $script, '/wp-login.php' );
	}

	private function lockout_message( int $minutes ): string {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		if ( str_starts_with( strtolower( $locale ), 'th' ) ) {
			return sprintf(
				'พยายามทำรายการมากเกินไป กรุณาลองใหม่อีกครั้งในอีก %d นาที',
				$minutes
			);
		}

		if ( 1 === $minutes ) {
			return 'Too many attempts. Please try again in 1 minute.';
		}

		return sprintf(
			'Too many attempts. Please try again in %d minutes.',
			$minutes
		);
	}
}
