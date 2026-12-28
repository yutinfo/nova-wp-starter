<?php
declare(strict_types=1);

namespace Nova\Core\Admin;

use Nova\Core\ActivityLog\Store;
use Nova\Core\Backups;
use Nova\Core\Consent;
use Nova\Core\Csp;
use Nova\Core\LoginGuard;
use Nova\Core\PageCache;
use Nova\Core\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nova → Overview: one screen with the state of every nova-core area and a link into each.
 * Read-only; every value is escaped on output.
 */
final class Overview {
	private const OK   = 'ok';
	private const WARN = 'warn';
	private const BAD  = 'bad';
	private const INFO = 'info';

	public static function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$env = wp_get_environment_type();
		echo '<div class="wrap nova-overview">';
		echo '<header class="nova-page-header">';
		echo '<h1 class="nova-overview__title">' . esc_html__( 'Nova', 'nova-core' )
			. ' <span class="nova-overview__env nova-overview__env--' . esc_attr( $env ) . '">' . esc_html( self::environment_label( $env ) ) . '</span></h1>';
		echo '<p>' . esc_html__( 'Everything that keeps this site fast, findable and safe — in one place.', 'nova-core' ) . '</p>';
		echo '</header><div class="nova-cards">';
		foreach ( self::cards() as $card ) {
			self::card( $card );
		}
		echo '</div></div>';
	}

	public static function render_dashboard_status(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<h3>' . esc_html__( 'Site status', 'nova-core' ) . '</h3>';
		foreach ( self::cards() as $card ) {
			echo '<details class="nova-dashboard__status"><summary>';
			echo '<strong>' . esc_html( Menu::label( $card['slug'] ) ) . '</strong> ';
			self::render_status( $card['state'], $card['status'] );
			echo '</summary>';
			self::render_details( $card );
			echo '</details>';
		}
	}

	/**
	 * Collect the same details for both views, at most once per request.
	 *
	 * @return list<array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>,events?:list<array{0:string,1:string}>}>
	 */
	private static function cards(): array {
		static $cards = null;
		if ( null === $cards ) {
			$env   = wp_get_environment_type();
			$cards = [
				self::company_card(),
				self::cache_card(),
				self::seo_card( $env ),
				self::security_card( $env ),
				self::backup_card( $env ),
				self::privacy_card(),
				self::activity_card(),
			];
		}

		return $cards;
	}

	private static function environment_label( string $environment ): string {
		return match ( $environment ) {
			'local'       => _x( 'Local', 'environment name', 'nova-core' ),
			'development' => _x( 'Development', 'environment name', 'nova-core' ),
			'staging'     => _x( 'Staging', 'environment name', 'nova-core' ),
			'production'  => _x( 'Production', 'environment name', 'nova-core' ),
		};
	}

	/**
	 * @param array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>,events?:list<array{0:string,1:string}>} $card
	 */
	private static function card( array $card ): void {
		echo '<section class="nova-card" aria-labelledby="nova-card-' . esc_attr( $card['slug'] ) . '">';
		echo '<h2 id="nova-card-' . esc_attr( $card['slug'] ) . '">' . esc_html( Menu::label( $card['slug'] ) ) . '</h2>';
		echo '<p class="nova-card__status">';
		self::render_status( $card['state'], $card['status'] );
		echo '</p>';
		self::render_details( $card );
		echo '</section>';
	}

	private static function render_status( string $state, string $status ): void {
		$icon = match ( $state ) {
			self::OK   => '✓',
			self::WARN => '!',
			self::BAD  => '×',
			self::INFO => 'ℹ',
		};

		echo '<span class="nova-status nova-status--' . esc_attr( $state ) . '">'
			. '<span aria-hidden="true">' . esc_html( $icon ) . '</span> ' . esc_html( $status ) . '</span>';
	}

	/** @param array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>,events?:list<array{0:string,1:string}>} $card */
	private static function render_details( array $card ): void {
		if ( [] !== $card['facts'] ) {
			echo '<dl class="nova-card__facts">';
			foreach ( $card['facts'] as [ $label, $value ] ) {
				echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
			}
			echo '</dl>';
		}

		if ( isset( $card['events'] ) ) {
			if ( [] === $card['events'] ) {
				echo '<p class="nova-card__empty">' . esc_html__( 'Nothing recorded yet.', 'nova-core' ) . '</p>';
			} else {
				echo '<ul class="nova-card__events">';
				foreach ( $card['events'] as [ $event, $when ] ) {
					echo '<li><span class="nova-card__event">' . esc_html( $event ) . '</span>'
						. '<span class="nova-card__when">' . esc_html( $when ) . '</span></li>';
				}
				echo '</ul>';
			}
		}

		echo '<p class="nova-card__action"><a class="button" href="' . esc_url( Menu::url( $card['slug'] ) ) . '">'
			/* translators: %s: screen name, e.g. "SEO" */
			. esc_html( sprintf( __( 'Open %s', 'nova-core' ), Menu::label( $card['slug'] ) ) ) . '</a></p>';
	}

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>} */
	private static function company_card(): array {
		$name    = Settings::get( 'name' );
		$phone   = Settings::get( 'phone' );
		$email   = Settings::get( 'email' );
		$missing = '' === $phone || '' === $email || '' === $name;

		return [
			'slug'   => 'nova-settings',
			'state'  => $missing ? self::WARN : self::OK,
			'status' => $missing ? __( 'Some contact details are empty.', 'nova-core' ) : __( 'Contact details are complete.', 'nova-core' ),
			'facts'  => [
				[ __( 'Name', 'nova-core' ), '' !== $name ? $name : '—' ],
				[ __( 'Phone', 'nova-core' ), '' !== $phone ? $phone : '—' ],
				[ __( 'Email', 'nova-core' ), '' !== $email ? $email : '—' ],
			],
		];
	}

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>} */
	private static function cache_card(): array {
		$status  = class_exists( PageCache::class ) ? PageCache::status() : null;
		$enabled = defined( 'WP_CACHE' ) && WP_CACHE && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' );
		$ok      = null !== $status && $enabled;

		$facts = [
			[ __( 'Page cache', 'nova-core' ), $ok ? __( 'On (Redis)', 'nova-core' ) : __( 'Off', 'nova-core' ) ],
		];
		if ( null !== $status ) {
			$facts[] = [ __( 'Cached entries', 'nova-core' ), number_format_i18n( max( 0, $status['keys'] - 1 ) ) ];
		}
		$facts[] = [ __( 'Object cache', 'nova-core' ), wp_using_ext_object_cache() ? __( 'On (Redis)', 'nova-core' ) : __( 'Off', 'nova-core' ) ];
		$facts[] = [ __( 'New images', 'nova-core' ), __( 'Saved as WebP', 'nova-core' ) ];

		return [
			'slug'   => 'nova-performance',
			'state'  => $ok ? self::OK : self::WARN,
			'status' => $ok ? __( 'Pages are served from the cache.', 'nova-core' ) : __( 'The page cache is not running.', 'nova-core' ),
			'facts'  => $facts,
		];
	}

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>} */
	private static function seo_card( string $env ): array {
		$public     = '1' === (string) get_option( 'blog_public' );
		$production = 'production' === $env;
		$seo        = get_option( 'nova_seo', [] );
		$image      = is_array( $seo ) && ! empty( $seo['default_image'] );

		if ( $public ) {
			$state  = self::OK;
			$status = __( 'Search engines can index the site.', 'nova-core' );
		} elseif ( $production ) {
			$state  = self::WARN;
			$status = __( 'Search engines are blocked on a production site.', 'nova-core' );
		} else {
			$state  = self::INFO;
			$status = __( 'Search engines are blocked (normal for a non-production site).', 'nova-core' );
		}

		return [
			'slug'   => 'nova-seo',
			'state'  => $state,
			'status' => $status,
			'facts'  => [
				[ __( 'Sitemap', 'nova-core' ), home_url( '/wp-sitemap.xml' ) ],
				[ __( 'Default share image', 'nova-core' ), $image ? __( 'Set', 'nova-core' ) : __( 'Not set', 'nova-core' ) ],
			],
		];
	}

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>} */
	private static function security_card( string $env ): array {
		$lockouts = class_exists( LoginGuard::class ) ? count( ( new LoginGuard() )->get_active_lockouts() ) : 0;
		$settings = class_exists( LoginGuard::class ) ? LoginGuard::get_settings() : [];
		$mode     = is_string( $settings['twofa_mode'] ?? null ) ? $settings['twofa_mode'] : 'auto';
		$enforced = 'on' === $mode || ( 'auto' === $mode && 'production' === $env );
		$has_2fa  = class_exists( 'Two_Factor_Core' ) && \Two_Factor_Core::is_user_using_two_factor( get_current_user_id() );
		$reports  = 0;
		foreach ( Csp::recent_reports() as $report ) {
			$reports += ( (int) ( $report['time'] ?? 0 ) > time() - WEEK_IN_SECONDS ) ? 1 : 0;
		}

		$state  = ( $enforced && ! $has_2fa ) || $lockouts > 0 ? self::WARN : self::OK;
		$status = $enforced && ! $has_2fa
			? __( 'Set up two-factor sign-in for your account.', 'nova-core' )
			: ( $lockouts > 0 ? __( 'Some IP addresses are locked out right now.', 'nova-core' ) : __( 'No active threats.', 'nova-core' ) );

		return [
			'slug'   => 'nova-security',
			'state'  => $state,
			'status' => $status,
			'facts'  => [
				[ __( 'Locked-out IPs', 'nova-core' ), number_format_i18n( $lockouts ) ],
				[ __( 'Two-factor for admins', 'nova-core' ), $enforced ? __( 'Required', 'nova-core' ) : __( 'Optional', 'nova-core' ) ],
				[ __( 'Your account', 'nova-core' ), $has_2fa ? __( 'Two-factor on', 'nova-core' ) : __( 'Two-factor off', 'nova-core' ) ],
				[ __( 'Blocked scripts (7 days)', 'nova-core' ), number_format_i18n( $reports ) ],
			],
		];
	}

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>} */
	private static function backup_card( string $env ): array {
		$status  = Backups::status();
		$last    = (array) ( $status['data']['last_success'] ?? [] );
		$offsite = Backups::offsite( $status );
		$state   = match ( $status['state'] ) {
			Backups::OK      => 'production' === $env && 'ok' !== $offsite ? self::WARN : self::OK,
			Backups::FAILED  => self::BAD,
			Backups::MISSING => 'production' === $env ? self::WARN : self::INFO,
			default          => self::WARN,
		};

		return [
			'slug'   => Backups::PAGE_SLUG,
			'state'  => $state,
			'status' => Backups::describe( $status ),
			'facts'  => [
				[ __( 'Last backup', 'nova-core' ), null !== $status['age'] ? sprintf( /* translators: %s: human time difference, e.g. "5 mins" */ __( '%s ago', 'nova-core' ), human_time_diff( time() - $status['age'] ) ) : '—' ],
				[ __( 'Test restore', 'nova-core' ), ! empty( $last['verified'] ) ? __( 'Passed', 'nova-core' ) : '—' ],
				[ __( 'Encryption', 'nova-core' ), ! empty( $last['encrypted'] ) ? __( 'On', 'nova-core' ) : __( 'Off', 'nova-core' ) ],
				[
					__( 'Off-site copy', 'nova-core' ),
				match ( $offsite ) {
						'ok'     => __( 'On', 'nova-core' ),
						'failed' => __( 'Failed', 'nova-core' ),
						default  => __( 'Off', 'nova-core' ),
					},
				],
			],
		];
	}

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>} */
	private static function privacy_card(): array {
		$settings = class_exists( Consent::class ) ? Consent::settings() : [];
		$enabled  = ! empty( $settings['enabled'] );
		$pages    = ! empty( $settings['page_th'] ) && ! empty( $settings['page_en'] );
		$stats    = class_exists( Consent::class ) && Consent::DB_VERSION === get_option( Consent::DB_VERSION_OPT )
			? ( new Consent() )->stats()
			: [ 'accept' => 0, 'reject' => 0, 'partial' => 0 ];

		$state = $enabled && $pages ? self::OK : self::WARN;
		if ( ! $enabled ) {
			$status = __( 'The cookie banner is off.', 'nova-core' );
		} elseif ( ! $pages ) {
			$status = __( 'Link your privacy policy page in both languages.', 'nova-core' );
		} else {
			$status = __( 'The cookie banner is on.', 'nova-core' );
		}

		return [
			'slug'   => 'nova-privacy',
			'state'  => $state,
			'status' => $status,
			'facts'  => [
				[ __( 'Accepted all (30 days)', 'nova-core' ), number_format_i18n( $stats['accept'] ) ],
				[ __( 'Rejected (30 days)', 'nova-core' ), number_format_i18n( $stats['reject'] ) ],
				[ __( 'Chose some (30 days)', 'nova-core' ), number_format_i18n( $stats['partial'] ) ],
			],
		];
	}

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>,events:list<array{0:string,1:string}>} */
	private static function activity_card(): array {
		$rows   = class_exists( Store::class ) && Store::DB_VERSION === get_option( Store::DB_VERSION_OPT )
			? Store::query( [], 6, 0 )
			: [];
		$events = [];
		foreach ( $rows as $row ) {
			$time = strtotime( (string) ( $row['created_at'] ?? '' ) . ' UTC' );
			$when = false !== $time
				/* translators: %s: human time difference, e.g. "5 mins" */
				? sprintf( __( '%s ago', 'nova-core' ), human_time_diff( $time ) )
				: '';
			$events[] = [ (string) ( $row['summary'] ?? $row['event'] ?? '' ), $when ];
		}

		return [
			'slug'   => 'nova-activity',
			'state'  => self::INFO,
			'status' => __( 'Latest events', 'nova-core' ),
			'facts'  => [],
			'events' => $events,
		];
	}
}
