<?php
/**
 * Idempotent bilingual seed script for Nova Studio (Thai + English).
 *
 * Run inside the wpcli container:
 *   wp eval-file /scripts/seed-content.php
 */


if ( ! defined( 'ABSPATH' ) ) {
	exit( "This script must be run within WordPress (wp eval-file).\n" );
}

$GLOBALS['nova_seed_stats'] = [
	'languages' => 0,
	'images'    => 0,
	'terms'     => 0,
	'posts'     => 0,
	'updated'   => 0,
	'reused'    => 0,
	'warnings'  => 0,
];
$nova_seed_stats = &$GLOBALS['nova_seed_stats'];

/**
 * Output helpers (WP-CLI safe).
 */
function nova_seed_log( string $message ): void {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::log( $message );
	} else {
		echo $message . "\n";
	}
}

function nova_seed_warn( string $message ): void {
	global $nova_seed_stats;
	++$nova_seed_stats['warnings'];

	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::warning( $message );
	} else {
		echo '[WARNING] ' . $message . "\n";
	}
}

function nova_seed_success( string $message ): void {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::success( $message );
	} else {
		echo '[SUCCESS] ' . $message . "\n";
	}
}

/**
 * Look up an existing post by post_type, slug, and language (idempotency).
 */
function nova_seed_find_post( string $post_type, string $slug, string $lang ): int {
	$args = [
		'post_type'        => $post_type,
		'name'             => $slug,
		'post_status'      => [ 'publish', 'draft', 'private', 'pending' ],
		'posts_per_page'   => 10,
		'fields'           => 'ids',
		'suppress_filters' => false,
		'no_found_rows'    => true,
	];

	if ( function_exists( 'pll_languages_list' ) ) {
		$args['lang'] = '';
	}

	$ids = get_posts( $args );
	if ( ! is_array( $ids ) || [] === $ids ) {
		return 0;
	}

	foreach ( $ids as $id ) {
		$post_id = (int) $id;
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			return $post_id;
		}
		$post_lang = pll_get_post_language( $post_id, 'slug' );
		if ( $post_lang === $lang || false === $post_lang ) {
			return $post_id;
		}
	}

	return 0;
}

/**
 * Create or reuse a post in a specific language, with optional thumbnail and meta.
 *
 * @param array<string, mixed> $post_data
 * @param array<string, mixed> $meta
 * @param array<string, list<int>> $tax_terms
 */
function nova_seed_upsert_post(
	string $post_type,
	string $slug,
	string $lang,
	array $post_data,
	int $thumbnail_id = 0,
	array $meta = [],
	array $tax_terms = []
): int {
	global $nova_seed_stats;

	$existing_id = nova_seed_find_post( $post_type, $slug, $lang );
	if ( $existing_id > 0 ) {
		if ( function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $existing_id, $lang );
		}
		++$nova_seed_stats['reused'];
		return $existing_id;
	}

	$insert_args = array_merge(
		[
			'post_type'   => $post_type,
			'post_name'   => $slug,
			'post_status' => 'publish',
		],
		$post_data
	);

	$post_id = wp_insert_post( $insert_args, true );
	if ( is_wp_error( $post_id ) ) {
		nova_seed_warn( sprintf( 'Failed to insert %s (%s/%s): %s', $post_type, $slug, $lang, $post_id->get_error_message() ) );
		return 0;
	}

	$post_id = (int) $post_id;
	++$nova_seed_stats['posts'];

	if ( function_exists( 'pll_set_post_language' ) ) {
		pll_set_post_language( $post_id, $lang );
	}

	if ( $thumbnail_id > 0 ) {
		set_post_thumbnail( $post_id, $thumbnail_id );
	}

	foreach ( $meta as $meta_key => $meta_value ) {
		update_post_meta( $post_id, $meta_key, $meta_value );
	}

	foreach ( $tax_terms as $taxonomy => $term_ids ) {
		if ( [] !== $term_ids ) {
			wp_set_object_terms( $post_id, $term_ids, $taxonomy, false );
		}
	}

	return $post_id;
}

/**
 * Link TH and EN post translations via Polylang.
 */
function nova_seed_link_posts( int $th_id, int $en_id ): void {
	if ( $th_id <= 0 || $en_id <= 0 ) {
		return;
	}
	if ( function_exists( 'pll_set_post_language' ) ) {
		pll_set_post_language( $th_id, 'th' );
		pll_set_post_language( $en_id, 'en' );
	}
	if ( function_exists( 'pll_save_post_translations' ) ) {
		pll_save_post_translations(
			[
				'th' => $th_id,
				'en' => $en_id,
			]
		);
	}
}

/**
 * Create or reuse a taxonomy term in a specific language.
 */
function nova_seed_upsert_term( string $taxonomy, string $name, string $slug, string $lang ): int {
	global $nova_seed_stats;

	$existing = get_term_by( 'slug', $slug, $taxonomy );
	if ( $existing instanceof \WP_Term ) {
		$term_id = (int) $existing->term_id;
		if ( function_exists( 'pll_set_term_language' ) ) {
			pll_set_term_language( $term_id, $lang );
		}
		return $term_id;
	}

	$result = wp_insert_term( $name, $taxonomy, [ 'slug' => $slug ] );
	if ( is_wp_error( $result ) ) {
		$existing_id = $result->get_error_data( 'term_exists' );
		if ( is_numeric( $existing_id ) ) {
			$term_id = (int) $existing_id;
			if ( function_exists( 'pll_set_term_language' ) ) {
				pll_set_term_language( $term_id, $lang );
			}
			return $term_id;
		}
		nova_seed_warn( sprintf( 'Failed to insert term %s (%s): %s', $slug, $taxonomy, $result->get_error_message() ) );
		return 0;
	}

	$term_id = (int) $result['term_id'];
	++$nova_seed_stats['terms'];

	if ( function_exists( 'pll_set_term_language' ) ) {
		pll_set_term_language( $term_id, $lang );
	}

	return $term_id;
}

/**
 * Link TH and EN taxonomy term translations via Polylang.
 */
function nova_seed_link_terms( int $th_id, int $en_id ): void {
	if ( $th_id <= 0 || $en_id <= 0 ) {
		return;
	}
	if ( function_exists( 'pll_set_term_language' ) ) {
		pll_set_term_language( $th_id, 'th' );
		pll_set_term_language( $en_id, 'en' );
	}
	if ( function_exists( 'pll_save_term_translations' ) ) {
		pll_save_term_translations(
			[
				'th' => $th_id,
				'en' => $en_id,
			]
		);
	}
}

/**
 * Build an image block if an attachment ID is available.
 */
function nova_seed_image_block( int $attachment_id, string $alt, string $class_name = 'nova-frame' ): string {
	if ( $attachment_id <= 0 ) {
		return '';
	}
	$url = wp_get_attachment_image_url( $attachment_id, 'large' );
	if ( ! is_string( $url ) || '' === $url ) {
		return '';
	}
	$clean_class = trim( $class_name );
	if ( '' !== $clean_class ) {
		return sprintf(
			'<!-- wp:image {"id":%1$d,"sizeSlug":"large","linkDestination":"none","className":"%4$s"} -->'
			. '<figure class="wp-block-image size-large %4$s"><img src="%2$s" alt="%3$s" class="wp-image-%1$d"/></figure>'
			. '<!-- /wp:image -->',
			$attachment_id,
			esc_url( $url ),
			esc_attr( $alt ),
			esc_attr( $clean_class )
		);
	}
	return sprintf(
		'<!-- wp:image {"id":%1$d,"sizeSlug":"large","linkDestination":"none"} -->'
		. '<figure class="wp-block-image size-large"><img src="%2$s" alt="%3$s" class="wp-image-%1$d"/></figure>'
		. '<!-- /wp:image -->',
		$attachment_id,
		esc_url( $url ),
		esc_attr( $alt )
	);
}

/**
 * Build a core/details FAQ item block.
 */
function nova_seed_details_block( string $question, string $answer ): string {
	return sprintf(
		'<!-- wp:details -->'
		. '<details class="wp-block-details"><summary>%1$s</summary>'
		. '<!-- wp:paragraph --><p>%2$s</p><!-- /wp:paragraph -->'
		. '</details>'
		. '<!-- /wp:details -->',
		esc_html( $question ),
		esc_html( $answer )
	);
}

/**
 * Build a core/list block from plain items.
 *
 * @param list<string> $items
 */
function nova_seed_list_block( array $items ): string {
	$inner = '';
	foreach ( $items as $item ) {
		$inner .= '<!-- wp:list-item --><li>' . esc_html( $item ) . '</li><!-- /wp:list-item -->';
	}
	return '<!-- wp:list --><ul class="wp-block-list">' . $inner . '</ul><!-- /wp:list -->';
}

/* ============================================================================
 * STEP 1: Polylang languages (th default + en)
 * ========================================================================== */
