<?php
declare(strict_types=1);

namespace Nova\Core\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {
	private const OPTION = 'nova_seo';
	private const SLUG = 'nova-seo';
	private const SEPARATORS = [ '|', '–', '·' ];
	private const DEFAULTS = [
		'default_image' => 0,
		'separator' => '|',
		'json_ld' => true,
		'organization_logo' => 0,
	];
	public const META = [
		'_nova_seo_title'       => [ 'type' => 'string', 'default' => '' ],
		'_nova_seo_description' => [ 'type' => 'string', 'default' => '' ],
		'_nova_seo_noindex'     => [ 'type' => 'boolean', 'default' => false ],
		'_nova_seo_canonical'   => [ 'type' => 'string', 'default' => '' ],
		'_nova_seo_og_image'    => [ 'type' => 'integer', 'default' => 0 ],
	];

	public function register_meta(): void {
		foreach ( get_post_types( [ 'public' => true ] ) as $type ) {
			if ( use_block_editor_for_post_type( $type ) ) {
				add_post_type_support( $type, 'custom-fields' );
			}
			foreach ( self::META as $key => $definition ) {
				register_post_meta(
					$type,
					$key,
					$definition + [
						'single' => true,
						'show_in_rest' => true,
						'sanitize_callback' => static fn( mixed $value ): string|bool|int => self::sanitize_meta( $key, $value ),
						'auth_callback' => static fn( bool $allowed, string $meta_key, int $post_id ): bool => current_user_can( 'edit_post', $post_id ),
					]
				);
			}
		}
	}

	public static function sanitize_meta( string $key, mixed $value ): string|bool|int {
		return match ( $key ) {
			'_nova_seo_title', '_nova_seo_description' => is_string( $value ) ? sanitize_text_field( $value ) : '',
			'_nova_seo_noindex' => is_scalar( $value ) && rest_sanitize_boolean( $value ),
			'_nova_seo_canonical' => Page::http_url( $value ),
			'_nova_seo_og_image' => self::image_id( $value ),
			default => '',
		};
	}

