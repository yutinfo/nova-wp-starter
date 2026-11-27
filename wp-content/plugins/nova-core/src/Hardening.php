<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Hardening {
	public function register(): void {
		if ( $this->is_enabled( 'disable_xmlrpc' ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			remove_action( 'wp_head', 'rsd_link' );
		}

		if ( $this->is_enabled( 'remove_generator' ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
		}

		if ( $this->is_enabled( 'block_author_enum' ) ) {
			add_action( 'template_redirect', [ $this, 'block_author_enumeration' ] );
		}

		if ( $this->is_enabled( 'hide_rest_users' ) ) {
			add_filter( 'rest_endpoints', [ $this, 'filter_rest_endpoints' ] );
		}

		if ( $this->is_enabled( 'security_headers' ) ) {
			add_filter( 'wp_headers', [ $this, 'add_security_headers' ] );
		}
	}

	private function is_enabled( string $feature ): bool {
		return (bool) apply_filters( "nova_core_feature_{$feature}", true );
	}

	public function block_author_enumeration(): void {
		if ( is_admin() || is_user_logged_in() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public query parameter check.
		if ( isset( $_GET['author'] ) && is_numeric( $_GET['author'] ) ) {
			wp_die(
				esc_html__( 'Forbidden', 'nova-core' ),
				esc_html__( 'Forbidden', 'nova-core' ),
				[ 'response' => 403 ]
			);
		}
	}

	/**
	 * @param array<string, mixed> $endpoints
	 * @return array<string, mixed>
	 */
	public function filter_rest_endpoints( array $endpoints ): array {
		if ( is_user_logged_in() ) {
			return $endpoints;
		}

		unset( $endpoints['/wp/v2/users'] );
		unset( $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );

		return $endpoints;
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	public function add_security_headers( array $headers ): array {
		if ( is_admin() ) {
			return $headers;
		}

		$headers['X-Content-Type-Options'] = 'nosniff';
		$headers['Referrer-Policy']        = 'strict-origin-when-cross-origin';
		$headers['X-Frame-Options']        = 'SAMEORIGIN';
		$headers['Permissions-Policy']     = 'camera=(), microphone=(), geolocation=()';

		return $headers;
	}
}
