<?php
/**
 * Removes everything Nova Core created. Runs only on "Delete" in Plugins (not on deactivate).
 * Keep evidence? Export the consent log (Settings → Nova Privacy) before deleting the plugin.
 */
declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Options.
$options = [
	'nova_company',
	'nova_contact_form_id',
	'nova_nav_ids',
	'nova_seeded_version',
	'nova_seo',
	'nova_security',
	'nova_privacy',
	'nova_consent_db_version',
	'nova_activity_db_version',
	'nova_activity_retention',
	'nova_al_agg_index',
	'nova_lg_lockouts',
	'nova_backup_alert',
	'nova_admin_scheme_applied',
];
foreach ( $options as $option ) {
	delete_option( $option );
}

// Transients created by modules (rate limits, counters, CSP samples).
// esc_like() so "_" is literal (unescaped it matches any character and could hit other options).
foreach ( [ '_transient_nova_', '_transient_timeout_nova_' ] as $prefix ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
}

// Post meta written by the SEO panel.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_nova_seo_' ) . '%' ) );

// Tables.
$tables = [ $wpdb->prefix . 'nova_activity', $wpdb->prefix . 'nova_consent_log', $wpdb->prefix . 'nova_limits' ];
foreach ( $tables as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS `" . esc_sql( $table ) . "`" ); // phpcs:ignore -- fixed internal names.
}

// Cron hooks.
foreach ( [ 'nova_activity_purge', 'nova_activity_flush', 'nova_consent_purge', 'nova_backup_check', 'nova_limits_purge' ] as $hook ) {
	wp_clear_scheduled_hook( $hook );
}

// Page cache drop-in (only ours).
$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
if ( is_file( $dropin ) && is_writable( $dropin ) ) {
	$head = (string) file_get_contents( $dropin, false, null, 0, 200 );
	if ( str_contains( $head, 'Nova page cache' ) ) {
		unlink( $dropin );
	}
}
