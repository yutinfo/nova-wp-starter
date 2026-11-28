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
		if ( ! $tags->next_tag( 'img' ) ) {
			return $html;
		}

		$ext     = '~\.(?:jpe?g|png)$~i';
		$updated = false;

		$src = (string) $tags->get_attribute( 'src' );
		$old = wp_parse_url( $src, PHP_URL_PATH );
		if ( is_string( $old ) && preg_match( $ext, $old ) ) {
			$size     = (string) ( $block['attrs']['sizeSlug'] ?? 'full' );
			$image    = wp_get_attachment_image_src( $id, $size );
			$new      = $image ? wp_parse_url( $image[0], PHP_URL_PATH ) : false;
			$old_host = wp_parse_url( $src, PHP_URL_HOST );
			if (
				is_string( $new )
				&& preg_replace( $ext, '.webp', $old ) === $new
				&& ( ! $old_host || $old_host === wp_parse_url( $image[0], PHP_URL_HOST ) )
			) {
				// Saved image blocks still contain the original JPEG/PNG URL after regeneration.
				$tags->set_attribute( 'src', esc_url_raw( $image[0] ) );
				$updated = true;
			}
		}

		$srcset = (string) $tags->get_attribute( 'srcset' );
		if ( '' !== $srcset ) {
			$rewritten = $this->rewrite_srcset_webp( $srcset, $id );
			if ( $rewritten !== $srcset ) {
				$tags->set_attribute( 'srcset', $rewritten );
				$updated = true;
			}
		}

		return $updated ? $tags->get_updated_html() : $html;
	}

	private function rewrite_srcset_webp( string $srcset, int $attachment_id ): string {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) ) {
			return $srcset;
		}

		$webp_files = self::metadata_webp_basenames( $metadata );
		if ( [] === $webp_files ) {
			return $srcset;
		}

		$base_url   = wp_get_attachment_url( $attachment_id );
		$base_host  = is_string( $base_url ) ? wp_parse_url( $base_url, PHP_URL_HOST ) : null;
		$base_dir   = is_string( $base_url ) ? rtrim( dirname( (string) wp_parse_url( $base_url, PHP_URL_PATH ) ), '/' ) : '';
		$ext        = '~\.(?:jpe?g|png)\z~i';
		$candidates = preg_split( '/(,[ \t\n\r\f]+|,\z)/', $srcset, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $candidates ) {
			return $srcset;
		}

		// Keep the separators, whitespace and descriptors as supplied by the block.
		for ( $i = 0; $i < count( $candidates ); $i += 2 ) {
			if ( ! preg_match( '/^([ \t\n\r\f]*)([^ \t\n\r\f]+)(.*)$/sD', $candidates[$i], $parts ) ) {
				continue;
			}

			[ , $leading, $url, $descriptor ] = $parts;
			$url_parts = wp_parse_url( $url );
			$path      = $url_parts['path'] ?? '';
			$host      = $url_parts['host'] ?? null;
			$scheme    = strtolower( $url_parts['scheme'] ?? '' );
			if (
				in_array( $scheme, [ '', 'http', 'https' ], true )
				&& preg_match( $ext, $path )
				&& ( ! $host || ! $base_host || $host === $base_host )
				&& ( '' === $base_dir || rtrim( dirname( $path ), '/' ) === $base_dir )
			) {
				$sibling = preg_replace( $ext, '.webp', basename( $path ) );
				if ( is_string( $sibling ) && isset( $webp_files[ $sibling ] ) ) {
					$path_end       = strcspn( $url, '?#' );
					$rewritten      = preg_replace( $ext, '.webp', substr( $url, 0, $path_end ) );
					$candidates[$i] = $leading . $rewritten . substr( $url, $path_end ) . $descriptor;
				}
			}
		}

		return implode( '', $candidates );
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return array<string, true>
	 */
	private static function metadata_webp_basenames( array $metadata ): array {
		$files = [];
		$add   = static function ( mixed $value ) use ( &$files ): void {
			if ( is_string( $value ) && '' !== $value ) {
				$base = basename( $value );
				if ( preg_match( '~\.webp$~i', $base ) ) {
					$files[ $base ] = true;
				}
			}
		};

		$add( $metadata['file'] ?? null );
		if ( isset( $metadata['sources']['image/webp']['file'] ) ) {
			$add( $metadata['sources']['image/webp']['file'] );
		}
		if ( isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size ) {
				if ( ! is_array( $size ) ) {
					continue;
				}
				$add( $size['file'] ?? null );
				if ( isset( $size['sources']['image/webp']['file'] ) ) {
					$add( $size['sources']['image/webp']['file'] );
				}
			}
		}

		return $files;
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
