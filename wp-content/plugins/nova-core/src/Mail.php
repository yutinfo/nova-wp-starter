<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mail {
	public function register(): void {
		add_action( 'phpmailer_init', [ $this, 'configure_phpmailer' ] );
		add_filter( 'wp_mail_from', [ $this, 'from_email' ] );
		add_filter( 'wp_mail_from_name', [ $this, 'from_name' ] );
	}

	/**
	 * WordPress's default sender is wordpress@<host>. wp_mail() validates it before phpmailer_init runs,
	 * so on a host without a dot (localhost) every core e-mail fails; elsewhere it is rarely a real mailbox.
	 * Use the company e-mail instead, and leave senders chosen by other plugins alone.
	 *
	 * @param mixed $email
	 */
	public function from_email( $email ): string {
		$email   = (string) $email;
		$company = Settings::get_raw( 'email' );

		return str_starts_with( $email, 'wordpress@' ) && '' !== $company && is_email( $company ) ? $company : $email;
	}

	/** @param mixed $name */
	public function from_name( $name ): string {
		$name    = (string) $name;
		$company = Settings::get_raw( 'name' );

		return 'WordPress' === $name && '' !== $company ? $company : $name;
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
			} elseif ( ! $has_auth && 'production' !== wp_get_environment_type() ) {
				$phpmailer->SMTPAutoTLS = false;
			}
		}

		// Deliberately forces every message (Contact Form 7 included) to come from the company address, like
		// "Force From Email" in SMTP plugins: the sender stays on the company domain for SPF/DKIM alignment.
		// Senders with their own address put it in Reply-To instead (the contact form does).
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