	private static function image_id( mixed $value ): int {
		$id = is_int( $value ) || is_string( $value )
			? filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] )
			: false;
		return $id && wp_attachment_is_image( $id ) ? $id : 0;
	}

	/** @return array{default_image: int, separator: string, json_ld: bool, organization_logo: int} */
	public static function option(): array {
		$stored = get_option( self::OPTION, self::DEFAULTS );
		return self::sanitize_settings( ( is_array( $stored ) ? $stored : [] ) + self::DEFAULTS );
	}

	/** @return array{default_image: int, separator: string, json_ld: bool, organization_logo: int} */
	public static function sanitize_settings( mixed $input ): array {
		$input = is_array( $input ) ? $input : [];
		$separator = $input['separator'] ?? '';
		return [
			'default_image' => self::image_id( $input['default_image'] ?? 0 ),
			'separator' => in_array( $separator, self::SEPARATORS, true ) ? $separator : '|',
			'json_ld' => in_array( $input['json_ld'] ?? false, [ true, 1, '1' ], true ),
			'organization_logo' => self::image_id( $input['organization_logo'] ?? 0 ),
		];
	}

	public function add_menu(): void {
		\Nova\Core\Admin\Menu::add_page( self::SLUG, [ $this, 'render_settings' ] );
	}

	public function register_settings(): void {
		register_setting( self::SLUG, self::OPTION, [
			'type' => 'array',
			'sanitize_callback' => [ self::class, 'sanitize_settings' ],
			'default' => self::DEFAULTS,
		] );
		add_settings_section( 'nova_seo_metadata', '', '__return_empty_string', self::SLUG );
		$labels = [
			'default_image' => __( 'Default Open Graph image', 'nova-core' ),
			'separator' => __( 'Title separator', 'nova-core' ),
			'json_ld' => __( 'Structured data', 'nova-core' ),
			'organization_logo' => __( 'Organization logo override', 'nova-core' ),
		];
		foreach ( $labels as $key => $label ) {
			add_settings_field(
				$key,
				$label,
				[ $this, 'render_field' ],
				self::SLUG,
				'nova_seo_metadata',
				[ 'key' => $key, 'label_for' => self::OPTION . '_' . $key ]
			);
		}
	}

	public function render_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'nova-core' ) );
		}
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::SLUG );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form></div>';
	}

	/** @param array{key: string, label_for: string} $args */
	public function render_field( array $args ): void {
		$key = $args['key'];
		$id = $args['label_for'];
		$name = self::OPTION . '[' . $key . ']';
		$value = self::option()[ $key ];
		if ( 'separator' === $key ) {
			printf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $name ) );
			foreach ( self::SEPARATORS as $separator ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $separator ), selected( $value, $separator, false ), esc_html( $separator ) );
			}
			echo '</select>';
			return;
		}
		if ( 'json_ld' === $key ) {
			printf(
				'<input type="hidden" name="%1$s" value="0" /><input type="checkbox" name="%1$s" id="%2$s" value="1"%3$s /> <label for="%2$s">%4$s</label>',
				esc_attr( $name ),
				esc_attr( $id ),
				checked( $value, true, false ),
				esc_html__( 'Output JSON-LD structured data', 'nova-core' )
			);
			return;
		}
		echo '<div data-nova-seo-media>';
		printf(
			'<input type="number" min="0" step="1" id="%s" name="%s" value="%s" class="small-text" /> ',
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( (string) $value )
		);
		if ( current_user_can( 'upload_files' ) ) {
			echo '<button type="button" class="button" data-nova-seo-select>' . esc_html__( 'Choose image', 'nova-core' ) . '</button> ';
		}
		echo '<button type="button" class="button" data-nova-seo-clear>' . esc_html__( 'Remove image', 'nova-core' ) . '</button>';
		echo '</div>';
	}

	public function enqueue_settings( string $hook ): void {
		if ( 'settings_page_' . self::SLUG !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_media();
		$this->enqueue( [ 'media-editor' ] );
	}

	public function enqueue_editor(): void {
		$screen = get_current_screen();
		$type = $screen && $screen->post_type ? get_post_type_object( $screen->post_type ) : null;
		if ( ! $screen || 'post' !== $screen->base || ! $screen->is_block_editor() || ! $type || ! $type->public ) {
			return;
		}
		$post = get_post();
		$lang = $post && function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $post->ID, 'slug' ) : false;
		$page = new Page( is_string( $lang ) ? $lang : null );
		$front_id = (int) get_option( 'page_on_front' );
		if ( $front_id && is_string( $lang ) && function_exists( 'pll_get_post' ) ) {
			$front_id = (int) pll_get_post( $front_id, $lang ) ?: $front_id;
		}
		$this->enqueue( [ 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-block-editor', 'wp-components', 'wp-core-data', 'wp-data', 'wp-element', 'wp-i18n', 'wp-html-entities' ] );
		$config = wp_json_encode( [
			'siteName' => $page->site_name(),
			'separator' => self::option()['separator'],
			'frontId' => 'page' === get_option( 'show_on_front' ) ? $front_id : 0,
			'homeUrl' => $page->home_url(),
			'tagline' => $page->company( 'tagline' ) ?: Page::plain( get_bloginfo( 'description', 'raw' ) ),
		], JSON_HEX_TAG );
		if ( false !== $config ) {
			wp_add_inline_script( 'nova-seo-panel', 'window.novaSeoEditor = ' . $config . ';', 'before' );
		}
	}

	/** @param list<string> $dependencies */
	private function enqueue( array $dependencies ): void {
		$file = 'assets/seo-panel.js';
		wp_enqueue_script(
			'nova-seo-panel',
			plugins_url( $file, NOVA_CORE_FILE ),
			$dependencies,
			(string) filemtime( NOVA_CORE_DIR . '/' . $file ),
			[ 'in_footer' => true, 'strategy' => 'defer' ]
		);
		wp_set_script_translations( 'nova-seo-panel', 'nova-core' );
	}

	public function purge_option( string $option, mixed $old = null, mixed $new = null ): void {
		if ( in_array( $option, [ self::OPTION, 'blog_public' ], true )
			|| ( str_starts_with( $option, 'theme_mods_' ) && ! self::same_theme_mods( $old, $new ) ) ) {
			do_action( 'nova_page_cache_purge' );
		}
	}

	public function purge_added_option( string $option, mixed $value = null ): void {
		$this->purge_option( $option, [], $value );
	}

	/**
	 * WordPress saves the result of a lookup in the theme mods while it renders a page
	 * (`custom_css_post_id`, in wp_get_custom_css_post()). That write changes no output: purging on it
	 * threw away the first page rendered on a new site, together with every other cached page.
	 */
	private static function same_theme_mods( mixed $old, mixed $new ): bool {
		if ( ! is_array( $old ) || ! is_array( $new ) ) {
			return false;
		}
		unset( $old['custom_css_post_id'], $new['custom_css_post_id'] );
		return $old === $new;
	}

	public function purge_meta( int|array $meta_id, int $post_id, string $key ): void {
		if ( isset( self::META[ $key ] ) || in_array( $key, [ '_thumbnail_id', '_wp_attachment_image_alt' ], true ) ) {
			do_action( 'nova_page_cache_purge' );
		}
	}
}
