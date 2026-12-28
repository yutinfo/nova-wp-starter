<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bindings {
	public function register(): void {
		add_action( 'init', [ $this, 'register_sources' ] );
	}

	public function register_sources(): void {
		if ( ! function_exists( 'register_block_bindings_source' ) ) {
			return;
		}

		register_block_bindings_source(
			'nova/meta',
			[
				'label'              => __( 'Nova Post Meta', 'nova-core' ),
				'uses_context'       => [ 'postId', 'postType' ],
				'get_value_callback' => [ self::class, 'get_meta_value' ],
			]
		);

		register_block_bindings_source(
			'nova/company',
			[
				'label'              => __( 'Nova Company Info', 'nova-core' ),
				'get_value_callback' => [ self::class, 'get_company_value' ],
			]
		);
	}

	/**
	 * @param array<string, mixed> $source_args
	 */
	public static function get_meta_value( array $source_args, object $block_instance, string $attribute_name = '' ): ?string {
		$key = isset( $source_args['key'] ) && is_string( $source_args['key'] )
			? $source_args['key']
			: '';

		if ( '' === $key || ! in_array( $key, Meta::ALLOWED_KEYS, true ) ) {
			return null;
		}

		$post_id = 0;
		if ( isset( $block_instance->context['postId'] ) && is_numeric( $block_instance->context['postId'] ) ) {
			$post_id = (int) $block_instance->context['postId'];
		} else {
			$current_id = get_the_ID();
			$post_id    = is_int( $current_id ) ? $current_id : 0;
		}

		if ( $post_id <= 0 ) {
			return null;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		if ( post_password_required( $post ) ) {
			return null;
		}

		if ( ! is_post_publicly_viewable( $post ) && ! current_user_can( 'read_post', $post_id ) ) {
			return null;
		}

		$value = get_post_meta( $post_id, $key, true );
		if ( '' === $value || false === $value || null === $value ) {
			return null;
		}

		if ( in_array( $attribute_name, [ 'url', 'href', 'src' ], true ) ) {
			return esc_url( (string) $value );
		}

		return esc_html( (string) $value );
	}

	/**
	 * @param array<string, mixed> $source_args
	 */
	public static function get_company_value( array $source_args, object $block_instance, string $attribute_name = '' ): ?string {
		$key = isset( $source_args['key'] ) && is_string( $source_args['key'] )
			? $source_args['key']
			: '';

		if ( '' === $key || ! array_key_exists( $key, Settings::DEFAULTS ) ) {
			return null;
		}

		$value = Settings::get( $key );
		if ( '' === $value ) {
			return null;
		}

		if ( in_array( $attribute_name, [ 'url', 'href', 'src' ], true ) ) {
			return esc_url( $value );
		}

		return esc_html( $value );
	}
}
