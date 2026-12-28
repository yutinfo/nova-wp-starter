<?php
declare(strict_types=1);

namespace Nova\Core\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Nova colour scheme and the site's shared admin branding.
 */
final class Skin {
	private const SCHEME = 'nova';
	private const WIDGET = 'nova_overview';

	public function register(): void {
		add_action( 'admin_init', [ $this, 'register_scheme' ], 1 );
		add_filter( 'insert_user_meta', [ $this, 'default_scheme' ], 10, 4 );
		add_filter( 'admin_body_class', [ $this, 'body_classes' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin' ] );
		add_action( 'login_enqueue_scripts', [ $this, 'enqueue_login' ] );
		add_filter( 'login_headerurl', [ $this, 'login_url' ] );
		add_filter( 'login_headertext', [ $this, 'site_name' ] );
		add_action( 'wp_dashboard_setup', [ $this, 'setup_dashboard' ], 100 );
		add_action( 'admin_bar_menu', [ $this, 'add_environment_badge' ], 31 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_badge' ] );
		add_filter( 'admin_footer_text', [ $this, 'footer_text' ] );
	}

	public function register_scheme(): void {
		$file = 'assets/admin/scheme.css';

		wp_admin_css_color(
			self::SCHEME,
			__( 'Nova', 'nova-core' ),
			// Core can append its own ver argument when resolving the colours handle.
			add_query_arg( 'nova-ver', (string) filemtime( NOVA_CORE_DIR . '/' . $file ), plugins_url( $file, NOVA_CORE_FILE ) ),
			[ '#0A1024', '#060A18', '#2F5BFF', '#FFB224' ],
			[ 'base' => '#A9B4D0', 'focus' => '#FFFFFF', 'current' => '#FFFFFF' ]
		);
	}

	/**
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $userdata
	 * @return array<string, mixed>
	 */
	public function default_scheme( array $meta, \WP_User $user, bool $update, array $userdata ): array {
		if ( ! $update && empty( $userdata['admin_color'] ) ) {
			$meta['admin_color'] = self::SCHEME;
		}

		return $meta;
	}

	public function body_classes( string $classes ): string {
		global $hook_suffix;

		if ( self::uses_nova_scheme() ) {
			$classes .= ' nova-skin';
		}
		if ( self::is_nova_screen( (string) $hook_suffix ) ) {
			$classes .= ' nova-admin-screen';
		}

		return $classes;
	}

	public function enqueue_admin( string $hook_suffix ): void {
		if ( self::uses_nova_scheme() ) {
			self::enqueue_style( 'nova-admin-skin', 'skin.css', [ 'colors' ] );
			if ( 'nova' === get_template() ) {
				self::add_admin_fonts();
			}
		}

		if ( self::is_nova_screen( $hook_suffix ) || 'dashboard' === get_current_screen()?->base ) {
			self::enqueue_style( 'nova-admin-screens', 'screens.css', [ 'colors' ] );
		}

		$this->enqueue_badge();
	}

	private static function uses_nova_scheme(): bool {
		return self::SCHEME === get_user_option( 'admin_color' );
	}

	private static function is_nova_screen( string $hook_suffix ): bool {
		global $plugin_page;

		return is_string( $plugin_page )
			&& isset( Menu::labels()[ $plugin_page ] )
			&& get_plugin_page_hookname( $plugin_page, Menu::PARENT ) === $hook_suffix;
	}

	/** @param list<string> $dependencies */
	private static function enqueue_style( string $handle, string $name, array $dependencies ): void {
		$file = 'assets/admin/' . $name;
		wp_enqueue_style( $handle, plugins_url( $file, NOVA_CORE_FILE ), $dependencies, (string) filemtime( NOVA_CORE_DIR . '/' . $file ) );
	}

	private static function add_admin_fonts(): void {
		// The Thai and Latin files use the same Unicode ranges as theme.json.
		$ranges = [
			'thai'  => 'U+0E01-0E5B, U+200C-200D, U+25CC',
			'latin' => 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+2074, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD',
		];
		$path = get_template_directory() . '/assets/fonts/';
		$url  = get_template_directory_uri() . '/assets/fonts/';
		$css  = 'body.nova-skin { --nova-ui-font: "IBM Plex Sans Thai"; }' . "\n";

		foreach ( [ 400, 600 ] as $weight ) {
			foreach ( $ranges as $subset => $range ) {
				$file = "ibm-plex-sans-thai-{$subset}-{$weight}-normal.woff2";
				if ( ! is_file( $path . $file ) ) {
					continue;
				}

				$src  = self::css_url( add_query_arg( 'ver', (string) filemtime( $path . $file ), $url . $file ) );
				$css .= sprintf(
					"@font-face { font-family: \"IBM Plex Sans Thai\"; font-style: normal; font-weight: %d; font-display: swap; src: url('%s') format('woff2'); unicode-range: %s; }\n",
					$weight,
					$src,
					$range
				);
			}
		}

		wp_add_inline_style( 'nova-admin-skin', $css );
	}

	/** Escape for a single-quoted CSS URL in an inline stylesheet. */
	private static function css_url( string $url ): string {
		return str_replace( [ '\\', "'" ], [ '%5C', '%27' ], esc_url_raw( $url, [ 'http', 'https' ] ) );
	}

	public function enqueue_login(): void {
		self::enqueue_style( 'nova-admin-login', 'login.css', [ 'login' ] );

		$icon = self::css_url( get_site_icon_url( 168 ) );
		if ( '' !== $icon ) {
			wp_add_inline_style(
				'nova-admin-login',
				"body.login { --nova-login-icon: url('{$icon}') / ''; --nova-login-wordmark-size: 0; }"
			);
		}
	}

	public function login_url(): string {
		return home_url( '/' );
	}

	public function site_name(): string {
		return get_bloginfo( 'name' );
	}

	public function setup_dashboard(): void {
		global $wp_meta_boxes;

		remove_meta_box( 'dashboard_primary', 'dashboard', 'side' );
		remove_meta_box( 'dashboard_rediscache', 'dashboard', 'normal' );
		remove_action( 'welcome_panel', 'wp_welcome_panel' );

		wp_add_dashboard_widget( self::WIDGET, __( 'Nova', 'nova-core' ), [ $this, 'render_dashboard' ], null, null, 'normal', 'high' );

		// Core can also register high-priority widgets, such as Site Health.
		$widgets = $wp_meta_boxes['dashboard']['normal']['high'] ?? null;
		if ( is_array( $widgets ) && isset( $widgets[ self::WIDGET ] ) ) {
			$wp_meta_boxes['dashboard']['normal']['high'] = [ self::WIDGET => $widgets[ self::WIDGET ] ] + $widgets;
		}
	}

	public function render_dashboard(): void {
		$actions = [];
		$types   = [
			'post'         => __( 'New post', 'nova-core' ),
			'page'         => __( 'New page', 'nova-core' ),
			'nova_project' => __( 'New project', 'nova-core' ),
			'nova_service' => __( 'New service', 'nova-core' ),
		];

		foreach ( $types as $slug => $label ) {
			$type = post_type_exists( $slug ) ? get_post_type_object( $slug ) : null;
			if ( $type && current_user_can( $type->cap->create_posts ) ) {
				$url       = admin_url( 'post-new.php' );
				$actions[] = [ $label, 'post' === $slug ? $url : add_query_arg( 'post_type', $slug, $url ) ];
			}
		}

		if ( current_user_can( 'upload_files' ) ) {
			$actions[] = [ __( 'Media library', 'nova-core' ), admin_url( 'upload.php' ) ];
		}
		if ( current_user_can( Menu::CAPABILITY ) ) {
			$actions[] = [ __( 'Company info', 'nova-core' ), Menu::url( 'nova-settings' ) ];
		}
		if ( current_user_can( 'read' ) ) {
			$actions[] = [ __( 'View site', 'nova-core' ), home_url( '/' ) ];
		}

		echo '<div class="nova-dashboard"><h3>' . esc_html__( 'Quick actions', 'nova-core' ) . '</h3><ul class="nova-dashboard__actions">';
		foreach ( $actions as [ $label, $url ] ) {
			echo '<li><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul>';
		Overview::render_dashboard_status();
		echo '</div>';
	}

	private static function badge_environment(): string {
		$environment = wp_get_environment_type();

		return 'production' !== $environment && current_user_can( 'edit_posts' ) ? $environment : '';
	}

	public function add_environment_badge( \WP_Admin_Bar $bar ): void {
		$environment = self::badge_environment();
		if ( '' === $environment ) {
			return;
		}

		[ $label, $type ] = match ( $environment ) {
			'local'       => [ _x( 'LOCAL', 'admin toolbar environment', 'nova-core' ), _x( 'local', 'environment type in a sentence', 'nova-core' ) ],
			'development' => [ _x( 'DEVELOPMENT', 'admin toolbar environment', 'nova-core' ), _x( 'development', 'environment type in a sentence', 'nova-core' ) ],
			'staging'     => [ _x( 'STAGING', 'admin toolbar environment', 'nova-core' ), _x( 'staging', 'environment type in a sentence', 'nova-core' ) ],
		};
		/* translators: %s: environment type, e.g. "staging". */
		$title = sprintf( __( 'This is the %s site, not the live one.', 'nova-core' ), $type );

		// Core adds site-name at priority 30. Keep the badge in the same group.
		$bar->add_node(
			[
				'id'     => 'nova-environment',
				'parent' => $bar->get_node( 'site-name' )->parent ?? false,
				'title'  => '<span class="nova-environment-badge">' . esc_html( $label ) . '</span>',
				'meta'   => [
					'class' => 'nova-environment--' . $environment,
					'title' => $title, // WP_Admin_Bar escapes the attribute when rendering it.
				],
			]
		);
	}

	public function enqueue_badge(): void {
		if ( ! is_admin_bar_showing() || '' === self::badge_environment() ) {
			return;
		}

		wp_add_inline_style(
			'admin-bar',
			// Wide screens only: on a phone the toolbar has no room and its last item would wrap.
			'@media (min-width: 783px) { #wpadminbar #wp-admin-bar-nova-environment { display: block; } }'
			. '#wpadminbar #wp-admin-bar-nova-environment .nova-environment-badge { background: #0A1024; color: #9DB6FF; border-radius: 4px; padding: 2px 5px; font-size: 10px; font-weight: 600; white-space: nowrap; }'
			. '#wpadminbar #wp-admin-bar-nova-environment.nova-environment--staging .nova-environment-badge { background: #FFB224; color: #0A1024; }'
		);
	}

	public function footer_text(): string {
		$brand = esc_html__( 'Nova', 'nova-core' );
		if ( current_user_can( Menu::CAPABILITY ) ) {
			$brand = '<a href="' . esc_url( Menu::url( Menu::PARENT ) ) . '">' . $brand . '</a>';
		}

		/* translators: 1: Nova brand name, 2: site name. */
		return sprintf( esc_html__( '%1$s · %2$s', 'nova-core' ), $brand, esc_html( $this->site_name() ) );
	}
}
