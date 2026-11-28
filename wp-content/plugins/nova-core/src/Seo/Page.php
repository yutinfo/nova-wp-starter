<?php
declare(strict_types=1);

namespace Nova\Core\Seo;

use Nova\Core\Polylang;
use Nova\Core\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Page {
	private const TEXT = [
		'th' => [
			'home' => 'หน้าแรก', 'blog' => 'บทความ', 'page' => 'หน้า %d',
			'search' => 'ผลการค้นหา: %s', '404' => 'ไม่พบหน้า', 'author' => 'บทความตามผู้เขียน',
			'services' => 'บริการ', 'projects' => 'ผลงาน',
		],
		'en' => [
			'home' => 'Home', 'blog' => 'Blog', 'page' => 'Page %d',
			'search' => 'Search results for: %s', '404' => 'Page not found', 'author' => 'Author archive',
			'services' => 'Services', 'projects' => 'Projects',
		],
	];

	private readonly string $language;

	public function __construct( ?string $language = null ) {
		$language ??= function_exists( 'pll_current_language' ) ? pll_current_language( 'slug' ) : 'th';
		$this->language = 'en' === $language ? 'en' : 'th';
	}

	public function label( string $key ): string {
		return self::TEXT[ $this->language ][ $key ];
	}

	/** @return array{current: string, alternates: list<string>} */
	public function locales(): array {
		$map = [ 'th' => 'th_TH', 'en' => 'en_US' ];
		$slugs = function_exists( 'pll_languages_list' ) ? pll_languages_list( [ 'fields' => 'slug' ] ) : [];
		$alternates = [];
		foreach ( $slugs as $slug ) {
			if ( $slug !== $this->language && isset( $map[ $slug ] ) ) {
				$alternates[] = $map[ $slug ];
			}
		}
		return [ 'current' => $map[ $this->language ], 'alternates' => array_values( array_unique( $alternates ) ) ];
	}

	public function home_url(): string {
		$url = function_exists( 'pll_home_url' ) ? pll_home_url( $this->language ) : '';
		return self::http_url( $url ) ?: home_url( '/' );
	}

	public function company( string $key ): string {
		$value = Settings::get( $key );
		if ( in_array( $key, Polylang::TRANSLATABLE_COMPANY_FIELDS, true ) && function_exists( 'pll_translate_string' ) ) {
			$raw = Settings::get_raw( $key );
			$translated = '' !== $raw ? pll_translate_string( $raw, $this->language ) : '';
			if ( is_string( $translated ) && '' !== $translated ) {
				$value = $translated;
			}
		}
		return self::plain( $value );
	}

	public function site_name(): string {
		return self::plain( get_bloginfo( 'name', 'raw' ) ) ?: $this->company( 'name' );
	}

	private function tagline(): string {
		return $this->company( 'tagline' ) ?: self::plain( get_bloginfo( 'description', 'raw' ) );
	}

	public function post(): ?\WP_Post {
		$post = get_queried_object();
		return ( is_singular() || is_home() ) && $post instanceof \WP_Post ? $post : null;
	}

	public function is_article(): bool {
		return is_singular( 'post' );
	}

	public function is_collection(): bool {
		return is_archive() || ( is_home() && ! is_front_page() );
	}

	public function archive_label( string $type ): string {
		$posts_page = 'post' === $type ? $this->posts_page() : 0;
		return match ( $type ) {
			'post' => $posts_page ? self::plain( get_the_title( $posts_page ) ) : $this->label( 'blog' ),
			'nova_service' => $this->label( 'services' ),
			'nova_project' => $this->label( 'projects' ),
			default => self::plain( post_type_archive_title( '', false ) ?: '' ),
		};
	}

	private function posts_page(): int {
		$id = (int) get_option( 'page_for_posts' );
		if ( $id && function_exists( 'pll_get_post' ) ) {
			$id = (int) pll_get_post( $id, $this->language ) ?: $id;
		}
		return $id;
	}

	public function name(): string {
		$object = get_queried_object();
		if ( is_404() ) {
			return $this->label( '404' );
		}
		if ( is_front_page() ) {
			return $this->label( 'home' );
		}
		if ( is_search() ) {
			return sprintf( $this->label( 'search' ), self::plain( get_search_query( false ) ) );
		}
		if ( is_author() ) {
			return $this->label( 'author' );
		}
		if ( $object instanceof \WP_Term ) {
			return self::plain( $object->name );
		}
		if ( $object instanceof \WP_Post_Type ) {
			return $this->archive_label( $object->name );
		}
		if ( is_date() ) {
			return self::plain( get_the_archive_title() );
		}
		$post = $this->post();
		return $post ? self::plain( get_the_title( $post ) ) : $this->archive_label( 'post' );
	}

	public function title(): string {
		$post = $this->post();
		$title = $post ? self::plain( (string) get_post_meta( $post->ID, '_nova_seo_title', true ) ) : '';
		if ( '' === $title ) {
			$site = $this->site_name();
			$title = is_front_page()
				? implode( ' — ', array_filter( [ $site, $this->tagline() ] ) )
				: implode( ' ' . Admin::option()['separator'] . ' ', array_filter( [ $this->name(), $site ] ) );
		}
		$page = $this->page_number();
		return $page > 1 ? $title . ' – ' . sprintf( $this->label( 'page' ), $page ) : $title;
	}

	public function description(): string {
		$post = $this->post();
		$text = $post ? self::plain( (string) get_post_meta( $post->ID, '_nova_seo_description', true ) ) : '';
		if ( '' === $text && is_front_page() ) {
			$text = $this->tagline();
		}
		if ( '' === $text && $post && '' === $post->post_password ) {
			$text = self::plain( $post->post_excerpt );
			if ( '' === $text ) {
				$content = strip_shortcodes( $post->post_content );
				if ( preg_match( '/<p(?:\s[^>]*)?>(.*?)<\/p\s*>/is', $content, $paragraph ) ) {
					$text = self::plain( $paragraph[1] );
				} else {
					$paragraphs = preg_split( '/\R\s*\R/u', trim( $content ), 2 );
					$text = self::plain( $paragraphs[0] ?? '' );
				}
			}
		}
		$object = get_queried_object();
		if ( '' === $text && $object instanceof \WP_Term ) {
			$text = self::plain( $object->description );
		}
		if ( ! preg_match( '/^(.{154})(.)(.+)$/us', $text, $parts ) ) {
			return $text;
		}

		$prefix = $parts[1];
		if ( ' ' !== $parts[2] && ! preg_match( '/\p{Thai}$/u', $prefix ) ) {
			$prefix = preg_replace( '/ \S*$/u', '', $prefix ) ?: $prefix;
		}
		return rtrim( $prefix ) . '…';
	}

	public function page_number(): int {
		return max( 1, (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
	}

	/** @param array<string, bool|string> $robots */
	public function robots( array $robots ): array {
		if ( ! get_option( 'blog_public' ) ) {
			return $robots;
		}
		$post = $this->post();
		if (
			is_search() || is_404() || is_attachment() || is_author() || is_date()
			|| ( ( is_home() || is_archive() ) && $this->page_number() > 1 )
			|| ( $post && get_post_meta( $post->ID, '_nova_seo_noindex', true ) )
		) {
			unset( $robots['index'], $robots['nofollow'], $robots['max-image-preview'] );
			$robots['noindex'] = true;
			$robots['follow'] = true;
		} elseif ( empty( $robots['noindex'] ) ) {
			$robots['max-image-preview'] = 'large';
		}
		return $robots;
	}

	public function canonical(): string {
		$post = $this->post();
		if ( $post ) {
			$override = self::http_url( get_post_meta( $post->ID, '_nova_seo_canonical', true ) );
			if ( '' !== $override ) {
				return $override;
			}
		}
		if ( is_search() || is_404() || is_author() ) {
			return '';
		}
		if ( is_front_page() ) {
			return $this->paginate( $this->home_url(), is_singular() );
		}
		if ( $post && is_singular() ) {
			return self::http_url( wp_get_canonical_url( $post ) );
		}
		return $this->page_url();
	}

	public function page_url(): string {
		$object = get_queried_object();
		$post = $this->post();
		if ( is_404() || is_author() ) {
			return '';
		}
		if ( is_front_page() ) {
			return $this->paginate( $this->home_url(), is_singular() );
		}
		if ( is_singular() && $post ) {
			$url = self::http_url( wp_get_canonical_url( $post ) );
			return '' !== $url ? $url : self::http_url( get_permalink( $post ) );
		}
		if ( is_home() ) {
			return $this->paginate( $this->archive_url( 'post' ) );
		}
		if ( is_search() ) {
			$url = self::http_url( get_search_link( get_search_query( false ) ) );
		} elseif ( $object instanceof \WP_Term ) {
			$url = self::http_url( get_term_link( $object ) );
		} elseif ( $object instanceof \WP_Post_Type ) {
			return $this->paginate( $this->archive_url( $object->name ) );
		} elseif ( is_date() ) {
			$url = $this->date_archive_url();
		} else {
			return '';
		}
		return $this->paginate( $this->localize_url( $url ) );
	}

	public function archive_url( string $type ): string {
		$id = 'post' === $type ? $this->posts_page() : 0;
		$url = $id ? get_permalink( $id ) : get_post_type_archive_link( $type );
		return $this->localize_url( self::http_url( $url ) );
	}

	private function date_archive_url(): string {
		$date = (string) get_query_var( 'm' );
		$year = (int) get_query_var( 'year' ) ?: (int) substr( $date, 0, 4 );
		$month = (int) get_query_var( 'monthnum' ) ?: (int) substr( $date, 4, 2 );
		$day = (int) get_query_var( 'day' ) ?: (int) substr( $date, 6, 2 );
		return $day ? get_day_link( $year, $month, $day ) : ( $month ? get_month_link( $year, $month ) : get_year_link( $year ) );
	}

	private function localize_url( string $url ): string {
		if ( '' === $url || ! function_exists( 'pll_home_url' ) ) {
			return $url;
		}
		$base = untrailingslashit( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) );
		$home = $this->home_url();
		$prefix = untrailingslashit( (string) wp_parse_url( $home, PHP_URL_PATH ) );
		$path = untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( $prefix !== $base && ( $path === $base || str_starts_with( $path, $base . '/' ) )
			&& $path !== $prefix && ! str_starts_with( $path, $prefix . '/' )
			&& wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( $home, PHP_URL_HOST ) ) {
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			$home_parts = explode( '?', $home, 2 );
			$url = trailingslashit( $home_parts[0] ) . ltrim( substr( (string) wp_parse_url( $url, PHP_URL_PATH ), strlen( $base ) ), '/' );
			if ( is_string( $query ) && '' !== $query ) {
				$url .= '?' . $query;
			}
		}
		parse_str( (string) wp_parse_url( $home, PHP_URL_QUERY ), $home_query );
		return isset( $home_query['lang'] ) ? add_query_arg( 'lang', $this->language, $url ) : $url;
	}

	private function paginate( string $url, bool $singular = false ): string {
		$page = $singular ? (int) get_query_var( 'page' ) : $this->page_number();
		if ( '' === $url || $page <= 1 ) {
			return $url;
		}
		global $wp_rewrite;
		if ( ! $wp_rewrite->using_permalinks() || wp_parse_url( $url, PHP_URL_QUERY ) ) {
			return add_query_arg( $singular ? 'page' : 'paged', $page, $url );
		}
		return user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $page, $singular ? 'single_paged' : 'paged' );
	}

	public function date( bool $modified ): string {
		$post = $this->post();
		if ( ! $post ) {
			return '';
		}
		$datetime = get_post_datetime( $post, $modified ? 'modified' : 'date', 'gmt' );
		return $datetime ? $datetime->format( DATE_W3C ) : '';
	}

	/** @return array{url: string, width: int, height: int, alt: string}|array{} */
	public function image(): array {
		$post = $this->post();
		$ids = [
			$post ? (int) get_post_meta( $post->ID, '_nova_seo_og_image', true ) : 0,
			$post ? (int) get_post_thumbnail_id( $post ) : 0,
			Admin::option()['default_image'],
			(int) get_option( 'site_icon' ),
		];
		foreach ( array_unique( $ids ) as $id ) {
			$image = self::attachment_image( $id );
			if ( [] !== $image ) {
				return $image;
			}
		}
		return [];
	}

	/** @return array{url: string, width: int, height: int, alt: string}|array{} */
	public static function attachment_image( int $id ): array {
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			return [];
		}
		$data = wp_get_attachment_image_src( $id, 'full' );
		$url = $data ? self::http_url( $data[0] ) : '';
		if ( '' === $url ) {
			return [];
		}
		return [
			'url' => $url, 'width' => (int) $data[1], 'height' => (int) $data[2],
			'alt' => self::plain( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
		];
	}

	public static function http_url( mixed $value ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}
		$url = esc_url_raw( $value, [ 'http', 'https' ] );
		$parts = wp_parse_url( $url );
		return isset( $parts['scheme'], $parts['host'] ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ? $url : '';
	}

	public static function plain( string $text ): string {
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/[\s\p{Z}]+/u', ' ', $text ) ?? '' );
	}
}
