<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\Support\RateLimiter;
use Nova\Core\Support\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PDPA / GDPR-style cookie consent (replaces Complianz).
 *
 * Cache-safe: the banner markup is identical for every visitor of a language and hidden by
 * default; assets/consent.js reads the nova_consent cookie at runtime and decides what to show.
 *
 * Script activation API (documented in Settings -> Nova Privacy):
 *   <script type="text/plain" data-nova-consent="analytics|marketing" data-src="https://..."></script>
 * Inline text/plain scripts are NOT supported (CSP).
 */
final class Consent {
	public const OPTION         = 'nova_privacy';
	public const DB_VERSION_OPT = 'nova_consent_db_version';
	public const DB_VERSION     = '1';
	public const COOKIE         = 'nova_consent';
	public const CRON_HOOK      = 'nova_consent_purge';
	public const PAGE_SLUG      = 'nova-privacy';
	public const GROUP          = 'nova_privacy_group';

	private const UUID_REGEX    = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
	private const VERSION_REGEX = '/^[A-Za-z0-9._-]{1,20}$/';
	private const RATE_LIMIT    = 10;

	/** @var array<string, mixed>|null */
	private static ?array $settings = null;

	public function register(): void {
		add_action( 'wp_head', [ $this, 'print_consent_mode' ], 1 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'wp_footer', [ $this, 'render_banner' ], 20 );
		// Paragraph-specific filter at 20 runs after the theme's year filter (10), so links come after "© Nova Studio 2026".
		add_filter( 'render_block_core/paragraph', [ $this, 'append_footer_link' ], 20, 2 );

		add_action( 'rest_api_init', [ $this, 'register_routes' ] );

		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_init', [ $this, 'maybe_install' ] );
		// Visitors post consent through REST before any admin page load may have happened.
		add_action( 'rest_api_init', [ $this, 'maybe_install' ] );
		add_action( 'admin_menu', [ $this, 'add_menu' ] );
		add_action( 'admin_post_nova_consent_export', [ $this, 'handle_export' ] );
		add_action( 'update_option_' . self::OPTION, [ $this, 'on_settings_updated' ] );

		add_action( 'init', [ $this, 'schedule_cron' ] );
		add_action( self::CRON_HOOK, [ $this, 'purge' ] );
	}

	/* ------------------------------------------------------------------ settings */

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'enabled'       => 1,
			'version'       => '1',
			'page_th'       => 0,
			'page_en'       => 0,
			'cat_analytics' => 1,
			'cat_marketing' => 1,
			'retention'     => 365,
			'title_th'      => 'เราใช้คุกกี้เพื่อประสบการณ์ที่ดีขึ้น',
			'text_th'       => 'เว็บไซต์นี้ใช้คุกกี้ที่จำเป็นเพื่อให้ทำงานได้ และใช้คุกกี้วิเคราะห์หรือการตลาดเฉพาะเมื่อคุณอนุญาต คุณเปลี่ยนใจได้ทุกเมื่อ',
			'accept_th'     => 'ยอมรับทั้งหมด',
			'reject_th'     => 'ปฏิเสธ',
			'prefs_th'      => 'ตั้งค่า',
			'save_th'       => 'บันทึกการตั้งค่า',
			'title_en'      => 'We use cookies to improve your experience',
			'text_en'       => 'This website uses necessary cookies to work, and analytics or marketing cookies only if you allow them. You can change your mind at any time.',
			'accept_en'     => 'Accept all',
			'reject_en'     => 'Reject',
			'prefs_en'      => 'Preferences',
			'save_en'       => 'Save preferences',
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		if ( null !== self::$settings ) {
			return self::$settings;
		}

