<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress hardening layer. Every feature can be disabled independently via:
 *   add_filter( 'nova_core_feature_<name>', '__return_false' );
 */
final class Hardening {
	/**
	 * Permissions-Policy aligned with docker/wordpress/nova.conf for portability
	 * on hosts that do not load our Apache configuration.
	 */
	private const PERMISSIONS_POLICY = 'accelerometer=(), autoplay=(), bluetooth=(), camera=(), display-capture=(), geolocation=(), gyroscope=(), hid=(), magnetometer=(), microphone=(), midi=(), payment=(), publickey-credentials-get=(self), serial=(), usb=(), xr-spatial-tracking=(), browsing-topics=()';

	/**
	 * Dangerous intermediate extensions rejected in uploaded filenames (e.g. file.php.jpg).
	 */
	private const DANGEROUS_DOUBLE_EXT_PATTERN = '/^(?:php\d?|phtml|pht|phps|phar|shtml|cgi|pl|py|rb|sh|bash|exe|bat|cmd|com|scr|asp|aspx|jsp|htaccess|htpasswd|ini|dll|so)$/i';

	/**
	 * Capabilities considered elevated for default_role protection.
	 *
	 * @var list<string>
	 */
	private const ELEVATED_CAPS = [
		'manage_options',
		'edit_users',
		'delete_users',
		'create_users',
		'activate_plugins',
		'edit_plugins',
		'install_plugins',
		'edit_themes',
		'switch_themes',
		'unfiltered_html',
		'edit_others_posts',
		'publish_posts',
		'edit_posts',
		'upload_files',
		'moderate_comments',
	];

