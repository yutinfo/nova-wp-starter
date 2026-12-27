<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\Seo\Admin;
use Nova\Core\Seo\Cli;
use Nova\Core\Seo\Page;
use Nova\Core\Seo\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Seo {
	public function register(): void {
		$admin = new Admin();
		add_action( 'init', [ $admin, 'register_meta' ], 20 );
		add_action( 'admin_menu', [ $admin, 'add_menu' ] );
		add_action( 'admin_init', [ $admin, 'register_settings' ] );
		add_action( 'admin_enqueue_scripts', [ $admin, 'enqueue_settings' ] );
		add_action( 'enqueue_block_editor_assets', [ $admin, 'enqueue_editor' ] );
		add_action( 'added_option', [ $admin, 'purge_added_option' ], 10, 2 );
		add_action( 'updated_option', [ $admin, 'purge_option' ], 10, 3 );
		add_action( 'deleted_option', [ $admin, 'purge_option' ] );
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
			add_action( $hook, [ $admin, 'purge_meta' ], 10, 3 );
		}

		// Check after all active plugins have loaded, regardless of load order.
		add_action( 'plugins_loaded', [ $this, 'register_frontend' ] );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'plugins_loaded', [ Cli::class, 'register' ] );
		}
	}

	public function register_frontend(): void {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return;
		}

		add_filter( 'pre_get_document_title', [ $this, 'document_title' ] );
		add_filter( 'wp_robots', [ $this, 'robots' ], 20 );
		add_filter( 'get_canonical_url', [ $this, 'canonical_override' ], 10, 2 );
		add_action( 'wp_head', [ $this, 'render_head' ], 9 );

		add_filter( 'wp_sitemaps_add_provider', [ $this, 'sitemap_provider' ], 10, 2 );
		add_filter( 'wp_sitemaps_post_types', [ $this, 'sitemap_post_types' ] );
		add_filter( 'wp_sitemaps_posts_query_args', [ $this, 'sitemap_query' ] );
		add_filter( 'wp_sitemaps_posts_entry', [ $this, 'sitemap_entry' ], 10, 2 );
	}

	public function document_title( string $title ): string {
		return '' === $title ? esc_html( ( new Page() )->title() ) : $title;
	}

	/** @param array<string, bool|string> $robots */
	public function robots( array $robots ): array {
		return ( new Page() )->robots( $robots );
	}

	public function canonical_override( string $url, \WP_Post $post ): string {
		$override = Page::http_url( get_post_meta( $post->ID, '_nova_seo_canonical', true ) );
		if ( '' !== $override ) {
			return $override;
		}
		if ( is_front_page() && (int) get_queried_object_id() === (int) $post->ID ) {
			$front = ( new Page() )->page_url();
			if ( '' !== $front ) {
				return $front;
			}
		}
		return $url;
	}

	public function render_head(): void {
		$page  = new Page();
		$url   = $page->canonical();
		$image = $page->image();
		if ( '' !== $url && ! is_singular() ) {
			printf( "<link rel=\"canonical\" href=\"%s\" />\n", esc_url( $url ) );
		}

		$description = $page->description();
		if ( '' !== $description ) {
			$this->tag( 'name', 'description', $description );
		}

		$locales = $page->locales();
		$og = [
			'og:site_name'   => $page->site_name(),
			'og:type'        => $page->is_article() ? 'article' : 'website',
			'og:title'       => $page->title(),
			'og:description' => $description,
			'og:url'         => '' !== $url ? $url : $page->page_url(),
			'og:locale'      => $locales['current'],
		];
		if ( [] !== $image ) {
			$og['og:image']        = $image['url'];
			$og['og:image:width']  = (string) $image['width'];
			$og['og:image:height'] = (string) $image['height'];
			$og['og:image:alt']    = $image['alt'];
		}
		if ( $page->is_article() ) {
			$og['article:published_time'] = $page->date( false );
			$og['article:modified_time']  = $page->date( true );
		}
		foreach ( $og as $key => $value ) {
			if ( '' !== $value || 'og:image:alt' === $key ) {
				$this->tag( 'property', $key, $value );
			}
		}
		foreach ( $locales['alternates'] as $locale ) {
			$this->tag( 'property', 'og:locale:alternate', $locale );
		}
		$this->tag( 'name', 'twitter:card', 'summary_large_image' );

		if ( Admin::option()['json_ld'] ) {
			$json = wp_json_encode(
				( new Schema( $page, $image ) )->data(),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG
			);
			if ( false !== $json ) {
				// JSON_HEX_TAG prevents a closing script tag inside any value.
				echo '<script type="application/ld+json">' . $json . "</script>\n";
			}
		}
	}

	private function tag( string $attribute, string $key, string $value ): void {
		printf( "<meta %s=\"%s\" content=\"%s\" />\n", esc_attr( $attribute ), esc_attr( $key ), esc_attr( $value ) );
	}

	public function sitemap_provider( mixed $provider, string $name ): mixed {
		return 'users' === $name ? false : $provider;
	}

	/** @param array<string, \WP_Post_Type> $types */
	public function sitemap_post_types( array $types ): array {
		unset( $types['nova_testimonial'], $types['attachment'] );
		return $types;
	}

	/** @param array<string, mixed> $args */
	public function sitemap_query( array $args ): array {
		$indexable = [
			'relation' => 'OR',
			[ 'key' => '_nova_seo_noindex', 'compare' => 'NOT EXISTS' ],
			[ 'key' => '_nova_seo_noindex', 'value' => '1', 'compare' => '!=' ],
		];
		$args['meta_query'] = empty( $args['meta_query'] )
			? $indexable
			: [ 'relation' => 'AND', $args['meta_query'], $indexable ];
		return $args;
	}

	/** @param array<string, string> $entry */
	public function sitemap_entry( array $entry, \WP_Post $post ): array {
		if ( empty( $entry['lastmod'] ) ) {
			$modified = get_post_modified_time( DATE_W3C, true, $post );
			if ( $modified ) {
				$entry['lastmod'] = $modified;
			}
		}
		return $entry;
	}
}
