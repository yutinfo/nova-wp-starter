<?php
declare(strict_types=1);

namespace Nova\Core\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {
	private readonly string $home;
	private readonly string $org;
	private readonly string $website;

	/** @param array{url: string, width: int, height: int, alt: string}|array{} $image */
	public function __construct( private readonly Page $page, private readonly array $image ) {
		$this->home    = $page->home_url();
		$this->org     = $this->home . '#org';
		$this->website = $this->home . '#website';
	}

	/** @return array<string, mixed> */
	public function data(): array {
		$url = $this->page->canonical() ?: $this->page->page_url();
		$language = str_replace( '_', '-', $this->page->locales()['current'] );
		$website = [
			'@type' => 'WebSite',
			'@id'   => $this->website,
			'url'   => $this->home,
			'name'  => $this->page->site_name(),
			'inLanguage' => $language,
			'publisher' => [ '@id' => $this->org ],
			'potentialAction' => [
				'@type' => 'SearchAction',
				'target' => [
					'@type' => 'EntryPoint',
					'urlTemplate' => str_replace(
						'nova-search-term',
						'{search_term_string}',
						add_query_arg( 's', 'nova-search-term', $this->home )
					),
				],
				'query-input' => 'required name=search_term_string',
			],
		];
		$webpage = self::present( [
			'@type' => $this->page->is_collection() ? 'CollectionPage' : 'WebPage',
			'@id'   => $this->fragment( $url, 'webpage' ),
			'url'   => $url,
			'name'  => $this->page->title(),
			'description' => $this->page->description(),
			'inLanguage' => $language,
			'isPartOf' => [ '@id' => $this->website ],
			'primaryImageOfPage' => isset( $this->image['url'] ) ? [ '@type' => 'ImageObject', 'url' => $this->image['url'] ] : [],
		] );

		$graph = [ $this->organization(), $website ];
		$breadcrumbs = $this->breadcrumbs();
		if ( [] !== $breadcrumbs ) {
			$crumb_id = $this->fragment( $url ?: $this->home, '' !== $url ? 'breadcrumb' : ( is_404() ? 'not-found-breadcrumb' : 'archive-breadcrumb' ) );
			$webpage['breadcrumb'] = [ '@id' => $crumb_id ];
			$graph[] = [ '@type' => 'BreadcrumbList', '@id' => $crumb_id, 'itemListElement' => $breadcrumbs ];
		}
		$entity = $this->entity( $url );
		if ( [] !== $entity ) {
			if ( isset( $webpage['@id'] ) ) {
				$entity['mainEntityOfPage'] = [ '@id' => $webpage['@id'] ];
			}
			if ( isset( $entity['@id'] ) ) {
				$webpage['mainEntity'] = [ '@id' => $entity['@id'] ];
			}
			$graph[] = $entity;
		}
		$graph[] = $webpage;
		return [ '@context' => 'https://schema.org', '@graph' => $graph ];
	}

