<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PostTypes {
	public function register(): void {
		add_action( 'init', [ $this, 'register_types' ] );
		add_action( 'template_redirect', [ $this, 'block_testimonial_singles' ] );
		add_filter( 'wpseo_sitemap_exclude_post_type', [ $this, 'exclude_from_sitemap' ], 10, 2 );
	}

	/**
	 * Testimonials are only shown inside Query Loops; never as their own page.
	 */
	public function block_testimonial_singles(): void {
		if ( is_singular( 'nova_testimonial' ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	public function exclude_from_sitemap( bool $excluded, string $post_type ): bool {
		return 'nova_testimonial' === $post_type ? true : $excluded;
	}

	public static function activate(): void {
		( new self() )->register_types();
		flush_rewrite_rules();
	}

	public function register_types(): void {
		$this->register_service();
		$this->register_project();
		$this->register_testimonial();
		$this->register_project_type_taxonomy();
	}

	private function register_service(): void {
		$labels = [
			'name'                  => _x( 'Services', 'Post type general name', 'nova-core' ),
			'singular_name'         => _x( 'Service', 'Post type singular name', 'nova-core' ),
			'menu_name'             => _x( 'Services', 'Admin Menu text', 'nova-core' ),
			'name_admin_bar'        => _x( 'Service', 'Add New on Toolbar', 'nova-core' ),
			'add_new'               => __( 'Add New', 'nova-core' ),
			'add_new_item'          => __( 'Add New Service', 'nova-core' ),
			'new_item'              => __( 'New Service', 'nova-core' ),
			'edit_item'             => __( 'Edit Service', 'nova-core' ),
			'view_item'             => __( 'View Service', 'nova-core' ),
			'all_items'             => __( 'All Services', 'nova-core' ),
			'search_items'          => __( 'Search Services', 'nova-core' ),
			'not_found'             => __( 'No services found.', 'nova-core' ),
			'not_found_in_trash'    => __( 'No services found in Trash.', 'nova-core' ),
			'archives'              => __( 'Service Archives', 'nova-core' ),
		];

		register_post_type(
			'nova_service',
			[
				'labels'       => $labels,
				'public'       => true,
				'has_archive'  => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-admin-tools',
				'rewrite'      => [
					'slug'       => 'services',
					'with_front' => false,
				],
				'supports'     => [
					'title',
					'editor',
					'excerpt',
					'thumbnail',
					'page-attributes',
					'custom-fields',
				],
			]
		);
	}

	private function register_project(): void {
		$labels = [
			'name'                  => _x( 'Projects', 'Post type general name', 'nova-core' ),
			'singular_name'         => _x( 'Project', 'Post type singular name', 'nova-core' ),
			'menu_name'             => _x( 'Projects', 'Admin Menu text', 'nova-core' ),
			'name_admin_bar'        => _x( 'Project', 'Add New on Toolbar', 'nova-core' ),
			'add_new'               => __( 'Add New', 'nova-core' ),
			'add_new_item'          => __( 'Add New Project', 'nova-core' ),
			'new_item'              => __( 'New Project', 'nova-core' ),
			'edit_item'             => __( 'Edit Project', 'nova-core' ),
			'view_item'             => __( 'View Project', 'nova-core' ),
			'all_items'             => __( 'All Projects', 'nova-core' ),
			'search_items'          => __( 'Search Projects', 'nova-core' ),
			'not_found'             => __( 'No projects found.', 'nova-core' ),
			'not_found_in_trash'    => __( 'No projects found in Trash.', 'nova-core' ),
			'archives'              => __( 'Project Archives', 'nova-core' ),
		];

		register_post_type(
			'nova_project',
			[
				'labels'       => $labels,
				'public'       => true,
				'has_archive'  => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-portfolio',
				'rewrite'      => [
					'slug'       => 'projects',
					'with_front' => false,
				],
				'supports'     => [
					'title',
					'editor',
					'excerpt',
					'thumbnail',
					'custom-fields',
				],
			]
		);
	}

	private function register_testimonial(): void {
		$labels = [
			'name'               => _x( 'Testimonials', 'Post type general name', 'nova-core' ),
			'singular_name'      => _x( 'Testimonial', 'Post type singular name', 'nova-core' ),
			'menu_name'          => _x( 'Testimonials', 'Admin Menu text', 'nova-core' ),
			'name_admin_bar'     => _x( 'Testimonial', 'Add New on Toolbar', 'nova-core' ),
			'add_new'            => __( 'Add New', 'nova-core' ),
			'add_new_item'       => __( 'Add New Testimonial', 'nova-core' ),
			'new_item'           => __( 'New Testimonial', 'nova-core' ),
			'edit_item'          => __( 'Edit Testimonial', 'nova-core' ),
			'view_item'          => __( 'View Testimonial', 'nova-core' ),
			'all_items'          => __( 'All Testimonials', 'nova-core' ),
			'search_items'       => __( 'Search Testimonials', 'nova-core' ),
			'not_found'          => __( 'No testimonials found.', 'nova-core' ),
			'not_found_in_trash' => __( 'No testimonials found in Trash.', 'nova-core' ),
		];

		register_post_type(
			'nova_testimonial',
			[
				'labels'              => $labels,
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				// Must be queryable or the core Query Loop block silently falls back to posts.
				// Single views are blocked in block_testimonial_singles().
				'publicly_queryable'  => true,
				'exclude_from_search' => true,
				'menu_icon'           => 'dashicons-format-quote',
				'supports'            => [
					'title',
					'editor',
					'thumbnail',
					'custom-fields',
				],
			]
		);
	}

	private function register_project_type_taxonomy(): void {
		$labels = [
			'name'              => _x( 'Project Types', 'Taxonomy general name', 'nova-core' ),
			'singular_name'     => _x( 'Project Type', 'Taxonomy singular name', 'nova-core' ),
			'search_items'      => __( 'Search Project Types', 'nova-core' ),
			'all_items'         => __( 'All Project Types', 'nova-core' ),
			'parent_item'       => __( 'Parent Project Type', 'nova-core' ),
			'parent_item_colon' => __( 'Parent Project Type:', 'nova-core' ),
			'edit_item'         => __( 'Edit Project Type', 'nova-core' ),
			'update_item'       => __( 'Update Project Type', 'nova-core' ),
			'add_new_item'      => __( 'Add New Project Type', 'nova-core' ),
			'new_item_name'     => __( 'New Project Type Name', 'nova-core' ),
			'menu_name'         => __( 'Project Types', 'nova-core' ),
		];

		register_taxonomy(
			'nova_project_type',
			[ 'nova_project' ],
			[
				'labels'            => $labels,
				'hierarchical'      => true,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => [
					'slug'       => 'project-type',
					'with_front' => false,
				],
			]
		);
	}
}
