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
	private const INFO = 'info';

	public static function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$env   = wp_get_environment_type();
		$cards = [
			self::company_card(),
			self::cache_card(),
			self::seo_card(),
			self::security_card( $env ),
			self::backup_card( $env ),
			self::privacy_card(),
			self::activity_card(),
		];

		echo '<div class="wrap nova-overview">';
		self::styles();
		echo '<h1 class="nova-overview__title">' . esc_html__( 'Nova', 'nova-core' )
			. ' <span class="nova-overview__env nova-overview__env--' . esc_attr( $env ) . '">' . esc_html( $env ) . '</span></h1>';
		echo '<p class="nova-overview__lead">' . esc_html__( 'Everything that keeps this site fast, findable and safe — in one place.', 'nova-core' ) . '</p>';
		echo '<div class="nova-overview__grid">';
		foreach ( $cards as $card ) {
			self::card( $card );
		}
		echo '</div></div>';
	}

	/**
	 * @param array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>,extra?:string} $card
	 */
	private static function card( array $card ): void {
		echo '<section class="nova-card" aria-labelledby="nova-card-' . esc_attr( $card['slug'] ) . '">';
		echo '<h2 id="nova-card-' . esc_attr( $card['slug'] ) . '">' . esc_html( Menu::label( $card['slug'] ) ) . '</h2>';
		echo '<p class="nova-card__status nova-card__status--' . esc_attr( $card['state'] ) . '">' . esc_html( $card['status'] ) . '</p>';

		if ( [] !== $card['facts'] ) {
			echo '<dl class="nova-card__facts">';
			foreach ( $card['facts'] as [ $label, $value ] ) {
				echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
			}
			echo '</dl>';
		}

		if ( isset( $card['extra'] ) ) {
			echo $card['extra']; // Built from escaped parts in activity_card().
		}

		echo '<p class="nova-card__action"><a class="button" href="' . esc_url( Menu::url( $card['slug'] ) ) . '">'
			/* translators: %s: screen name, e.g. "SEO" */
			. esc_html( sprintf( __( 'Open %s', 'nova-core' ), Menu::label( $card['slug'] ) ) ) . '</a></p>';
		echo '</section>';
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
	private static function seo_card(): array {
		$public     = '1' === (string) get_option( 'blog_public' );
		$production = 'production' === wp_get_environment_type();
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
		$status = Backups::status();
		$last   = (array) ( $status['data']['last_success'] ?? [] );

		if ( Backups::OK === $status['state'] ) {
			$state = 'production' === $env && 'ok' !== Backups::offsite( $status ) ? self::WARN : self::OK;
		} else {
			$state = Backups::MISSING === $status['state'] && 'production' !== $env ? self::INFO : self::WARN;
		}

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
					match ( Backups::offsite( $status ) ) {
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
		$stats    = class_exists( Consent::class ) ? ( new Consent() )->stats() : [ 'accept' => 0, 'reject' => 0, 'partial' => 0 ];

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

	/** @return array{slug:string,state:string,status:string,facts:list<array{0:string,1:string}>,extra:string} */
	private static function activity_card(): array {
		$rows  = class_exists( Store::class ) ? Store::query( [], 6, 0 ) : [];
		$extra = '';

		if ( [] === $rows ) {
			$extra = '<p class="nova-card__empty">' . esc_html__( 'Nothing recorded yet.', 'nova-core' ) . '</p>';
		} else {
			$extra = '<ul class="nova-card__events">';
			foreach ( $rows as $row ) {
				$time   = strtotime( (string) ( $row['created_at'] ?? '' ) . ' UTC' );
				$when   = false !== $time
					/* translators: %s: human time difference, e.g. "5 mins" */
					? sprintf( __( '%s ago', 'nova-core' ), human_time_diff( $time ) )
					: '';
				$extra .= '<li><span class="nova-card__event">' . esc_html( (string) ( $row['summary'] ?? $row['event'] ?? '' ) ) . '</span>'
					. '<span class="nova-card__when">' . esc_html( $when ) . '</span></li>';
			}
			$extra .= '</ul>';
		}

		return [
			'slug'   => 'nova-activity',
			'state'  => self::INFO,
			'status' => __( 'Latest events', 'nova-core' ),
			'facts'  => [],
			'extra'  => $extra,
		];
	}

	private static function styles(): void {
		?>
		<style>
			.nova-overview__title { display: flex; align-items: center; gap: 10px; }
			.nova-overview__env { font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; padding: 2px 8px; border-radius: 999px; background: #f0f0f1; color: #3c434a; }
			.nova-overview__env--production { background: #edfaef; color: #00450c; }
			.nova-overview__lead { color: #50575e; margin: 4px 0 20px; max-width: 70ch; }
			.nova-overview__grid { display: grid; gap: 16px; grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr)); }
			.nova-card { display: flex; flex-direction: column; background: #fff; border: 1px solid #dcdcde; border-radius: 8px; padding: 18px 20px; }
			.nova-card h2 { margin: 0 0 8px; font-size: 15px; }
			.nova-card__status { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; font-weight: 500; }
			.nova-card__status::before { content: ""; flex: none; width: 9px; height: 9px; border-radius: 50%; background: #8c8f94; }
			.nova-card__status--ok::before { background: #00a32a; }
			.nova-card__status--warn::before { background: #dba617; }
			.nova-card__status--info::before { background: #2271b1; }
			.nova-card__facts { margin: 0 0 12px; display: grid; gap: 6px; }
			.nova-card__facts div { display: flex; justify-content: space-between; gap: 12px; border-top: 1px solid #f0f0f1; padding-top: 6px; }
			.nova-card__facts dt { color: #50575e; }
			.nova-card__facts dd { margin: 0; font-weight: 500; text-align: end; overflow-wrap: anywhere; }
			.nova-card__events { margin: 0 0 12px; }
			.nova-card__events li { display: flex; justify-content: space-between; gap: 12px; border-top: 1px solid #f0f0f1; padding-top: 6px; margin: 0 0 6px; }
			.nova-card__when { color: #646970; white-space: nowrap; }
			.nova-card__empty { color: #646970; }
			.nova-card__action { margin: auto 0 0; }
		</style>
		<?php
	}
}
