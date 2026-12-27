<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\Support\RateLimiter;
use Nova\Core\Support\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cache-safe anti-spam layer for Contact Form 7 (no third-party CAPTCHA).
 *
 * All injected HTML is identical for every visitor so full-page caching remains valid.
 * Client-side interaction timing is populated at runtime by assets/form-shield.js.
 */
final class FormShield {
	private const HONEYPOT_FIELD    = 'nova_hp_url';
	private const TIMESTAMP_FIELD   = 'nova_ts';
	private const ELAPSED_FIELD     = 'nova_elapsed';
	private const MIN_ELAPSED_MS    = 3000;
	private const MAX_ELAPSED_MS    = 21600000; // 6 hours.
	private const MAX_FIELD_CHARS   = 5000;
	private const MAX_PAYLOAD_DEPTH = 3;
	private const MAX_STRINGS       = 200;
	private const MAX_TOTAL_CHARS   = 20000;
	private const MAX_URLS          = 3;
	private const RATE_LIMIT_MAX    = 5;
	private const RATE_LIMIT_WINDOW = 600; // 10 minutes.

	public function register(): void {
		add_filter( 'wpcf7_form_elements', [ $this, 'append_shield_fields' ] );
		add_action( 'wpcf7_enqueue_scripts', [ $this, 'enqueue_script' ] );
		add_filter( 'wpcf7_spam', [ $this, 'check_spam' ], 10, 2 );
	}

	public function append_shield_fields( string $elements ): string {
		if ( str_contains( $elements, 'name="' . self::HONEYPOT_FIELD . '"' ) ) {
			return $elements;
		}

		$hp = sprintf(
			'<span class="nova-hp" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;"><label>Website<input type="text" name="%s" value="" tabindex="-1" autocomplete="off"></label></span>',
			esc_attr( self::HONEYPOT_FIELD )
		);

		$ts = sprintf(
			'<input type="hidden" name="%s" value="">',
			esc_attr( self::TIMESTAMP_FIELD )
		);

		$elapsed = sprintf(
			'<input type="hidden" name="%s" value="">',
			esc_attr( self::ELAPSED_FIELD )
		);

		return $elements . $hp . $ts . $elapsed;
	}

