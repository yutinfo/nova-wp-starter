<?php
declare(strict_types=1);

namespace Nova\Core;

use Nova\Core\PageCache\RedisOutage;
use Nova\Core\PageCache\RedisStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PageCache {
	private const SLUG = 'nova-performance';
	private const PURGE_ACTION = 'nova_page_cache_purge';
	private const POST_TYPES = [
		'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_block',
		'wpcf7_contact_form', 'nova_testimonial', 'polylang_mo', 'custom_css',
	];
	private const OPTIONS = [
		'blogname', 'blogdescription', 'show_on_front', 'page_on_front', 'page_for_posts',
		'permalink_structure', 'polylang', 'site_icon', 'WPLANG', 'home', 'siteurl',
	];
	private const NOVA_OPTIONS = [ 'nova_company', 'nova_seo', 'nova_privacy', 'nova_security' ];
	private const DROP_IN_MARKER = 'Plugin Name: Nova page cache';

	private bool $purge_pending = false;
	private ?int $purged_generation = null;

	public function register(): void {
		add_filter( 'nova_page_cache_enabled', '__return_true' );
		add_action( 'transition_post_status', [ $this, 'status_changed' ], 10, 3 );
		add_action( 'save_post', [ $this, 'post_changed' ], 10, 2 );
		add_action( 'deleted_post', [ $this, 'post_changed' ], 10, 2 );
		add_action( 'trashed_post', [ $this, 'post_changed' ] );

		foreach ( [ 'edit_attachment', 'set_object_terms', 'edited_term', 'created_term', 'delete_term',
			'wp_update_nav_menu', 'switch_theme', 'activated_plugin', 'deactivated_plugin',
			'upgrader_process_complete', 'customize_save_after', self::PURGE_ACTION ] as $event ) {
			add_action( $event, [ $this, 'schedule_purge' ], 10, 0 );
		}
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $event ) {
			add_action( $event, [ $this, 'post_meta_changed' ], 10, 3 );
		}
		foreach ( self::NOVA_OPTIONS as $option ) {
			add_action( 'update_option_' . $option, [ $this, 'schedule_purge' ], 10, 0 );
		}
		foreach ( [ 'updated_option', 'added_option', 'deleted_option' ] as $event ) {
			add_action( $event, [ $this, 'option_changed' ] );
		}
		add_action( 'shutdown', [ $this, 'purge_if_pending' ], PHP_INT_MAX );
		add_action( 'admin_menu', [ $this, 'add_settings_page' ] );
		add_action( 'admin_bar_menu', [ $this, 'add_toolbar_node' ], 100 );
		add_action( 'admin_post_' . self::PURGE_ACTION, [ $this, 'handle_purge' ] );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			// WP-CLI does not load advanced-cache.php, where a web request does this.
			self::load_store();
			if ( RedisOutage::recover() ) {
				wp_cache_flush_runtime();
			}
			\WP_CLI::add_command( 'nova cache purge', [ $this, 'cli_purge' ] );
			\WP_CLI::add_command( 'nova cache status', [ $this, 'cli_status' ] );
			\WP_CLI::add_command( 'nova cache install', [ $this, 'cli_install' ], [ 'synopsis' => '[--force]' ] );
			\WP_CLI::add_command( 'nova cache uninstall', [ $this, 'cli_uninstall' ] );
		}
	}

	public function status_changed( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( $new_status !== $old_status ) {
			$this->post_changed( (int) $post->ID, $post );
		}
	}

	public function post_changed( int $post_id, ?\WP_Post $post = null ): void {
		$post ??= get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( in_array( $post->post_type, self::POST_TYPES, true ) || get_post_type_object( $post->post_type )?->public ) {
			$this->schedule_purge();
		}
	}

	public function post_meta_changed( mixed $meta_id, int $post_id, string $meta_key ): void {
		if ( in_array( $meta_key, Meta::ALLOWED_KEYS, true ) || str_starts_with( $meta_key, '_nova_seo_' ) ) {
			$this->schedule_purge();
		}
	}

	public function option_changed( string $option ): void {
		if ( str_starts_with( $option, 'nova_' ) || in_array( $option, self::OPTIONS, true ) ) {
			$this->schedule_purge();
		}
	}

	public function schedule_purge(): void {
		$this->purge_pending = true;
	}

	public function purge_if_pending(): void {
		if ( $this->purge_pending ) {
			$this->purge();
		}
	}

	private function purge(): ?int {
		if ( null !== $this->purged_generation ) {
			return $this->purged_generation;
		}

		self::load_store();
		$generation = RedisStore::quietly(
			static function (): ?int {
				$redis = RedisStore::connect();
				return $redis ? RedisStore::advance( $redis ) : null;
			}
		);
		if ( null !== $generation ) {
			$this->purged_generation = $generation;
			do_action( 'nova_core_log', 'cache_purged', [ 'generation' => $generation ], 'info' );
		}
		return $generation;
	}

	/** @return array{generation: int, keys: int}|null */
	public static function status(): ?array {
		self::load_store();
		return RedisStore::quietly(
			static function (): ?array {
				$redis = RedisStore::connect();
				$gen   = $redis ? RedisStore::generation( $redis ) : null;
				$keys  = $redis ? $redis->dbSize() : false;
				return null !== $gen && false !== $keys ? [ 'generation' => $gen, 'keys' => $keys ] : null;
			}
		);
	}

	public function add_settings_page(): void {
		\Nova\Core\Admin\Menu::add_page( self::SLUG, [ $this, 'render_settings_page' ] );
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage the page cache.', 'nova-core' ), '', [ 'response' => 403 ] );
		}

		$status = self::status();
		$result = isset( $_GET['nova_cache_result'] ) && is_string( $_GET['nova_cache_result'] )
			? sanitize_key( wp_unslash( $_GET['nova_cache_result'] ) ) : '';
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php if ( 'purged' === $result ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Page cache purged.', 'nova-core' ); ?></p></div>
			<?php elseif ( 'failed' === $result ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The page cache could not be purged. Check the Redis connection.', 'nova-core' ); ?></p></div>
			<?php endif; ?>
			<p><?php echo esc_html( self::drop_in_status() ); ?></p>
			<p><?php echo esc_html( $status ? __( 'Redis connected.', 'nova-core' ) : __( 'Redis unavailable.', 'nova-core' ) ); ?></p>
			<p><?php echo esc_html( function_exists( 'brotli_compress' ) ? __( 'Brotli available.', 'nova-core' ) : __( 'Brotli unavailable.', 'nova-core' ) ); ?></p>
			<?php if ( $status ) : ?>
				<ul>
					<li><?php echo esc_html( sprintf( __( 'Generation %s', 'nova-core' ), number_format_i18n( $status['generation'] ) ) ); ?></li>
					<li><?php echo esc_html( sprintf( __( 'Approximately %1$s keys in Redis database %2$d.', 'nova-core' ), number_format_i18n( $status['keys'] ), RedisStore::database() ) ); ?></li>
				</ul>
			<?php endif; ?>
			<p><?php esc_html_e( 'Open the home page twice in a private browser window and look for X-Nova-Cache: HIT in the second response.', 'nova-core' ); ?></p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::PURGE_ACTION ); ?>">
				<?php wp_nonce_field( self::PURGE_ACTION ); ?>
				<?php submit_button( __( 'Purge page cache', 'nova-core' ) ); ?>
			</form>
		</div>
		<?php
	}

	public function add_toolbar_node( \WP_Admin_Bar $bar ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$form = sprintf(
			'<form method="post" action="%1$s" style="display:inline;margin:0;padding:0;">'
			. '<input type="hidden" name="action" value="%2$s">'
			. '%3$s'
			. '<button type="submit" style="background:none;border:0;color:inherit;font:inherit;line-height:inherit;padding:0;cursor:pointer;">%4$s</button>'
			. '</form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::PURGE_ACTION ),
			wp_nonce_field( self::PURGE_ACTION, '_wpnonce', true, false ),
			esc_html__( 'Purge page cache', 'nova-core' )
		);
		$bar->add_node( [
			'id'    => 'nova-page-cache-purge',
			'title' => $form,
		] );
	}

	public function handle_purge(): void {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			if ( ! headers_sent() ) {
				header( 'Allow: POST' );
			}
			wp_die( esc_html__( 'Method Not Allowed.', 'nova-core' ), '', [ 'response' => 405 ] );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage the page cache.', 'nova-core' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::PURGE_ACTION );
		$result = null === $this->purge() ? 'failed' : 'purged';
		wp_safe_redirect( \Nova\Core\Admin\Menu::url( self::SLUG, [ 'nova_cache_result' => $result ] ) );
		exit;
	}

	public function cli_purge(): void {
		$gen = $this->purge();
		if ( null === $gen ) {
			\WP_CLI::error( 'Could not purge the page cache. Check the Redis connection.' );
			return;
		}
		\WP_CLI::success( 'Page cache purged. Generation: ' . $gen );
	}

	public function cli_status(): void {
		\WP_CLI::log( self::drop_in_status() );
		$status = self::status();
		if ( null === $status ) {
			\WP_CLI::log( 'Redis unavailable.' );
			return;
		}
		\WP_CLI::log( sprintf( 'Redis connected. DB: %d. Generation: %d. Approximate keys: %d.', RedisStore::database(), $status['generation'], $status['keys'] ) );
	}

	/** @param array<string, mixed> $options */
	public function cli_install( array $args, array $options ): void {
		$target = self::destination();
		$force  = ! empty( $options['force'] );
		if ( self::foreign_drop_in() && ! $force ) {
			\WP_CLI::error( 'A foreign advanced-cache.php is installed. Use --force to replace it.' );
			return;
		}
		$content_dir = realpath( WP_CONTENT_DIR );
		$temp        = tempnam( WP_CONTENT_DIR, 'nova-cache-' );
		if ( false === $temp ) {
			\WP_CLI::error( 'Could not create a temporary drop-in file.' );
			return;
		}
		if ( false === $content_dir || realpath( dirname( $temp ) ) !== $content_dir ) {
			unlink( $temp );
			\WP_CLI::error( 'Could not create a temporary drop-in file inside wp-content.' );
			return;
		}
		$installed = false;
		try {
			$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
			$installed = copy( self::source(), $temp ) && chmod( $temp, $mode )
				&& ( $force || ! self::foreign_drop_in() ) && rename( $temp, $target );
		} finally {
			if ( ! $installed ) {
				unlink( $temp );
			}
		}
		if ( ! $installed ) {
			\WP_CLI::error( 'Could not install the Nova page cache drop-in.' );
			return;
		}
		$this->purge();
		\WP_CLI::success( 'Installed Nova advanced-cache.php.' );
	}

	public function cli_uninstall(): void {
		if ( self::foreign_drop_in() ) {
			\WP_CLI::error( 'The installed advanced-cache.php belongs to another plugin.' );
			return;
		}
		$target = self::destination();
		if ( ! file_exists( $target ) ) {
			\WP_CLI::success( 'Nova advanced-cache.php is already absent.' );
			return;
		}
		if ( ! unlink( $target ) ) {
			\WP_CLI::error( 'Could not remove the Nova page cache drop-in.' );
			return;
		}
		$this->purge();
		\WP_CLI::success( 'Removed Nova advanced-cache.php.' );
	}

	private static function drop_in_status(): string {
		if ( self::foreign_drop_in() ) {
			return __( 'A foreign advanced-cache.php is installed.', 'nova-core' );
		}
		if ( ! file_exists( self::destination() ) ) {
			return __( 'Nova advanced-cache.php is absent.', 'nova-core' );
		}
		return defined( 'WP_CACHE' ) && WP_CACHE
			? __( 'Nova advanced-cache.php is enabled.', 'nova-core' )
			: __( 'Nova advanced-cache.php is installed. Enable WP_CACHE to load it.', 'nova-core' );
	}

	private static function foreign_drop_in(): bool {
		$target = self::destination();
		if ( is_link( $target ) ) {
			return true;
		}
		if ( ! file_exists( $target ) ) {
			return false;
		}
		$header = is_file( $target ) && is_readable( $target ) ? file_get_contents( $target, false, null, 0, 1024 ) : false;
		return ! is_string( $header ) || ! str_contains( $header, self::DROP_IN_MARKER );
	}

	private static function load_store(): void {
		if ( ! class_exists( RedisStore::class, false ) ) {
			require_once self::source();
		}
	}

	private static function source(): string {
		return dirname( __DIR__ ) . '/dropins/advanced-cache.php';
	}

	private static function destination(): string {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}
}
