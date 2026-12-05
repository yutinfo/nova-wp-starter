<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\Admin\Menu;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nova → Backups: shows what the backup container (docker/backup/nova-backup.sh) reports, adds a
 * Site Health test, and e-mails the site admin when backups stop working.
 *
 * WordPress cannot start, restore or delete backups, on purpose: the web container only gets a
 * read-only status.json (mounted at /var/lib/nova-backup), never the backups or the Docker socket.
 * Backups are driven on the server with scripts/backup.sh.
 */
final class Backups {
	public const PAGE_SLUG    = 'nova-backups';
	public const CHECK_HOOK   = 'nova_backup_check';
	public const ALERT_OPTION = 'nova_backup_alert';

	public const OK      = 'ok';
	public const STALE   = 'stale';
	public const FAILED  = 'failed';
	public const MISSING = 'missing';

	/** One nightly backup plus a 12-hour grace period. */
	private const STALE_AFTER = 36 * HOUR_IN_SECONDS;

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_page' ] );
		add_filter( 'site_status_tests', [ $this, 'add_site_health_test' ] );
		add_action( self::CHECK_HOOK, [ $this, 'check' ] );
		add_action( 'init', [ $this, 'schedule_cron' ] );
	}

	public static function status_file(): string {
		return defined( 'NOVA_BACKUP_STATUS_FILE' ) ? (string) NOVA_BACKUP_STATUS_FILE : '/var/lib/nova-backup/status.json';
	}

	/**
	 * Current backup state, from the container's status.json.
	 *
	 * @return array{state:string, age:?int, data:array<string, mixed>}
	 */
	public static function status(): array {
		$file = self::status_file();
		$data = [];
		if ( is_readable( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			$raw  = file_get_contents( $file, false, null, 0, 262144 );
			$json = is_string( $raw ) ? json_decode( $raw, true ) : null;
			$data = is_array( $json ) ? $json : [];
		}

		$last   = (int) ( $data['last_success']['finished_at'] ?? 0 );
		$age    = $last > 0 ? max( 0, time() - $last ) : null;
		$result = (string) ( $data['last_run']['result'] ?? '' );

		if ( 'failed' === $result ) {
			$state = self::FAILED;
		} elseif ( null === $age ) {
			$state = self::MISSING;
		} elseif ( $age > self::STALE_AFTER ) {
			$state = self::STALE;
		} else {
			$state = self::OK;
		}

		return [
			'state' => $state,
			'age'   => $age,
			'data'  => $data,
		];
	}

	/**
	 * One translated sentence describing the state.
	 *
	 * @param array{state:string, age:?int, data:array<string, mixed>} $status
	 */
	public static function describe( array $status ): string {
		$last = (array) ( $status['data']['last_success'] ?? [] );
		$ago  = null !== $status['age'] ? human_time_diff( time() - $status['age'] ) : '';

		switch ( $status['state'] ) {
			case self::OK:
				return ! empty( $last['verified'] )
					/* translators: %s: time since the last backup, e.g. "3 hours" */
					? sprintf( __( 'Last backup %s ago, and it passed a test restore.', 'nova-core' ), $ago )
					/* translators: %s: time since the last backup, e.g. "3 hours" */
					: sprintf( __( 'Last backup %s ago.', 'nova-core' ), $ago );
			case self::FAILED:
				$message = (string) ( $status['data']['last_run']['message'] ?? '' );
				/* translators: %s: reason reported by the backup container, in English */
				return sprintf( __( 'The last backup failed: %s', 'nova-core' ), '' !== $message ? $message : '?' );
			case self::STALE:
				/* translators: %s: time since the last backup, e.g. "3 days" */
				return sprintf( __( 'No backup for %s. Is the backup container running?', 'nova-core' ), $ago );
			default:
				return __( 'No backups yet. Is the backup container running?', 'nova-core' );
		}
	}

	/** Off-site state of the last backup: none | ok | failed. */
	public static function offsite( array $status ): string {
		$value = (string) ( $status['data']['last_success']['offsite'] ?? 'none' );

		return in_array( $value, [ 'ok', 'failed' ], true ) ? $value : 'none';
	}

	/* ------------------------------------------------------------------ admin page */

	public function add_page(): void {
		Menu::add_page( self::PAGE_SLUG, [ $this, 'render_page' ] );
	}

	public function render_page(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$status   = self::status();
		$data     = $status['data'];
		$last     = (array) ( $data['last_success'] ?? [] );
		$schedule = (array) ( $data['schedule'] ?? [] );
		$prod     = 'production' === wp_get_environment_type();
		$notice   = match ( true ) {
			self::OK === $status['state']                => 'notice-success',
			self::MISSING === $status['state'] && ! $prod => 'notice-info',
			default                                      => 'notice-error',
		};

		echo '<div class="wrap nova-backups">';
		echo '<h1>' . esc_html( Menu::label( self::PAGE_SLUG ) ) . '</h1>';
		echo '<p>' . esc_html__( 'Every night the database and wp-content (uploads, plugins, languages) are backed up, test-restored into a throwaway database, and old backups are removed. Backups are kept outside WordPress, so this page can only show them.', 'nova-core' ) . '</p>';
		echo '<div class="notice inline ' . esc_attr( $notice ) . '"><p>' . esc_html( self::describe( $status ) ) . '</p></div>';

		$rows = [];
		if ( ! empty( $last['finished_at'] ) ) {
			$rows[] = [ __( 'Last backup', 'nova-core' ), self::when( (int) $last['finished_at'] ) . ' · ' . (string) ( $last['set'] ?? '' ) ];
		}
		if ( ! empty( $data['next_run'] ) ) {
			$rows[] = [ __( 'Next backup', 'nova-core' ), wp_date( self::date_format(), (int) $data['next_run'] ) ];
		}
		$test   = (array) ( $last['restore_test'] ?? [] );
		$rows[] = [
			__( 'Test restore', 'nova-core' ),
			! empty( $last['verified'] )
				/* translators: 1: number of database tables, 2: number of published posts and pages */
				? sprintf( __( 'Passed: %1$s tables, %2$s published items', 'nova-core' ), number_format_i18n( (int) ( $test['tables'] ?? 0 ) ), number_format_i18n( (int) ( $test['published_posts'] ?? 0 ) ) )
				: __( 'Off', 'nova-core' ),
		];
		$rows[] = [ __( 'Encryption', 'nova-core' ), ! empty( $last['encrypted'] ) ? __( 'On (age): only the private key can open the backups', 'nova-core' ) : __( 'Off', 'nova-core' ) ];
		$rows[] = [
			__( 'Off-site copy', 'nova-core' ),
			match ( self::offsite( $status ) ) {
				'ok'     => __( 'On', 'nova-core' ),
				'failed' => __( 'Failed on the last backup', 'nova-core' ),
				default  => __( 'Off: backups are only on this server', 'nova-core' ),
			},
		];
		if ( isset( $schedule['keep'] ) && is_array( $schedule['keep'] ) ) {
			$keep   = $schedule['keep'];
			$rows[] = [
				__( 'Kept', 'nova-core' ),
				/* translators: 1: daily, 2: weekly, 3: monthly backups kept, 4: days manual backups are kept */
				sprintf( __( '%1$s daily, %2$s weekly, %3$s monthly; manual backups %4$s days', 'nova-core' ), (int) ( $keep['daily'] ?? 0 ), (int) ( $keep['weekly'] ?? 0 ), (int) ( $keep['monthly'] ?? 0 ), (int) ( $keep['manual_days'] ?? 0 ) ),
			];
		}
		if ( isset( $data['disk']['free_mb'] ) ) {
			$rows[] = [ __( 'Free space for backups', 'nova-core' ), size_format( (int) $data['disk']['free_mb'] * MB_IN_BYTES, 1 ) ];
		}
		if ( ! empty( $data['last_restore']['finished_at'] ) ) {
			$rows[] = [ __( 'Last restore', 'nova-core' ), self::when( (int) $data['last_restore']['finished_at'] ) . ' · ' . (string) ( $data['last_restore']['set'] ?? '' ) ];
		}

		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $rows as [ $label, $value ] ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		self::render_sets( (array) ( $data['sets'] ?? [] ) );
		self::render_howto();
		echo '</div>';
	}

	/** @param array<int, mixed> $sets */
	private static function render_sets( array $sets ): void {
		echo '<h2>' . esc_html__( 'Backups on the server', 'nova-core' ) . '</h2>';
		if ( [] === $sets ) {
			echo '<p>' . esc_html__( 'None yet.', 'nova-core' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped nova-backups__sets"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Backup', 'nova-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Type', 'nova-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Size', 'nova-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Test restore', 'nova-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Encrypted', 'nova-core' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $sets as $set ) {
			if ( ! is_array( $set ) ) {
				continue;
			}
			$label = (string) ( $set['label'] ?? '' );
			$type  = match ( $label ) {
				''            => __( 'Nightly', 'nova-core' ),
				'manual'      => __( 'Manual', 'nova-core' ),
				'pre-restore' => __( 'Before a restore', 'nova-core' ),
				default       => $label,
			};
			echo '<tr><td><code>' . esc_html( (string) ( $set['name'] ?? '' ) ) . '</code><br><span class="description">'
				. esc_html( ! empty( $set['created_at'] ) ? wp_date( self::date_format(), (int) $set['created_at'] ) : '' ) . '</span></td>'
				. '<td>' . esc_html( $type ) . '</td>'
				. '<td>' . esc_html( size_format( (int) ( $set['bytes'] ?? 0 ), 1 ) ) . '</td>'
				. '<td>' . esc_html( ! empty( $set['verified'] ) ? __( 'Passed', 'nova-core' ) : '—' ) . '</td>'
				. '<td>' . esc_html( ! empty( $set['encrypted'] ) ? __( 'Yes', 'nova-core' ) : __( 'No', 'nova-core' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_howto(): void {
		$commands = [
			[ __( 'Back up now', 'nova-core' ), 'bash scripts/backup.sh now' ],
			[ __( 'List backups', 'nova-core' ), 'bash scripts/backup.sh list' ],
			[ __( 'Restore a backup (asks for confirmation, takes a safety backup first)', 'nova-core' ), 'bash scripts/backup.sh restore <name>' ],
			[ __( 'See the backup log', 'nova-core' ), 'bash scripts/backup.sh logs' ],
		];

		echo '<h2>' . esc_html__( 'On the server', 'nova-core' ) . '</h2>';
		echo '<p>' . esc_html__( 'Run these in the project folder. Settings (time, how many to keep, encryption, off-site copy) are in .env; see README → Backups.', 'nova-core' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $commands as [ $label, $command ] ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><code>' . esc_html( $command ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function when( int $timestamp ): string {
		/* translators: 1: date and time, 2: time since, e.g. "3 hours" */
		return sprintf( __( '%1$s (%2$s ago)', 'nova-core' ), wp_date( self::date_format(), $timestamp ), human_time_diff( $timestamp ) );
	}

	private static function date_format(): string {
		return get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	}

	/* ------------------------------------------------------------------ Site Health */

	/**
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function add_site_health_test( array $tests ): array {
		$tests['direct']['nova_backups'] = [
			'label' => __( 'Backups', 'nova-core' ),
			'test'  => [ $this, 'site_health_test' ],
		];

		return $tests;
	}

	/** @return array<string, mixed> */
	public function site_health_test(): array {
		$status  = self::status();
		$prod    = 'production' === wp_get_environment_type();
		$offsite = self::offsite( $status );

		$result = [
			'label'       => __( 'Backups run every night', 'nova-core' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Backups', 'nova-core' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html( self::describe( $status ) ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( Menu::url( self::PAGE_SLUG ) ) . '">' . esc_html__( 'Open Backups', 'nova-core' ) . '</a></p>',
			'test'        => 'nova_backups',
		];

		if ( self::OK === $status['state'] ) {
			if ( empty( $status['data']['last_success']['verified'] ) ) {
				$result['status']       = 'recommended';
				$result['label']        = __( 'Backups are not test-restored', 'nova-core' );
				$result['description'] .= '<p>' . esc_html__( 'Set BACKUP_VERIFY=1 so every backup is restored into a throwaway database before it counts.', 'nova-core' ) . '</p>';
			} elseif ( $prod && 'ok' !== $offsite ) {
				$result['status'] = 'recommended';
				$result['label']  = 'failed' === $offsite
					? __( 'The off-site copy of the last backup failed', 'nova-core' )
					: __( 'Backups are only stored on this server', 'nova-core' );
				$result['description'] .= '<p>' . esc_html__( 'A backup on the same server does not survive losing the server. Set up an off-site copy (README → Backups).', 'nova-core' ) . '</p>';
			}
			return $result;
		}

		$result['status'] = ( $prod || self::FAILED === $status['state'] ) ? 'critical' : 'recommended';
		$result['label']  = match ( $status['state'] ) {
			self::FAILED => __( 'The last backup failed', 'nova-core' ),
			self::STALE  => __( 'Backups have stopped', 'nova-core' ),
			default      => __( 'No backups found', 'nova-core' ),
		};

		return $result;
	}

	/* ------------------------------------------------------------------ alerts */

	public function schedule_cron(): void {
		if ( ! wp_next_scheduled( self::CHECK_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'twicedaily', self::CHECK_HOOK );
		}
	}

	/**
	 * Twice a day: e-mail the site admin when backups failed or stopped. One e-mail per problem
	 * (a problem lasts until the next successful backup, however many nightly runs fail meanwhile),
	 * repeated every 3 days while it lasts; retried until the e-mail actually goes out.
	 */
	public function check(): void {
		$status  = self::status();
		$prod    = 'production' === wp_get_environment_type();
		$problem = in_array( $status['state'], [ self::FAILED, self::STALE ], true )
			|| ( self::MISSING === $status['state'] && $prod );

		if ( ! $problem ) {
			delete_option( self::ALERT_OPTION );
			return;
		}

		$problem_key = md5(
			( self::MISSING === $status['state'] ? 'missing' : 'broken' )
			. '|' . (string) ( $status['data']['last_success']['finished_at'] ?? '' )
		);
		$key         = $problem_key . '|' . intdiv( time(), 3 * DAY_IN_SECONDS );
		$alert       = get_option( self::ALERT_OPTION );
		$alert       = is_array( $alert ) ? $alert : [];
		if ( ( $alert['sent'] ?? '' ) === $key ) {
			return;
		}

		$summary = self::describe( $status );
		if ( ( $alert['logged'] ?? '' ) !== $problem_key ) {
			do_action(
				'nova_core_log',
				'backup_problem',
				[
					'summary' => $summary,
					'state'   => $status['state'],
					'system'  => true,
				],
				'warning'
			);
			$alert['logged'] = $problem_key;
			update_option( self::ALERT_OPTION, $alert, false );
		}

		$to = sanitize_email( (string) get_option( 'admin_email', '' ) );
		if ( '' === $to || ! is_email( $to ) ) {
			return;
		}
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Backups need attention', 'nova-core' ), $site );
		$body    = $summary . "\n\n"
			. __( 'Details:', 'nova-core' ) . ' ' . Menu::url( self::PAGE_SLUG ) . "\n"
			. __( 'On the server, in the project folder:', 'nova-core' ) . "\n"
			. "  bash scripts/backup.sh logs\n  bash scripts/backup.sh now\n";

		if ( wp_mail( $to, $subject, $body ) ) {
			$alert['sent'] = $key;
			update_option( self::ALERT_OPTION, $alert, false );
		}
	}
}