	public function enqueue_script(): void {
		$path = NOVA_CORE_DIR . '/assets/form-shield.js';
		if ( ! is_readable( $path ) ) {
			return;
		}

		$mtime   = filemtime( $path );
		$version = false !== $mtime ? (string) $mtime : NOVA_CORE_VERSION;

		wp_enqueue_script(
			'nova-form-shield',
			plugins_url( 'assets/form-shield.js', NOVA_CORE_FILE ),
			[],
			$version,
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
	}

	/**
	 * Evaluate CF7 submission against per-IP rate limit, honeypot, interaction timing,
	 * payload bounds, field length, and URL count. Never forces wpcf7_skip_spam_check.
	 */
	public function check_spam( bool $spam, mixed $submission = null ): bool {
		if ( $spam ) {
			return true;
		}

		// 1. Rate limit first so rejected submissions still consume the per-IP quota.
		if ( $this->is_rate_limited() ) {
			$this->log_blocked( 'rate_limited', $submission );
			return true;
		}

		$posted = $this->extract_posted_data( $submission );

		// 2. Honeypot must remain empty.
		$honeypot = $this->read_field( $posted, self::HONEYPOT_FIELD );
		if ( '' !== trim( $honeypot ) ) {
			$this->log_blocked( 'honeypot', $submission );
			return true;
		}

		// 3. Elapsed time since first user interaction must be within [3 s, 6 h].
		$elapsed_raw = trim( $this->read_field( $posted, self::ELAPSED_FIELD ) );
		if ( '' !== $elapsed_raw ) {
			if ( 1 !== preg_match( '/^\d{1,9}$/', $elapsed_raw ) ) {
				$this->log_blocked( 'missing_or_invalid_ts', $submission );
				return true;
			}
			$elapsed_ms = (int) $elapsed_raw;
		} else {
			// Fallback for pages cached before this change; remove in the next release.
			$ts_raw = trim( $this->read_field( $posted, self::TIMESTAMP_FIELD ) );
			if ( '' === $ts_raw || 1 !== preg_match( '/^\d{10,16}$/', $ts_raw ) ) {
				$this->log_blocked( 'missing_or_invalid_ts', $submission );
				return true;
			}
			$now_ms     = (int) round( microtime( true ) * 1000 );
			$elapsed_ms = $now_ms - (int) $ts_raw;
		}

		if ( $elapsed_ms < self::MIN_ELAPSED_MS ) {
			$this->log_blocked( 'too_fast', $submission );
			return true;
		}

		if ( $elapsed_ms > self::MAX_ELAPSED_MS ) {
			$this->log_blocked( 'too_old', $submission );
			return true;
		}

		// 4. Reject oversized payloads, oversized fields (> 5000 chars), and excessive URLs (> 3 URLs).
		$strings = $this->collect_user_strings( $posted );
		if ( null === $strings ) {
			$this->log_blocked( 'payload_too_large', $submission );
			return true;
		}

		$url_count = 0;
		foreach ( $strings as $value ) {
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
			if ( $length > self::MAX_FIELD_CHARS ) {
				$this->log_blocked( 'field_too_long', $submission );
				return true;
			}

			$matches = preg_match_all( '#(?:https?://|www\.)[^\s<>"\']+#i', $value );
			if ( is_int( $matches ) && $matches > 0 ) {
				$url_count += $matches;
			}
		}

		if ( $url_count > self::MAX_URLS ) {
			$this->log_blocked( 'too_many_urls', $submission );
			return true;
		}

		return false;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function extract_posted_data( mixed $submission ): array {
		if ( is_object( $submission ) && method_exists( $submission, 'get_posted_data' ) ) {
			$data = $submission->get_posted_data();
			if ( is_array( $data ) ) {
				return $data;
			}
		}

		return [];
	}

	/**
	 * Read a shield field from CF7 posted data with $_POST fallback.
	 *
	 * @param array<string, mixed> $posted
	 */
	private function read_field( array $posted, string $name ): string {
		if ( array_key_exists( $name, $posted ) && is_scalar( $posted[ $name ] ) ) {
			return (string) $posted[ $name ];
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles submission verification before wpcf7_spam.
		if ( isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return (string) wp_unslash( $_POST[ $name ] );
		}

		return '';
	}

	/**
	 * Flatten user-submitted string values, excluding internal CF7 and shield fields.
	 * Returns null when the payload exceeds depth, string-count, or total-character bounds.
	 *
	 * @param array<string, mixed> $posted
	 * @return list<string>|null
	 */
	private function collect_user_strings( array $posted ): ?array {
		$strings     = [];
		$total_chars = 0;

		foreach ( $posted as $key => $value ) {
			$key_str = (string) $key;
			if (
				str_starts_with( $key_str, '_wpcf7' )
				|| self::HONEYPOT_FIELD === $key_str
				|| self::TIMESTAMP_FIELD === $key_str
				|| self::ELAPSED_FIELD === $key_str
			) {
				continue;
			}

			if ( ! $this->append_strings( $value, $strings, $total_chars, 0 ) ) {
				return null;
			}
		}

		return $strings;
	}

	/**
	 * @param list<string> $strings
	 */
	private function append_strings( mixed $value, array &$strings, int &$total_chars, int $depth ): bool {
		if ( is_string( $value ) ) {
			if ( count( $strings ) >= self::MAX_STRINGS ) {
				return false;
			}

			$length       = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
			$total_chars += $length;
			if ( $total_chars > self::MAX_TOTAL_CHARS ) {
				return false;
			}

			$strings[] = $value;
			return true;
		}

		if ( is_array( $value ) ) {
			if ( $depth >= self::MAX_PAYLOAD_DEPTH ) {
				return false;
			}

			foreach ( $value as $item ) {
				if ( ! $this->append_strings( $item, $strings, $total_chars, $depth + 1 ) ) {
					return false;
				}
			}
		}

		return true;
	}

	private function is_rate_limited(): bool {
		$count = RateLimiter::hit( 'fs_rate:' . Request::ip_hash(), self::RATE_LIMIT_WINDOW );

		return $count > self::RATE_LIMIT_MAX;
	}

	private function log_blocked( string $reason, mixed $submission ): void {
		$form_id = 0;
		if ( is_object( $submission ) && method_exists( $submission, 'get_contact_form' ) ) {
			$form = $submission->get_contact_form();
			if ( is_object( $form ) && method_exists( $form, 'id' ) ) {
				$form_id = (int) $form->id();
			}
		}

		do_action(
			'nova_core_log',
			'form_spam_blocked',
			[
				'reason'  => $reason,
				'form_id' => $form_id,
				'ip_hash' => Request::ip_hash(),
			],
			'warning'
		);
	}
}
