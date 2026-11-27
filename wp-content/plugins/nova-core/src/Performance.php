<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Performance {
	private const JQUERY = [ 'jquery', 'jquery-core', 'jquery-migrate' ];
	private const POLYLANG_ASSETS = [ 'pll-switcher', 'pll_switcher', 'pll-cookie', 'pll_cookie', 'pll-language-switcher', 'polylang-language-switcher' ];

	/** @var array<string, true> */
	private array $warned = [];

	public function register(): void {
		add_filter( 'wpcf7_load_css', '__return_false' );
		add_filter( 'wpcf7_load_js', '__return_false' );
		add_action( 'init', [ $this, 'clean_head' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_contact_scripts' ], 20 );
		add_action( 'wp_enqueue_scripts', [ $this, 'dequeue_assets' ], PHP_INT_MAX );
		add_action( 'wp_print_styles', [ $this, 'dequeue_assets' ], PHP_INT_MAX );
		add_action( 'wp_print_footer_scripts', [ $this, 'dequeue_assets' ], 0 );
		add_filter( 'styles_inline_size_limit', [ $this, 'inline_size_limit' ] );
		add_filter( 'script_loader_src', [ $this, 'version_plugin_asset' ] );
		add_filter( 'style_loader_src', [ $this, 'version_plugin_asset' ] );
		add_filter( 'wp_speculation_rules_configuration', [ $this, 'speculation_configuration' ] );
		add_filter( 'wp_speculation_rules_href_exclude_paths', [ $this, 'speculation_exclusions' ] );
	}

	public function clean_head(): void {
		if ( is_admin() ) {
			return;
		}

		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		remove_action( 'wp_head', 'wp_oembed_add_host_js' );
		remove_action( 'wp_head', 'rsd_link' );
		remove_action( 'wp_head', 'wlwmanifest_link' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
		remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
		remove_action( 'wp_head', 'adjacent_posts_rel_link_wp_head', 10 );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_script' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_scripts' );
		remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		remove_action( 'template_redirect', 'rest_output_link_header', 11 );
	}

	public function enqueue_contact_scripts(): void {
		if ( ! is_singular() || ! function_exists( 'wpcf7_enqueue_scripts' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( $post instanceof \WP_Post && ( has_shortcode( $post->post_content, 'contact-form-7' ) || has_shortcode( $post->post_content, 'nova_contact' ) ) ) {
			wpcf7_enqueue_scripts();
		}
	}

	public function dequeue_assets(): void {
		if ( is_admin() ) {
			return;
		}
		foreach ( [ wp_styles(), wp_scripts() ] as $assets ) {
			foreach ( $assets->queue as $handle ) {
				$src = $assets->registered[$handle]->src ?? '';
				if ( in_array( $handle, self::POLYLANG_ASSETS, true )
					|| ( is_string( $src ) && preg_match( '~/(?:polylang|polylang-pro)/[^?]*(?:switcher|cookie)[^?]*\.(?:js|css)(?:\?|$)~i', $src ) ) ) {
					$assets->dequeue( $handle );
				}
			}
		}
		foreach ( [ 'wp-embed', 'wp-emoji', 'wp-emoji-loader', 'wp-emoji-release', 'wp-emoji-settings' ] as $handle ) {
			wp_dequeue_script( $handle );
			wp_dequeue_script_module( $handle );
		}
		foreach ( self::POLYLANG_ASSETS as $handle ) {
			wp_dequeue_script_module( $handle );
		}
		wp_dequeue_style( 'wp-emoji-styles' );

		if ( ! is_user_logged_in() ) {
			$this->dequeue_jquery( wp_scripts() );
		}
	}

	private function dequeue_jquery( \WP_Scripts $scripts ): void {
		foreach ( self::JQUERY as $handle ) {
			// A dependent script can still load the registered dependency when it needs it.
			wp_dequeue_script( $handle );
		}
		$dependencies = [];
		$warnings = [];
		foreach ( $scripts->queue as $handle ) {
			if ( ! isset( $this->warned[$handle] ) && $this->uses_jquery( $handle, $scripts, $dependencies ) ) {
				$warnings[] = $handle;
				$this->warned[$handle] = true;
			}
		}
		if ( [] !== $warnings ) {
			do_action( 'nova_core_log', 'jquery_frontend_dependency', [ 'handles' => $warnings ], 'warning' );
		}
	}

	/** @param array<string, bool> $dependencies */
	private function uses_jquery( string $handle, \WP_Scripts $scripts, array &$dependencies ): bool {
		if ( in_array( $handle, self::JQUERY, true ) ) {
			return true;
		}
		if ( isset( $dependencies[$handle] ) ) {
			return $dependencies[$handle];
		}
		$dependencies[$handle] = false;
		foreach ( $scripts->registered[$handle]->deps ?? [] as $dependency ) {
			if ( $this->uses_jquery( $dependency, $scripts, $dependencies ) ) {
				return $dependencies[$handle] = true;
			}
		}
		return false;
	}

	public function inline_size_limit( int $limit ): int {
		return is_admin() ? $limit : 50000;
	}

	public function version_plugin_asset( string $src ): string {
		static $base;
		$base ??= (string) wp_parse_url( plugins_url( 'assets/', NOVA_CORE_FILE ), PHP_URL_PATH );
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		if ( '' === $base || ! str_starts_with( $path, $base ) ) {
			return $src;
		}
		$relative = substr( $path, strlen( $base ) );
		if ( ! preg_match( '~\A(?:[a-z0-9_-]+/)*[a-z0-9_.-]+\.(?:css|js)\z~i', $relative ) ) {
			return $src;
		}
		$file = NOVA_CORE_DIR . '/assets/' . $relative;
		$mtime = is_file( $file ) ? filemtime( $file ) : false;
		return false !== $mtime ? add_query_arg( 'ver', (string) $mtime, $src ) : $src;
	}

	public function speculation_configuration( ?array $configuration ): ?array {
		return null === $configuration ? null : array_replace( $configuration, [ 'mode' => 'prerender', 'eagerness' => 'conservative' ] );
	}

	public function speculation_exclusions( array $paths ): array {
		// Core also excludes nofollow links and .no-prerender elements for this mode.
		return array_values( array_unique( array_merge( $paths, [ '/wp-admin/*', '/wp-login.php' ] ) ) );
	}
}