nova_seed_log( '==> Step 1: Ensuring Polylang languages (th, en)' );
try {
	if ( function_exists( 'PLL' ) && is_object( PLL() ) && isset( PLL()->model ) ) {
		$pll_model = PLL()->model;

		if ( ! $pll_model->get_language( 'th' ) ) {
			$res = $pll_model->add_language(
				[
					'name'       => 'ไทย',
					'slug'       => 'th',
					'locale'     => 'th',
					'rtl'        => 0,
					'flag'       => 'th',
					'term_group' => 0,
				]
			);
			if ( is_wp_error( $res ) ) {
				nova_seed_warn( 'Could not add Thai language: ' . $res->get_error_message() );
			} else {
				++$nova_seed_stats['languages'];
			}
		}

		if ( ! $pll_model->get_language( 'en' ) ) {
			$res = $pll_model->add_language(
				[
					'name'       => 'English',
					'slug'       => 'en',
					'locale'     => 'en_US',
					'rtl'        => 0,
					'flag'       => 'us',
					'term_group' => 1,
				]
			);
			if ( is_wp_error( $res ) ) {
				nova_seed_warn( 'Could not add English language: ' . $res->get_error_message() );
			} else {
				++$nova_seed_stats['languages'];
			}
		}

		if ( method_exists( $pll_model, 'update_default_lang' ) ) {
			$pll_model->update_default_lang( 'th' );
		}

		// URLs: Thai without prefix, /en/ for English, translated front page at /en/.
		$pll_options = get_option( 'polylang', [] );
		if ( is_array( $pll_options ) ) {
			$pll_options['force_lang']    = 1;
			$pll_options['hide_default']  = 1;
			$pll_options['redirect_lang'] = 1;
			update_option( 'polylang', $pll_options );
		}

		if ( method_exists( $pll_model, 'clean_languages_cache' ) ) {
			$pll_model->clean_languages_cache();
		}

		if ( method_exists( $pll_model, 'set_language_in_mass' ) ) {
			$pll_model->set_language_in_mass();
		} elseif ( function_exists( 'pll_get_post_language' ) && function_exists( 'pll_set_post_language' ) ) {
			$unassigned = get_posts(
				[
					'post_type'      => [ 'post', 'page', 'nova_service', 'nova_project', 'nova_testimonial' ],
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'lang'           => '',
				]
			);
			foreach ( $unassigned as $uid ) {
				if ( false === pll_get_post_language( (int) $uid ) ) {
					pll_set_post_language( (int) $uid, 'th' );
				}
			}
		}
	} else {
		nova_seed_warn( 'Polylang is not active; skipping language setup.' );
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 1 (Polylang languages) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 2: Import images from /content/images/*.jpg
 * ========================================================================== */
nova_seed_log( '==> Step 2: Importing images into Media Library' );
$images = [];
try {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$image_dir = is_dir( '/content/images' ) ? '/content/images' : dirname( __DIR__ ) . '/content/images';
	$expected  = [
		'hero.jpg'         => 'Nova Studio Hero',
		'hero-night.jpg'   => 'Nova Studio Hero Night',
		'about.jpg'        => 'Nova Studio Team',
		'studio-night.jpg' => 'Nova Studio Bangkok Workspace at Night',
		'service-1.jpg'    => 'Web Design Service',
		'service-2.jpg'    => 'Mobile App Service',
		'service-3.jpg'    => 'Branding Service',
		'service-4.jpg'    => 'Digital Marketing Service',
		'project-1.jpg'    => 'Siam Retail E-commerce Project',
		'project-2.jpg'    => 'Aroka Health Mobile App Project',
		'project-3.jpg'    => 'Khao Yai Eco Resort Website Project',
		'project-4.jpg'    => 'FinFlow B2B Portal Project',
		'post-1.jpg'       => 'Modern Web Architecture',
		'post-2.jpg'       => 'UX Design for Thai Users',
		'post-3.jpg'       => 'Core Web Vitals Optimization',
	];

	foreach ( $expected as $filename => $title ) {
		$existing_att = get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_nova_seed_filename',
				'meta_value'     => $filename,
				'lang'           => '',
			]
		);

		if ( is_array( $existing_att ) && isset( $existing_att[0] ) ) {
			$images[ $filename ] = (int) $existing_att[0];
			continue;
		}

		$source = $image_dir . '/' . $filename;
		if ( ! is_readable( $source ) ) {
			continue;
		}

		$tmp = wp_tempnam( $filename );
		if ( ! is_string( $tmp ) || ! copy( $source, $tmp ) ) {
			nova_seed_warn( 'Could not copy image to temp file: ' . $filename );
			continue;
		}

		$att_id = media_handle_sideload(
			[
				'name'     => $filename,
				'tmp_name' => $tmp,
			],
			0,
			$title
		);

		if ( is_wp_error( $att_id ) ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			nova_seed_warn( sprintf( 'Failed to sideload %s: %s', $filename, $att_id->get_error_message() ) );
			continue;
		}

		$att_id = (int) $att_id;
		update_post_meta( $att_id, '_nova_seed_filename', $filename );
		update_post_meta( $att_id, '_wp_attachment_image_alt', $title );
		$images[ $filename ] = $att_id;
		++$nova_seed_stats['images'];
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 2 (Image import) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 3: Create bilingual content & link translations
 * ========================================================================== */
nova_seed_log( '==> Step 3: Creating bilingual pages, CPTs, taxonomies, and posts' );

$pages = [
	'home'             => [ 'th' => 0, 'en' => 0 ],
	'about'            => [ 'th' => 0, 'en' => 0 ],
	'service-overview' => [ 'th' => 0, 'en' => 0 ],
	'contact'          => [ 'th' => 0, 'en' => 0 ],
	'blog'             => [ 'th' => 0, 'en' => 0 ],
];

// 3A. Pages (two-pass so button hrefs use real translated permalinks; supports NOVA_SEED_REFRESH=1)
try {
	$refresh_pages = '1' === (string) getenv( 'NOVA_SEED_REFRESH' );
	if ( $refresh_pages ) {
		nova_seed_log( 'NOVA_SEED_REFRESH=1 active: updating post_content for the 8 redesigned pages.' );
	}

	$page_shells = [
		'home'             => [
			'th' => [ 'slug' => 'home', 'title' => 'หน้าแรก' ],
			'en' => [ 'slug' => 'home-en', 'title' => 'Home' ],
		],
		'about'            => [
			'th' => [ 'slug' => 'about', 'title' => 'เกี่ยวกับเรา' ],
			'en' => [ 'slug' => 'about-us', 'title' => 'About Us' ],
		],
		'service-overview' => [
			'th' => [ 'slug' => 'service-overview', 'title' => 'ภาพรวมบริการ' ],
			'en' => [ 'slug' => 'service-overview-en', 'title' => 'Services Overview' ],
		],
		'contact'          => [
			'th' => [ 'slug' => 'contact', 'title' => 'ติดต่อเรา' ],
			'en' => [ 'slug' => 'contact-us', 'title' => 'Contact Us' ],
		],
		'blog'             => [
			'th' => [ 'slug' => 'blog', 'title' => 'บทความและข่าวสาร' ],
			'en' => [ 'slug' => 'news', 'title' => 'News & Insights' ],
		],
	];

	$page_created = [];
	foreach ( $page_shells as $key => $spec ) {
		$th_existed = nova_seed_find_post( 'page', $spec['th']['slug'], 'th' ) > 0;
		$en_existed = nova_seed_find_post( 'page', $spec['en']['slug'], 'en' ) > 0;

		$th_id = nova_seed_upsert_post(
			'page',
			$spec['th']['slug'],
			'th',
			[
				'post_title'   => $spec['th']['title'],
				'post_content' => '',
			]
		);
		$en_id = nova_seed_upsert_post(
			'page',
			$spec['en']['slug'],
			'en',
			[
				'post_title'   => $spec['en']['title'],
				'post_content' => '',
			]
		);

		nova_seed_link_posts( $th_id, $en_id );
		$pages[ $key ]        = [ 'th' => $th_id, 'en' => $en_id ];
		$page_created[ $key ] = [
			'th' => ! $th_existed && $th_id > 0,
			'en' => ! $en_existed && $en_id > 0,
		];
	}

	$resolve_page_url = static function ( int $post_id, string $fallback_path ): string {
		if ( $post_id > 0 ) {
			$permalink = get_permalink( $post_id );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				return esc_url( $permalink );
			}
		}
		return esc_url( home_url( $fallback_path ) );
	};

	$url_contact_th  = $resolve_page_url( $pages['contact']['th'], '/contact/' );
	$url_contact_en  = $resolve_page_url( $pages['contact']['en'], '/en/contact-us/' );
	$url_blog_th     = $resolve_page_url( $pages['blog']['th'], '/blog/' );
	$url_blog_en     = $resolve_page_url( $pages['blog']['en'], '/en/news/' );
	$url_projects_th = esc_url( home_url( '/projects/' ) );
	$url_projects_en = esc_url( home_url( '/en/projects/' ) );

	$hero_att_id   = $images['hero-night.jpg'] ?? ( $images['hero.jpg'] ?? 0 );
	$studio_att_id = $images['studio-night.jpg'] ?? ( $images['about.jpg'] ?? 0 );

	$hero_img_th   = nova_seed_image_block( $hero_att_id, 'ภาพกรุงเทพฯ ยามค่ำและตัวอย่างผลิตภัณฑ์ดิจิทัลของ Nova Studio', 'nova-frame' );
	$hero_img_en   = nova_seed_image_block( $hero_att_id, 'Bangkok skyline at night with Nova Studio digital product preview', 'nova-frame' );
	$studio_img_th = nova_seed_image_block( $studio_att_id, 'บรรยากาศสตูดิโอ Nova Studio สุขุมวิท กรุงเทพฯ ยามค่ำ', 'nova-frame' );
	$studio_img_en = nova_seed_image_block( $studio_att_id, 'Nova Studio workspace in Sukhumvit, Bangkok at night', 'nova-frame' );

	// Home TH (10 sections per Visual 2.0 contract)
	$home_th_content = implode(
		"\n\n",
		[
			// 1. Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"verticalAlignment":"center","align":"wide","className":"nova-split"} -->'
			. '<div class="wp-block-columns alignwide are-vertically-aligned-center nova-split">'
			. '<!-- wp:column {"verticalAlignment":"center","className":"nova-stagger"} --><div class="wp-block-column is-vertically-aligned-center nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">เปิดรับโปรเจกต์ใหม่ ไตรมาส 1/2027</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">ออกแบบผลิตภัณฑ์ดิจิทัลที่พาธุรกิจ<mark class="nova-accent-text">พุ่งไปข้างหน้า</mark></h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Nova Studio คือดิจิทัลสตูดิโอในกรุงเทพฯ ที่ผสานงานดีไซน์เรียบคมเข้ากับวิศวกรรมซอฟต์แวร์ความเร็วสูง เพื่อให้เว็บไซต์และแอปพลิเคชันของคุณเติบโตอย่างมั่นคง</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">เริ่มต้นคุยโปรเจกต์</a></div><!-- /wp:button -->'
			. '<!-- wp:button {"className":"is-style-ghost-light"} --><div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="' . $url_projects_th . '">ชมผลงานของเรา</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column {"verticalAlignment":"center"} --><div class="wp-block-column is-vertically-aligned-center">'
			. '<!-- wp:group {"layout":{"type":"default"}} --><div class="wp-block-group">'
			. $hero_img_th
			. '<!-- wp:group {"className":"nova-float-chip","layout":{"type":"default"}} --><div class="wp-block-group nova-float-chip">'
			. '<!-- wp:paragraph {"fontSize":"small"} --><p class="has-small-font-size">+42% อัตราการสั่งซื้อ · Siam Retail</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// 2. Logo marquee
			'<!-- wp:group {"align":"full","backgroundColor":"night-2","className":"nova-section-night","style":{"spacing":{"padding":{"top":"var:preset|spacing|30","bottom":"var:preset|spacing|30"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night has-night-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30)">'
			. '<!-- wp:group {"align":"wide","className":"nova-marquee","layout":{"type":"flex","flexWrap":"nowrap"}} --><div class="wp-block-group alignwide nova-marquee">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Siam Retail</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Aroka Health</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Khao Yai Eco</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">FinFlow</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Mekong Logistics</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Chao Phraya Energy</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Lumphini Capital</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Sathorn BioLabs</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// 3. Services (bento + spotlight)
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ความเชี่ยวชาญ</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">บริการหลักของสตูดิโอ</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">ดูแลครบตั้งแต่การวางตำแหน่งแบรนด์ ออกแบบประสบการณ์ผู้ใช้ พัฒนาระบบจริง ไปจนถึงการเติบโตทางการตลาดที่วัดผลได้</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":4,"pages":0,"offset":0,"postType":"nova_service","order":"asc","orderBy":"menu_order","inherit":false},"align":"wide","className":"nova-bento"} -->'
			. '<div class="wp-block-query alignwide nova-bento">'
			. '<!-- wp:post-template -->'
			. '<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:post-excerpt {"excerptLength":20} /-->'
			. '<!-- wp:read-more {"content":"ดูรายละเอียด →"} /-->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 4. Stats (night counters)
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">120+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">โปรเจกต์ที่ส่งมอบจริง</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">98%</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">อัตราการกลับมาใช้บริการซ้ำ</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">7 ปี</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">ประสบการณ์ในสายงาน</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">95+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">คะแนนความเร็ว Lighthouse</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// 5. Projects (base-2, media-zoom, terms + client binding)
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">กรณีศึกษา</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">ผลงานคัดสรรล่าสุด</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">แพลตฟอร์มอีคอมเมิร์ซ แอปพลิเคชันสุขภาพ และเว็บไซต์องค์กรที่สร้างผลลัพธ์ทางธุรกิจจริง</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="' . $url_projects_th . '">ดูผลงานทั้งหมด</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":4,"pages":0,"offset":0,"postType":"nova_project","order":"desc","orderBy":"date","inherit":false},"align":"wide"} -->'
			. '<div class="wp-block-query alignwide">'
			. '<!-- wp:post-template {"layout":{"type":"grid","columnCount":2}} -->'
			. '<!-- wp:group {"className":"nova-media-zoom","style":{"border":{"radius":"20px"}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-media-zoom" style="border-radius:20px">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /-->'
			. '<!-- wp:post-terms {"term":"nova_project_type","fontSize":"small"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:paragraph {"fontSize":"small","metadata":{"bindings":{"content":{"source":"nova/meta","args":{"key":"nova_client"}}}}} --><p class="has-small-font-size"></p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 6. Process (nova-route)
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ขั้นตอนการทำงาน</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">จากไอเดียสู่วันเปิดตัว ตรงเวลาทุกรายละเอียด</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">สี่สถานีการทำงานที่ชัดเจน มีจุดตรวจรับทุกสัปดาห์ พร้อมลิงก์ทดสอบให้เห็นความคืบหน้าจริงตลอดทาง</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:group {"align":"wide","className":"nova-route nova-stagger","layout":{"type":"default"}} --><div class="wp-block-group alignwide nova-route nova-stagger">'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">01</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">สำรวจ</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">เจาะลึกกลุ่มเป้าหมาย โครงสร้างข้อมูล และตัวชี้วัดธุรกิจให้ชัดก่อนเริ่มออกแบบหน้าจอแรก</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">02</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">ออกแบบ</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">สร้างต้นแบบที่กดทดลองได้จริงและระบบดีไซน์สองภาษาไทย-อังกฤษที่คมชัดทุกหน้าจอ</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">03</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">พัฒนา</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">เขียนโค้ดตามมาตรฐานสมัยใหม่ ทดสอบความเร็ว Core Web Vitals ความปลอดภัย และการเข้าถึงครบทุกจุด</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">04</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">เติบโต</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">อบรมทีมงานของคุณ ติดตามข้อมูลผู้ใช้จริง และปรับปรุงอัตราการเปลี่ยนผู้เยี่ยมชมเป็นลูกค้าอย่างต่อเนื่อง</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// 7. Testimonials (night + marquee + glass)
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">เสียงจากลูกค้า</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">ผลลัพธ์ที่ทีมงานลูกค้ายืนยันจริง</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">ความไว้วางใจระยะยาวจากผู้ก่อตั้ง ผู้อำนวยการฝ่ายการตลาด และทีมผลิตภัณฑ์ในหลากหลายอุตสาหกรรม</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":6,"pages":0,"offset":0,"postType":"nova_testimonial","order":"desc","orderBy":"date","inherit":false},"align":"wide","className":"nova-marquee"} -->'
			. '<div class="wp-block-query alignwide nova-marquee">'
			. '<!-- wp:post-template -->'
			. '<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:post-content /-->'
			. '<!-- wp:post-title {"level":3,"fontSize":"medium"} /-->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small","metadata":{"bindings":{"content":{"source":"nova/meta","args":{"key":"nova_author_role"}}}}} --><p class="has-glow-color has-text-color has-small-font-size"></p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 8. FAQ (nova-split + 5 core/details)
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">คำถามที่พบบ่อย</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">ทุกเรื่องที่ควรรู้ก่อนเริ่มโปรเจกต์</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">หากมีโจทย์เฉพาะขององค์กรหรือต้องการขอใบเสนอราคาเบื้องต้น สามารถนัดคุยกับทีมงานได้ทันที</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">สอบถามทีมงานโดยตรง</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. nova_seed_details_block( 'ระยะเวลาพัฒนาเว็บไซต์องค์กรทั่วไปใช้เวลานานเท่าไหร่?', 'โดยเฉลี่ยใช้เวลา 4–6 สัปดาห์ ตั้งแต่ขั้นตอนวางโครงสร้างเนื้อหา ออกแบบ UI/UX พัฒนา Block Theme ทดสอบความเร็ว ไปจนถึงการอบรมทีมงานก่อนเปิดใช้งานจริง' )
			. nova_seed_details_block( 'เว็บไซต์รองรับสองภาษา (ไทย-อังกฤษ) และปรับแก้เนื้อหาเองได้ไหม?', 'ได้แน่นอน ทุกเว็บไซต์ที่เราพัฒนาใช้ Block Editor ของ WordPress ร่วมกับ Polylang ทำให้ทีมของคุณแก้ไขข้อความ รูปภาพ และบทความได้เองโดยไม่ต้องเขียนโค้ด' )
			. nova_seed_details_block( 'สามารถนำไฟล์ Figma ที่มีอยู่แล้วมาให้ทีมพัฒนาต่อได้หรือไม่?', 'ได้ครับ เราร่วมงานกับทีมดีไซน์ภายในองค์กรเป็นประจำ ทั้งการรับไฟล์ Figma มาพัฒนาให้ตรงแบบและช่วยปรับปรุงประสิทธิภาพความเร็วเว็บ' )
			. nova_seed_details_block( 'หากยังไม่มีภาพถ่ายหรือข้อความพร้อม เริ่มต้นโปรเจกต์ได้ไหม?', 'เริ่มต้นได้ทันที ทีมของเราช่วยวางโครงสร้างหน้าเว็บ ร่างข้อความเบื้องต้น และกำหนดทิศทางภาพประกอบให้เข้ากับอัตลักษณ์แบรนด์ของคุณ' )
			. nova_seed_details_block( 'มีบริการดูแลระบบและสำรองข้อมูลหลังส่งมอบหรือไม่?', 'มีบริการดูแลรายเดือนครอบคลุมการอัปเดตความปลอดภัย สำรองข้อมูลอัตโนมัติ ตรวจสอบความเร็วเว็บไซต์ และให้คำปรึกษาเมื่อต้องการต่อยอดฟีเจอร์ใหม่' )
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// 9. Latest Posts (base-2, 3 posts + blog link)
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">บทความและมุมมอง</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">บทความล่าสุดจากสตูดิโอ</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">บันทึกประสบการณ์จริงเรื่องสถาปัตยกรรมเว็บ การออกแบบสองภาษา และการปรับแต่ง Core Web Vitals</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="' . $url_blog_th . '">อ่านบทความทั้งหมด</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":3,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","inherit":false},"align":"wide"} -->'
			. '<div class="wp-block-query alignwide">'
			. '<!-- wp:post-template {"layout":{"type":"grid","columnCount":3}} -->'
			. '<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"16/9"} /-->'
			. '<!-- wp:post-date {"textColor":"contrast-2","fontSize":"small"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:post-excerpt {"excerptLength":20} /-->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 10. CTA (nova-cta-ring inside nova-section-night)
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">'
			. '<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} --><p class="has-text-align-center nova-eyebrow">พร้อมเริ่มไปด้วยกัน</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">พร้อมยกระดับเว็บไซต์และผลิตภัณฑ์ดิจิทัลของคุณหรือยัง?</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"align":"center","className":"nova-lead"} --><p class="has-text-align-center nova-lead">เล่าเป้าหมายธุรกิจของคุณให้เราฟัง เพื่อรับข้อเสนอและแผนการทำงานที่เหมาะกับกรอบเวลาและงบประมาณ</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">นัดปรึกษาฟรี</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} --><p class="has-text-align-center has-glow-color has-text-color has-small-font-size">หรือโทรคุยกับสตูดิโอของเราโดยตรง: [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',
		]
	);

	// Home EN (10 sections per Visual 2.0 contract)
	$home_en_content = implode(
		"\n\n",
		[
			// 1. Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"verticalAlignment":"center","align":"wide","className":"nova-split"} -->'
			. '<div class="wp-block-columns alignwide are-vertically-aligned-center nova-split">'
			. '<!-- wp:column {"verticalAlignment":"center","className":"nova-stagger"} --><div class="wp-block-column is-vertically-aligned-center nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Booking new projects for Q1 2027</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">Digital products engineered to <mark class="nova-accent-text">move fast</mark></h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Nova Studio is a Bangkok digital product and web studio pairing sharp visual craft with lightweight, resilient engineering built for long-term growth.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Start a Project</a></div><!-- /wp:button -->'
			. '<!-- wp:button {"className":"is-style-ghost-light"} --><div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="' . $url_projects_en . '">View Our Work</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column {"verticalAlignment":"center"} --><div class="wp-block-column is-vertically-aligned-center">'
			. '<!-- wp:group {"layout":{"type":"default"}} --><div class="wp-block-group">'
			. $hero_img_en
			. '<!-- wp:group {"className":"nova-float-chip","layout":{"type":"default"}} --><div class="wp-block-group nova-float-chip">'
			. '<!-- wp:paragraph {"fontSize":"small"} --><p class="has-small-font-size">+42% conversion · Siam Retail</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// 2. Logo marquee
			'<!-- wp:group {"align":"full","backgroundColor":"night-2","className":"nova-section-night","style":{"spacing":{"padding":{"top":"var:preset|spacing|30","bottom":"var:preset|spacing|30"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night has-night-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30)">'
			. '<!-- wp:group {"align":"wide","className":"nova-marquee","layout":{"type":"flex","flexWrap":"nowrap"}} --><div class="wp-block-group alignwide nova-marquee">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Siam Retail</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Aroka Health</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Khao Yai Eco</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">FinFlow</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Mekong Logistics</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Chao Phraya Energy</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Lumphini Capital</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Sathorn BioLabs</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// 3. Services (bento + spotlight)
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Capabilities</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Our core services</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">From brand systems and product interfaces to production WordPress engineering and measurable acquisition growth.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":4,"pages":0,"offset":0,"postType":"nova_service","order":"asc","orderBy":"menu_order","inherit":false},"align":"wide","className":"nova-bento"} -->'
			. '<div class="wp-block-query alignwide nova-bento">'
			. '<!-- wp:post-template -->'
			. '<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:post-excerpt {"excerptLength":20} /-->'
			. '<!-- wp:read-more {"content":"Explore service →"} /-->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 4. Stats (night counters)
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">120+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Projects delivered</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">98%</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Client retention</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">7 years</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">In practice</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">95+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Lighthouse score</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// 5. Projects (base-2, media-zoom, terms + client binding)
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Case studies</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Featured projects</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Commerce storefronts, healthcare apps, and B2B platforms shipped with measurable lift in conversion and speed.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="' . $url_projects_en . '">View all projects</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":4,"pages":0,"offset":0,"postType":"nova_project","order":"desc","orderBy":"date","inherit":false},"align":"wide"} -->'
			. '<div class="wp-block-query alignwide">'
			. '<!-- wp:post-template {"layout":{"type":"grid","columnCount":2}} -->'
			. '<!-- wp:group {"className":"nova-media-zoom","style":{"border":{"radius":"20px"}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-media-zoom" style="border-radius:20px">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /-->'
			. '<!-- wp:post-terms {"term":"nova_project_type","fontSize":"small"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:paragraph {"fontSize":"small","metadata":{"bindings":{"content":{"source":"nova/meta","args":{"key":"nova_client"}}}}} --><p class="has-small-font-size"></p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 6. Process (nova-route)
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Process</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">From kickoff to launch, on rails</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Four predictable stations with weekly staging demos, clear milestones, and zero handoff drift.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:group {"align":"wide","className":"nova-route nova-stagger","layout":{"type":"default"}} --><div class="wp-block-group alignwide nova-route nova-stagger">'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">01</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Discover</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Align on customer journeys, site architecture, and concrete KPIs before sketching a single screen.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">02</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Design</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Craft clickable prototypes and bilingual Thai-English design systems tuned for clarity and contrast.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">03</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Build</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Ship lean, accessible WordPress and app code audited for security and Core Web Vitals.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">04</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Grow</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Train your editors, monitor real-user metrics, and iterate on conversion after go-live.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// 7. Testimonials (night + marquee + glass)
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Client voices</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">What our clients say</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Long-term partnerships with founders, marketing directors, and product leaders across Thailand.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":6,"pages":0,"offset":0,"postType":"nova_testimonial","order":"desc","orderBy":"date","inherit":false},"align":"wide","className":"nova-marquee"} -->'
			. '<div class="wp-block-query alignwide nova-marquee">'
			. '<!-- wp:post-template -->'
			. '<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:post-content /-->'
			. '<!-- wp:post-title {"level":3,"fontSize":"medium"} /-->'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small","metadata":{"bindings":{"content":{"source":"nova/meta","args":{"key":"nova_author_role"}}}}} --><p class="has-glow-color has-text-color has-small-font-size"></p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 8. FAQ (nova-split + 5 core/details)
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Questions</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Frequently asked questions</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Straight answers on timelines, bilingual publishing, design handoffs, and ongoing care.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Ask us directly</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. nova_seed_details_block( 'How long does a typical company website take?', 'Most corporate websites ship in 4 to 6 weeks, covering discovery, UX/UI design, WordPress block theme engineering, performance testing, and team handover.' )
			. nova_seed_details_block( 'Can our team edit both Thai and English content without coding?', 'Yes. Every site is built natively on the WordPress Block Editor with Polylang, so your marketing team can update copy, media, and articles directly.' )
			. nova_seed_details_block( 'Can you build from our existing Figma files?', 'Yes. We regularly collaborate with in-house design teams to translate Figma systems into lean, maintainable WordPress themes and apps.' )
			. nova_seed_details_block( 'What if we do not have final copy or photography ready yet?', 'No problem. We guide information architecture, draft initial messaging, and establish visual direction during the discovery sprint.' )
			. nova_seed_details_block( 'Do you offer ongoing maintenance after launch?', 'We provide monthly care plans covering security updates, automated backups, uptime monitoring, and continuous performance tuning.' )
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// 9. Latest Posts (base-2, 3 posts + blog link)
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Journal</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Latest insights</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Field notes on WordPress block architecture, bilingual Thai-English UX, and Core Web Vitals.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="' . $url_blog_en . '">Read all articles</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":3,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","inherit":false},"align":"wide"} -->'
			. '<div class="wp-block-query alignwide">'
			. '<!-- wp:post-template {"layout":{"type":"grid","columnCount":3}} -->'
			. '<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"16/9"} /-->'
			. '<!-- wp:post-date {"textColor":"contrast-2","fontSize":"small"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:post-excerpt {"excerptLength":20} /-->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// 10. CTA (nova-cta-ring inside nova-section-night)
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">'
			. '<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} --><p class="has-text-align-center nova-eyebrow">Ready when you are</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">Ready to build your next digital product?</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"align":"center","className":"nova-lead"} --><p class="has-text-align-center nova-lead">Tell us about your goals and receive a clear roadmap tailored to your timeline and budget.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Book a Free Consultation</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} --><p class="has-text-align-center has-glow-color has-text-color has-small-font-size">Prefer to talk? Call our Bangkok studio: [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',
		]
	);

	// About TH
	$about_th_content = implode(
		"\n\n",
		[
			// Short Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero nova-hero--short","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero nova-hero--short has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--60)">'
			. '<!-- wp:group {"align":"wide","className":"nova-stagger","layout":{"type":"constrained"}} --><div class="wp-block-group alignwide nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">เกี่ยวกับ Nova Studio</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">สตูดิโอในกรุงเทพฯ ที่ยืนหยัดด้วย<mark class="nova-accent-text">ความประณีตและแม่นยำ</mark></h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">เราทำงานเคียงข้างผู้ก่อตั้งและทีมผลิตภัณฑ์ เพื่อส่งมอบเว็บไซต์และแอปพลิเคชันที่โหลดเร็ว ใช้งานง่าย และเติบโตไปพร้อมธุรกิจได้จริง</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Story in nova-split + studio-night.jpg in nova-frame
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">เรื่องราวของเรา</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">สร้างผลิตภัณฑ์ที่แข็งแรงตั้งแต่วันแรกจนถึงปีที่ห้า</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph --><p>Nova Studio ก่อตั้งขึ้นในกรุงเทพฯ ปี 2019 ด้วยความเชื่อว่าเว็บไซต์และผลิตภัณฑ์ดิจิทัลที่ดีไม่ควรแค่ดูสวยในวันเปิดตัว แต่ต้องโหลดเร็ว อ่านง่ายทั้งภาษาไทยและอังกฤษ และเปิดโอกาสให้ทีมภายในของคุณปรับแก้ต่อยอดเองได้โดยไม่ติดคอขวด</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">เราจับคู่ดีไซเนอร์และวิศวกรระดับซีเนียร์ให้ทำงานร่วมกับคุณโดยตรง ตั้งแต่ขั้นสำรวจความต้องการผู้ใช้งาน ออกแบบระบบดีไซน์ จนถึงวันส่งมอบและดูแลระยะยาว</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:group {"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}},"layout":{"type":"default"}} --><div class="wp-block-group alignwide" style="margin-top:var(--wp--preset--spacing--50)">'
			. $studio_img_th
			. '<!-- wp:group {"className":"nova-float-chip","layout":{"type":"default"}} --><div class="wp-block-group nova-float-chip">'
			. '<!-- wp:paragraph {"fontSize":"small"} --><p class="has-small-font-size">สุขุมวิท กรุงเทพฯ · ก่อตั้งปี 2019</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Values as 3 distinct nova-spotlight cards
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">หลักการทำงาน</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">สามมาตรฐานที่เราไม่ประนีประนอม</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">วิธีคิดที่อยู่เบื้องหลังทุกต้นแบบ ทุกบรรทัดของโค้ด และทุกการส่งมอบให้ทีมลูกค้า</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"primary","fontSize":"xx-large"} --><p class="has-primary-color has-text-color has-xx-large-font-size">1.2 วิ</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">ความเร็วคือหัวใจของงานดีไซน์</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">เราตั้งเป้าหมายเวลาโหลดตั้งแต่ขั้นตอน Wireframe เพื่อให้ทุกหน้าเว็บเปิดติดทันใจแม้บนเครือข่ายมือถือ</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><em>"ความชัดเจนชนะการตกแต่งเกินจำเป็นในทุกหน้าจอ"</em></p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">เรียบคมอย่างมีเป้าหมาย</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">จัดวางไทโปกราฟีไทย-อังกฤษและระดับคอนทราสต์ให้ผู้ใช้เข้าใจคุณค่าของสินค้าตั้งแต่วินาทีแรก</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">อิสระจากการผูกมัด</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">ส่งมอบระบบที่ทีมคุณเป็นเจ้าของจริง</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">พัฒนาบนมาตรฐานเปิด ไม่มีปลั๊กอินหนักเครื่อง พร้อมคู่มือและการอบรมเพื่อให้ทีมคุณบริหารจัดการต่อได้อย่างมั่นใจ</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// Stats counters
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">120+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">โปรเจกต์ที่ส่งมอบจริง</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">98%</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">อัตราการกลับมาใช้บริการซ้ำ</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">7 ปี</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">ประสบการณ์ในสายงาน</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">95+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">คะแนนความเร็ว Lighthouse</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// Team culture
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">วัฒนธรรมการทำงาน</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">ทีมซีเนียร์ขนาดกะทัดรัด สื่อสารตรงไม่ตกหล่น</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph --><p>ทุกโปรเจกต์ดูแลโดยดีไซเนอร์และวิศวกรที่ลงมือสร้างระบบจริงโดยตรง คุณจึงไม่ต้องผ่านหลายชั้นงานหรือรอคำตอบข้ามสัปดาห์เหมือนโครงสร้างเอเจนซีขนาดใหญ่</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">เราประชุมเดโมงานทุกสัปดาห์ทั้งภาษาไทยและอังกฤษ เปิดลิงก์ทดสอบตั้งแต่ช่วงแรก และสรุปทุกการตัดสินใจเป็นลายลักษณ์อักษรให้ติดตามได้ง่าย</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// CTA ring
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">'
			. '<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} --><p class="has-text-align-center nova-eyebrow">ร่วมงานกับเรา</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">อยากทำความรู้จักทีม Nova Studio มากขึ้น?</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"align":"center","className":"nova-lead"} --><p class="has-text-align-center nova-lead">นัดคุยสั้นๆ 30 นาทีเพื่อแลกเปลี่ยนโจทย์และดูว่าเราช่วยต่อยอดผลิตภัณฑ์ของคุณได้อย่างไร</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">ติดต่อเรา</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} --><p class="has-text-align-center has-glow-color has-text-color has-small-font-size">สายตรงสตูดิโอกรุงเทพฯ: [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',
		]
	);

	// About EN
	$about_en_content = implode(
		"\n\n",
		[
			// Short Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero nova-hero--short","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero nova-hero--short has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--60)">'
			. '<!-- wp:group {"align":"wide","className":"nova-stagger","layout":{"type":"constrained"}} --><div class="wp-block-group alignwide nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">About Nova Studio</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">A Bangkok studio built on <mark class="nova-accent-text">precision and craft</mark></h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">We work directly with founders and product leaders to design and engineer fast, durable websites and apps.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Story in nova-split + studio-night.jpg in nova-frame
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Our story</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Built to stay fast long after launch day</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph --><p>Founded in Bangkok in 2019, Nova Studio started with a simple conviction: great digital products should not merely look sharp in a pitch deck—they must load instantaneously, read effortlessly in both Thai and English, and remain easy for your team to evolve.</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">We pair senior designers and engineers directly with client teams from first workshop through production rollout and post-launch optimization.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:group {"align":"wide","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"}}},"layout":{"type":"default"}} --><div class="wp-block-group alignwide" style="margin-top:var(--wp--preset--spacing--50)">'
			. $studio_img_en
			. '<!-- wp:group {"className":"nova-float-chip","layout":{"type":"default"}} --><div class="wp-block-group nova-float-chip">'
			. '<!-- wp:paragraph {"fontSize":"small"} --><p class="has-small-font-size">Sukhumvit, Bangkok · Est. 2019</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Values as 3 distinct nova-spotlight cards
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Principles</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Three standards we never compromise</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">The operating rules behind every prototype, commit, and handover we deliver.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"primary","fontSize":"xx-large"} --><p class="has-primary-color has-text-color has-xx-large-font-size">1.2s</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Speed as a design material</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Performance budgets start at the wireframe stage so pages feel instant on real mobile connections.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><em>"Clarity beats ornament on every screen."</em></p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Restraint with intent</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Bilingual Thai and English typography balanced for legibility, contrast, and calm user decisions.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">ZERO VENDOR LOCK-IN</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Built for your team to own</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Open-source WordPress architecture, documented blocks, and practical handover without bloated page builders.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// Stats counters
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">120+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Projects delivered</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">98%</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Client retention</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">7 years</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">In practice</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph {"className":"nova-counter","fontSize":"display"} --><p class="nova-counter has-display-font-size">95+</p><!-- /wp:paragraph --><!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Lighthouse score</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// Team culture
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Studio culture</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Small senior squads, zero handoff drift</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph --><p>Every engagement is led directly by the designers and engineers writing the code—no account-layer telephone game and no agency overhead slowing decisions down.</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">We run focused weekly demos in Thai or English, share live staging builds early, and document every architectural choice clearly.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// CTA ring
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">'
			. '<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} --><p class="has-text-align-center nova-eyebrow">Work with us</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">Want to build something together?</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"align":"center","className":"nova-lead"} --><p class="has-text-align-center nova-lead">Book a 30-minute intro call to discuss your goals and see how our Bangkok team can help.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Get in Touch</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} --><p class="has-text-align-center has-glow-color has-text-color has-small-font-size">Direct studio line: [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',
		]
	);

	// Service Overview TH
	$services_th_content = implode(
		"\n\n",
		[
			// Short Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero nova-hero--short","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero nova-hero--short has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--60)">'
			. '<!-- wp:group {"align":"wide","className":"nova-stagger","layout":{"type":"constrained"}} --><div class="wp-block-group alignwide nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ภาพรวมบริการ</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">ออกแบบและพัฒนา<mark class="nova-accent-text">ครบจบในทีมเดียว</mark></h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">เราช่วยองค์กรและแบรนด์สมัยใหม่สร้างระบบดิจิทัลที่พร้อมใช้งานจริง ตั้งแต่แบรนด์ เว็บไซต์ แอปพลิเคชัน ไปจนถึง SEO และการเติบโต</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">ขอใบเสนอราคา</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Bento Services Query Loop
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ขอบเขตความเชี่ยวชาญ</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">บริการที่ออกแบบมาเพื่อผลลัพธ์จริง</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">เลือกเริ่มจากบริการเดียวหรือผสานครบวงจรตามระยะการเติบโตของธุรกิจคุณ</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":4,"pages":0,"offset":0,"postType":"nova_service","order":"asc","orderBy":"menu_order","inherit":false},"align":"wide","className":"nova-bento"} -->'
			. '<div class="wp-block-query alignwide nova-bento">'
			. '<!-- wp:post-template -->'
			. '<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:post-excerpt {"excerptLength":22} /-->'
			. '<!-- wp:read-more {"content":"ดูรายละเอียด →"} /-->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// Process route
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ขั้นตอนการทำงาน</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">เส้นทางส่งมอบ 4 สถานี</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">โครงสร้างการทำงานที่ตรวจสอบได้ทุกขั้นตอน ลดความเสี่ยงเรื่องงบบานปลายและงานล่าช้า</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:group {"align":"wide","className":"nova-route nova-stagger","layout":{"type":"default"}} --><div class="wp-block-group alignwide nova-route nova-stagger">'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">01</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">สำรวจ</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">วิเคราะห์ผู้ใช้ โครงสร้างหน้าเว็บ และเป้าหมายทางธุรกิจเพื่อสรุปขอบเขตที่ชัดเจน</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">02</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">ออกแบบ</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">จัดทำต้นแบบ UI/UX และระบบดีไซน์ที่ใช้งานง่ายทั้งบนเดสก์ท็อปและสมาร์ตโฟน</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">03</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">พัฒนา</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">พัฒนาโค้ดสะอาด ทดสอบความเร็ว SEO และความปลอดภัยครบทุกหน้าก่อนเปิดตัว</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">04</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">เติบโต</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">อบรมทีมงาน ส่งมอบคู่มือ และดูแลอัปเดตระบบอย่างต่อเนื่องหลังเปิดใช้งานจริง</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Pricing hints as 3 nova-glass cards
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">กรอบงบประมาณเบื้องต้น</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">ราคาเริ่มต้นที่โปร่งใส</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">ทุกใบเสนอราคาปรับให้ตรงกับขอบเขตงานจริง แบ่งงวดชัดเจน ไม่มีค่าใช้จ่ายแอบแฝง</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">4–6 สัปดาห์</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">เว็บไซต์องค์กรและแบรนด์</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><strong>เริ่มต้น 45,000 บาท</strong></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow"} --><p class="has-glow-color has-text-color">ออกแบบและพัฒนา Block Theme สองภาษา ตั้งค่า SEO พื้นฐาน และอบรมทีมแก้ไขเนื้อหา</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"is-style-ghost-light"} --><div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">ขอรายละเอียดขอบเขตงาน</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">8–12 สัปดาห์</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">ผลิตภัณฑ์ดิจิทัลและแอปมือถือ</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><strong>เริ่มต้น 120,000 บาท</strong></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow"} --><p class="has-glow-color has-text-color">ต้นแบบ UX ที่กดทดลองได้ พัฒนาแอป iOS/Android หรือเว็บแอป เชื่อมต่อ API และนำขึ้นสโตร์</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">เริ่มวิเคราะห์โจทย์</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">ดูแลรายเดือน</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">การเติบโต SEO และดูแลระบบ</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><strong>เริ่มต้น 25,000 บาท/เดือน</strong></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow"} --><p class="has-glow-color has-text-color">ปรับปรุง Conversion ทำคอนเทนต์ SEO สองภาษา สำรองข้อมูลอัตโนมัติ และดูแลความปลอดภัย</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"is-style-ghost-light"} --><div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">ดูแพ็กเกจรายเดือน</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// FAQ
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">คำถามเกี่ยวกับบริการ</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">ข้อสงสัยที่พบบ่อยก่อนเริ่มงาน</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">สามารถปรับขอบเขตงานให้สอดคล้องกับทีมภายในและแผนเปิดตัวขององค์กรได้เสมอ</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. nova_seed_details_block( 'สามารถเลือกใช้เฉพาะบางบริการ เช่น ออกแบบอย่างเดียวได้ไหม?', 'ได้ครับ เราสามารถปรับขอบเขตงานให้เหมาะกับทีมของคุณ ไม่ว่าจะเป็นการออกแบบระบบดีไซน์ หรือพัฒนาต่อจากไฟล์ Figma ที่มีอยู่แล้ว' )
			. nova_seed_details_block( 'การชำระเงินแบ่งงวดอย่างไร?', 'โดยทั่วไปแบ่งชำระ 3 งวดตามความคืบหน้าของงาน: เริ่มโปรเจกต์ 40%, อนุมัติแบบดีไซน์ 30%, และส่งมอบเปิดใช้งานจริง 30%' )
			. nova_seed_details_block( 'ทีมของเราจะเป็นเจ้าของโค้ดและโดเมนทั้งหมดใช่ไหม?', 'ใช่ครับ ซอร์สโค้ด โดเมน บัญชีโฮสติ้ง และไฟล์ออกแบบทั้งหมดส่งมอบเป็นกรรมสิทธิ์ของบริษัทคุณ 100%' )
			. nova_seed_details_block( 'หลังเปิดตัวแล้วมีระยะเวลารับประกันงานหรือไม่?', 'ทุกโปรเจกต์มาพร้อมการรับประกันแก้ไขบั๊ก 60 วันหลังเปิดใช้งานจริง พร้อมทางเลือกแพ็กเกจดูแลรายเดือนในระยะยาว' )
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// CTA ring
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">'
			. '<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} --><p class="has-text-align-center nova-eyebrow">เริ่มต้นง่ายๆ</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">ไม่แน่ใจว่าควรเริ่มจากบริการไหน?</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"align":"center","className":"nova-lead"} --><p class="has-text-align-center nova-lead">ส่งโจทย์คร่าวๆ มาคุยกับเราก่อน เราช่วยประเมินขอบเขตและจัดลำดับความสำคัญให้ฟรี</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_th . '">นัดปรึกษาฟรี</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} --><p class="has-text-align-center has-glow-color has-text-color has-small-font-size">สายตรงสตูดิโอกรุงเทพฯ: [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',
		]
	);

	// Service Overview EN
	$services_en_content = implode(
		"\n\n",
		[
			// Short Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero nova-hero--short","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero nova-hero--short has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--60)">'
			. '<!-- wp:group {"align":"wide","className":"nova-stagger","layout":{"type":"constrained"}} --><div class="wp-block-group alignwide nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Services</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">Design and engineering <mark class="nova-accent-text">end to end</mark></h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">We help ambitious organizations ship brand systems, fast websites, mobile apps, and growth programs under one roof.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Request a Proposal</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Bento Services Query Loop
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Capabilities</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Focused services built for outcomes</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Engage us for a single focused sprint or combine disciplines across brand, product, and growth.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:query {"query":{"perPage":4,"pages":0,"offset":0,"postType":"nova_service","order":"asc","orderBy":"menu_order","inherit":false},"align":"wide","className":"nova-bento"} -->'
			. '<div class="wp-block-query alignwide nova-bento">'
			. '<!-- wp:post-template -->'
			. '<!-- wp:group {"className":"nova-spotlight","backgroundColor":"base","borderColor":"outline","style":{"border":{"width":"1px","radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|30","right":"var:preset|spacing|30","bottom":"var:preset|spacing|30","left":"var:preset|spacing|30"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-spotlight has-border-color has-outline-border-color has-base-background-color has-background" style="border-width:1px;border-radius:20px;padding-top:var(--wp--preset--spacing--30);padding-right:var(--wp--preset--spacing--30);padding-bottom:var(--wp--preset--spacing--30);padding-left:var(--wp--preset--spacing--30)">'
			. '<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3"} /-->'
			. '<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"large"} /-->'
			. '<!-- wp:post-excerpt {"excerptLength":22} /-->'
			. '<!-- wp:read-more {"content":"Explore service →"} /-->'
			. '</div><!-- /wp:group -->'
			. '<!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
			. '</div><!-- /wp:group -->',

			// Process route
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Process</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Four stations from brief to launch</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">A clear, repeatable delivery track that keeps timelines predictable and stakeholders aligned.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:group {"align":"wide","className":"nova-route nova-stagger","layout":{"type":"default"}} --><div class="wp-block-group alignwide nova-route nova-stagger">'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">01</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Discover</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Align on audience needs, site architecture, and clear success metrics.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">02</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Design</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Interactive prototypes crafted for clarity across desktop and mobile screens.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">03</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Build</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Clean, accessible implementation tested for Core Web Vitals and security.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '<!-- wp:group {"className":"nova-route__stop","layout":{"type":"default"}} --><div class="wp-block-group nova-route__stop"><!-- wp:paragraph {"textColor":"primary","fontSize":"small"} --><p class="has-primary-color has-text-color has-small-font-size">04</p><!-- /wp:paragraph --><!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Grow</h3><!-- /wp:heading --><!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Team training, documentation, and proactive post-launch optimization.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Pricing hints as 3 nova-glass cards
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Engagement guides</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Transparent starting ranges</h2><!-- /wp:heading -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Every proposal is tailored to your exact deliverables with fixed milestones and zero hidden retainers.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '<!-- wp:columns {"align":"wide","className":"nova-stagger"} --><div class="wp-block-columns alignwide nova-stagger">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">4–6 weeks</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Corporate Web &amp; Brand</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><strong>From THB 45,000</strong></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow"} --><p class="has-glow-color has-text-color">Bilingual block theme, brand alignment, technical SEO setup, and full editor training.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"is-style-ghost-light"} --><div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Request scope</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">8–12 weeks</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Product &amp; Mobile App</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><strong>From THB 120,000</strong></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow"} --><p class="has-glow-color has-text-color">Clickable UX prototypes, iOS/Android or web app build, API integration, and store launch.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Start discovery</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} --><div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"textColor":"glow","fontSize":"small"} --><p class="has-glow-color has-text-color has-small-font-size">Monthly retainer</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">Growth, SEO &amp; Care</h3><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"fontSize":"large"} --><p class="has-large-font-size"><strong>From THB 25,000/mo</strong></p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"textColor":"glow"} --><p class="has-glow-color has-text-color">Ongoing conversion optimization, bilingual content SEO, automated backups, and security updates.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"is-style-ghost-light"} --><div class="wp-block-button is-style-ghost-light"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Explore retainers</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// FAQ
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Service FAQs</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Common questions on scope &amp; billing</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">We tailor every engagement to complement your in-house team and launch calendar.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. nova_seed_details_block( 'Can we engage Nova Studio for design-only or development-only work?', 'Yes. We regularly collaborate with in-house teams—either delivering a Figma design system or building directly from your existing designs.' )
			. nova_seed_details_block( 'How are project milestones billed?', 'Standard projects follow a 40 / 30 / 30 milestone schedule: project kickoff, design approval, and production launch.' )
			. nova_seed_details_block( 'Do we own 100% of the code, design files, and hosting accounts?', 'Yes. All source code, Figma files, domains, and infrastructure accounts are delivered under your organization ownership.' )
			. nova_seed_details_block( 'Is post-launch warranty included?', 'Every build includes a 60-day post-launch warranty covering bug fixes, alongside optional monthly care retainers.' )
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// CTA ring
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-section-night nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-section-night nova-reveal has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:group {"align":"wide","backgroundColor":"night-2","className":"nova-cta-ring","style":{"border":{"radius":"24px"},"spacing":{"padding":{"top":"var:preset|spacing|60","right":"var:preset|spacing|50","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignwide nova-cta-ring has-night-2-background-color has-background" style="border-radius:24px;padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)">'
			. '<!-- wp:paragraph {"align":"center","className":"nova-eyebrow"} --><p class="has-text-align-center nova-eyebrow">Easy kickoff</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">Not sure which service fits best?</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"align":"center","className":"nova-lead"} --><p class="has-text-align-center nova-lead">Share a short brief and we will recommend a focused scope and timeline at no cost.</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-glow"} --><div class="wp-block-button is-style-glow"><a class="wp-block-button__link wp-element-button" href="' . $url_contact_en . '">Book a Free Consultation</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '<!-- wp:paragraph {"align":"center","textColor":"glow","fontSize":"small"} --><p class="has-text-align-center has-glow-color has-text-color has-small-font-size">Direct studio line: [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',
		]
	);

	// Contact TH
	$contact_th_content = implode(
		"\n\n",
		[
			// Short Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero nova-hero--short","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero nova-hero--short has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--60)">'
			. '<!-- wp:group {"align":"wide","className":"nova-stagger","layout":{"type":"constrained"}} --><div class="wp-block-group alignwide nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ติดต่อเรา</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">มาวางแผนโปรเจกต์<mark class="nova-accent-text">เปิดตัวครั้งถัดไป</mark>ด้วยกัน</h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">มีโปรเจกต์ที่กำลังวางแผนหรืออยากขอคำปรึกษาเบื้องต้น? ส่งข้อความมาได้เลย ทีมงานของเราติดต่อกลับภายใน 1 วันทำการ</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Split glass panels (left: company info, right: form)
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ช่องทางติดต่อโดยตรง</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">สตูดิโอกรุงเทพฯ</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">เปิดทำการวันจันทร์–ศุกร์ เวลา 09:30–18:30 น. ยินดีนัดประชุมทั้งออนไลน์และที่สตูดิโอสุขุมวิท</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>โทรศัพท์:</strong> [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>อีเมล:</strong> [nova_company key="email"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>LINE:</strong> [nova_company key="line_id"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>ที่อยู่:</strong> [nova_company key="address"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="https://maps.google.com/?q=13.7367,100.5612" target="_blank" rel="noreferrer noopener">เปิดแผนที่ Google Maps</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:heading --><h2 class="wp-block-heading">ส่งรายละเอียดโปรเจกต์</h2><!-- /wp:heading -->'
			. '<!-- wp:shortcode -->[nova_contact]<!-- /wp:shortcode -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// Small FAQ
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">ก่อนส่งข้อความ</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">คำถามเบื้องต้น</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">ข้อมูลสั้นๆ ที่ช่วยให้เราเตรียมข้อเสนอเบื้องต้นให้คุณได้ตรงจุดตั้งแต่การคุยครั้งแรก</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. nova_seed_details_block( 'ควรเตรียมข้อมูลอะไรบ้างก่อนทักมาคุย?', 'เพียงเป้าหมายหลักของโปรเจกต์ ช่วงเวลาที่อยากเปิดตัว และงบประมาณคร่าวๆ ก็เพียงพอสำหรับนัดคุยเบื้องต้นแล้วครับ' )
			. nova_seed_details_block( 'ทีมงานตอบกลับภายในกี่ชั่วโมง?', 'เราตอบกลับทุกข้อความภายใน 1 วันทำการ พร้อมนัดเวลาคุยออนไลน์หรือพบกันที่สตูดิโอตามสะดวก' )
			. nova_seed_details_block( 'รับงานจากบริษัทนอกกรุงเทพฯ หรือต่างประเทศไหม?', 'รับครับ เรามีประสบการณ์ทำงานออนไลน์กับลูกค้าทั้งในต่างจังหวัดและต่างประเทศ โดยสื่อสารได้คล่องทั้งภาษาไทยและอังกฤษ' )
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',
		]
	);

	// Contact EN
	$contact_en_content = implode(
		"\n\n",
		[
			// Short Hero
			'<!-- wp:group {"align":"full","backgroundColor":"night","className":"nova-hero nova-hero--short","style":{"spacing":{"padding":{"top":"var:preset|spacing|80","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-hero nova-hero--short has-night-background-color has-background" style="padding-top:var(--wp--preset--spacing--80);padding-bottom:var(--wp--preset--spacing--60)">'
			. '<!-- wp:group {"align":"wide","className":"nova-stagger","layout":{"type":"constrained"}} --><div class="wp-block-group alignwide nova-stagger">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Contact</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":1,"className":"nova-display"} --><h1 class="wp-block-heading nova-display">Let us map out your <mark class="nova-accent-text">next launch</mark></h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">Planning a new website, app, or brand refresh? Send us a message and our Bangkok team will reply within one business day.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:group -->',

			// Split glass panels (left: company info, right: form)
			'<!-- wp:group {"align":"full","backgroundColor":"base-2","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-2-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Direct channels</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Bangkok studio</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"textColor":"contrast-2"} --><p class="has-contrast-2-color has-text-color">Monday–Friday, 09:30–18:30 ICT. Available for video calls or in-person workshops in Sukhumvit.</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>Phone:</strong> [nova_company key="phone"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>Email:</strong> [nova_company key="email"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>LINE:</strong> [nova_company key="line_id"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p><strong>Address:</strong> [nova_company key="address"]</p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons">'
			. '<!-- wp:button {"className":"is-style-outline"} --><div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="https://maps.google.com/?q=13.7367,100.5612" target="_blank" rel="noreferrer noopener">Open in Google Maps</a></div><!-- /wp:button -->'
			. '</div><!-- /wp:buttons -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:group {"className":"nova-glass","style":{"border":{"radius":"20px"},"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->'
			. '<div class="wp-block-group nova-glass" style="border-radius:20px;padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Send us a message</h2><!-- /wp:heading -->'
			. '<!-- wp:shortcode -->[nova_contact]<!-- /wp:shortcode -->'
			. '</div><!-- /wp:group -->'
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',

			// Small FAQ
			'<!-- wp:group {"align":"full","backgroundColor":"base","className":"nova-reveal","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<div class="wp-block-group alignfull nova-reveal has-base-background-color has-background" style="padding-top:var(--wp--preset--spacing--70);padding-bottom:var(--wp--preset--spacing--70)">'
			. '<!-- wp:columns {"align":"wide","className":"nova-split"} --><div class="wp-block-columns alignwide nova-split">'
			. '<!-- wp:column --><div class="wp-block-column">'
			. '<!-- wp:paragraph {"className":"nova-eyebrow"} --><p class="nova-eyebrow">Before you write</p><!-- /wp:paragraph -->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">Quick answers</h2><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"className":"nova-lead"} --><p class="nova-lead">A few helpful details so we can make our first conversation immediately productive.</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column">'
			. nova_seed_details_block( 'What should we include in our initial message?', 'Your core business goal, target launch window, and a rough budget range are plenty for us to prepare an informed first call.' )
			. nova_seed_details_block( 'How quickly will someone get back to us?', 'We respond to every inquiry within one business day with suggested times for a 30-minute discovery call.' )
			. nova_seed_details_block( 'Do you work with clients outside Bangkok?', 'Yes. We collaborate remotely with teams across Thailand, Southeast Asia, and international time zones in both English and Thai.' )
			. '</div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->'
			. '</div><!-- /wp:group -->',
		]
	);

	$redesigned_contents = [
		'home'             => [
			'th' => $home_th_content,
			'en' => $home_en_content,
		],
		'about'            => [
			'th' => $about_th_content,
			'en' => $about_en_content,
		],
		'service-overview' => [
			'th' => $services_th_content,
			'en' => $services_en_content,
		],
		'contact'          => [
			'th' => $contact_th_content,
			'en' => $contact_en_content,
		],
	];

	foreach ( $redesigned_contents as $key => $langs ) {
		foreach ( [ 'th', 'en' ] as $lang ) {
			$post_id     = $pages[ $key ][ $lang ] ?? 0;
			$was_created = $page_created[ $key ][ $lang ] ?? false;
			if ( $post_id <= 0 ) {
				continue;
			}
			if ( $was_created || $refresh_pages ) {
				$updated = wp_update_post(
					wp_slash(
						[
							'ID'           => $post_id,
							'post_content' => $langs[ $lang ],
						]
					),
					true
				);
				if ( is_wp_error( $updated ) ) {
					nova_seed_warn( sprintf( 'Failed to update page %s (%s): %s', $key, $lang, $updated->get_error_message() ) );
				} elseif ( ! $was_created && $refresh_pages ) {
					++$nova_seed_stats['updated'];
				}
			}
		}
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 3A (Pages) failed: ' . $e->getMessage() );
}

// 3B. Services (4 x TH + EN)
try {
	$services_data = [
		[
			'image'      => 'service-1.jpg',
			'icon'       => 'dashicons-desktop',
			'menu_order' => 1,
			'th'         => [
				'slug'       => 'web-design-th',
				'title'      => 'ออกแบบและพัฒนาเว็บไซต์',
				'excerpt'    => 'เว็บไซต์บริษัทและแลนดิ้งเพจที่โหลดเร็ว รองรับมือถือทุกขนาด และแก้ไขเนื้อหาได้เองผ่าน WordPress Block Editor',
				'price_from' => 'เริ่มต้น 45,000 บาท',
				'paragraphs' => [
					'เราออกแบบและพัฒนาเว็บไซต์โดยยึดประสบการณ์ของผู้ใช้งานเป็นศูนย์กลาง ตั้งแต่การวางโครงสร้างข้อมูลที่อ่านง่าย การออกแบบหน้าตาให้สะท้อนตัวตนของแบรนด์ ไปจนถึงการเลือกใช้ฟอนต์ภาษาไทยและอังกฤษที่คมชัดทุกหน้าจอ',
					'ทุกโปรเจกต์พัฒนาด้วยสถาปัตยกรรม Block Theme รุ่นใหม่ของ WordPress ไม่มีปลั๊กอินหนักเครื่อง ทำให้เว็บไซต์ทำคะแนน Core Web Vitals ได้ยอดเยี่ยม รองรับ SEO พื้นฐานครบถ้วน และพร้อมขยายเป็นหลายภาษาได้ทันที',
					'ก่อนส่งมอบเราทดสอบการแสดงผลบนเบราว์เซอร์หลัก ตรวจสอบความปลอดภัย พร้อมจัดอบรมการใช้งานให้ทีมของคุณสามารถเพิ่มบทความ เปลี่ยนภาพ หรือปรับข้อความได้ด้วยตัวเองอย่างคล่องตัว',
				],
			],
			'en'         => [
				'slug'       => 'web-design',
				'title'      => 'Web Design & Development',
				'excerpt'    => 'Fast, responsive corporate websites and landing pages built natively on the WordPress Block Editor.',
				'price_from' => 'From THB 45,000',
				'paragraphs' => [
					'We craft corporate websites and high-converting landing pages grounded in clear information architecture, thoughtful typography, and responsive layouts that look sharp on every screen size.',
					'Every site is engineered as a lightweight WordPress block theme without bloated page builders—delivering strong Core Web Vitals, clean semantic markup for SEO, and effortless bilingual publishing.',
					'Before launch we run cross-browser QA, security hardening, and a hands-on handover session so your team can update pages, publish articles, and manage media independently.',
				],
			],
		],
		[
			'image'      => 'service-2.jpg',
			'icon'       => 'dashicons-smartphone',
			'menu_order' => 2,
			'th'         => [
				'slug'       => 'mobile-app-th',
				'title'      => 'พัฒนาแอปพลิเคชันมือถือ',
				'excerpt'    => 'ออกแบบและพัฒนาแอปพลิเคชัน iOS และ Android ที่ลื่นไหล เชื่อมต่อระบบหลังบ้านและ API ขององค์กรอย่างปลอดภัย',
				'price_from' => 'เริ่มต้น 120,000 บาท',
				'paragraphs' => [
					'ไม่ว่าจะเป็นแอปสำหรับลูกค้าสมาชิก ระบบจองบริการ หรือแอปทำงานภายในองค์กร เราเริ่มต้นจากการทำ User Journey และต้นแบบที่กดทดลองใช้ได้จริง เพื่อยืนยันความเข้าใจร่วมกันก่อนลงมือเขียนโค้ด',
					'ทีมวิศวกรของเราพัฒนาแอปที่รองรับทั้ง iOS และ Android ด้วยโค้ดฐานเดียวที่ดูแลรักษาง่าย พร้อมเชื่อมต่อ API ระบบชำระเงิน การแจ้งเตือน และระบบยืนยันตัวตนตามมาตรฐานความปลอดภัย',
					'เราดูแลครบขั้นตอนตั้งแต่การทดสอบกับผู้ใช้งานจริง การเตรียมเอกสารส่งขึ้น App Store และ Google Play ไปจนถึงการติดตามสถิติการใช้งานหลังเปิดตัว',
				],
			],
			'en'         => [
				'slug'       => 'mobile-app',
				'title'      => 'Mobile App Development',
				'excerpt'    => 'Smooth iOS and Android applications integrated securely with your backend APIs and business workflows.',
				'price_from' => 'From THB 120,000',
				'paragraphs' => [
					'Whether you are launching a customer loyalty app, booking platform, or internal operations tool, we start with user journeys and clickable prototypes to validate flows early.',
					'Our engineers build maintainable cross-platform iOS and Android apps connected cleanly to your APIs, payment gateways, push notifications, and authentication services.',
					'We support you through usability testing, App Store and Google Play submissions, and post-launch analytics so every release improves retention.',
				],
			],
		],
		[
			'image'      => 'service-3.jpg',
			'icon'       => 'dashicons-art',
			'menu_order' => 3,
			'th'         => [
				'slug'       => 'branding-th',
				'title'      => 'ออกแบบอัตลักษณ์แบรนด์',
				'excerpt'    => 'สร้างภาพลักษณ์แบรนด์ให้จดจำได้ง่าย ด้วยโลโก้ ชุดสี ไทโปกราฟี และคู่มือ Brand Guidelines ที่นำไปใช้ได้จริงทุกสื่อ',
				'price_from' => 'เริ่มต้น 35,000 บาท',
				'paragraphs' => [
					'แบรนด์ที่แข็งแรงช่วยให้ลูกค้าตัดสินใจเลือกคุณได้ง่ายขึ้น เราช่วยวางตำแหน่งแบรนด์ วิเคราะห์คู่แข่ง และถอดบุคลิกของธุรกิจออกมาเป็นภาษาภาพที่สอดคล้องกันทั้งออนไลน์และออฟไลน์',
					'สิ่งที่ส่งมอบครอบคลุมโลโก้หลักและโลโก้รอง ระบบสี คู่ฟอนต์ภาษาไทย-อังกฤษ ไอคอน และเทมเพลตสื่อโซเชียลหรือพรีเซนเทชันที่ทีมการตลาดหยิบไปใช้ต่อได้ทันที',
					'ทุกชิ้นงานมาพร้อมคู่มือ Brand Guidelines ที่ชัดเจน ช่วยให้ไม่ว่าใครจะออกแบบสื่อในอนาคต ภาพลักษณ์ของแบรนด์ก็จะยังคงคมชัดและเป็นหนึ่งเดียวกันเสมอ',
				],
			],
			'en'         => [
				'slug'       => 'branding',
				'title'      => 'Brand Identity & Design Systems',
				'excerpt'    => 'Memorable visual identities with logos, color systems, typography, and practical brand guidelines.',
				'price_from' => 'From THB 35,000',
				'paragraphs' => [
					'A cohesive brand earns trust before a single sales call. We clarify your positioning, audit competitors, and translate your company personality into a distinctive visual language.',
					'Deliverables include primary and secondary logos, color palettes, bilingual Thai-English typography pairings, iconography, and ready-to-use social and deck templates.',
					'Everything is documented in a practical Brand Guidelines manual so internal teams and external partners stay consistent as your brand grows.',
				],
			],
		],
		[
			'image'      => 'service-4.jpg',
			'icon'       => 'dashicons-chart-line',
			'menu_order' => 4,
			'th'         => [
				'slug'       => 'digital-marketing-th',
				'title'      => 'การตลาดดิจิทัลและ SEO',
				'excerpt'    => 'เพิ่มผู้เข้าชมคุณภาพและยอดติดต่อจากลูกค้าเป้าหมาย ด้วยการปรับแต่ง SEO เชิงเทคนิค คอนเทนต์ และแคมเปญโฆษณา',
				'price_from' => 'เริ่มต้น 25,000 บาท/เดือน',
				'paragraphs' => [
					'เว็บไซต์ที่ดีย่อมต้องมีผู้ค้นพบ เราวางแผน SEO ทั้งเชิงเทคนิคและเชิงเนื้อหา ตั้งแต่วิเคราะห์คำค้นหาของลูกค้าไทยและต่างชาติ ปรับโครงสร้างหัวข้อ ไปจนถึงการติดวัดผล Conversion อย่างแม่นยำ',
					'ควบคู่กับการทำคอนเทนต์ให้ความรู้และแคมเปญโฆษณาบน Search และ Social Media ที่เน้นผลตอบแทนคุ้มค่า ไม่ใช่วัดเพียงยอดการมองเห็นอย่างเดียว',
					'ทุกสิ้นเดือนคุณจะได้รับรายงานสรุปที่อ่านเข้าใจง่าย พร้อมข้อเสนอแนะเชิงปฏิบัติเพื่อปรับปรุงหน้าแลนดิ้งเพจและขยายผลลัพธ์อย่างต่อเนื่อง',
				],
			],
			'en'         => [
				'slug'       => 'digital-marketing',
				'title'      => 'Digital Marketing & SEO',
				'excerpt'    => 'Attract qualified traffic and leads through technical SEO, content strategy, and conversion-focused campaigns.',
				'price_from' => 'From THB 25,000/mo',
				'paragraphs' => [
					'A fast website deserves qualified traffic. We combine technical SEO audits, bilingual keyword research, and clean conversion tracking so you know exactly which channels drive inquiries.',
					'Alongside organic growth, we plan content calendars and search/social campaigns focused on qualified leads and measurable return on ad spend rather than vanity metrics.',
					'Monthly reports translate performance data into clear next steps for landing-page optimization and sustained growth.',
				],
			],
		],
	];

	foreach ( $services_data as $item ) {
		$thumb_id = $images[ $item['image'] ] ?? 0;
		$ids      = [];
		foreach ( [ 'th', 'en' ] as $lang ) {
			$d       = $item[ $lang ];
			$content = '';
			foreach ( $d['paragraphs'] as $p ) {
				$content .= '<!-- wp:paragraph --><p>' . esc_html( $p ) . '</p><!-- /wp:paragraph -->' . "\n\n";
			}
			$ids[ $lang ] = nova_seed_upsert_post(
				'nova_service',
				$d['slug'],
				$lang,
				[
					'post_title'   => $d['title'],
					'post_excerpt' => $d['excerpt'],
					'post_content' => trim( $content ),
					'menu_order'   => $item['menu_order'],
				],
				$thumb_id,
				[
					'nova_icon'       => $item['icon'],
					'nova_price_from' => $d['price_from'],
				]
			);
		}
		nova_seed_link_posts( $ids['th'], $ids['en'] );
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 3B (Services) failed: ' . $e->getMessage() );
}

// 3C. Project Type Taxonomy + Projects (4 x TH + EN)
try {
	$project_type_specs = [
		'website'    => [
			'th' => [ 'name' => 'เว็บไซต์', 'slug' => 'website-th' ],
			'en' => [ 'name' => 'Website', 'slug' => 'website' ],
		],
		'mobile_app' => [
			'th' => [ 'name' => 'แอปพลิเคชันมือถือ', 'slug' => 'mobile-app-type-th' ],
			'en' => [ 'name' => 'Mobile App', 'slug' => 'mobile-app-type' ],
		],
		'ecommerce'  => [
			'th' => [ 'name' => 'อีคอมเมิร์ซ', 'slug' => 'ecommerce-th' ],
			'en' => [ 'name' => 'E-commerce', 'slug' => 'ecommerce' ],
		],
	];

	$project_types = [];
	foreach ( $project_type_specs as $key => $spec ) {
		$th_term = nova_seed_upsert_term( 'nova_project_type', $spec['th']['name'], $spec['th']['slug'], 'th' );
		$en_term = nova_seed_upsert_term( 'nova_project_type', $spec['en']['name'], $spec['en']['slug'], 'en' );
		nova_seed_link_terms( $th_term, $en_term );
		$project_types[ $key ] = [ 'th' => $th_term, 'en' => $en_term ];
	}

	$projects_data = [
		[
			'image' => 'project-1.jpg',
			'year'  => 2026,
			'url'   => 'https://example.com/siam-retail',
			'types' => [ 'ecommerce', 'website' ],
			'th'    => [
				'slug'    => 'siam-retail-ecommerce-th',
				'title'   => 'แพลตฟอร์มอีคอมเมิร์ซ Siam Retail',
				'client'  => 'Siam Retail Group',
				'excerpt' => 'ปรับโฉมร้านค้าออนไลน์พร้อมระบบค้นหาสินค้าที่รวดเร็ว ช่วยเพิ่มอัตราการสั่งซื้อบนมือถือขึ้น 42%',
				'content' => '<!-- wp:paragraph --><p>Siam Retail ต้องการปรับปรุงร้านค้าออนไลน์เดิมที่โหลดช้าและใช้งานยากบนมือถือ ทีม Nova Studio ได้วางโครงสร้างหมวดหมู่สินค้าใหม่ ออกแบบขั้นตอนชำระเงินให้จบภายใน 2 หน้าจอ และปรับแต่งความเร็วภาพรวมจนโหลดเสร็จภายใน 1.5 วินาที</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>หลังเปิดใช้งาน 3 เดือน อัตราการสั่งซื้อผ่านสมาร์ตโฟนเพิ่มขึ้น 42% และทีมบริหารสินค้าสามารถจัดโปรโมชันหน้าแรกเองได้ทันทีโดยไม่ต้องรอฝ่ายไอที</p><!-- /wp:paragraph -->',
			],
			'en'    => [
				'slug'    => 'siam-retail-ecommerce',
				'title'   => 'Siam Retail E-commerce Platform',
				'client'  => 'Siam Retail Group',
				'excerpt' => 'Redesigned online storefront with instant filtering and streamlined mobile checkout, lifting conversion by 42%.',
				'content' => '<!-- wp:paragraph --><p>Siam Retail needed to replace a sluggish legacy storefront that struggled on mobile devices. Nova Studio rebuilt the catalog navigation, condensed checkout into two clear steps, and optimized page load times to under 1.5 seconds.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>Within three months of launch, mobile conversion climbed 42% and merchandisers gained full control over seasonal campaigns without engineering bottlenecks.</p><!-- /wp:paragraph -->',
			],
		],
		[
			'image' => 'project-2.jpg',
			'year'  => 2025,
			'url'   => 'https://example.com/aroka-health',
			'types' => [ 'mobile_app' ],
			'th'    => [
				'slug'    => 'aroka-health-app-th',
				'title'   => 'แอปพลิเคชันนัดหมายแพทย์ Aroka Health',
				'client'  => 'Aroka Wellness Clinic',
				'excerpt' => 'แอปมือถือสำหรับจองคิวแพทย์ ดูประวัติการตรวจ และรับการแจ้งเตือนนัดหมายแบบเรียลไทม์',
				'content' => '<!-- wp:paragraph --><p>Aroka Wellness Clinic ต้องการลดภาระงานของเคาน์เตอร์รับนัดและมอบประสบการณ์ที่สะดวกสบายยิ่งขึ้นให้ผู้รับบริการ เราออกแบบแอปพลิเคชันที่เน้นตัวอักษรอ่านง่าย ขั้นตอนการจองไม่ซับซ้อน และเชื่อมต่อกับตารางแพทย์ของคลินิกแบบเรียลไทม์</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>ระบบแจ้งเตือนอัตโนมัติก่อนวันนัดช่วยลดอัตราการไม่มาตามนัดลง 31% และได้รับคะแนนรีวิว 4.9 ดาวบนทั้ง App Store และ Google Play</p><!-- /wp:paragraph -->',
			],
			'en'    => [
				'slug'    => 'aroka-health-app',
				'title'   => 'Aroka Health Patient Mobile App',
				'client'  => 'Aroka Wellness Clinic',
				'excerpt' => 'iOS and Android appointment booking, visit history, and automated clinic reminders.',
				'content' => '<!-- wp:paragraph --><p>Aroka Wellness Clinic wanted to reduce front-desk phone volume while giving patients effortless control over bookings. We designed an accessible mobile app synced in real time with doctor availability.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>Automated reminders cut no-show rates by 31%, and the app maintains a 4.9-star rating across both App Store and Google Play.</p><!-- /wp:paragraph -->',
			],
		],
		[
			'image' => 'project-3.jpg',
			'year'  => 2025,
			'url'   => 'https://example.com/khaoyai-eco-resort',
			'types' => [ 'website' ],
			'th'    => [
				'slug'    => 'khaoyai-eco-resort-th',
				'title'   => 'เว็บไซต์สองภาษา Khao Yai Eco Resort',
				'client'  => 'Khao Yai Eco Hospitality',
				'excerpt' => 'เว็บไซต์โรงแรมสไตล์ธรรมชาติที่เชื่อมระบบจองห้องพักตรง เพิ่มยอดจองตรงผ่านเว็บไซต์ 58%',
				'content' => '<!-- wp:paragraph --><p>Khao Yai Eco Resort ต้องการลดการพึ่งพาตัวแทนจองห้องพักและสื่อสารเรื่องราวความยั่งยืนของรีสอร์ตให้นักท่องเที่ยวทั้งไทยและต่างชาติได้สัมผัส เราสร้างเว็บไซต์สองภาษาที่เล่าเรื่องด้วยภาพถ่ายธรรมชาติและผสานปุ่มจองห้องพักที่เข้าถึงง่ายในทุกหน้า</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>ผลลัพธ์คือยอดจองตรงผ่านเว็บไซต์เพิ่มขึ้น 58% ภายในไตรมาสแรก และเวลาที่ผู้เยี่ยมชมอยู่บนหน้าเว็บไซต์เพิ่มขึ้นเกือบสองเท่า</p><!-- /wp:paragraph -->',
			],
			'en'    => [
				'slug'    => 'khaoyai-eco-resort',
				'title'   => 'Khao Yai Eco Resort Bilingual Website',
				'client'  => 'Khao Yai Eco Hospitality',
				'excerpt' => 'Editorial bilingual resort website with direct booking integration, growing direct reservations by 58%.',
				'content' => '<!-- wp:paragraph --><p>Khao Yai Eco Resort aimed to grow direct bookings while showcasing its sustainability story to local and international travelers. We crafted a fast bilingual website pairing calm editorial layouts with seamless booking entry points.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>Direct bookings rose 58% in the first quarter after launch, accompanied by nearly double the average session duration.</p><!-- /wp:paragraph -->',
			],
		],
		[
			'image' => 'project-4.jpg',
			'year'  => 2024,
			'url'   => 'https://example.com/finflow-portal',
			'types' => [ 'website', 'ecommerce' ],
			'th'    => [
				'slug'    => 'finflow-b2b-portal-th',
				'title'   => 'เว็บไซต์องค์กรและพอร์ทัลลูกค้า FinFlow',
				'client'  => 'FinFlow Technologies Co., Ltd.',
				'excerpt' => 'เว็บไซต์ SaaS สำหรับธุรกิจ B2B พร้อมศูนย์รวมเอกสารความรู้และระบบนัดเดโมผลิตภัณฑ์',
				'content' => '<!-- wp:paragraph --><p>FinFlow ผู้ให้บริการซอฟต์แวร์บัญชีสำหรับองค์กรต้องการเว็บไซต์ที่สร้างความน่าเชื่อถือในสายตาผู้บริหารฝ่ายการเงิน เราออกแบบหน้าผลิตภัณฑ์ที่อธิบายฟีเจอร์ซับซ้อนให้เข้าใจง่ายภายในไม่กี่นาที พร้อมคลังบทความที่รองรับการทำ SEO เต็มรูปแบบ</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>ยอดการลงทะเบียนขอนัดเดโมจากลูกค้าองค์กรเพิ่มขึ้น 65% และทีมขายสามารถใช้หน้าเว็บประกอบการนำเสนอได้ทันที</p><!-- /wp:paragraph -->',
			],
			'en'    => [
				'slug'    => 'finflow-b2b-portal',
				'title'   => 'FinFlow B2B Corporate Site & Portal',
				'client'  => 'FinFlow Technologies Co., Ltd.',
				'excerpt' => 'B2B SaaS marketing site, knowledge hub, and demo-booking experience built for finance leaders.',
				'content' => '<!-- wp:paragraph --><p>FinFlow needed an authoritative web presence to communicate complex accounting workflows clearly to CFOs and finance teams. We built modular product pages, an SEO-ready resource hub, and frictionless demo scheduling.</p><!-- /wp:paragraph -->'
					. '<!-- wp:paragraph --><p>Qualified enterprise demo requests increased 65% while giving the sales team clear, shareable collateral.</p><!-- /wp:paragraph -->',
			],
		],
	];

	foreach ( $projects_data as $item ) {
		$thumb_id = $images[ $item['image'] ] ?? 0;
		$ids      = [];
		foreach ( [ 'th', 'en' ] as $lang ) {
			$d        = $item[ $lang ];
			$term_ids = [];
			foreach ( $item['types'] as $type_key ) {
				if ( isset( $project_types[ $type_key ][ $lang ] ) && $project_types[ $type_key ][ $lang ] > 0 ) {
					$term_ids[] = $project_types[ $type_key ][ $lang ];
				}
			}

			$ids[ $lang ] = nova_seed_upsert_post(
				'nova_project',
				$d['slug'],
				$lang,
				[
					'post_title'   => $d['title'],
					'post_excerpt' => $d['excerpt'],
					'post_content' => $d['content'],
				],
				$thumb_id,
				[
					'nova_client' => $d['client'],
					'nova_year'   => $item['year'],
					'nova_url'    => $item['url'],
				],
				[
					'nova_project_type' => $term_ids,
				]
			);
		}
		nova_seed_link_posts( $ids['th'], $ids['en'] );
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 3C (Projects) failed: ' . $e->getMessage() );
}

// 3D. Testimonials (3 x TH + EN)
try {
	$testimonials_data = [
		[
			'rating' => 5,
			'th'     => [
				'slug'  => 'testimonial-nattapong-th',
				'title' => 'คุณณัฐพงศ์ วรโชติ',
				'role'  => 'ผู้อำนวยการฝ่ายการตลาด, Siam Retail Group',
				'quote' => 'ทีม Nova Studio ทำงานเป็นระบบและเข้าใจโจทย์ธุรกิจจริง เว็บไซต์ใหม่โหลดเร็วขึ้นมากและยอดสั่งซื้อจากมือถือโตขึ้นอย่างเห็นได้ชัดตั้งแต่เดือนแรก',
			],
			'en'     => [
				'slug'  => 'testimonial-nattapong',
				'title' => 'Nattapong Vorachot',
				'role'  => 'Marketing Director, Siam Retail Group',
				'quote' => 'Nova Studio works with rare clarity and discipline. Our new site loads dramatically faster and mobile conversions climbed noticeably in the very first month.',
			],
		],
		[
			'rating' => 5,
			'th'     => [
				'slug'  => 'testimonial-siriporn-th',
				'title' => 'พญ. ศิริพร กิตติวัฒน์',
				'role'  => 'ผู้ร่วมก่อตั้ง, Aroka Wellness Clinic',
				'quote' => 'ประทับใจตั้งแต่ขั้นตอนการออกแบบต้นแบบ ทีมงานรับฟังความเห็นของเจ้าหน้าที่คลินิกและคนไข้ ทำให้แอปออกมาใช้งานง่ายทุกช่วงวัย',
			],
			'en'     => [
				'slug'  => 'testimonial-siriporn',
				'title' => 'Dr. Siriporn Kittiwat',
				'role'  => 'Co-Founder, Aroka Wellness Clinic',
				'quote' => 'From the earliest prototypes, the team listened closely to both our staff and patients. The finished app feels intuitive for visitors of every age.',
			],
		],
		[
			'rating' => 5,
			'th'     => [
				'slug'  => 'testimonial-kittisak-th',
				'title' => 'คุณกิตติศักดิ์ ธนากูล',
				'role'  => 'ประธานเจ้าหน้าที่ฝ่ายผลิตภัณฑ์, FinFlow Technologies',
				'quote' => 'สิ่งที่ชอบที่สุดคือความง่ายในการดูแลต่อ ทีมคอนเทนต์ของเราปรับหน้าแลนดิ้งเพจและลงบทความสองภาษาเองได้ทันทีโดยไม่ต้องรอคิววิศวกร',
			],
			'en'     => [
				'slug'  => 'testimonial-kittisak',
				'title' => 'Kittisak Thanakul',
				'role'  => 'Chief Product Officer, FinFlow Technologies',
				'quote' => 'What stood out most was maintainability. Our content team now updates landing pages and publishes bilingual articles without waiting on engineering sprints.',
			],
		],
	];

	foreach ( $testimonials_data as $item ) {
		$ids = [];
		foreach ( [ 'th', 'en' ] as $lang ) {
			$d            = $item[ $lang ];
			$ids[ $lang ] = nova_seed_upsert_post(
				'nova_testimonial',
				$d['slug'],
				$lang,
				[
					'post_title'   => $d['title'],
					'post_content' => '<!-- wp:paragraph --><p>"' . esc_html( $d['quote'] ) . '"</p><!-- /wp:paragraph -->',
				],
				0,
				[
					'nova_author_role' => $d['role'],
					'nova_rating'      => $item['rating'],
				]
			);
		}
		nova_seed_link_posts( $ids['th'], $ids['en'] );
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 3D (Testimonials) failed: ' . $e->getMessage() );
}

// 3E. Blog Categories, Tags, and 3 Bilingual Posts (~400 words each)
try {
	$cat_news_th     = nova_seed_upsert_term( 'category', 'ข่าวสาร', 'news-th', 'th' );
	$cat_news_en     = nova_seed_upsert_term( 'category', 'News', 'news', 'en' );
	nova_seed_link_terms( $cat_news_th, $cat_news_en );

	$cat_insights_th = nova_seed_upsert_term( 'category', 'บทความ', 'insights-th', 'th' );
	$cat_insights_en = nova_seed_upsert_term( 'category', 'Insights', 'insights', 'en' );
	nova_seed_link_terms( $cat_insights_th, $cat_insights_en );

	$tag_wp_th  = nova_seed_upsert_term( 'post_tag', 'WordPress', 'wordpress-th', 'th' );
	$tag_wp_en  = nova_seed_upsert_term( 'post_tag', 'WordPress', 'wordpress', 'en' );
	nova_seed_link_terms( $tag_wp_th, $tag_wp_en );

	$tag_ux_th  = nova_seed_upsert_term( 'post_tag', 'UX/UI', 'ux-ui-th', 'th' );
	$tag_ux_en  = nova_seed_upsert_term( 'post_tag', 'UX/UI', 'ux-ui', 'en' );
	nova_seed_link_terms( $tag_ux_th, $tag_ux_en );

	$tag_seo_th = nova_seed_upsert_term( 'post_tag', 'ความเร็วเว็บไซต์', 'performance-th', 'th' );
	$tag_seo_en = nova_seed_upsert_term( 'post_tag', 'Web Performance', 'performance', 'en' );
	nova_seed_link_terms( $tag_seo_th, $tag_seo_en );

	$posts_data = [
		[
			'image' => 'post-1.jpg',
			'cat'   => [ 'th' => $cat_insights_th, 'en' => $cat_insights_en ],
			'tags'  => [ 'th' => [ $tag_wp_th, $tag_seo_th ], 'en' => [ $tag_wp_en, $tag_seo_en ] ],
			'th'    => [
				'slug'    => 'why-block-themes-matter-for-company-websites-th',
				'title'   => 'ทำไม WordPress Block Theme จึงเป็นทางเลือกที่คุ้มค่าสำหรับเว็บไซต์องค์กรยุคใหม่',
				'excerpt' => 'เจาะลึกข้อดีของ Block Theme ที่ช่วยให้เว็บไซต์บริษัทโหลดเร็วขึ้น ดูแลรักษาง่ายขึ้น และลดต้นทุนระยะยาวโดยไม่ต้องพึ่ง Page Builder หนักเครื่อง',
				'content' => implode(
					"\n\n",
					[
						'<!-- wp:paragraph --><p>ในช่วงหลายปีที่ผ่านมา เว็บไซต์องค์กรจำนวนมากมักสร้างขึ้นด้วยปลั๊กอิน Page Builder สำเร็จรูปเพื่อให้แก้ไขหน้าเว็บได้สะดวก แต่เมื่อเวลาผ่านไป หลายบริษัทกลับต้องเผชิญปัญหาหน้าเว็บโหลดช้า โค้ดซ้อนทับกันซับซ้อน และค่าใช้จ่ายในการอัปเดตปลั๊กอินรายปีที่เพิ่มขึ้นเรื่อยๆ ปัจจุบันสถาปัตยกรรม Block Theme ของ WordPress ได้เข้ามาเปลี่ยนภาพนี้ไปอย่างสิ้นเชิง</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>ความเร็วและโครงสร้างโค้ดที่สะอาดกว่าเดิม</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>Block Theme ทำงานร่วมกับแกนหลักของ WordPress โดยตรงผ่านไฟล์กำหนดค่า theme.json ซึ่งรวบรวมระบบสี ขนาดตัวอักษร ระยะห่าง และโครงสร้างเลย์เอาต์ไว้ในที่เดียว ระบบจะโหลดเฉพาะสไตล์ของบล็อกที่ใช้งานจริงบนหน้านั้นๆ จึงลดปริมาณไฟล์ CSS และ JavaScript ส่วนเกินลงได้มาก ส่งผลดีทั้งต่อประสบการณ์ผู้ใช้งานบนมือถือและอันดับการค้นหาบน Google</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>ประโยชน์หลักที่ทีมการตลาดและไอทีได้รับพร้อมกัน</h2><!-- /wp:heading -->',
						nova_seed_list_block(
							[
								'แก้ไขหน้าเว็บและสร้างหน้าแคมเปญใหม่ได้เองจาก Pattern สำเร็จรูปที่คุมโทนแบรนด์ไว้อย่างแม่นยำ',
								'ลดความเสี่ยงจากปลั๊กอินภายนอกที่หยุดพัฒนา หรือเกิดปัญหาหลังอัปเดตเวอร์ชัน PHP และ WordPress',
								'เชื่อมข้อมูลบริษัทและข้อมูลเมตาผ่าน Block Bindings ได้จากศูนย์กลาง แก้ไขเบอร์โทรหรือที่อยู่ครั้งเดียวอัปเดตทั้งเว็บ',
								'รองรับการขยายเป็นเว็บไซต์สองภาษาและหลายภาษาได้อย่างราบรื่นโดยโครงสร้างเทมเพลตไม่เพี้ยน',
							]
						),
						'<!-- wp:heading --><h2>เริ่มต้นวางแผนย้ายระบบอย่างไรให้ราบรื่น</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>หากองค์กรของคุณกำลังวางแผนปรับโฉมเว็บไซต์ใหม่ในปีนี้ แนะนำให้เริ่มจากการสำรวจหน้าสำคัญที่มีผู้เข้าชมสูงสุด รวบรวมองค์ประกอบที่ใช้ซ้ำ เช่น ส่วนแนะนำบริการ ผลงาน คำนิยม และคำถามที่พบบ่อย จากนั้นออกแบบเป็นชุด Pattern มาตรฐานของแบรนด์ การลงทุนวางรากฐานตั้งแต่ต้นด้วย Block Theme จะช่วยให้ทีมของคุณทำงานคล่องตัวขึ้นในทุกแคมเปญ และลดภาระงานดูแลระบบไปได้อีกหลายปี</p><!-- /wp:paragraph -->',
					]
				),
			],
			'en'    => [
				'slug'    => 'why-block-themes-matter-for-company-websites',
				'title'   => 'Why WordPress Block Themes Are the Smart Choice for Modern Company Websites',
				'excerpt' => 'How native Block Themes deliver faster load times, lower maintenance costs, and brand-safe editing without heavy page builders.',
				'content' => implode(
					"\n\n",
					[
						'<!-- wp:paragraph --><p>For years, corporate websites relied on third-party page builders to give marketing teams visual editing control. Over time, however, many organizations ran into familiar trade-offs: sluggish mobile load times, tangled shortcodes, and recurring license costs just to keep basic layouts running. Modern WordPress Block Themes solve those challenges at the architectural level.</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>Cleaner markup and faster performance out of the box</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>Block Themes define design tokens—colors, fluid typography, spacing scales, and layout widths—inside a single theme.json contract. WordPress then loads only the styles required for the blocks rendered on a given page. By eliminating redundant wrappers and heavy JavaScript libraries, sites routinely achieve strong Core Web Vitals on mobile connections while staying simple to debug.</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>Shared wins for marketing and engineering teams</h2><!-- /wp:heading -->',
						nova_seed_list_block(
							[
								'Launch new campaign pages quickly using curated, brand-locked block patterns.',
								'Reduce security exposure and upgrade friction by relying on WordPress core instead of heavy builder plugins.',
								'Connect company details and custom fields centrally via Block Bindings so updates propagate everywhere automatically.',
								'Scale cleanly into bilingual Thai and English publishing with consistent templates across languages.',
							]
						),
						'<!-- wp:heading --><h2>How to plan a smooth transition</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>If your team is planning a website refresh, start by auditing your highest-traffic pages and cataloging recurring sections such as hero banners, service grids, case studies, and FAQs. Turning those sections into a cohesive set of native patterns gives editors creative speed without sacrificing visual consistency—making your website an asset that stays fast and maintainable for years to come.</p><!-- /wp:paragraph -->',
					]
				),
			],
		],
		[
			'image' => 'post-2.jpg',
			'cat'   => [ 'th' => $cat_insights_th, 'en' => $cat_insights_en ],
			'tags'  => [ 'th' => [ $tag_ux_th ], 'en' => [ $tag_ux_en ] ],
			'th'    => [
				'slug'    => 'bilingual-thai-english-ux-typography-guide-th',
				'title'   => 'แนวทางออกแบบ UX และไทโปกราฟีสำหรับเว็บไซต์สองภาษา ไทย-อังกฤษ ให้อ่านสบายตา',
				'excerpt' => 'รายละเอียดเล็กๆ ที่สร้างความแตกต่างให้เว็บไซต์สองภาษา ทั้งการเลือกฟอนต์ ระยะห่างบรรทัด ความยาวข้อความ และการจัดวางปุ่มนำทาง',
				'content' => implode(
					"\n\n",
					[
						'<!-- wp:paragraph --><p>การทำเว็บไซต์สองภาษาไทยและอังกฤษไม่ได้จบแค่การแปลข้อความจากภาษาหนึ่งไปอีกภาษาหนึ่ง แต่ต้องคำนึงถึงธรรมชาติของตัวอักษร พฤติกรรมการอ่าน และพื้นที่หน้าจอที่แตกต่างกันอย่างชัดเจน เว็บไซต์ที่ออกแบบมาดีในภาษาอังกฤษอาจดูอึดอัดหรืออ่านยากทันทีเมื่อเปลี่ยนเป็นภาษาไทย หากไม่ได้วางระบบไทโปกราฟีและเลย์เอาต์รองรับไว้ตั้งแต่ต้น</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>ระยะห่างบรรทัดและการเลือกใช้ฟอนต์ภาษาไทย</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>อักษรไทยมีวรรณยุกต์และสระที่วางอยู่ทั้งด้านบนและด้านล่างของพยัญชนะ ทำให้ต้องการความสูงบรรทัดมากกว่าภาษาอังกฤษโดยธรรมชาติ โดยทั่วไปเนื้อหาภาษาไทยควรกำหนดค่า line-height อย่างน้อย 1.7 เพื่อไม่ให้สระซ้อนทับกันและช่วยให้สายตาไล่อ่านย่อหน้ายาวๆ ได้อย่างสบาย นอกจากนี้การโฮสต์ฟอนต์ไว้บนเซิร์ฟเวอร์ของตัวเองในรูปแบบ WOFF2 ยังช่วยให้หน้าเว็บแสดงผลไวและลดปัญหาฟอนต์กระพริบ</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>เช็กลิสต์สำคัญในการออกแบบ UI สองภาษา</h2><!-- /wp:heading -->',
						nova_seed_list_block(
							[
								'เผื่อความกว้างของปุ่มและเมนูนำทางให้รองรับข้อความภาษาไทยที่อาจยาวกว่าคำภาษาอังกฤษ 20–30%',
								'หลีกเลี่ยงการตัดคำด้วยตัวอักษรพิมพ์ใหญ่ทั้งหมด หรือใส่ข้อความสำคัญฝังไว้ในไฟล์รูปภาพ',
								'วางตัวสลับภาษาในตำแหน่งที่มองเห็นได้ทันทีบนส่วนหัวของเว็บไซต์ พร้อมระบุชื่อภาษาให้ชัดเจน',
								'ใช้รูปแบบวันที่และหน่วยเงินให้เหมาะสมกับบริบทของแต่ละภาษาเพื่อสร้างความคุ้นเคยและความน่าเชื่อถือ',
							]
						),
						'<!-- wp:heading --><h2>ออกแบบครั้งเดียวเพื่อประสบการณ์ที่เท่าเทียม</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>เมื่อทีมออกแบบและนักพัฒนาทดสอบหน้าเว็บด้วยเนื้อหาจริงทั้งภาษาไทยและภาษาอังกฤษควบคู่กันตั้งแต่ขั้นตอนต้นแบบ ปัญหาข้อความล้นกรอบหรือหัวข้อตัดบรรทัดไม่สวยจะถูกแก้ไขได้ทันที ผลลัพธ์คือเว็บไซต์ที่ให้ความรู้สึกเป็นมืออาชีพและใส่ใจผู้ใช้งานทุกคนไม่ว่าจะเลือกอ่านในภาษาใด</p><!-- /wp:paragraph -->',
					]
				),
			],
			'en'    => [
				'slug'    => 'bilingual-thai-english-ux-typography-guide',
				'title'   => 'Designing Comfortable Bilingual Thai-English Web Typography and UX',
				'excerpt' => 'Practical typography, spacing, and layout habits that make Thai and English interfaces feel equally crisp and readable.',
				'content' => implode(
					"\n\n",
					[
						'<!-- wp:paragraph --><p>Building a great bilingual Thai and English website takes more than translating copy. Both scripts have distinct vertical proportions, word-wrapping rules, and reading rhythms. A layout that looks balanced in English can quickly feel cramped in Thai if typography and component spacing are not planned for both languages from day one.</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>Line height and self-hosted Thai webfonts</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>Because Thai combines base consonants with upper tone marks and lower vowels, body copy needs generous vertical breathing room—at least a 1.7 line-height—to prevent glyphs from colliding across lines. Choosing a harmonised bilingual typeface such as IBM Plex Sans Thai and self-hosting subsetted WOFF2 files keeps text crisp while avoiding third-party font delays.</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>Practical checklist for bilingual UI layouts</h2><!-- /wp:heading -->',
						nova_seed_list_block(
							[
								'Allow flexible widths on navigation items and buttons so longer Thai labels never wrap awkwardly.',
								'Never bake critical headlines into static images; keep all messaging as real selectable text.',
								'Place a clear language switcher in the header so visitors can toggle between Thai and English effortlessly.',
								'Localize date formats, phone numbers, and pricing cues to match each audience’s expectations.',
							]
						),
						'<!-- wp:heading --><h2>Test both languages in real prototypes</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>Reviewing wireframes and staging pages with genuine Thai and English copy catches overflow issues early. That attention to craft ensures every visitor experiences the same clarity, trust, and visual polish regardless of the language they choose.</p><!-- /wp:paragraph -->',
					]
				),
			],
		],
		[
			'image' => 'post-3.jpg',
			'cat'   => [ 'th' => $cat_news_th, 'en' => $cat_news_en ],
			'tags'  => [ 'th' => [ $tag_seo_th, $tag_wp_th ], 'en' => [ $tag_seo_en, $tag_wp_en ] ],
			'th'    => [
				'slug'    => 'core-web-vitals-checklist-for-business-sites-th',
				'title'   => 'เช็กลิสต์ปรับความเร็วเว็บไซต์และ Core Web Vitals สำหรับธุรกิจในปี 2026',
				'excerpt' => 'รวมเทคนิคสำคัญที่ช่วยลดเวลาโหลดหน้าแรก ป้องกันอาการหน้าเว็บกระโดด และยกระดับประสบการณ์ลูกค้าบนมือถืออย่างเป็นรูปธรรม',
				'content' => implode(
					"\n\n",
					[
						'<!-- wp:paragraph --><p>ความเร็วในการเปิดหน้าเว็บส่งผลโดยตรงต่อทั้งอัตราการอยู่ต่อของผู้เยี่ยมชมและโอกาสในการปิดการขาย งานวิจัยจำนวนมากยืนยันตรงกันว่าหากหน้าเว็บใช้เวลาโหลดนานเกิน 3 วินาทีบนเครือข่ายมือถือ ผู้ใช้งานมากกว่าครึ่งพร้อมปิดหน้าต่างและไปค้นหาคู่แข่งทันที การดูแล Core Web Vitals ให้ผ่านเกณฑ์สีเขียวจึงเป็นพื้นฐานสำคัญของทุกเว็บไซต์ธุรกิจ</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>เข้าใจตัวชี้วัดหลัก 3 ตัวของ Core Web Vitals</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>ตัวชี้วัดแรกคือ LCP (Largest Contentful Paint) ซึ่งวัดความเร็วในการแสดงผลองค์ประกอบหลักบนหน้าจอ เช่น ภาพ Hero หรือหัวข้อใหญ่ ควรต่ำกว่า 2.5 วินาที ตัวที่สองคือ INP (Interaction to Next Paint) วัดความไวในการตอบสนองเมื่อผู้ใช้คลิกปุ่มหรือกรอกฟอร์ม และตัวที่สามคือ CLS (Cumulative Layout Shift) ที่ช่วยตรวจสอบว่าหน้าเว็บไม่กระโดดขณะกำลังโหลดรูปภาพหรือฟอนต์</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>5 จุดที่ปรับแล้วเห็นผลเร็วที่สุด</h2><!-- /wp:heading -->',
						nova_seed_list_block(
							[
								'บีบอัดรูปภาพให้มีขนาดเหมาะสมก่อนอัปโหลด (ไม่เกิน 250KB สำหรับภาพแบนเนอร์) และระบุสัดส่วนภาพให้ชัดเจน',
								'เปิดใช้งาน Object Cache ด้วย Redis และระบบ Page Cache เพื่อลดภาระการดึงข้อมูลจากฐานข้อมูลซ้ำๆ',
								'โฮสต์ฟอนต์บนเซิร์ฟเวอร์ตัวเองและใช้ font-display: swap เพื่อลดเวลารอการแสดงข้อความ',
								'ตัดสคริปต์ติดตามผลและปลั๊กอินที่ไม่ได้ใช้งานจริงออกจากหน้าเว็บไซต์',
								'ตรวจสอบประสิทธิภาพด้วย Lighthouse และ PageSpeed Insights ทุกครั้งหลังเพิ่มฟีเจอร์ใหม่',
							]
						),
						'<!-- wp:heading --><h2>ความเร็วคือส่วนหนึ่งของคุณภาพแบรนด์</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>เว็บไซต์ที่ตอบสนองฉับไวสร้างความประทับใจแรกที่ดีและสะท้อนถึงความใส่ใจในรายละเอียดขององค์กร ที่ Nova Studio เราวางมาตรฐานความเร็วไว้ตั้งแต่ขั้นตอนสถาปัตยกรรมและการเลือกใช้เครื่องมือ เพื่อให้ทุกหน้าเว็บทำงานเต็มประสิทธิภาพตั้งแต่วันแรกที่เปิดให้บริการ</p><!-- /wp:paragraph -->',
					]
				),
			],
			'en'    => [
				'slug'    => 'core-web-vitals-checklist-for-business-sites',
				'title'   => 'A Practical Core Web Vitals Checklist for Business Websites in 2026',
				'excerpt' => 'Actionable steps to speed up first paint, eliminate layout shifts, and keep mobile visitors engaged.',
				'content' => implode(
					"\n\n",
					[
						'<!-- wp:paragraph --><p>Website speed directly shapes bounce rates, search visibility, and lead generation. On mobile networks, delays beyond three seconds cause a steep drop in engagement before visitors even read your headline. Keeping Core Web Vitals firmly in the green is therefore a practical business priority rather than a purely technical exercise.</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>The three Core Web Vitals that matter</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>Largest Contentful Paint (LCP) measures how quickly your main hero image or headline appears—aim for under 2.5 seconds. Interaction to Next Paint (INP) tracks responsiveness when visitors tap menus or submit forms. Cumulative Layout Shift (CLS) ensures elements do not jump unexpectedly as images and fonts finish loading.</p><!-- /wp:paragraph -->',
						'<!-- wp:heading --><h2>Five high-impact optimizations</h2><!-- /wp:heading -->',
						nova_seed_list_block(
							[
								'Optimize and resize web images before upload (keeping hero assets under 250KB) with explicit aspect ratios.',
								'Enable Redis object caching and page caching so repeat requests avoid unnecessary database queries.',
								'Self-host WOFF2 fonts with font-display: swap to render readable copy immediately.',
								'Audit third-party tracking scripts and remove unused plugins that add blocking JavaScript.',
								'Re-test key templates with Lighthouse whenever new content blocks or features ship.',
							]
						),
						'<!-- wp:heading --><h2>Speed as a signal of brand quality</h2><!-- /wp:heading -->',
						'<!-- wp:paragraph --><p>A snappy, stable site communicates professionalism from the very first click. At Nova Studio, performance budgets are built into our architecture from day one so your team launches fast and stays fast as content grows.</p><!-- /wp:paragraph -->',
					]
				),
			],
		],
	];

	foreach ( $posts_data as $item ) {
		$thumb_id = $images[ $item['image'] ] ?? 0;
		$ids      = [];
		foreach ( [ 'th', 'en' ] as $lang ) {
			$d            = $item[ $lang ];
			$ids[ $lang ] = nova_seed_upsert_post(
				'post',
				$d['slug'],
				$lang,
				[
					'post_title'   => $d['title'],
					'post_excerpt' => $d['excerpt'],
					'post_content' => $d['content'],
				],
				$thumb_id,
				[],
				[
					'category' => [ $item['cat'][ $lang ] ],
					'post_tag' => $item['tags'][ $lang ],
				]
			);
		}
		nova_seed_link_posts( $ids['th'], $ids['en'] );
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 3E (Blog posts) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 4: WordPress settings, company defaults, and permalinks
 * ========================================================================== */
nova_seed_log( '==> Step 4: Configuring WordPress reading, general, and permalink settings' );
try {
	if ( $pages['home']['th'] > 0 ) {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $pages['home']['th'] );
	}
	if ( $pages['blog']['th'] > 0 ) {
		update_option( 'page_for_posts', $pages['blog']['th'] );
	}

	$thai_tagline = 'สตูดิโอออกแบบและพัฒนาผลิตภัณฑ์ดิจิทัลเพื่อการเติบโตของธุรกิจคุณ';

	update_option( 'blogname', 'Nova Studio' );
	update_option( 'blogdescription', $thai_tagline );
	update_option( 'timezone_string', 'Asia/Bangkok' );
	update_option( 'date_format', 'j F Y' );

	$existing_company = get_option( 'nova_company', null );
	if ( ! is_array( $existing_company ) || [] === $existing_company ) {
		update_option(
			'nova_company',
			[
				'name'      => 'Nova Studio',
				'tagline'   => $thai_tagline,
				'phone'     => '+66 2 123 4567',
				'email'     => 'hello@novastudio.test',
				'address'   => '123 ถนนสุขุมวิท แขวงคลองเตย เขตคลองเตย กรุงเทพมหานคร 10110',
				'line_id'   => '@novastudio',
				'facebook'  => 'https://facebook.com/novastudiobkk',
				'instagram' => 'https://instagram.com/novastudiobkk',
				'linkedin'  => 'https://linkedin.com/company/novastudiobkk',
				'map_url'   => 'https://maps.google.com/?q=13.7367,100.5612',
			]
		);
	}

	global $wp_rewrite;
	if ( $wp_rewrite instanceof \WP_Rewrite ) {
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
	}
	flush_rewrite_rules();
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 4 (Settings) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 5: Contact Form 7 form
 * ========================================================================== */
nova_seed_log( '==> Step 5: Ensuring Contact Form 7 form' );
try {
	$existing_form_id = (int) get_option( 'nova_contact_form_id', 0 );
	$has_valid_form   = $existing_form_id > 0 && 'wpcf7_contact_form' === get_post_type( $existing_form_id );

	if ( ! $has_valid_form ) {
		if ( class_exists( 'WPCF7_ContactForm' ) ) {
			$company       = get_option( 'nova_company', [] );
			$company_email = is_array( $company ) && ! empty( $company['email'] ) && is_email( (string) $company['email'] )
				? (string) $company['email']
				: 'hello@novastudio.test';

			$form = \WPCF7_ContactForm::get_template();
			$form->set_title( 'Nova Contact Form' );

			$properties         = $form->get_properties();
			$properties['form'] = implode(
				"\n\n",
				[
					'<label>ชื่อ-นามสกุล / Full Name * [text* your-name autocomplete:name]</label>',
					'<label>อีเมล / Email * [email* your-email autocomplete:email]</label>',
					'<label>เบอร์โทรศัพท์ / Phone [tel your-phone autocomplete:tel]</label>',
					'<label>หัวข้อ / Subject * [text* your-subject]</label>',
					'<label>รายละเอียด / Message * [textarea* your-message]</label>',
					'[acceptance pdpa-consent] ยินยอมให้เก็บข้อมูลเพื่อติดต่อกลับ / I agree to be contacted [/acceptance]',
					'[submit "ส่งข้อความ / Send Message"]',
				]
			);

			if ( isset( $properties['mail'] ) && is_array( $properties['mail'] ) ) {
				$properties['mail']['recipient'] = $company_email;
				$properties['mail']['subject']   = '[Nova Studio] [your-subject]';
				$properties['mail']['body']      = "From: [your-name] <[your-email]>\nPhone: [your-phone]\nSubject: [your-subject]\n\nMessage:\n[your-message]";
			}

			$form->set_properties( $properties );
			$saved_id = (int) $form->save();

			if ( $saved_id > 0 ) {
				update_option( 'nova_contact_form_id', $saved_id );
			} else {
				nova_seed_warn( 'Contact Form 7 save() returned 0.' );
			}
		} else {
			nova_seed_warn( 'Contact Form 7 is not active; skipping form creation.' );
		}
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 5 (Contact Form 7) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 6: Navigation menus (wp_navigation for TH & EN)
 * ========================================================================== */
nova_seed_log( '==> Step 6: Ensuring wp_navigation menus (Main TH, Main EN)' );
try {
	$existing_navs = get_option( 'nova_nav_ids', [] );
	$nav_ids       = is_array( $existing_navs ) ? $existing_navs : [];

	$build_nav_links = static function ( array $items ): string {
		$blocks = [];
		foreach ( $items as $item ) {
			$attrs = [
				'label' => $item['label'],
				'url'   => $item['url'],
				'kind'  => $item['kind'] ?? 'custom',
			];
			if ( isset( $item['id'] ) && $item['id'] > 0 ) {
				$attrs['id']   = $item['id'];
				$attrs['type'] = 'page';
			}
			$blocks[] = '<!-- wp:navigation-link ' . wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ' /-->';
		}
		return implode( "\n", $blocks );
	};

	$nav_specs = [
		'th' => [
			'title' => 'Main TH',
			'slug'  => 'main-th',
			'items' => [
				[ 'label' => 'หน้าแรก', 'url' => home_url( '/' ), 'kind' => 'post-type', 'id' => $pages['home']['th'] ],
				[ 'label' => 'เกี่ยวกับเรา', 'url' => $pages['about']['th'] > 0 ? (string) get_permalink( $pages['about']['th'] ) : home_url( '/about/' ), 'kind' => 'post-type', 'id' => $pages['about']['th'] ],
				[ 'label' => 'บริการ', 'url' => home_url( '/services/' ), 'kind' => 'custom' ],
				[ 'label' => 'ผลงาน', 'url' => home_url( '/projects/' ), 'kind' => 'custom' ],
				[ 'label' => 'บทความ', 'url' => $pages['blog']['th'] > 0 ? (string) get_permalink( $pages['blog']['th'] ) : home_url( '/blog/' ), 'kind' => 'post-type', 'id' => $pages['blog']['th'] ],
				[ 'label' => 'ติดต่อเรา', 'url' => $pages['contact']['th'] > 0 ? (string) get_permalink( $pages['contact']['th'] ) : home_url( '/contact/' ), 'kind' => 'post-type', 'id' => $pages['contact']['th'] ],
			],
		],
		'en' => [
			'title' => 'Main EN',
			'slug'  => 'main-en',
			'items' => [
				[ 'label' => 'Home', 'url' => home_url( '/en/' ), 'kind' => 'post-type', 'id' => $pages['home']['en'] ],
				[ 'label' => 'About', 'url' => $pages['about']['en'] > 0 ? (string) get_permalink( $pages['about']['en'] ) : home_url( '/en/about-us/' ), 'kind' => 'post-type', 'id' => $pages['about']['en'] ],
				[ 'label' => 'Services', 'url' => home_url( '/en/services/' ), 'kind' => 'custom' ],
				[ 'label' => 'Projects', 'url' => home_url( '/en/projects/' ), 'kind' => 'custom' ],
				[ 'label' => 'News', 'url' => $pages['blog']['en'] > 0 ? (string) get_permalink( $pages['blog']['en'] ) : home_url( '/en/news/' ), 'kind' => 'post-type', 'id' => $pages['blog']['en'] ],
				[ 'label' => 'Contact', 'url' => $pages['contact']['en'] > 0 ? (string) get_permalink( $pages['contact']['en'] ) : home_url( '/en/contact-us/' ), 'kind' => 'post-type', 'id' => $pages['contact']['en'] ],
			],
		],
	];

	foreach ( $nav_specs as $lang => $spec ) {
		$stored_id = isset( $nav_ids[ $lang ] ) ? (int) $nav_ids[ $lang ] : 0;
		if ( $stored_id > 0 && 'wp_navigation' === get_post_type( $stored_id ) ) {
			continue;
		}

		$existing_nav = get_page_by_path( $spec['slug'], OBJECT, 'wp_navigation' );
		if ( $existing_nav instanceof \WP_Post ) {
			$nav_ids[ $lang ] = (int) $existing_nav->ID;
			continue;
		}

		$nav_id = wp_insert_post(
			[
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => $spec['title'],
				'post_name'    => $spec['slug'],
				'post_content' => $build_nav_links( $spec['items'] ),
			],
			true
		);

		if ( is_wp_error( $nav_id ) ) {
			nova_seed_warn( sprintf( 'Failed to create %s navigation: %s', $spec['title'], $nav_id->get_error_message() ) );
		} else {
			$nav_ids[ $lang ] = (int) $nav_id;
		}
	}

	update_option( 'nova_nav_ids', $nav_ids );
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 6 (Navigation) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 7: Polylang string translations for English company tagline & address
 * ========================================================================== */
nova_seed_log( '==> Step 7: Setting Polylang string translations (en)' );
try {
	if ( class_exists( 'PLL_MO' ) && function_exists( 'PLL' ) && is_object( PLL() ) && isset( PLL()->model ) ) {
		$en_lang = PLL()->model->get_language( 'en' );
		$company = get_option( 'nova_company', [] );
		if ( $en_lang && is_array( $company ) ) {
			$mo = new \PLL_MO();
			if ( method_exists( $mo, 'import_from_db' ) && method_exists( $mo, 'export_to_db' ) ) {
				$mo->import_from_db( $en_lang );

				$th_tagline = isset( $company['tagline'] ) ? (string) $company['tagline'] : '';
				$th_address = isset( $company['address'] ) ? (string) $company['address'] : '';

				if ( '' !== $th_tagline ) {
					$mo->add_entry(
						$mo->make_entry(
							$th_tagline,
							'We design and build digital products that grow your business.'
						)
					);
				}

				if ( '' !== $th_address ) {
					$mo->add_entry(
						$mo->make_entry(
							$th_address,
							'123 Sukhumvit Rd, Khlong Toei, Bangkok 10110'
						)
					);
				}

				$mo->export_to_db( $en_lang );
			}
		}
	} else {
		nova_seed_log( 'Polylang PLL_MO not available; skipping string translation.' );
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 7 (Polylang string translations) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 7B: PDPA privacy policy pages (TH + EN) from content/legal/*.html
 * Content is regenerated with: python scripts/dev/build-legal.py
 * Existing pages are only overwritten when NOVA_SEED_REFRESH=1, when they are not published,
 * or when they still hold WordPress' default privacy text (no "nova-legal-summary" marker).
 * ========================================================================== */
nova_seed_log( '==> Step 7B: Privacy policy pages (TH/EN)' );
try {
	$legal_dir = is_dir( '/content/legal' ) ? '/content/legal' : dirname( __DIR__ ) . '/content/legal';
	// NOVA_SEED_REFRESH_LEGAL=1 refreshes only these pages (NOVA_SEED_REFRESH=1 also rewrites the main pages).
	$refresh   = '1' === (string) getenv( 'NOVA_SEED_REFRESH' ) || '1' === (string) getenv( 'NOVA_SEED_REFRESH_LEGAL' );
	$policy    = [
		'th' => [ 'slug' => 'privacy-policy', 'title' => 'นโยบายความเป็นส่วนตัว', 'file' => 'privacy-policy.th.html' ],
		'en' => [ 'slug' => 'privacy-policy-en', 'title' => 'Privacy Policy', 'file' => 'privacy-policy.en.html' ],
	];
	$policy_ids = [];

	foreach ( $policy as $lang => $spec ) {
		$file = $legal_dir . '/' . $spec['file'];
		if ( ! is_readable( $file ) ) {
			nova_seed_warn( 'Missing ' . $file . ' (run scripts/dev/build-legal.py).' );
			continue;
		}
		$content = (string) file_get_contents( $file );
		$page    = get_page_by_path( $spec['slug'], OBJECT, 'page' );

		if ( $page instanceof \WP_Post ) {
			$needs_update = $refresh || 'publish' !== $page->post_status || ! str_contains( $page->post_content, 'nova-legal-summary' );
			if ( $needs_update ) {
				wp_update_post(
					wp_slash(
						[
							'ID'           => $page->ID,
							'post_title'   => $spec['title'],
							'post_content' => $content,
							'post_status'  => 'publish',
						]
					)
				);
				++$nova_seed_stats['updated'];
			} else {
				++$nova_seed_stats['reused'];
			}
			$policy_ids[ $lang ] = (int) $page->ID;
		} else {
			$new_id = wp_insert_post(
				wp_slash(
					[
						'post_type'    => 'page',
						'post_name'    => $spec['slug'],
						'post_title'   => $spec['title'],
						'post_content' => $content,
						'post_status'  => 'publish',
					]
				),
				true
			);
			if ( is_wp_error( $new_id ) ) {
				nova_seed_warn( 'Could not create privacy page (' . $lang . '): ' . $new_id->get_error_message() );
				continue;
			}
			++$nova_seed_stats['posts'];
			$policy_ids[ $lang ] = (int) $new_id;
		}

		if ( function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $policy_ids[ $lang ], $lang );
		}
	}

	if ( isset( $policy_ids['th'], $policy_ids['en'] ) ) {
		nova_seed_link_posts( $policy_ids['th'], $policy_ids['en'] );
		update_option( 'wp_page_for_privacy_policy', $policy_ids['th'] );

		// Point the cookie banner (Nova → Cookies & PDPA) at the policy, unless already chosen.
		$privacy = get_option( 'nova_privacy', [] );
		$privacy = is_array( $privacy ) ? $privacy : [];
		if ( empty( $privacy['page_th'] ) || empty( $privacy['page_en'] ) ) {
			$privacy['page_th'] = $policy_ids['th'];
			$privacy['page_en'] = $policy_ids['en'];
			update_option( 'nova_privacy', $privacy );
		}
	}
} catch ( \Throwable $e ) {
	nova_seed_warn( 'Step 7B (privacy pages) failed: ' . $e->getMessage() );
}

/* ============================================================================
 * STEP 8: Marker option & summary
 * ========================================================================== */
update_option( 'nova_seeded_version', '2.0.0' );

nova_seed_success(
	sprintf(
		'Nova seed complete (v2.0.0) — languages added: %d, images imported: %d, terms created: %d, posts created: %d, pages updated: %d, posts reused: %d, warnings: %d.',
		$nova_seed_stats['languages'],
		$nova_seed_stats['images'],
		$nova_seed_stats['terms'],
		$nova_seed_stats['posts'],
		$nova_seed_stats['updated'],
		$nova_seed_stats['reused'],
		$nova_seed_stats['warnings']
	)
);