		$defaults = self::defaults();
		$saved    = get_option( self::OPTION, [] );
		$saved    = is_array( $saved ) ? $saved : [];
		$merged   = $defaults;

		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $saved ) ) {
				continue;
			}
			$value = $saved[ $key ];
			// Empty text fields fall back to the default copy.
			if ( is_string( $default ) && '' === trim( (string) $value ) ) {
				continue;
			}
			$merged[ $key ] = $value;
		}

		self::$settings = $merged;

		return self::$settings;
	}

	private function enabled(): bool {
		return (bool) self::settings()['enabled'];
	}

	public function register_settings(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_settings' ],
				'default'           => self::defaults(),
			]
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ): array {
		$input    = is_array( $input ) ? $input : [];
		$defaults = self::defaults();
		$out      = [];

		$out['enabled']       = ! empty( $input['enabled'] ) ? 1 : 0;
		$out['cat_analytics'] = ! empty( $input['cat_analytics'] ) ? 1 : 0;
		$out['cat_marketing'] = ! empty( $input['cat_marketing'] ) ? 1 : 0;

		$version        = isset( $input['version'] ) ? preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $input['version'] ) : '';
		$version        = substr( (string) $version, 0, 20 );
		$out['version'] = '' === $version ? (string) $defaults['version'] : $version;

		$out['page_th'] = isset( $input['page_th'] ) ? absint( $input['page_th'] ) : 0;
		$out['page_en'] = isset( $input['page_en'] ) ? absint( $input['page_en'] ) : 0;

		$retention        = isset( $input['retention'] ) ? absint( $input['retention'] ) : (int) $defaults['retention'];
		$out['retention'] = max( 1, min( 3650, $retention ) );

		foreach ( [ 'th', 'en' ] as $lang ) {
			foreach ( [ 'title', 'accept', 'reject', 'prefs', 'save' ] as $field ) {
				$key         = $field . '_' . $lang;
				$out[ $key ] = isset( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : '';
			}
			$out[ 'text_' . $lang ] = isset( $input[ 'text_' . $lang ] ) ? sanitize_textarea_field( (string) $input[ 'text_' . $lang ] ) : '';
		}

		return $out;
	}

	public function on_settings_updated(): void {
		self::$settings = null;
		// Banner HTML is cached with every page.
		do_action( 'nova_page_cache_purge' );
		do_action( 'nova_core_log', 'settings_saved', [ 'module' => 'consent', 'summary' => 'Nova Privacy settings saved' ], 'info' );
	}

	/* ------------------------------------------------------------------ language / copy */

	private function current_lang(): string {
		$lang = function_exists( 'pll_current_language' ) ? pll_current_language( 'slug' ) : 'th';

		return 'en' === $lang ? 'en' : 'th';
	}

	/**
	 * @return array<string, string>
	 */
	private function copy( string $lang ): array {
		$s = self::settings();

		$fixed = [
			'th' => [
				'policy'          => 'นโยบายความเป็นส่วนตัว',
				'region'          => 'การตั้งค่าคุกกี้',
				'dialog_title'    => 'ตั้งค่าคุกกี้',
				'dialog_intro'    => 'เลือกประเภทคุกกี้ที่คุณอนุญาต คุณเปลี่ยนการตั้งค่าได้ทุกเมื่อจากลิงก์ “ตั้งค่าคุกกี้” ท้ายหน้าเว็บ',
				'close'           => 'ปิด',
				'always_on'       => 'เปิดตลอดเวลา',
				'necessary'       => 'คุกกี้ที่จำเป็น',
				'necessary_desc'  => 'จำเป็นต่อการทำงานของเว็บไซต์ เช่น ความปลอดภัยและการจดจำการตั้งค่านี้ ปิดไม่ได้',
				'analytics'       => 'คุกกี้วิเคราะห์',
				'analytics_desc'  => 'ช่วยให้เราเข้าใจว่าผู้เข้าชมใช้งานเว็บไซต์อย่างไร เพื่อปรับปรุงเนื้อหาและประสิทธิภาพ',
				'marketing'       => 'คุกกี้การตลาด',
				'marketing_desc'  => 'ใช้วัดผลโฆษณาและแสดงเนื้อหาที่เกี่ยวข้องกับความสนใจของคุณ',
				'footer_link'     => 'ตั้งค่าคุกกี้',
			],
			'en' => [
				'policy'          => 'Privacy policy',
				'region'          => 'Cookie settings',
				'dialog_title'    => 'Cookie preferences',
				'dialog_intro'    => 'Choose which cookies you allow. You can change this at any time from the “Cookie settings” link in the footer.',
				'close'           => 'Close',
				'always_on'       => 'Always on',
				'necessary'       => 'Necessary cookies',
				'necessary_desc'  => 'Required for the site to work, for example security and remembering this choice. They cannot be turned off.',
				'analytics'       => 'Analytics cookies',
				'analytics_desc'  => 'Help us understand how visitors use the site so we can improve content and performance.',
				'marketing'       => 'Marketing cookies',
				'marketing_desc'  => 'Used to measure advertising and show content relevant to your interests.',
				'footer_link'     => 'Cookie settings',
			],
		];

		$copy = $fixed[ $lang ];
		foreach ( [ 'title', 'text', 'accept', 'reject', 'prefs', 'save' ] as $field ) {
			$copy[ $field ] = (string) $s[ $field . '_' . $lang ];
		}

		return $copy;
	}

	private function privacy_url( string $lang ): string {
		$s       = self::settings();
		$page_id = (int) $s[ 'page_' . $lang ];

		if ( 0 === $page_id ) {
			$other = 'th' === $lang ? (int) $s['page_en'] : (int) $s['page_th'];
			if ( $other > 0 && function_exists( 'pll_get_post' ) ) {
				$translated = pll_get_post( $other, $lang );
				$page_id    = is_numeric( $translated ) ? (int) $translated : 0;
			}
		}

		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		return (string) get_privacy_policy_url();
	}

	/* ------------------------------------------------------------------ front end */

	/**
	 * Static for every visitor: the cookie is read at runtime inside the script.
	 */
	public function print_consent_mode(): void {
		if ( ! $this->enabled() ) {
			return;
		}

		// Site-wide values (same for every visitor), so the script text is identical for all and hashable by the CSP.
		$s       = self::settings();
		$version = wp_json_encode( (string) $s['version'] );
		$an      = $s['cat_analytics'] ? 'true' : 'false';
		$mk      = $s['cat_marketing'] ? 'true' : 'false';

		$js = "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}"
			. "gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'denied',functionality_storage:'granted',security_storage:'granted',wait_for_update:500});"
			. "try{var V=" . $version . ",A=" . $an . ",M=" . $mk . ";var m=document.cookie.match(/(?:^|; )nova_consent=([^;]*)/);if(m){var c=JSON.parse(decodeURIComponent(m[1]));"
			. "if(c&&typeof c==='object'&&c.v===V){var mk=M&&c.marketing===true?'granted':'denied';gtag('consent','update',{ad_storage:mk,ad_user_data:mk,ad_personalization:mk,analytics_storage:A&&c.analytics===true?'granted':'denied'});}}}catch(e){}";

		wp_print_inline_script_tag( $js, [ 'id' => 'nova-consent-mode' ] );
	}

	public function enqueue(): void {
		if ( ! $this->enabled() || is_admin() ) {
			return;
		}

		$dir = dirname( NOVA_CORE_FILE ) . '/assets/';
		$url = plugin_dir_url( NOVA_CORE_FILE ) . 'assets/';

		$css_ver = file_exists( $dir . 'consent.css' ) ? (string) filemtime( $dir . 'consent.css' ) : '1';
		$js_ver  = file_exists( $dir . 'consent.js' ) ? (string) filemtime( $dir . 'consent.js' ) : '1';

		wp_enqueue_style( 'nova-consent', $url . 'consent.css', [], $css_ver );
		wp_enqueue_script(
			'nova-consent',
			$url . 'consent.js',
			[],
			$js_ver,
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
	}

	public function render_banner(): void {
		if ( ! $this->enabled() ) {
			return;
		}

		$lang = $this->current_lang();
		$c    = $this->copy( $lang );
		$s    = self::settings();
		$url  = $this->privacy_url( $lang );

		$analytics = (bool) $s['cat_analytics'];
		$marketing = (bool) $s['cat_marketing'];

		echo '<div class="nova-consent-root" data-nova-consent-root'
			. ' data-version="' . esc_attr( (string) $s['version'] ) . '"'
			. ' data-lang="' . esc_attr( $lang ) . '"'
			. ' data-endpoint="' . esc_url( rest_url( 'nova/v1/consent' ) ) . '"'
			. ' data-analytics="' . ( $analytics ? '1' : '0' ) . '"'
			. ' data-marketing="' . ( $marketing ? '1' : '0' ) . '">';

		// Banner.
		echo '<div id="nova-consent-banner" class="nova-consent" role="region" aria-labelledby="nova-consent-title" hidden>';
		echo '<div class="nova-consent__body">';
		echo '<p id="nova-consent-title" class="nova-consent__title">' . esc_html( $c['title'] ) . '</p>';
		echo '<p class="nova-consent__text">' . esc_html( $c['text'] );
		if ( '' !== $url ) {
			echo ' <a class="nova-consent__link" href="' . esc_url( $url ) . '">' . esc_html( $c['policy'] ) . '</a>';
		}
		echo '</p></div>';
		echo '<div class="nova-consent__actions">';
		echo '<button type="button" class="nova-consent__btn" data-nova-action="accept">' . esc_html( $c['accept'] ) . '</button>';
		echo '<button type="button" class="nova-consent__btn" data-nova-action="reject">' . esc_html( $c['reject'] ) . '</button>';
		echo '<button type="button" class="nova-consent__btn" data-nova-action="prefs" aria-haspopup="dialog">' . esc_html( $c['prefs'] ) . '</button>';
		echo '</div></div>';

		// Preferences dialog.
		echo '<dialog id="nova-consent-dialog" class="nova-consent-dialog" aria-labelledby="nova-consent-dialog-title">';
		echo '<div class="nova-consent-dialog__head">';
		echo '<h2 id="nova-consent-dialog-title" class="nova-consent-dialog__title">' . esc_html( $c['dialog_title'] ) . '</h2>';
		echo '<button type="button" class="nova-consent-dialog__close" data-nova-action="close" aria-label="' . esc_attr( $c['close'] ) . '"><span aria-hidden="true">&times;</span></button>';
		echo '</div>';
		echo '<p class="nova-consent-dialog__intro">' . esc_html( $c['dialog_intro'] ) . '</p>';

		echo '<div class="nova-consent-cat">';
		echo '<div class="nova-consent-cat__row"><span class="nova-consent-cat__name" id="nova-cat-necessary">' . esc_html( $c['necessary'] ) . '</span>';
		echo '<span class="nova-consent-cat__badge">' . esc_html( $c['always_on'] ) . '</span></div>';
		echo '<p class="nova-consent-cat__desc">' . esc_html( $c['necessary_desc'] ) . '</p></div>';

		foreach (
			[
				'analytics' => $analytics,
				'marketing' => $marketing,
			] as $cat => $on
		) {
			if ( ! $on ) {
				continue;
			}
			echo '<div class="nova-consent-cat"><div class="nova-consent-cat__row">';
			echo '<label class="nova-consent-cat__name" for="nova-cat-' . esc_attr( $cat ) . '">' . esc_html( $c[ $cat ] ) . '</label>';
			echo '<input type="checkbox" role="switch" class="nova-consent-switch" id="nova-cat-' . esc_attr( $cat ) . '" data-nova-cat="' . esc_attr( $cat ) . '" aria-describedby="nova-cat-' . esc_attr( $cat ) . '-desc">';
			echo '</div><p class="nova-consent-cat__desc" id="nova-cat-' . esc_attr( $cat ) . '-desc">' . esc_html( $c[ $cat . '_desc' ] ) . '</p></div>';
		}

		echo '<div class="nova-consent-dialog__actions">';
		echo '<button type="button" class="nova-consent__btn" data-nova-action="save">' . esc_html( $c['save'] ) . '</button>';
		echo '<button type="button" class="nova-consent__btn" data-nova-action="accept">' . esc_html( $c['accept'] ) . '</button>';
		echo '</div></dialog>';

		echo '</div>';
	}

	/**
	 * Append a "Cookie settings" link to the footer copyright paragraph.
	 *
	 * @param array<string, mixed> $block
	 */
	public function append_footer_link( string $content, array $block ): string {
		if ( ! $this->enabled() ) {
			return $content;
		}

		$class = isset( $block['attrs']['className'] ) ? (string) $block['attrs']['className'] : '';
		if ( 1 !== preg_match( '/(?:^|\s)nova-copyright(?:\s|$)/', $class ) ) {
			return $content;
		}
		if ( str_contains( $content, '#nova-cookie-settings' ) ) {
			return $content;
		}

		$pos = strripos( $content, '</p>' );
		if ( false === $pos ) {
			return $content;
		}

		$lang = $this->current_lang();
		$c    = $this->copy( $lang );
		$link = '';

		// Privacy policy of the current language (Nova → Cookies & PDPA), shown before "Cookie settings".
		$page_id = (int) ( self::settings()[ 'en' === $lang ? 'page_en' : 'page_th' ] ?? 0 );
		$url     = $page_id > 0 && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : false;
		if ( is_string( $url ) ) {
			$label = 'en' === $lang ? 'Privacy policy' : 'นโยบายความเป็นส่วนตัว';
			$link .= ' <span aria-hidden="true">&middot;</span> <a href="' . esc_url( $url ) . '" class="nova-privacy-link">' . esc_html( $label ) . '</a>';
		}

		$link .= ' <span aria-hidden="true">&middot;</span> <a href="#nova-cookie-settings" class="nova-cookie-link">' . esc_html( $c['footer_link'] ) . '</a>';

		return substr( $content, 0, $pos ) . $link . substr( $content, $pos );
	}

	/* ------------------------------------------------------------------ REST + log table */

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'nova_consent_log';
	}

	public function maybe_install(): void {
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPT ) ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  consent_id char(36) NOT NULL,
  ip_hash char(32) NOT NULL,
  choices varchar(64) NOT NULL,
  policy_version varchar(20) NOT NULL,
  lang char(2) NOT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY consent_id (consent_id)
) {$charset};";

		dbDelta( $sql );
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			error_log( 'Nova Core could not install table ' . $table );
			return;
		}

		update_option( self::DB_VERSION_OPT, self::DB_VERSION, false );
	}

	public function register_routes(): void {
		register_rest_route(
			'nova/v1',
			'/consent',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'rest_log' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'nonce'     => [
						'required'          => false,
						'type'              => 'string',
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && 1 === preg_match( self::UUID_REGEX, $v ),
					],
					'id'        => [
						'required'          => false,
						'type'              => 'string',
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && ( '' === $v || 1 === preg_match( self::UUID_REGEX, $v ) ),
					],
					'sig'       => [
						'required'          => false,
						'type'              => 'string',
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && ( '' === $v || 1 === preg_match( '/^[0-9a-f]{64}$/', $v ) ),
					],
					'analytics' => [
						'required'          => true,
						'type'              => 'boolean',
						'validate_callback' => static fn( $v ): bool => is_bool( $v ),
					],
					'marketing' => [
						'required'          => true,
						'type'              => 'boolean',
						'validate_callback' => static fn( $v ): bool => is_bool( $v ),
					],
					'version'   => [
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && 1 === preg_match( self::VERSION_REGEX, $v ),
					],
					'lang'      => [
						'required'          => true,
						'type'              => 'string',
						'enum'              => [ 'th', 'en' ],
						'validate_callback' => static fn( $v ): bool => in_array( $v, [ 'th', 'en' ], true ),
					],
				],
			]
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_log( \WP_REST_Request $request ) {
		if ( ! $this->same_origin( $request ) ) {
			return new \WP_Error( 'nova_consent_forbidden', 'Cross-site request rejected.', [ 'status' => 403 ] );
		}

		if ( RateLimiter::hit( 'consent:' . Request::ip_hash(), HOUR_IN_SECONDS ) > self::RATE_LIMIT ) {
			return new \WP_Error( 'nova_consent_rate_limited', 'Too many requests.', [ 'status' => 429 ] );
		}

		$cap = (int) apply_filters( 'nova_consent_hourly_cap', 3000 );
		if ( RateLimiter::hit( 'consent:all', HOUR_IN_SECONDS ) > $cap ) {
			return new \WP_Error( 'nova_consent_rate_limited', 'Too many requests.', [ 'status' => 429 ] );
		}

		$s = self::settings();
		if ( ! $s['enabled'] ) {
			return new \WP_Error( 'nova_consent_disabled', 'Consent banner is disabled.', [ 'status' => 400 ] );
		}
		if ( (string) $request->get_param( 'version' ) !== (string) $s['version'] ) {
			return new \WP_Error( 'nova_consent_version', 'Policy version mismatch.', [ 'status' => 400 ] );
		}

		// Server-issued receipt: an existing ID is reused only with a valid signature.
		$id  = strtolower( (string) $request->get_param( 'id' ) );
		$sig = (string) $request->get_param( 'sig' );
		if ( '' === $id || '' === $sig || ! hash_equals( self::sign( $id ), strtolower( $sig ) ) ) {
			$id = strtolower( wp_generate_uuid4() );
		}

		$this->maybe_install();

		global $wpdb;
		$choices = wp_json_encode(
			[
				'analytics' => (bool) $s['cat_analytics'] && true === (bool) $request->get_param( 'analytics' ),
				'marketing' => (bool) $s['cat_marketing'] && true === (bool) $request->get_param( 'marketing' ),
			]
		);

		$ok = $wpdb->insert(
			self::table(),
			[
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
				'consent_id'     => $id,
				'ip_hash'        => Request::ip_hash(),
				'choices'        => (string) $choices,
				'policy_version' => (string) $s['version'],
				'lang'           => (string) $request->get_param( 'lang' ),
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $ok ) {
			return new \WP_Error( 'nova_consent_failed', 'Could not store consent.', [ 'status' => 500 ] );
		}

		return new \WP_REST_Response(
			[
				'ok'    => true,
				'id'    => $id,
				'sig'   => self::sign( $id ),
				'nonce' => (string) $request->get_param( 'nonce' ),
			],
			201
		);
	}

	private static function sign( string $id ): string {
		return hash_hmac( 'sha256', $id, wp_salt( 'auth' ) );
	}

	/**
	 * Origin (or Referer when Origin is absent) host must equal the site host.
	 */
	private function same_origin( \WP_REST_Request $request ): bool {
		$source = (string) $request->get_header( 'origin' );
		if ( '' === $source ) {
			$source = (string) $request->get_header( 'referer' );
		}
		if ( '' === $source ) {
			return false;
		}

		$host = wp_parse_url( $source, PHP_URL_HOST );
		$site = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) && is_string( $site ) && '' !== $host && strtolower( $host ) === strtolower( $site );
	}

	/* ------------------------------------------------------------------ retention */

	public function schedule_cron(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public function purge(): void {
		global $wpdb;

		$days   = max( 1, (int) self::settings()['retention'] );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$table  = self::table();

		// Batched so a large table does not lock for long.
		for ( $i = 0; $i < 50; $i++ ) {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT 1000", $cutoff ) );
			if ( ! is_int( $deleted ) || $deleted < 1000 ) {
				break;
			}
		}
	}

	/* ------------------------------------------------------------------ admin */

	public function add_menu(): void {
		\Nova\Core\Admin\Menu::add_page( self::PAGE_SLUG, [ $this, 'render_page' ] );
	}

	/**
	 * @return array{accept:int,reject:int,partial:int}
	 */
	public function stats(): array {
		global $wpdb;

		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$out   = [
			'accept'  => 0,
			'reject'  => 0,
			'partial' => 0,
		];

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT choices, COUNT(*) AS c FROM {$table} WHERE created_at >= %s GROUP BY choices", $since ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return $out;
		}

		foreach ( $rows as $row ) {
			$choices = json_decode( (string) $row['choices'], true );
			$a       = is_array( $choices ) && ! empty( $choices['analytics'] );
			$m       = is_array( $choices ) && ! empty( $choices['marketing'] );
			$n       = (int) $row['c'];
			if ( $a && $m ) {
				$out['accept'] += $n;
			} elseif ( ! $a && ! $m ) {
				$out['reject'] += $n;
			} else {
				$out['partial'] += $n;
			}
		}

		return $out;
	}

	public function handle_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nova-core' ), 403 );
		}
		check_admin_referer( 'nova_consent_export' );

		global $wpdb;
		$table = self::table();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="nova-consent-log-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}

		fputcsv( $out, [ 'id', 'created_at_utc', 'consent_id', 'ip_hash', 'choices', 'policy_version', 'lang' ], ',', '"', '' );

		$last = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT id, created_at, consent_id, ip_hash, choices, policy_version, lang FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 1000", $last ),
				ARRAY_N
			);
			if ( ! is_array( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				fputcsv( $out, $row, ',', '"', '' );
				$last = (int) $row[0];
			}
		} while ( 1000 === count( $rows ) );

		fclose( $out );
		exit;
	}

	private function field_name( string $key ): string {
		return self::OPTION . '[' . $key . ']';
	}

	private function text_field( string $key, string $label, bool $textarea = false ): void {
		$s     = self::settings();
		$value = (string) $s[ $key ];

		echo '<tr><th scope="row"><label for="nova-privacy-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( $textarea ) {
			echo '<textarea class="large-text" rows="3" id="nova-privacy-' . esc_attr( $key ) . '" name="' . esc_attr( $this->field_name( $key ) ) . '">' . esc_textarea( $value ) . '</textarea>';
		} else {
			echo '<input type="text" class="regular-text" id="nova-privacy-' . esc_attr( $key ) . '" name="' . esc_attr( $this->field_name( $key ) ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '</td></tr>';
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'nova-core' ), 403 );
		}

		$this->maybe_install();
		$s     = self::settings();
		$stats = $this->stats();
		$url   = wp_nonce_url( admin_url( 'admin-post.php?action=nova_consent_export' ), 'nova_consent_export' );

		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		settings_errors();

		echo '<h2>' . esc_html__( 'Consent choices, last 30 days', 'nova-core' ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: accepted all, 2: rejected, 3: partial */
				__( 'Accepted all: %1$d · Rejected: %2$d · Custom: %3$d', 'nova-core' ),
				$stats['accept'],
				$stats['reject'],
				$stats['partial']
			)
		) . '</p>';
		echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Export consent log (CSV)', 'nova-core' ) . '</a></p>';

		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row">' . esc_html__( 'Banner', 'nova-core' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $this->field_name( 'enabled' ) ) . '" value="1"' . checked( (bool) $s['enabled'], true, false ) . '> ' . esc_html__( 'Enable the cookie banner', 'nova-core' ) . '</label></td></tr>';

		echo '<tr><th scope="row"><label for="nova-privacy-version">' . esc_html__( 'Policy version', 'nova-core' ) . '</label></th><td><input type="text" class="small-text" maxlength="20" id="nova-privacy-version" name="' . esc_attr( $this->field_name( 'version' ) ) . '" value="' . esc_attr( (string) $s['version'] ) . '"><p class="description">' . esc_html__( 'Changing the version asks every visitor for consent again.', 'nova-core' ) . '</p></td></tr>';

		foreach ( [ 'th' => 'Thai', 'en' => 'English' ] as $lang => $name ) {
			echo '<tr><th scope="row"><label for="nova-privacy-page-' . esc_attr( $lang ) . '">' . esc_html( sprintf( /* translators: %s: language */ __( 'Privacy page (%s)', 'nova-core' ), $name ) ) . '</label></th><td>';
			wp_dropdown_pages(
				[
					'name'              => $this->field_name( 'page_' . $lang ),
					'id'                => 'nova-privacy-page-' . $lang,
					'selected'          => (int) $s[ 'page_' . $lang ],
					'show_option_none'  => __( '— None —', 'nova-core' ),
					'option_none_value' => '0',
				]
			);
			echo '</td></tr>';
		}

		echo '<tr><th scope="row">' . esc_html__( 'Optional categories', 'nova-core' ) . '</th><td>';
		echo '<label><input type="checkbox" name="' . esc_attr( $this->field_name( 'cat_analytics' ) ) . '" value="1"' . checked( (bool) $s['cat_analytics'], true, false ) . '> ' . esc_html__( 'Analytics', 'nova-core' ) . '</label><br>';
		echo '<label><input type="checkbox" name="' . esc_attr( $this->field_name( 'cat_marketing' ) ) . '" value="1"' . checked( (bool) $s['cat_marketing'], true, false ) . '> ' . esc_html__( 'Marketing', 'nova-core' ) . '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="nova-privacy-retention">' . esc_html__( 'Log retention (days)', 'nova-core' ) . '</label></th><td><input type="number" min="1" max="3650" class="small-text" id="nova-privacy-retention" name="' . esc_attr( $this->field_name( 'retention' ) ) . '" value="' . esc_attr( (string) (int) $s['retention'] ) . '"></td></tr>';

		echo '</table>';

		foreach ( [ 'th' => 'Thai', 'en' => 'English' ] as $lang => $name ) {
			echo '<h2>' . esc_html( sprintf( /* translators: %s: language */ __( 'Banner text (%s)', 'nova-core' ), $name ) ) . '</h2><table class="form-table" role="presentation">';
			$this->text_field( 'title_' . $lang, __( 'Title', 'nova-core' ) );
			$this->text_field( 'text_' . $lang, __( 'Text', 'nova-core' ), true );
			$this->text_field( 'accept_' . $lang, __( 'Accept all button', 'nova-core' ) );
			$this->text_field( 'reject_' . $lang, __( 'Reject button', 'nova-core' ) );
			$this->text_field( 'prefs_' . $lang, __( 'Preferences button', 'nova-core' ) );
			$this->text_field( 'save_' . $lang, __( 'Save button', 'nova-core' ) );
			echo '</table>';
		}

		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Loading scripts after consent', 'nova-core' ) . '</h2>';
		echo '<p>' . esc_html__( 'Third-party scripts must be added as external files and stay inactive until the visitor consents:', 'nova-core' ) . '</p>';
		echo '<pre><code>' . esc_html( '<script type="text/plain" data-nova-consent="analytics" data-src="https://example.com/script.js" async></script>' ) . '</code></pre>';
		echo '<p>' . esc_html__( 'Use data-nova-consent="analytics" or "marketing". Inline text/plain scripts are not supported because of the Content Security Policy. The source host must also be allowed through the nova_csp_directives filter. A "nova:consent" event is dispatched on document after every choice.', 'nova-core' ) . '</p>';
		echo '<p>' . esc_html__( 'Add a link with href="#nova-cookie-settings" anywhere to let visitors reopen the preferences.', 'nova-core' ) . '</p>';
		echo '</div>';
	}
}
