<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Shortcodes {
	public function register(): void {
		add_action( 'init', [ $this, 'register_shortcodes' ] );
	}

	public function register_shortcodes(): void {
		add_shortcode( 'nova_company', [ $this, 'render_company' ] );
		add_shortcode( 'nova_contact', [ $this, 'render_contact' ] );
	}

	/**
	 * @param array<string, mixed>|string $atts
	 */
	public function render_company( array|string $atts = [] ): string {
		$parsed = shortcode_atts(
			[
				'key' => '',
			],
			is_array( $atts ) ? $atts : [],
			'nova_company'
		);

		$key = sanitize_key( (string) $parsed['key'] );
		if ( '' === $key || ! array_key_exists( $key, Settings::DEFAULTS ) ) {
			return '';
		}

		$value = Settings::get( $key );
		if ( '' === $value ) {
			return '';
		}

		if ( in_array( $key, Settings::URL_FIELDS, true ) ) {
			return esc_url( $value );
		}

		return esc_html( $value );
	}

	public function render_contact(): string {
		$form_id = (int) get_option( 'nova_contact_form_id', 0 );

		if (
			$form_id > 0
			&& shortcode_exists( 'contact-form-7' )
			&& 'wpcf7_contact_form' === get_post_type( $form_id )
			&& 'publish' === get_post_status( $form_id )
		) {
			if ( function_exists( 'wpcf7_enqueue_scripts' ) ) {
				wpcf7_enqueue_scripts();
			}
			return do_shortcode( sprintf( '[contact-form-7 id="%d"]', $form_id ) );
		}

		$email = Settings::get( 'email' );
		if ( '' !== $email && is_email( $email ) ) {
			return sprintf(
				'<p class="nova-contact-fallback"><a href="%1$s">%2$s</a></p>',
				esc_url( 'mailto:' . $email ),
				esc_html( $email )
			);
		}

		return '<p class="nova-contact-fallback">' . esc_html__( 'Contact form is currently unavailable.', 'nova-core' ) . '</p>';
	}
}
