<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\Support\RateLimiter;
use Nova\Core\Support\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hash-based Content-Security-Policy for front-end HTML.
 *
 * Why hashes, not nonces: the page cache stores HTML + headers. A hash of an inline script is
 * identical on every cache hit, so the cached header stays valid and nothing has to be rewritten
 * per request (no placeholder that an attacker could reflect).
 *
 * script-src = 'self' + sha256 of every executable inline <script> in the final HTML
 * (import map, speculation rules, i18n/inline data, theme bootstrap). External scripts must be
 * same-origin; REST JSONP is disabled so 'self' cannot be abused as a JSONP gadget.
 *
 * Modes (constant NOVA_CSP_MODE or filter 'nova_csp_mode'): enforce | report | off.
 * Default: enforce for visitors, report-only for logged-in users (admin bar, dev tools).
 */
final class Csp {
	public const MODE_ENFORCE = 'enforce';
	public const MODE_REPORT  = 'report';
	public const MODE_OFF     = 'off';

	private const REPORT_ROUTE     = 'nova/v1';
	private const REPORT_PATH      = '/csp-report';
	private const REPORTS_KEY      = 'nova_csp_reports';
	private const MAX_STORED       = 50;
	private const RATE_PER_HOUR    = 30;
	private const EXECUTABLE_TYPES = [ '', 'text/javascript', 'application/javascript', 'module', 'importmap', 'speculationrules' ];

	/**
	 * Inline scripts printed through WordPress' script APIs during this request (trimmed source => true).
	 * Only these get a hash: markup injected by a bug/XSS elsewhere stays blocked.
	 *
	 * @var array<string, true>
	 */
	private static array $trusted = [];

	public function register(): void {
		add_filter( 'rest_jsonp_enabled', '__return_false' );
		add_action( 'rest_api_init', [ $this, 'register_report_route' ] );
		add_action( 'template_redirect', [ $this, 'start_buffer' ], PHP_INT_MIN );
		// wp_get_inline_script_tag() (wp_add_inline_script, script modules import map, speculation
		// rules, wp_print_inline_script_tag) passes the script source to this filter.
		add_filter( 'wp_inline_script_attributes', [ $this, 'trust_inline_script' ], PHP_INT_MAX, 2 );
	}

	/**
	 * @param array<string, mixed> $attributes
	 * @return array<string, mixed>
	 */
	public function trust_inline_script( array $attributes, string $javascript = '' ): array {
		self::trust( $javascript );

		return $attributes;
	}

	/**
	 * Mark an inline script source as trusted (for code that must print a <script> without the WP helpers).
	 */
	public static function trust( string $javascript ): void {
		$key = trim( $javascript );
		if ( '' !== $key ) {
			self::$trusted[ $key ] = true;
		}
	}

	public static function mode(): string {
		$mode = defined( 'NOVA_CSP_MODE' ) ? (string) NOVA_CSP_MODE : ( is_user_logged_in() ? self::MODE_REPORT : self::MODE_ENFORCE );
		$mode = (string) apply_filters( 'nova_csp_mode', $mode );

		return in_array( $mode, [ self::MODE_ENFORCE, self::MODE_REPORT, self::MODE_OFF ], true ) ? $mode : self::MODE_ENFORCE;
	}

	public function start_buffer(): void {
		if ( self::MODE_OFF === self::mode() || is_feed() || is_robots() || is_trackback() || is_admin() ) {
			return;
		}

		ob_start( [ $this, 'finish_buffer' ] );
	}

	/**
	 * Output-buffer callback: hash inline scripts and send the header (before any output is flushed).
	 */
	public function finish_buffer( string $html, int $phase ): string {
		if ( headers_sent() || '' === $html || ! self::is_html_response() ) {
			return $html;
		}

		$policy = self::build_policy( self::inline_script_hashes( $html ) );
		$name   = self::MODE_REPORT === self::mode() ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';

		header( $name . ': ' . $policy );
		header( 'Reporting-Endpoints: csp="' . esc_url_raw( rest_url( self::REPORT_ROUTE . self::REPORT_PATH ) ) . '"' );

		return $html;
	}

	/**
	 * @return list<string> base64 sha256 hashes
	 */
	public static function inline_script_hashes( string $html ): array {
		$hashes = [];
		$tags   = new \WP_HTML_Tag_Processor( $html );

		while ( $tags->next_tag( 'SCRIPT' ) ) {
			if ( null !== $tags->get_attribute( 'src' ) ) {
				continue;
			}

			$type = strtolower( trim( (string) ( $tags->get_attribute( 'type' ) ?? '' ) ) );
			if ( ! in_array( $type, self::EXECUTABLE_TYPES, true ) ) {
				continue; // JSON data blocks (ld+json, application/json) are not executed.
			}

			$text = $tags->get_modifiable_text();
			if ( '' === $text ) {
				continue; // Truly empty scripts never execute; whitespace-only ones do and are checked.
			}

			$trimmed = trim( $text );
			if ( '' !== $trimmed && ! isset( self::$trusted[ $trimmed ] ) ) {
				continue; // Not printed by WordPress' script APIs: leave it blocked.
			}

			$hashes[] = base64_encode( hash( 'sha256', $text, true ) );
		}

		return array_values( array_unique( $hashes ) );
	}

