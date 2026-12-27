<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Module registry. Each module is a final class in src/ with a public register(): void.
 * Modules that do not exist yet are skipped, so features can land independently.
 * Any module can be switched off with: add_filter( 'nova_core_module_<slug>', '__return_false' );
 *
 * Cross-module contract (see docs/DECISIONS.md):
 * - Logging:   do_action( 'nova_core_log', string $event, array $context = [], string $level = 'info' );
 * - Client IP: Support\Request::ip()  (REMOTE_ADDR only, trusted proxies via NOVA_TRUSTED_PROXIES)
 * - CSP:       Csp owns the Content-Security-Policy header; add sources via the 'nova_csp_directives' filter.
 */
final class Plugin {
	/** @var array<string, class-string> slug => class */
	private const MODULES = [
		'admin-menu'   => Admin\Menu::class,
		'admin-skin'   => Admin\Skin::class,
		'post-types'   => PostTypes::class,
		'meta'         => Meta::class,
		'bindings'     => Bindings::class,
		'settings'     => Settings::class,
		'shortcodes'   => Shortcodes::class,
		'polylang'     => Polylang::class,
		'hardening'    => Hardening::class,
		'mail'         => Mail::class,
		'csp'          => Csp::class,
		'page-cache'   => PageCache::class,
		'performance'  => Performance::class,
		'images'       => Images::class,
		'seo'          => Seo::class,
		'login-guard'  => LoginGuard::class,
		'form-shield'  => FormShield::class,
		'consent'      => Consent::class,
		'activity-log' => ActivityLog::class,
		'backups'      => Backups::class,
	];

	private static ?self $instance = null;
	private bool $initialized      = false;

	private function __construct() {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function init(): void {
		if ( $this->initialized ) {
			return;
		}

		$this->initialized = true;

		add_action( 'init', [ $this, 'load_textdomain' ], 1 );
		add_action( 'init', [ $this, 'schedule_limits_purge' ] );
		add_action( Support\RateLimiter::PURGE_HOOK, [ Support\RateLimiter::class, 'purge' ] );

		foreach ( self::MODULES as $slug => $class ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}
			if ( ! (bool) apply_filters( "nova_core_module_{$slug}", true ) ) {
				continue;
			}

			$module = new $class();
			if ( method_exists( $module, 'register' ) ) {
				$module->register();
			}
		}
	}

	/**
	 * Ended rate-limit entries are harmless (they are ignored when read) but should not pile up.
	 */
	public function schedule_limits_purge(): void {
		if ( ! wp_next_scheduled( Support\RateLimiter::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Support\RateLimiter::PURGE_HOOK );
		}
	}

	public function load_textdomain(): void {
		load_plugin_textdomain(
			'nova-core',
			false,
			dirname( plugin_basename( NOVA_CORE_FILE ) ) . '/languages'
		);
	}
}
