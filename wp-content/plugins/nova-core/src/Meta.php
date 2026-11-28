<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Meta {
	/**
	 * All registered meta keys allowed for block bindings.
	 *
	 * @var list<string>
	 */
	public const ALLOWED_KEYS = [
		'nova_icon',
		'nova_price_from',
		'nova_client',
		'nova_year',
		'nova_url',
		'nova_author_role',
		'nova_rating',
	];

	public function register(): void {
		add_action( 'init', [ $this, 'register_meta_fields' ] );
	}

	public function register_meta_fields(): void {
		$auth_callback = static fn (): bool => current_user_can( 'edit_posts' );

		$definitions = [
			'nova_service'     => [
				'nova_icon'       => [
					'type'              => 'string',
					'sanitize_callback' => [ self::class, 'sanitize_icon' ],
				],
				'nova_price_from' => [
					'type'              => 'string',
					'sanitize_callback' => [ self::class, 'sanitize_text' ],
				],
			],
			'nova_project'     => [
				'nova_client' => [
					'type'              => 'string',
					'sanitize_callback' => [ self::class, 'sanitize_text' ],
				],
				'nova_year'   => [
					'type'              => 'integer',
					'sanitize_callback' => [ self::class, 'sanitize_year' ],
				],
				'nova_url'    => [
					'type'              => 'string',
					'sanitize_callback' => [ self::class, 'sanitize_url' ],
				],
			],
			'nova_testimonial' => [
				'nova_author_role' => [
					'type'              => 'string',
					'sanitize_callback' => [ self::class, 'sanitize_text' ],
				],
				'nova_rating'      => [
					'type'              => 'integer',
					'sanitize_callback' => [ self::class, 'sanitize_rating' ],
				],
			],
		];

		foreach ( $definitions as $post_type => $fields ) {
			foreach ( $fields as $meta_key => $config ) {
				register_post_meta(
					$post_type,
					$meta_key,
					[
						'type'              => $config['type'],
						'single'            => true,
						'show_in_rest'      => true,
						'sanitize_callback' => $config['sanitize_callback'],
						'auth_callback'     => $auth_callback,
					]
				);
			}
		}
	}

	public static function sanitize_text( mixed $value ): string {
		return sanitize_text_field( (string) $value );
	}

	public static function sanitize_icon( mixed $value ): string {
		return sanitize_key( (string) $value );
	}

	public static function sanitize_url( mixed $value ): string {
		return esc_url_raw( (string) $value );
	}

	public static function sanitize_year( mixed $value ): int {
		return absint( $value );
	}

	public static function sanitize_rating( mixed $value ): int {
		$rating = (int) $value;
		return max( 1, min( 5, $rating ) );
	}
}
