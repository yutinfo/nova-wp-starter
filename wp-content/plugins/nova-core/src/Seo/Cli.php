<?php
declare(strict_types=1);

namespace Nova\Core\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cli {
	private const YOAST_META = [
		'_yoast_wpseo_title'                  => '_nova_seo_title',
		'_yoast_wpseo_metadesc'               => '_nova_seo_description',
		'_yoast_wpseo_meta-robots-noindex'    => '_nova_seo_noindex',
		'_yoast_wpseo_canonical'             => '_nova_seo_canonical',
		'_yoast_wpseo_opengraph-image-id'    => '_nova_seo_og_image',
	];

	public static function register(): void {
		\WP_CLI::add_command( 'nova seo import-yoast', [ self::class, 'import_yoast' ] );
		\WP_CLI::add_command( 'nova seo check', [ self::class, 'check' ] );
	}

	/**
	 * Import concrete Yoast SEO metadata into empty Nova SEO fields.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Count eligible values without writing them.
	 *
	 * @param list<string> $args
	 * @param array<string, mixed> $assoc_args
	 */
	public static function import_yoast( array $args, array $assoc_args ): void {
		$dry_run = isset( $assoc_args['dry-run'] );
		$query_meta = [ 'relation' => 'OR' ];
		foreach ( array_keys( self::YOAST_META ) as $key ) {
			$query_meta[] = [ 'key' => $key, 'compare' => 'EXISTS' ];
		}

		$fields = 0;
		$posts = 0;
		$failures = 0;
		$types = array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) );
		$statuses = array_values( array_diff( get_post_stati(), [ 'auto-draft', 'inherit' ] ) );
		for ( $batch = 1; ; ++$batch ) {
			$query = new \WP_Query( [
				'post_type' => $types,
				'post_status' => $statuses,
				'posts_per_page' => 200,
				'paged' => $batch,
				'orderby' => 'ID',
				'order' => 'ASC',
				'fields' => 'ids',
				'no_found_rows' => true,
				'ignore_sticky_posts' => true,
				'suppress_filters' => true,
				'lang' => '',
				'meta_query' => $query_meta,
			] );
			update_meta_cache( 'post', $query->posts );
			foreach ( $query->posts as $id ) {
				$count = self::import_post( $id, $dry_run, $failures );
				$fields += $count;
				$posts += $count > 0 ? 1 : 0;
			}
			if ( count( $query->posts ) < 200 ) {
				break;
			}
		}
		if ( $failures ) {
			\WP_CLI::error( sprintf( 'Imported %d fields across %d posts. %d writes failed.', $fields, $posts, $failures ) );
		}
		\WP_CLI::success(
			sprintf( $dry_run ? 'Would import %d fields across %d posts.' : 'Imported %d fields across %d posts.', $fields, $posts )
		);
	}

	private static function import_post( int $id, bool $dry_run, int &$failures ): int {
		$count = 0;
		foreach ( self::YOAST_META as $old => $new ) {
			$raw = get_post_meta( $id, $old, true );
			if ( ! is_scalar( $raw ) || '' === $raw || preg_match( '/%%[^%]+%%/', (string) $raw ) ) {
				continue;
			}
			$existing = get_post_meta( $id, $new, true );
			$has_value = match ( $new ) {
				'_nova_seo_noindex' => metadata_exists( 'post', $id, $new ),
				'_nova_seo_og_image' => (int) $existing > 0,
				default => is_string( $existing ) && '' !== $existing,
			};
			if ( $has_value ) {
				continue;
			}
			if ( '_nova_seo_noindex' === $new ) {
				if ( ! in_array( (string) $raw, [ '1', '2' ], true ) ) {
					continue;
				}
				$value = '1' === (string) $raw;
			} else {
				$value = Admin::sanitize_meta( $new, $raw );
				if ( '' === $value || 0 === $value ) {
					continue;
				}
			}
			if ( $dry_run || false !== update_post_meta( $id, $new, wp_slash( $value ) ) ) {
				++$count;
			} else {
				++$failures;
			}
		}
		return $count;
	}

	/**
	 * Print the Nova SEO values for a path on this site.
	 *
	 * ## OPTIONS
	 *
	 * <url-path>
	 * : The site-relative path, optionally with its query string.
	 *
	 * @param list<string> $args
	 */
	public static function check( array $args ): void {
		$input = $args[0];
		if ( ! str_starts_with( $input, '/' ) || str_starts_with( $input, '//' )
			|| preg_match( '/[\x00-\x20\x7f\\\\#]/', $input ) ) {
			\WP_CLI::error( 'Provide a site-relative URL path starting with /.' );
		}

		[ $path, $query ] = array_pad( explode( '?', $input, 2 ), 2, '' );
		$base = untrailingslashit( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) );
		if ( '' !== $base && $path !== $base && ! str_starts_with( $path, $base . '/' ) ) {
			$path = $base . $path;
		}
		parse_str( $query, $parameters );
		$language = self::request_language( $path, $parameters['lang'] ?? '' );

		// Run the main query locally. This also works during Yoast coexistence.
		$_SERVER['REQUEST_URI']  = $path . ( '' !== $query ? '?' . $query : '' );
		$_SERVER['QUERY_STRING'] = $query;
		$_SERVER['PHP_SELF']     = $base . '/index.php';
		unset( $_SERVER['PATH_INFO'] );
		$_GET = wp_slash( $parameters );
		$page = new Page( $language );
		$query_vars = [];
		if ( function_exists( 'pll_get_post' ) ) {
			$query_vars['lang'] = $language;
			$translate_page = static fn( mixed $id ): int => (int) $id > 0 ? ( (int) pll_get_post( (int) $id, $language ) ?: (int) $id ) : 0;
			add_filter( 'option_page_on_front', $translate_page, 99 );
			add_filter( 'option_page_for_posts', $translate_page, 99 );
		}
		$home_path = untrailingslashit( (string) wp_parse_url( $page->home_url(), PHP_URL_PATH ) );
		$front_id = (int) get_option( 'page_on_front' );
		if ( 'page' === get_option( 'show_on_front' ) && $front_id && untrailingslashit( $path ) === $home_path
			&& [] === array_intersect( array_keys( $parameters ), [ 's', 'p', 'page_id', 'pagename', 'post_type', 'cat', 'category_name', 'tag', 'm', 'year', 'author', 'author_name', 'attachment_id' ] ) ) {
			// The CLI bootstrap can load Polylang without its normal front-page routing.
			$query_vars['page_id'] = $front_id;
		}
		wp( $query_vars );

		$robots = [];
		foreach ( $page->robots( wp_robots_noindex( [] ) ) as $key => $value ) {
			$robots[] = is_bool( $value ) ? $key : $key . ':' . $value;
		}
		foreach ( [
			'Title' => $page->title(),
			'Description' => $page->description(),
			'Canonical' => $page->canonical(),
			'Robots' => implode( ', ', $robots ),
			'og:image' => $page->image()['url'] ?? '',
		] as $key => $value ) {
			\WP_CLI::line( $key . ': ' . $value );
		}
	}

	private static function request_language( string $path, mixed $query_lang ): string {
		if ( function_exists( 'pll_home_url' ) ) {
			if ( in_array( $query_lang, [ 'th', 'en' ], true ) ) {
				return $query_lang;
			}
			$matches = [];
			foreach ( [ 'th', 'en' ] as $language ) {
				$prefix = untrailingslashit( (string) wp_parse_url( pll_home_url( $language ), PHP_URL_PATH ) );
				if ( '' !== $prefix && ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) ) {
					$matches[ $language ] = strlen( $prefix );
				}
			}
			if ( [] !== $matches ) {
				arsort( $matches );
				return array_key_first( $matches );
			}
			if ( function_exists( 'pll_default_language' ) && 'en' === pll_default_language( 'slug' ) ) {
				return 'en';
			}
		}
		return 'th';
	}
}
