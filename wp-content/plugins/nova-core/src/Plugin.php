<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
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

		( new PostTypes() )->register();
		( new Meta() )->register();
		( new Bindings() )->register();
		( new Settings() )->register();
		( new Shortcodes() )->register();
		( new Polylang() )->register();
		( new Hardening() )->register();
		( new Mail() )->register();
	}

	public function load_textdomain(): void {
		load_plugin_textdomain(
			'nova-core',
			false,
			dirname( plugin_basename( NOVA_CORE_FILE ) ) . '/languages'
		);
	}
}