	public function register(): void {
		if ( $this->is_enabled( 'disable_xmlrpc' ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'xmlrpc_methods', [ $this, 'disable_pingback_methods' ] );
			add_filter( 'wp_headers', [ $this, 'remove_pingback_header' ] );
			add_filter( 'pings_open', '__return_false', 20 );
			add_action( 'pre_ping', [ $this, 'disable_self_pings' ] );
			remove_action( 'wp_head', 'rsd_link' );
		}

		if ( $this->is_enabled( 'remove_generator' ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
		}

		if ( $this->is_enabled( 'block_author_enum' ) ) {
			add_filter( 'request', [ $this, 'block_author_query_var' ], 1 );
			add_action( 'template_redirect', [ $this, 'block_author_enumeration' ], 1 );
			add_filter( 'oembed_response_data', [ $this, 'strip_oembed_author' ] );
			add_filter( 'wp_sitemaps_add_provider', [ $this, 'remove_users_sitemap_provider' ], 10, 2 );
		}

		if ( $this->is_enabled( 'hide_rest_users' ) ) {
			add_filter( 'rest_endpoints', [ $this, 'filter_rest_endpoints' ] );
			add_filter( 'rest_pre_dispatch', [ $this, 'block_rest_users_dispatch' ], 10, 3 );
		}

		if ( $this->is_enabled( 'security_headers' ) ) {
			add_filter( 'wp_headers', [ $this, 'add_security_headers' ] );
		}

		if ( $this->is_enabled( 'comments_off' ) ) {
			add_filter( 'comments_open', '__return_false', 20 );
			add_filter( 'pings_open', '__return_false', 20 );
			add_filter( 'comments_array', [ $this, 'empty_comments_array' ], 20 );
			add_filter( 'feed_links_show_comments_feed', '__return_false' );
			add_filter( 'feed_links_show_post_comments_feed', '__return_false' );
			add_filter( 'rest_endpoints', [ $this, 'disable_rest_comment_post' ] );
			add_action( 'admin_bar_menu', [ $this, 'remove_comments_admin_bar' ], 999 );
		}

		if ( $this->is_enabled( 'app_passwords_off' ) ) {
			add_filter( 'wp_is_application_passwords_available', '__return_false' );
		}

		if ( $this->is_enabled( 'registration_off' ) ) {
			add_filter( 'pre_option_users_can_register', static fn (): int => 0 );
		}

		if ( $this->is_enabled( 'protect_default_role' ) ) {
			add_filter( 'pre_update_option_default_role', [ $this, 'guard_default_role' ], 10, 2 );
		}

		if ( $this->is_enabled( 'hide_wp_version' ) ) {
			add_filter( 'style_loader_src', [ $this, 'obfuscate_asset_version' ], 9999 );
			add_filter( 'script_loader_src', [ $this, 'obfuscate_asset_version' ], 9999 );
		}

		if ( $this->is_enabled( 'restrict_uploads' ) ) {
			add_filter( 'upload_mimes', [ $this, 'filter_upload_mimes' ], 20, 2 );
			add_filter( 'wp_handle_upload_prefilter', [ $this, 'reject_double_extension_upload' ] );
		}

		if ( $this->is_enabled( 'auto_updates' ) ) {
			add_filter( 'auto_update_plugin', '__return_true' );
			add_filter( 'auto_update_translation', '__return_true' );
			add_filter( 'auto_update_theme', '__return_false' );
			add_filter( 'allow_minor_auto_core_updates', '__return_true' );
		}

		if ( $this->is_enabled( 'auth_cookie_lifetime' ) ) {
			add_filter( 'auth_cookie_expiration', [ $this, 'filter_auth_cookie_expiration' ], 10, 3 );
		}

		if ( $this->is_enabled( 'security_txt' ) ) {
			add_action( 'init', [ $this, 'maybe_serve_security_txt' ], 0 );
		}

		if ( $this->is_enabled( 'site_health' ) ) {
			add_filter( 'site_status_tests', [ $this, 'register_site_health_test' ] );
		}

		if ( $this->is_enabled( 'login_privacy' ) ) {
			add_filter( 'authenticate', [ $this, 'normalize_authenticate_error' ], 99, 3 );
			add_filter( 'login_errors', [ $this, 'generic_login_error' ], 999 );
			add_action( 'login_form_lostpassword', [ $this, 'handle_lostpassword_post' ], 999 );
			add_action( 'login_form_retrievepassword', [ $this, 'handle_lostpassword_post' ], 999 );
			add_filter( 'lostpassword_errors', [ $this, 'hide_lostpassword_errors' ], 999, 2 );
			add_filter( 'lostpassword_redirect', [ $this, 'force_lostpassword_redirect' ], 999 );
			add_filter( 'login_redirect', [ $this, 'validate_login_redirect' ], 999, 3 );
			add_filter( 'wp_login_errors', [ $this, 'sanitize_login_messages' ], 999 );
		}
	}

	private function is_enabled( string $feature ): bool {
		return (bool) apply_filters( "nova_core_feature_{$feature}", true );
	}

	/**
	 * @param array<string, mixed> $methods
	 * @return array<string, mixed>
	 */
	public function disable_pingback_methods( array $methods ): array {
		unset( $methods['pingback.ping'] );
		unset( $methods['pingback.extensions.getPingbacks'] );

		return $methods;
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	public function remove_pingback_header( array $headers ): array {
		unset( $headers['X-Pingback'] );

		return $headers;
	}

	/**
	 * @param array<int, string> $links
	 */
	public function disable_self_pings( array &$links ): void {
		$home = home_url();
		foreach ( $links as $index => $link ) {
			if ( str_starts_with( $link, $home ) ) {
				unset( $links[ $index ] );
			}
		}
	}

	/**
	 * Block `author` query var before canonical redirect can resolve an ID to a login name.
	 *
	 * @param array<string, mixed> $query_vars
	 * @return array<string, mixed>
	 */
	public function block_author_query_var( array $query_vars ): array {
		if (
			is_admin()
			|| is_user_logged_in()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| wp_doing_cron()
		) {
			return $query_vars;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public query parameter check.
		if ( isset( $_GET['author'] ) ) {
			nocache_headers();
			wp_die(
				esc_html__( 'Forbidden', 'nova-core' ),
				esc_html__( 'Forbidden', 'nova-core' ),
				[ 'response' => 403 ]
			);
		}

		if ( isset( $query_vars['author'] ) && '' !== $query_vars['author'] ) {
			unset( $query_vars['author'] );
			$query_vars['error'] = '404';
		}

		return $query_vars;
	}

	public function block_author_enumeration(): void {
		if ( is_admin() || is_user_logged_in() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public query parameter check.
		if ( isset( $_GET['author'] ) ) {
			nocache_headers();
			wp_die(
				esc_html__( 'Forbidden', 'nova-core' ),
				esc_html__( 'Forbidden', 'nova-core' ),
				[ 'response' => 403 ]
			);
		}

		if ( is_author() ) {
			global $wp_query;
			if ( $wp_query instanceof \WP_Query ) {
				$wp_query->set_404();
			}
			status_header( 404 );
			nocache_headers();
		}
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public function strip_oembed_author( array $data ): array {
		unset( $data['author_name'], $data['author_url'] );

		return $data;
	}

	public function remove_users_sitemap_provider( mixed $provider, string $name ): mixed {
		if ( 'users' === $name ) {
			return false;
		}

		return $provider;
	}

	/**
	 * @param array<string, mixed> $endpoints
	 * @return array<string, mixed>
	 */
	public function filter_rest_endpoints( array $endpoints ): array {
		if ( is_user_logged_in() ) {
			return $endpoints;
		}

		foreach ( array_keys( $endpoints ) as $route ) {
			if ( 1 === preg_match( '#^/wp/v2/users(?:/|$)#i', (string) $route ) ) {
				unset( $endpoints[ $route ] );
			}
		}

		return $endpoints;
	}

	/**
	 * Defense-in-depth for `/wp/v2/users` including `?rest_route=` variations.
	 */
	public function block_rest_users_dispatch( mixed $result, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
		if ( is_user_logged_in() ) {
			return $result;
		}

		$route = $request->get_route();
		if ( 1 === preg_match( '#^/wp/v2/users(?:/|$)#i', $route ) ) {
			return new \WP_Error(
				'rest_no_route',
				__( 'No route was found matching the URL and request method.', 'nova-core' ),
				[ 'status' => 404 ]
			);
		}

		return $result;
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	public function add_security_headers( array $headers ): array {
		if ( is_admin() ) {
			return $headers;
		}

		$headers['X-Content-Type-Options']            = 'nosniff';
		$headers['Referrer-Policy']                   = 'strict-origin-when-cross-origin';
		$headers['X-Frame-Options']                   = 'SAMEORIGIN';
		$headers['Permissions-Policy']                = self::PERMISSIONS_POLICY;
		$headers['Cross-Origin-Opener-Policy']        = 'same-origin';
		$headers['X-Permitted-Cross-Domain-Policies'] = 'none';

		return $headers;
	}

	/**
	 * @param array<int, mixed> $comments
	 * @return array<int, mixed>
	 */
	public function empty_comments_array( array $comments ): array {
		if ( is_admin() ) {
			return $comments;
		}

		return [];
	}

	/**
	 * @param array<string, mixed> $endpoints
	 * @return array<string, mixed>
	 */
	public function disable_rest_comment_post( array $endpoints ): array {
		if ( is_user_logged_in() || ! isset( $endpoints['/wp/v2/comments'] ) || ! is_array( $endpoints['/wp/v2/comments'] ) ) {
			return $endpoints;
		}

		foreach ( $endpoints['/wp/v2/comments'] as $key => $handler ) {
			if ( ! is_array( $handler ) || ! isset( $handler['methods'] ) ) {
				continue;
			}

			if ( is_array( $handler['methods'] ) ) {
				if ( array_key_exists( 'POST', $handler['methods'] ) ) {
					unset( $handler['methods']['POST'] );
					if ( [] === $handler['methods'] ) {
						unset( $endpoints['/wp/v2/comments'][ $key ] );
					} else {
						$endpoints['/wp/v2/comments'][ $key ]['methods'] = $handler['methods'];
					}
				} else {
					$remaining = array_values(
						array_filter(
							$handler['methods'],
							static fn ( mixed $m ): bool => 'POST' !== strtoupper( (string) $m )
						)
					);
					if ( [] === $remaining ) {
						unset( $endpoints['/wp/v2/comments'][ $key ] );
					} else {
						$endpoints['/wp/v2/comments'][ $key ]['methods'] = $remaining;
					}
				}
			} elseif ( is_string( $handler['methods'] ) ) {
				$parts = array_values(
					array_filter(
						array_map( 'trim', explode( ',', strtoupper( $handler['methods'] ) ) ),
						static fn ( string $m ): bool => '' !== $m && 'POST' !== $m
					)
				);
				if ( [] === $parts ) {
					unset( $endpoints['/wp/v2/comments'][ $key ] );
				} else {
					$endpoints['/wp/v2/comments'][ $key ]['methods'] = implode( ', ', $parts );
				}
			}
		}

		return $endpoints;
	}

	public function remove_comments_admin_bar( \WP_Admin_Bar $wp_admin_bar ): void {
		$wp_admin_bar->remove_node( 'comments' );
	}

	public function guard_default_role( mixed $value, mixed $old_value ): string {
		$role_name = is_string( $value ) ? $value : '';
		if ( 'subscriber' === $role_name ) {
			return 'subscriber';
		}

		$role        = get_role( $role_name );
		$is_elevated = true;

		if ( $role instanceof \WP_Role ) {
			$is_elevated = false;
			foreach ( self::ELEVATED_CAPS as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$is_elevated = true;
					break;
				}
			}
		}

		if ( $is_elevated ) {
			do_action(
				'nova_core_log',
				'settings_saved',
				[
					'option'    => 'default_role',
					'attempted' => sanitize_key( $role_name ),
					'forced'    => 'subscriber',
					'user_id'   => get_current_user_id(),
				],
				'warning'
			);

			return 'subscriber';
		}

		return $role_name;
	}

	public function obfuscate_asset_version( mixed $src ): mixed {
		if ( ! is_string( $src ) || '' === $src || is_admin() || ! str_contains( $src, 'ver=' ) ) {
			return $src;
		}

		$wp_version = (string) get_bloginfo( 'version' );
		if ( '' === $wp_version ) {
			return $src;
		}

		$query = wp_parse_url( $src, PHP_URL_QUERY );
		if ( ! is_string( $query ) || '' === $query ) {
			return $src;
		}

		parse_str( $query, $params );
		if ( ! isset( $params['ver'] ) || (string) $params['ver'] !== $wp_version ) {
			return $src;
		}

		$hashed = substr( hash_hmac( 'sha256', $wp_version, wp_salt( 'auth' ) ), 0, 12 );

		return add_query_arg( 'ver', $hashed, $src );
	}

	/**
	 * @param array<string, string> $mimes
	 * @return array<string, string>
	 */
	public function filter_upload_mimes( array $mimes, int|\WP_User|null $user = null ): array {
		$can_manage = null !== $user
			? user_can( $user, 'manage_options' )
			: current_user_can( 'manage_options' );

		if ( $can_manage ) {
			return $mimes;
		}

		$allowed = [
			'jpg|jpeg|jpe' => 'image/jpeg',
			'gif'          => 'image/gif',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
			'avif'         => 'image/avif',
			'pdf'          => 'application/pdf',
		];

		if ( $this->is_safe_svg_active() ) {
			$allowed['svg'] = 'image/svg+xml';
		}

		return $allowed;
	}

	/**
	 * Reject uploads with dangerous double extensions (e.g. file.php.jpg), null bytes, or dotfiles.
	 *
	 * @param array<string, mixed> $file
	 * @return array<string, mixed>
	 */
	public function reject_double_extension_upload( array $file ): array {
		$name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';
		if ( '' === $name ) {
			return $file;
		}

		if ( str_contains( $name, "\0" ) || str_starts_with( basename( $name ), '.' ) ) {
			$file['error'] = __( 'File name is not allowed.', 'nova-core' );
			return $file;
		}

		$parts = explode( '.', basename( $name ) );
		if ( count( $parts ) >= 3 ) {
			$intermediate = array_slice( $parts, 1, -1 );
			foreach ( $intermediate as $segment ) {
				if ( 1 === preg_match( self::DANGEROUS_DOUBLE_EXT_PATTERN, $segment ) ) {
					$file['error'] = __( 'File name contains a disallowed double extension.', 'nova-core' );
					return $file;
				}
			}
		}

		return $file;
	}

	public function filter_auth_cookie_expiration( int $length, int $user_id, mixed $remember ): int {
		return (bool) $remember ? 7 * DAY_IN_SECONDS : 8 * HOUR_IN_SECONDS;
	}

	public function maybe_serve_security_txt(): void {
		if (
			is_admin()
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| wp_doing_cron()
			|| wp_doing_ajax()
		) {
			return;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$path        = wp_parse_url( $request_uri, PHP_URL_PATH );
		if ( '/.well-known/security.txt' !== $path ) {
			return;
		}

		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET' );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			status_header( 405 );
			header( 'Allow: GET, HEAD' );
			exit;
		}

		$email = Settings::get( 'email' );
		if ( '' === $email || ! is_email( $email ) ) {
			$email = (string) get_option( 'admin_email', '' );
		}
		$email = sanitize_email( $email );

		$expires   = gmdate( 'Y-m-d\TH:i:s\Z', time() + YEAR_IN_SECONDS );
		$canonical = esc_url_raw( home_url( '/.well-known/security.txt' ) );

		$lines = [];
		if ( '' !== $email ) {
			$lines[] = 'Contact: mailto:' . $email;
		}
		$lines[] = 'Expires: ' . $expires;
		$lines[] = 'Preferred-Languages: th, en';
		$lines[] = 'Canonical: ' . $canonical;

		$body = implode( "\n", $lines ) . "\n";

		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: public, max-age=86400' );

		if ( 'HEAD' !== $method ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text RFC 9116 document with sanitized values.
			echo $body;
		}

		exit;
	}

	/**
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function register_site_health_test( array $tests ): array {
		$tests['direct']['nova_security'] = [
			'label' => __( 'Nova security', 'nova-core' ),
			'test'  => [ $this, 'run_site_health_test' ],
		];

		return $tests;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function run_site_health_test(): array {
		$env = wp_get_environment_type();

		if ( 'production' !== $env ) {
			return [
				'label'       => __( 'Nova security', 'nova-core' ),
				'status'      => 'good',
				'badge'       => [
					'label' => __( 'Security', 'nova-core' ),
					'color' => 'blue',
				],
				'description' => sprintf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: WordPress environment type */
							__( 'Production security checks are skipped because the site environment is "%s".', 'nova-core' ),
							$env
						)
					)
				),
				'actions'     => '',
				'test'        => 'nova_security',
			];
		}

