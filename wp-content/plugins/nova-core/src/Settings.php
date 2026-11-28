<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {
	public const OPTION_NAME  = 'nova_company';
	public const OPTION_GROUP = 'nova_company_group';
	public const PAGE_SLUG    = 'nova-settings';

	/**
	 * @var array<string, string>
	 */
	public const DEFAULTS = [
		'name'      => 'Nova Studio',
		'tagline'   => 'We design and build digital products that grow your business.',
		'phone'     => '+66 2 123 4567',
		'email'     => 'hello@novastudio.test',
		'address'   => '123 Sukhumvit Rd, Khlong Toei, Bangkok 10110',
		'line_id'   => '',
		'facebook'  => '',
		'instagram' => '',
		'linkedin'  => '',
		'map_url'   => '',
	];

	/**
	 * @var list<string>
	 */
	public const URL_FIELDS = [
		'facebook',
		'instagram',
		'linkedin',
		'map_url',
	];

	public function register(): void {
		add_action( 'init', [ $this, 'register_setting' ] );
		add_action( 'admin_menu', [ $this, 'add_menu_page' ] );
		add_action( 'admin_init', [ $this, 'register_fields' ] );
	}

	public function register_setting(): void {
		$properties = [];
		foreach ( array_keys( self::DEFAULTS ) as $field ) {
			$properties[ $field ] = [
				'type' => 'string',
			];
		}

		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			[
				'type'              => 'object',
				'default'           => self::DEFAULTS,
				'sanitize_callback' => [ self::class, 'sanitize_option' ],
				'show_in_rest'      => [
					'schema' => [
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => $properties,
					],
				],
			]
		);
	}

	public function add_menu_page(): void {
		add_options_page(
			__( 'Nova Settings', 'nova-core' ),
			__( 'Nova', 'nova-core' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	public function register_fields(): void {
		add_settings_section(
			'nova_company_section',
			__( 'Company Information', 'nova-core' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Manage company contact details and social links used across templates, block bindings, and shortcodes.', 'nova-core' ) . '</p>';
			},
			self::PAGE_SLUG
		);

		$fields = [
			'name'      => [
				'label' => __( 'Company Name', 'nova-core' ),
				'type'  => 'text',
			],
			'tagline'   => [
				'label' => __( 'Tagline', 'nova-core' ),
				'type'  => 'text',
			],
			'phone'     => [
				'label' => __( 'Phone', 'nova-core' ),
				'type'  => 'text',
			],
			'email'     => [
				'label' => __( 'Email', 'nova-core' ),
				'type'  => 'email',
			],
			'address'   => [
				'label' => __( 'Address', 'nova-core' ),
				'type'  => 'textarea',
			],
			'line_id'   => [
				'label' => __( 'LINE ID', 'nova-core' ),
				'type'  => 'text',
			],
			'facebook'  => [
				'label' => __( 'Facebook URL', 'nova-core' ),
				'type'  => 'url',
			],
			'instagram' => [
				'label' => __( 'Instagram URL', 'nova-core' ),
				'type'  => 'url',
			],
			'linkedin'  => [
				'label' => __( 'LinkedIn URL', 'nova-core' ),
				'type'  => 'url',
			],
			'map_url'   => [
				'label' => __( 'Map URL', 'nova-core' ),
				'type'  => 'url',
			],
		];

		foreach ( $fields as $key => $meta ) {
			add_settings_field(
				'nova_company_' . $key,
				$meta['label'],
				[ $this, 'render_field' ],
				self::PAGE_SLUG,
				'nova_company_section',
				[
					'label_for' => 'nova_company_' . $key,
					'key'       => $key,
					'type'      => $meta['type'],
				]
			);
		}
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function render_field( array $args ): void {
		$key   = isset( $args['key'] ) && is_string( $args['key'] ) ? $args['key'] : '';
		$type  = isset( $args['type'] ) && is_string( $args['type'] ) ? $args['type'] : 'text';
		$value = self::get_raw( $key );
		$id    = 'nova_company_' . $key;
		$name  = self::OPTION_NAME . '[' . $key . ']';

		if ( 'textarea' === $type ) {
			printf(
				'<textarea id="%1$s" name="%2$s" rows="3" class="large-text">%3$s</textarea>',
				esc_attr( $id ),
				esc_attr( $name ),
				esc_textarea( $value )
			);
			return;
		}

		printf(
			'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" class="regular-text" />',
			esc_attr( $type ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value )
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'nova-core' ) );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Nova Settings', 'nova-core' ) . '</h1>';
		echo '<form method="post" action="options.php">';
		settings_fields( self::OPTION_GROUP );
		do_settings_sections( self::PAGE_SLUG );
		submit_button();
		echo '</form>';
		echo '</div>';
	}

	/**
	 * @return array<string, string>
	 */
	public static function sanitize_option( mixed $input ): array {
		$raw       = is_array( $input ) ? $input : [];
		$sanitized = [];

		foreach ( self::DEFAULTS as $key => $default ) {
			$val = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';

			if ( 'email' === $key ) {
				$sanitized[ $key ] = sanitize_email( $val );
			} elseif ( 'address' === $key ) {
				$sanitized[ $key ] = sanitize_textarea_field( $val );
			} elseif ( in_array( $key, self::URL_FIELDS, true ) ) {
				$sanitized[ $key ] = esc_url_raw( $val );
			} else {
				$sanitized[ $key ] = sanitize_text_field( $val );
			}
		}

		return $sanitized;
	}

	public static function get_raw( string $key ): string {
		if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
			return '';
		}

		$options = get_option( self::OPTION_NAME, [] );
		if ( is_array( $options ) && array_key_exists( $key, $options ) && is_string( $options[ $key ] ) ) {
			return $options[ $key ];
		}

		return self::DEFAULTS[ $key ];
	}

	public static function get( string $key ): string {
		$value = self::get_raw( $key );
		if ( '' === $value ) {
			return '';
		}

		if (
			in_array( $key, Polylang::TRANSLATABLE_COMPANY_FIELDS, true )
			&& function_exists( 'pll__' )
		) {
			$translated = pll__( $value );
			if ( is_string( $translated ) && '' !== $translated ) {
				return $translated;
			}
		}

		return $value;
	}
}
