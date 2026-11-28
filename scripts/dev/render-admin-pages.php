<?php
/**
 * Dev check: render every Nova admin page as an administrator and report PHP errors.
 *   docker compose run --rm wpcli wp eval-file /scripts/dev/render-admin-pages.php
 */

$errors = [];
set_error_handler(
	static function ( int $level, string $message, string $file, int $line ) use ( &$errors ): bool {
		if ( str_contains( $file, 'nova-core' ) || str_contains( $file, 'themes/nova' ) ) {
			$errors[] = sprintf( '%s:%d %s', basename( $file ), $line, $message );
		}
		return false;
	}
);

require_once ABSPATH . 'wp-admin/includes/admin.php';

$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) ( $admins[0] ?? 1 ) );

if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
set_current_screen( 'dashboard' );
do_action( 'admin_menu' );
do_action( 'admin_init' );

global $submenu, $_registered_pages;
$targets = [];
foreach ( (array) $submenu as $parent => $items ) {
	foreach ( $items as $item ) {
		$slug = (string) ( $item[2] ?? '' );
		if ( str_starts_with( $slug, 'nova' ) ) {
			$targets[ $slug ] = $parent;
		}
	}
}

foreach ( $targets as $slug => $parent ) {
	$hook = get_plugin_page_hookname( $slug, $parent );
	$_GET['page'] = $slug;
	ob_start();
	try {
		do_action( 'load-' . $hook );
		do_action( $hook );
		$html = (string) ob_get_clean();
		printf( "%-28s %-22s %6d bytes %s\n", $slug, $parent, strlen( $html ), str_contains( $html, '<form' ) ? 'form' : '' );
	} catch ( \Throwable $e ) {
		ob_end_clean();
		$errors[] = $slug . ': ' . get_class( $e ) . ' ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine();
	}
}

echo $errors ? "ERRORS:\n - " . implode( "\n - ", array_unique( $errors ) ) . "\n" : "No PHP errors from Nova code.\n";
