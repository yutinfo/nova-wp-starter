<?php
declare(strict_types=1);

namespace Nova\Core\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One top-level "Nova" menu for every nova-core screen, with names and order defined in one place.
 *
 *   Nova
 *   ├─ Overview          (admin.php?page=nova)
 *   ├─ Company info      (nova-settings)
 *   ├─ Speed & cache     (nova-performance)
 *   ├─ SEO               (nova-seo)
 *   ├─ Security          (nova-security)
 *   ├─ Backups           (nova-backups)
 *   ├─ Cookies & PDPA    (nova-privacy)
 *   └─ Activity log      (nova-activity)
 *
 * Modules register their screen with Menu::add_page() and link to it with Menu::url().
 * Old locations (options-general.php / tools.php ?page=nova-*) redirect here.
 */
final class Menu {
	public const PARENT     = 'nova';
	public const CAPABILITY = 'manage_options';

	/** @var array<string, int> slug => position under the Nova menu */
	private const ORDER = [
		'nova-settings'    => 1,
		'nova-performance' => 2,
		'nova-seo'         => 3,
		'nova-security'    => 4,
		'nova-backups'     => 5,
		'nova-privacy'     => 6,
		'nova-activity'    => 7,
	];

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_parent' ], 9 );
		// Fires just before WordPress denies an unknown screen — the old URLs end up here.
		add_action( 'admin_page_access_denied', [ $this, 'redirect_legacy_urls' ] );
	}

	/**
	 * Menu labels (also used as page titles and screen headings).
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return [
			self::PARENT       => __( 'Overview', 'nova-core' ),
			'nova-settings'    => __( 'Company info', 'nova-core' ),
			'nova-performance' => __( 'Speed & cache', 'nova-core' ),
			'nova-seo'         => __( 'SEO', 'nova-core' ),
			'nova-security'    => __( 'Security', 'nova-core' ),
			'nova-backups'     => __( 'Backups', 'nova-core' ),
			'nova-privacy'     => __( 'Cookies & PDPA', 'nova-core' ),
			'nova-activity'    => __( 'Activity log', 'nova-core' ),
		];
	}

	public static function label( string $slug ): string {
		return self::labels()[ $slug ] ?? $slug;
	}

	public function add_parent(): void {
		add_menu_page(
			__( 'Nova', 'nova-core' ),
			__( 'Nova', 'nova-core' ),
			self::CAPABILITY,
			self::PARENT,
			[ Overview::class, 'render' ],
			self::icon(),
			3
		);

		// First submenu item replaces the duplicate "Nova" entry WordPress adds automatically.
		add_submenu_page(
			self::PARENT,
			self::label( self::PARENT ),
			self::label( self::PARENT ),
			self::CAPABILITY,
			self::PARENT,
			[ Overview::class, 'render' ],
			0
		);
	}

	/**
	 * Register a module screen under the Nova menu. Use instead of add_options_page().
	 *
	 * @return string|false The hook suffix, or false if the user lacks the capability.
	 */
	public static function add_page( string $slug, callable $callback ): string|false {
		return add_submenu_page(
			self::PARENT,
			self::label( $slug ),
			self::label( $slug ),
			self::CAPABILITY,
			$slug,
			$callback,
			self::ORDER[ $slug ] ?? null
		);
	}

	/**
	 * Admin URL of a Nova screen.
	 *
	 * @param array<string, string|int> $args Extra query arguments.
	 */
	public static function url( string $slug, array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => $slug ], $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * options-general.php?page=nova-seo (old bookmark) -> admin.php?page=nova-seo, keeping other args.
	 */
	public function redirect_legacy_urls(): void {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! in_array( $pagenow, [ 'options-general.php', 'tools.php' ], true )
			|| ( ! isset( self::ORDER[ $page ] ) && self::PARENT !== $page )
			|| ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
		wp_safe_redirect( add_query_arg( urlencode_deep( (array) $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Four-point "nova" star; WordPress recolours it to match the admin colour scheme.
	 */
	private static function icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 1.5l2.1 6.4 6.4 2.1-6.4 2.1-2.1 6.4-2.1-6.4L1.5 10l6.4-2.1z"/></svg>';

		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