		$issues   = [];
		$critical = false;

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$issues[] = __( 'WP_DEBUG is enabled in production.', 'nova-core' );
			$critical = true;
		}

		if ( ! defined( 'DISALLOW_FILE_EDIT' ) || ! DISALLOW_FILE_EDIT ) {
			$issues[] = __( 'DISALLOW_FILE_EDIT is not enabled.', 'nova-core' );
		}

		if ( ! defined( 'FORCE_SSL_ADMIN' ) || ! FORCE_SSL_ADMIN ) {
			$issues[] = __( 'FORCE_SSL_ADMIN is not enabled.', 'nova-core' );
		}

		if ( false !== get_user_by( 'login', 'admin' ) ) {
			$issues[] = __( 'A user account with the login name "admin" exists.', 'nova-core' );
			$critical = true;
		}

		if ( ! $this->has_admin_with_two_factor() ) {
			$issues[] = __( 'No administrator account has Two-Factor Authentication enabled.', 'nova-core' );
			$critical = true;
		}

		if ( $this->is_xmlrpc_reachable() ) {
			$issues[] = __( 'XML-RPC appears to be reachable.', 'nova-core' );
		}

		if ( '0' === (string) get_option( 'blog_public', '1' ) ) {
			$issues[] = __( 'Search engine indexing is discouraged (blog_public = 0) in production.', 'nova-core' );
		}

		if ( version_compare( PHP_VERSION, '8.3.0', '<' ) ) {
			$issues[] = sprintf(
				/* translators: %s: current PHP version */
				__( 'PHP version %s is below the required 8.3 minimum.', 'nova-core' ),
				PHP_VERSION
			);
			$critical = true;
		}

		if ( [] === $issues ) {
			return [
				'label'       => __( 'Nova security checks passed', 'nova-core' ),
				'status'      => 'good',
				'badge'       => [
					'label' => __( 'Security', 'nova-core' ),
					'color' => 'blue',
				],
				'description' => '<p>' . esc_html__( 'All Nova production security checks passed.', 'nova-core' ) . '</p>',
				'actions'     => '',
				'test'        => 'nova_security',
			];
		}

		$list_items = '';
		foreach ( $issues as $issue ) {
			$list_items .= '<li>' . esc_html( $issue ) . '</li>';
		}

		return [
			'label'       => __( 'Nova security found items to review', 'nova-core' ),
			'status'      => $critical ? 'critical' : 'recommended',
			'badge'       => [
				'label' => __( 'Security', 'nova-core' ),
				'color' => $critical ? 'red' : 'orange',
			],
			'description' => '<p>' . esc_html__( 'The following production security issues were detected:', 'nova-core' ) . '</p><ul>' . $list_items . '</ul>',
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'options-general.php?page=nova-security' ) ),
				esc_html__( 'Open Nova Security settings', 'nova-core' )
			),
			'test'        => 'nova_security',
		];
	}

	/**
	 * Collapse credential-leaking authentication errors into a single generic error code
	 * so wp-login.php does not behave differently for existing vs. non-existing accounts.
	 */
	public function normalize_authenticate_error( mixed $user, mixed $username = '', mixed $password = '' ): mixed {
		if ( ! $user instanceof \WP_Error ) {
			return $user;
		}

		$codes = $user->get_error_codes();
		if ( in_array( 'nova_locked', $codes, true ) ) {
			return $user;
		}

		// Preserve initial GET load of wp-login.php where core returns empty_* before any submission.
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '' );
		if (
			'GET' === $method
			&& '' === (string) $username
			&& '' === (string) $password
			&& [] === array_diff( $codes, [ 'empty_username', 'empty_password' ] )
		) {
			return $user;
		}

		foreach ( $codes as $code ) {
			$code_str = (string) $code;
			if (
				in_array( $code_str, [ 'invalid_username', 'invalid_email', 'incorrect_password' ], true )
				|| str_starts_with( $code_str, 'empty_' )
			) {
				return new \WP_Error(
					'nova_invalid_credentials',
					$this->generic_login_failure_message()
				);
			}
		}

		return $user;
	}

	public function generic_login_error( string $error ): string {
		if ( '' === trim( $error ) ) {
			return $error;
		}

		global $errors;
		if ( $errors instanceof \WP_Error ) {
			$codes = $errors->get_error_codes();
			if ( in_array( 'nova_locked', $codes, true ) ) {
				return $error;
			}
			// Preserve password-reset token status errors that do not reveal accounts.
			if ( [] !== array_intersect( $codes, [ 'invalidkey', 'expiredkey' ] ) && [] === array_diff( $codes, [ 'invalidkey', 'expiredkey' ] ) ) {
				return $error;
			}
		}

		return esc_html( $this->generic_login_failure_message() );
	}

	public function hide_lostpassword_errors( \WP_Error $errors, \WP_User|false|null $user_data = false ): \WP_Error {
		if ( ! $errors->has_errors() ) {
			return $errors;
		}

		$codes = $errors->get_error_codes();
		if ( in_array( 'nova_locked', $codes, true ) ) {
			return $errors;
		}

		$account_leak_codes = [ 'invalidcombo', 'invalid_email', 'retrieve_password_email_failure' ];
		$other_codes        = array_diff( $codes, $account_leak_codes );

		if ( [] === $other_codes ) {
			$sanitized = new \WP_Error();
			$sanitized->add( 'nova_checkemail', $this->lostpassword_confirm_message() );
			return $sanitized;
		}

		foreach ( $account_leak_codes as $code ) {
			$errors->remove( $code );
		}

		return $errors;
	}

	public function handle_lostpassword_post(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		// Run the core reset flow once, including the throttle, key generation, and mail delivery.
		$result = retrieve_password();
		if ( is_wp_error( $result ) && in_array( 'nova_locked', $result->get_error_codes(), true ) ) {
			wp_die(
				esc_html( $result->get_error_message( 'nova_locked' ) ),
				'',
				[
					'response'  => 429,
					'link_url'  => wp_lostpassword_url(),
					'link_text' => __( 'Lost your password?', 'nova-core' ),
				]
			);
		}

		wp_safe_redirect( $this->force_lostpassword_redirect( '' ) );
		exit;
	}

	/**
	 * Always redirect lost-password submissions to the same confirmation URL,
	 * ignoring any caller-supplied redirect_to parameter.
	 */
	public function force_lostpassword_redirect( mixed $redirect ): string {
		return add_query_arg( 'checkemail', 'confirm', wp_login_url() );
	}

	/**
	 * Constrain login redirects to validated local targets, defaulting to admin_url().
	 */
	public function validate_login_redirect( mixed $redirect_to, mixed $requested_redirect_to = '', mixed $user = null ): string {
		$default = admin_url();
		if ( ! is_string( $redirect_to ) || '' === trim( $redirect_to ) ) {
			return $default;
		}

		return wp_validate_redirect( $redirect_to, $default );
	}

	public function sanitize_login_messages( \WP_Error $errors ): \WP_Error {
		if ( $errors->get_error_messages( 'confirm' ) !== [] ) {
			$errors->remove( 'confirm' );
			$errors->add( 'confirm', $this->lostpassword_confirm_message(), 'message' );
		}

		return $errors;
	}

	private function generic_login_failure_message(): string {
		if ( $this->is_thai_locale() ) {
			return 'เข้าสู่ระบบไม่สำเร็จ กรุณาตรวจสอบข้อมูลแล้วลองใหม่อีกครั้ง';
		}

		return 'Login failed. Check your details and try again.';
	}

	private function lostpassword_confirm_message(): string {
		if ( $this->is_thai_locale() ) {
			return 'หากมีบัญชีที่ตรงกับข้อมูลที่ระบุ ระบบได้ส่งลิงก์สำหรับรีเซ็ตรหัสผ่านไปยังอีเมลแล้ว';
		}

		return 'If an account matches the details provided, a password reset link has been sent.';
	}

	private function is_thai_locale(): bool {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();

		return str_starts_with( strtolower( $locale ), 'th' );
	}

	private function is_safe_svg_active(): bool {
		if ( class_exists( 'safe_svg' ) || class_exists( 'SafeSvg\\safe_svg' ) ) {
			return true;
		}

		$active = (array) get_option( 'active_plugins', [] );
		if ( in_array( 'safe-svg/safe-svg.php', $active, true ) ) {
			return true;
		}

		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', [] );
			if ( isset( $network['safe-svg/safe-svg.php'] ) ) {
				return true;
			}
		}

		return false;
	}

	private function has_admin_with_two_factor(): bool {
		if ( ! class_exists( 'Two_Factor_Core' ) ) {
			return false;
		}

		$admins = get_users(
			[
				'role'   => 'administrator',
				'fields' => 'ID',
				'number' => 50,
			]
		);

		foreach ( $admins as $user_id ) {
			if ( \Two_Factor_Core::is_user_using_two_factor( (int) $user_id ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_xmlrpc_reachable(): bool {
		if ( (bool) apply_filters( 'xmlrpc_enabled', true ) ) {
			return true;
		}

		$response = wp_remote_head(
			site_url( 'xmlrpc.php' ),
			[
				'timeout'     => 2,
				'redirection' => 0,
			]
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		return ( $code >= 200 && $code < 400 ) || 405 === $code;
	}
}
