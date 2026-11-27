<?php
declare(strict_types=1);

namespace Nova\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Images {
	public function register(): void {
		add_filter( 'image_editor_output_format', [ $this, 'output_formats' ] );
		add_filter( 'wp_editor_set_quality', [ $this, 'quality' ], 10, 2 );
		add_filter( 'image_strip_meta', '__return_true' );
		add_filter( 'big_image_size_threshold', [ $this, 'size_threshold' ] );
		add_filter( 'render_block_core/image', [ $this, 'refresh_converted_image' ], 10, 2 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nova images regenerate', [ $this, 'cli_regenerate' ], [ 'synopsis' => '[--yes]' ] );
		}
	}

	/** @param array<string, string> $formats */
	public function output_formats( array $formats ): array {
		if ( wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ) ) {
			$formats['image/jpeg'] = 'image/webp';
			$formats['image/png']  = 'image/webp';
		}
		return $formats;
	}

	public function quality( int $quality, string $mime_type ): int {
		return match ( $mime_type ) {
			'image/webp' => 78,
			'image/jpeg' => 82,
			default      => $quality,
		};
	}

	public function size_threshold(): int {
		return 2560;
	}

	public function refresh_converted_image( string $html, array $block ): string {
		$id = (int) ( $block['attrs']['id'] ?? 0 );
		if ( $id < 1 || '' === $html || is_admin() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $html;
		}

		$tags = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag( 'img' ) || $tags->get_attribute( 'srcset' ) ) {
			return $html;
		}
		$src = (string) $tags->get_attribute( 'src' );
		$ext = '~\.(?:jpe?g|png)$~i';
		$old = wp_parse_url( $src, PHP_URL_PATH );
		if ( ! is_string( $old ) || ! preg_match( $ext, $old ) ) {
			return $html;
		}

		$size = (string) ( $block['attrs']['sizeSlug'] ?? 'full' );
		$image = wp_get_attachment_image_src( $id, $size );
		$new = $image ? wp_parse_url( $image[0], PHP_URL_PATH ) : false;
		$old_host = wp_parse_url( $src, PHP_URL_HOST );
		if ( ! is_string( $new ) || preg_replace( $ext, '.webp', $old ) !== $new
			|| ( $old_host && $old_host !== wp_parse_url( $image[0], PHP_URL_HOST ) ) ) {
			return $html;
		}

		// Saved image blocks still contain the original JPEG/PNG URL after regeneration.
		$tags->set_attribute( 'src', esc_url_raw( $image[0] ) );
		return $tags->get_updated_html();
	}

	/** @param array<string, mixed> $options */
	public function cli_regenerate( array $args, array $options ): void {
		\WP_CLI::confirm( 'Regenerate media attachment metadata and image sizes?', $options );
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$query_args = [
			'post_type'      => 'attachment',
			'post_status'    => array_values( array_diff( get_post_stati(), [ 'trash', 'auto-draft' ] ) ),
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'posts_per_page' => 100,
			'suppress_filters' => true,
			'lang'           => '',
		];
		$query = new \WP_Query( $query_args );
		if ( ! $query->found_posts ) {
			\WP_CLI::success( 'No media attachments to regenerate.' );
			return;
		}

		$progress   = \WP_CLI\Utils\make_progress_bar( 'Regenerating media', $query->found_posts );
		$page_count = $query->max_num_pages;
		$totals     = [ 'regenerated' => 0, 'skipped' => 0, 'failed' => 0 ];
		for ( $page = 1; $page <= $page_count; ++$page ) {
			if ( $page > 1 ) {
				$query = new \WP_Query( $query_args + [ 'paged' => $page, 'no_found_rows' => true ] );
			}
			foreach ( $query->posts as $attachment_id ) {
				$result = $this->regenerate( (int) $attachment_id );
				++$totals[$result];
				$progress->tick();
			}
		}
		$progress->finish();
		if ( $totals['regenerated'] > 0 || $totals['failed'] > 0 ) {
			do_action( 'nova_page_cache_purge' );
		}
		$summary = sprintf( 'Regenerated: %d. Skipped: %d. Failed: %d.', $totals['regenerated'], $totals['skipped'], $totals['failed'] );
		if ( $totals['failed'] > 0 ) {
			\WP_CLI::error( $summary );
			return;
		}
		\WP_CLI::success( $summary );
	}

	private function regenerate( int $attachment_id ): string {
		$file = wp_get_original_image_path( $attachment_id );
		if ( ! $file || ! is_readable( $file ) ) {
			$file = get_attached_file( $attachment_id );
		}
		if ( ! $file || ! is_readable( $file ) ) {
			\WP_CLI::warning( sprintf( 'Attachment %d has no readable source file.', $attachment_id ) );
			return 'failed';
		}

		$metadata = wp_generate_attachment_metadata( $attachment_id, $file );
		if ( ! $metadata ) {
			if ( wp_attachment_is_image( $attachment_id ) || 'application/pdf' === get_post_mime_type( $attachment_id ) ) {
				\WP_CLI::warning( sprintf( 'Attachment %d did not generate image metadata.', $attachment_id ) );
				return 'failed';
			}
			return 'skipped';
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );
		return 'regenerated';
	}
}
