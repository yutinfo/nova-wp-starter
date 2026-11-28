<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Polylang {
	/**
	 * Company settings fields registered with Polylang string translations.
	 *
	 * @var list<string>
	 */
	public const TRANSLATABLE_COMPANY_FIELDS = [
		'name',
		'tagline',
		'address',
	];

	public function register(): void {
		add_filter( 'pll_get_post_types', [ $this, 'filter_post_types' ], 10, 2 );
		add_filter( 'pll_get_taxonomies', [ $this, 'filter_taxonomies' ], 10, 2 );
		add_action( 'init', [ $this, 'register_strings' ], 20 );
		add_filter( 'render_block_data', [ $this, 'localize_navigation' ] );
		add_filter( 'block_core_navigation_render_inner_blocks', [ $this, 'refresh_post_link_urls' ] );
	}

	/**
	 * Navigation links that point at a post/page by ID always use its current
	 * permalink, so renamed slugs and language prefixes (/en/) stay correct.
	 * Menus loaded from a wp_navigation post skip `render_block_data`, so this
	 * works on the rendered block list instead.
	 */
	public function refresh_post_link_urls( \WP_Block_List $blocks ): \WP_Block_List {
		foreach ( $blocks as $block ) {
			$this->refresh_link( $block );
		}

		return $blocks;
	}

	private function refresh_link( \WP_Block $block ): void {
		if (
			in_array( $block->name, [ 'core/navigation-link', 'core/navigation-submenu' ], true )
			&& 'post-type' === ( $block->attributes['kind'] ?? '' )
			&& ! empty( $block->attributes['id'] )
		) {
			$url = get_permalink( (int) $block->attributes['id'] );
			if ( is_string( $url ) && '' !== $url ) {
				$block->attributes['url'] = $url;
			}
		}

		foreach ( $block->inner_blocks as $inner ) {
			$this->refresh_link( $inner );
		}
	}

	/**
	 * A core/navigation block with no menu chosen (no `ref`, no inner blocks)
	 * renders the menu stored for the current language in option `nova_nav_ids`.
	 *
	 * @param array<string, mixed> $block
	 * @return array<string, mixed>
	 */
	public function localize_navigation( array $block ): array {
		if (
			'core/navigation' !== ( $block['blockName'] ?? '' )
			|| ! empty( $block['attrs']['ref'] )
			|| ! empty( $block['innerBlocks'] )
			|| ! function_exists( 'pll_current_language' )
		) {
			return $block;
		}

		$lang    = pll_current_language( 'slug' );
		$nav_ids = get_option( 'nova_nav_ids', [] );

		if ( is_string( $lang ) && is_array( $nav_ids ) && isset( $nav_ids[ $lang ] ) ) {
			$nav_id = (int) $nav_ids[ $lang ];
			if ( $nav_id > 0 && 'wp_navigation' === get_post_type( $nav_id ) ) {
				$block['attrs']['ref'] = $nav_id;
			}
		}

		return $block;
	}

	/**
	 * @param array<string, string> $post_types
	 * @return array<string, string>
	 */
	public function filter_post_types( array $post_types, bool $is_settings ): array {
		$post_types['nova_service']     = 'nova_service';
		$post_types['nova_project']     = 'nova_project';
		$post_types['nova_testimonial'] = 'nova_testimonial';

		return $post_types;
	}

	/**
	 * @param array<string, string> $taxonomies
	 * @return array<string, string>
	 */
	public function filter_taxonomies( array $taxonomies, bool $is_settings ): array {
		$taxonomies['nova_project_type'] = 'nova_project_type';

		return $taxonomies;
	}

	public function register_strings(): void {
		if ( ! function_exists( 'pll_register_string' ) ) {
			return;
		}

		foreach ( self::TRANSLATABLE_COMPANY_FIELDS as $field ) {
			$value = Settings::get_raw( $field );
			if ( '' === $value ) {
				continue;
			}

			pll_register_string(
				'nova_company_' . $field,
				$value,
				'Nova Studio',
				'address' === $field
			);
		}
	}
}