	/** @return array<string, mixed> */
	private function organization(): array {
		$social = [];
		foreach ( [ 'facebook', 'instagram', 'linkedin' ] as $key ) {
			$url = Page::http_url( $this->page->company( $key ) );
			if ( '' !== $url ) {
				$social[] = $url;
			}
		}
		$line = $this->page->company( 'line_id' );
		if ( preg_match( '/^@?[a-z0-9._-]+$/iD', $line ) ) {
			$social[] = 'https://line.me/R/ti/p/' . rawurlencode( $line );
		}
		$logo = [];
		foreach ( [ Admin::option()['organization_logo'], (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_icon' ) ] as $id ) {
			$logo = Page::attachment_image( $id );
			if ( [] !== $logo ) {
				break;
			}
		}
		return self::present( [
			'@type' => 'Organization',
			'@id'   => $this->org,
			'name'  => $this->page->company( 'name' ) ?: $this->page->site_name(),
			'url'   => $this->home,
			'logo'  => $logo['url'] ?? '',
			'email' => $this->page->company( 'email' ),
			'telephone' => $this->page->company( 'phone' ),
			'address' => self::present( [
				'@type'           => 'PostalAddress',
				'streetAddress'   => $this->page->company( 'address' ),
				'addressLocality' => 'Bangkok',
				'addressCountry'  => 'TH',
			] ),
			'sameAs' => array_values( array_unique( $social ) ),
		] );
	}

	/** @return list<array<string, mixed>> */
	private function breadcrumbs(): array {
		if ( is_front_page() && 1 === $this->page->page_number() ) {
			return [];
		}
		$trail = [ [ $this->page->label( 'home' ), $this->home ] ];
		$post = $this->page->post();
		if ( $post && is_singular() ) {
			if ( in_array( $post->post_type, [ 'post', 'nova_service', 'nova_project' ], true ) ) {
				$archive = $this->page->archive_url( $post->post_type );
				if ( '' !== $archive && $this->home !== $archive ) {
					$trail[] = [ $this->page->archive_label( $post->post_type ), $archive ];
				}
			}
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $id ) {
				if ( 'publish' === get_post_status( $id ) ) {
					$url = Page::http_url( get_permalink( $id ) );
					if ( '' !== $url && $this->home !== $url ) {
						$trail[] = [ Page::plain( get_the_title( $id ) ), $url ];
					}
				}
			}
		} elseif ( is_tax( 'nova_project_type' ) ) {
			$archive = $this->page->archive_url( 'nova_project' );
			if ( '' !== $archive ) {
				$trail[] = [ $this->page->archive_label( 'nova_project' ), $archive ];
			}
		}
		$name = $this->page->name();
		if ( $this->page->page_number() > 1 ) {
			$name .= ' – ' . sprintf( $this->page->label( 'page' ), $this->page->page_number() );
		}
		$trail[] = [ $name ?: $this->page->title(), $this->page->page_url() ];
		$items = [];
		foreach ( $trail as $index => [ $label, $url ] ) {
			$items[] = self::present( [
				'@type' => 'ListItem', 'position' => $index + 1, 'name' => $label, 'item' => $url,
			] );
		}
		return $items;
	}

	/** @return array<string, mixed> */
	private function entity( string $url ): array {
		$post = $this->page->post();
		if ( ! $post || ! is_singular() ) {
			return [];
		}
		$name = $this->page->name();
		$common = [
			'description' => $this->page->description(),
			'image' => $this->image['url'] ?? '',
		];
		switch ( $post->post_type ) {
			case 'post':
				return self::present( [
					'@type' => 'BlogPosting',
					'@id' => $this->fragment( $url, 'article' ),
					'headline' => $name,
					'datePublished' => $this->page->date( false ),
					'dateModified' => $this->page->date( true ),
					'author' => [ '@id' => $this->org ],
					'publisher' => [ '@id' => $this->org ],
				] + $common );
			case 'nova_service':
				return self::present( [
					'@type' => 'Service',
					'@id' => $this->fragment( $url, 'service' ),
					'name' => $name,
					'provider' => [ '@id' => $this->org ],
					'areaServed' => [ '@type' => 'Country', 'name' => 'Thailand' ],
				] + $common );
			case 'nova_project':
				$year = (int) get_post_meta( $post->ID, 'nova_year', true );
				$client = Page::plain( (string) get_post_meta( $post->ID, 'nova_client', true ) );
				return self::present( [
					'@type' => 'CreativeWork',
					'@id' => $this->fragment( $url, 'project' ),
					'name' => $name,
					'dateCreated' => $year >= 1 && $year <= 9999 ? sprintf( '%04d', $year ) : '',
					'sourceOrganization' => '' !== $client ? [ '@type' => 'Organization', 'name' => $client ] : [],
				] + $common );
			default:
				return [];
		}
	}

	private function fragment( string $url, string $fragment ): string {
		return '' !== $url ? explode( '#', $url, 2 )[0] . '#' . $fragment : '';
	}

	/** @param array<string, mixed> $data */
	private static function present( array $data ): array {
		return array_filter( $data, static fn( mixed $value ): bool => '' !== $value && [] !== $value );
	}
}