	/**
	 * @param list<string> $hashes
	 */
	public static function build_policy( array $hashes ): string {
		$script = [ "'self'" ];
		foreach ( $hashes as $hash ) {
			$script[] = "'sha256-" . $hash . "'";
		}

		$report_url = rest_url( self::REPORT_ROUTE . self::REPORT_PATH );

		/** @var array<string, list<string>> $directives */
		$directives = [
			'default-src'     => [ "'self'" ],
			'script-src'      => $script,
			'script-src-attr' => [ "'none'" ],
			'style-src'       => [ "'self'", "'unsafe-inline'" ],
			'img-src'         => [ "'self'", 'data:', 'blob:', 'https:' ],
			'font-src'        => [ "'self'", 'data:' ],
			'connect-src'     => [ "'self'" ],
			'media-src'       => [ "'self'", 'https:' ],
			'frame-src'       => [ "'self'", 'https://www.google.com', 'https://maps.google.com', 'https://www.youtube-nocookie.com', 'https://player.vimeo.com' ],
			'worker-src'      => [ "'self'", 'blob:' ],
			'manifest-src'    => [ "'self'" ],
			'frame-ancestors' => [ "'self'" ],
			'form-action'     => [ "'self'" ],
			'base-uri'        => [ "'self'" ],
			'object-src'      => [ "'none'" ],
			'report-uri'      => [ esc_url_raw( $report_url ) ],
			'report-to'       => [ 'csp' ],
		];

		if ( is_ssl() ) {
			$directives['upgrade-insecure-requests'] = [];
		}

		/**
		 * Add third-party sources (e.g. analytics after consent) without weakening the rest.
		 *
		 * @param array<string, list<string>> $directives
		 */
		$directives = (array) apply_filters( 'nova_csp_directives', $directives );

		$parts = [];
		foreach ( $directives as $name => $values ) {
			$name = preg_replace( '/[^a-z-]/', '', strtolower( (string) $name ) ) ?? '';
			if ( '' === $name ) {
				continue;
			}
			$values  = array_map( static fn ( $v ): string => preg_replace( '/[;\r\n,]/', '', (string) $v ) ?? '', (array) $values );
			$parts[] = trim( $name . ' ' . implode( ' ', array_unique( $values ) ) );
		}

		return implode( '; ', $parts );
	}

	public function register_report_route(): void {
		register_rest_route(
			self::REPORT_ROUTE,
			self::REPORT_PATH,
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'receive_report' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Store a capped, rate-limited sample of violations in the object cache (Redis), never the DB.
	 */
	public function receive_report( \WP_REST_Request $request ): \WP_REST_Response {
		if ( RateLimiter::hit( 'csp:' . Request::ip_hash(), HOUR_IN_SECONDS ) > self::RATE_PER_HOUR ) {
			return new \WP_REST_Response( null, 204 );
		}

		// A real report is a few hundred bytes; never parse a large body sent to this public endpoint.
		$raw  = (string) $request->get_body();
		$body = strlen( $raw ) <= 16384 ? json_decode( $raw, true, 8 ) : null;
		if ( ! is_array( $body ) ) {
			return new \WP_REST_Response( null, 204 );
		}

		// Legacy report-uri format or Reporting API batch.
		$items = isset( $body['csp-report'] ) ? [ $body['csp-report'] ] : array_column( array_filter( $body, 'is_array' ), 'body' );

		$stored = get_transient( self::REPORTS_KEY );
		$stored = is_array( $stored ) ? $stored : [];

		foreach ( array_slice( $items, 0, 5 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$entry = [
				'time'      => time(),
				'directive' => sanitize_text_field( (string) ( $item['effective-directive'] ?? $item['effectiveDirective'] ?? $item['violated-directive'] ?? '' ) ),
				'blocked'   => esc_url_raw( (string) ( $item['blocked-uri'] ?? $item['blockedURL'] ?? '' ) ),
				'page'      => esc_url_raw( (string) ( $item['document-uri'] ?? $item['documentURL'] ?? '' ) ),
				'sample'    => substr( sanitize_text_field( (string) ( $item['script-sample'] ?? $item['sample'] ?? '' ) ), 0, 80 ),
			];
			array_unshift( $stored, $entry );

			do_action( 'nova_core_log', 'csp_violation', $entry, 'warning' );
		}

		set_transient( self::REPORTS_KEY, array_slice( $stored, 0, self::MAX_STORED ), WEEK_IN_SECONDS );

		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function recent_reports(): array {
		$stored = get_transient( self::REPORTS_KEY );

		return is_array( $stored ) ? array_values( $stored ) : [];
	}

	private static function is_html_response(): bool {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				return false !== stripos( $header, 'text/html' );
			}
		}

		return true; // PHP default is text/html.
	}
}
