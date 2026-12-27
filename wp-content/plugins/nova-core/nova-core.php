<?php
/**
 * Plugin Name: Nova Core
 * Description: Core functionality for Nova Studio website: custom post types, post meta, block bindings, company settings, shortcodes, Polylang integration, hardening, and SMTP.
 * Version: 1.0.0
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Author: Nova Studio
 * Text Domain: nova-core
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'NOVA_CORE_VERSION', '1.0.0' );
define( 'NOVA_CORE_FILE', __FILE__ );
define( 'NOVA_CORE_DIR', __DIR__ );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Nova\\Core\\';
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$file     = NOVA_CORE_DIR . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook(
	__FILE__,
	static function (): void {
		\Nova\Core\PostTypes::activate();
		// Rate-limit table (it is also created on first use if it is ever missing).
		\Nova\Core\Support\RateLimiter::install();
		// Create module tables up front (modules also self-heal on admin_init / rest_api_init).
		if ( class_exists( \Nova\Core\Consent::class ) ) {
			( new \Nova\Core\Consent() )->maybe_install();
		}
		if ( class_exists( \Nova\Core\ActivityLog\Store::class ) ) {
			\Nova\Core\ActivityLog\Store::maybe_install();
		}
	}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		flush_rewrite_rules();
	}
);

\Nova\Core\Plugin::instance()->init();
