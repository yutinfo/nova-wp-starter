<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mail {
	public function register(): void {
		add_action( 'phpmailer_init', [ $this, 'configure_phpmailer' ] );
	}

	public function configure_phpmailer( object $phpmailer ): void {
		if ( defined( 'SMTP_HOST' ) && is_string( SMTP_HOST ) && '' !== SMTP_HOST ) {
			if ( method_exists( $phpmailer, 'isSMTP' ) ) {
				$phpmailer->isSMTP();
			}

			$phpmailer->Host = SMTP_HOST;
			$phpmailer->Port = defined( 'SMTP_PORT' ) ? (int) SMTP_PORT : 1025;

			$has_auth            = defined( 'SMTP_USER' ) && is_string( SMTP_USER ) && '' !== SMTP_USER;
			$phpmailer->SMTPAuth = $has_auth;

			if ( $has_auth ) {
				$phpmailer->Username = SMTP_USER;
				$phpmailer->Password = defined( 'SMTP_PASS' ) && is_string( SMTP_PASS ) ? SMTP_PASS : '';
			}

			if ( defined( 'SMTP_SECURE' ) && is_string( SMTP_SECURE ) && '' !== SMTP_SECURE ) {
				$phpmailer->SMTPSecure = SMTP_SECURE;
			} else {
				$phpmailer->SMTPAutoTLS = false;
			}
		}

		$company_email = Settings::get_raw( 'email' );
		if ( '' !== $company_email && is_email( $company_email ) && method_exists( $phpmailer, 'setFrom' ) ) {
			$company_name = Settings::get_raw( 'name' );
			try {
				$phpmailer->setFrom(
					$company_email,
					'' !== $company_name ? $company_name : 'Nova Studio',
					false
				);
			} catch ( \Throwable ) {
				// Ignore invalid sender errors so mail delivery is not interrupted.
			}
		}
	}
}
