<?php
declare(strict_types=1);

namespace Nova\Core\ActivityLog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Read-only list of activity entries (no destructive bulk actions).
 */
final class ListTable extends \WP_List_Table {
	public const PER_PAGE = 50;

	/** @var array<string, string> */
	private array $filters;

	/**
	 * @param array<string, string> $filters Sanitized filters.
	 */
	public function __construct( array $filters ) {
		parent::__construct(
			[
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
			]
		);
		$this->filters = $filters;
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return [
			'time'    => __( 'Time', 'nova-core' ),
			'user'    => __( 'User', 'nova-core' ),
			'event'   => __( 'Event', 'nova-core' ),
			'object'  => __( 'Object', 'nova-core' ),
			'summary' => __( 'Summary', 'nova-core' ),
			'level'   => __( 'Level', 'nova-core' ),
		];
	}

	public function prepare_items(): void {
		$this->_column_headers = [ $this->get_columns(), [], [], 'time' ];

		$total  = Store::count( $this->filters );
		$paged  = $this->get_pagenum();
		$offset = ( $paged - 1 ) * self::PER_PAGE;

		$this->items = Store::query( $this->filters, self::PER_PAGE, $offset );
		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			]
		);
	}

	public function no_items(): void {
		esc_html_e( 'No activity found.', 'nova-core' );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_time( $item ): string {
		$ts = strtotime( (string) $item['created_at'] . ' UTC' );

		return esc_html( false === $ts ? (string) $item['created_at'] : wp_date( 'Y-m-d H:i:s', $ts ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_user( $item ): string {
		$id = (int) ( $item['user_id'] ?? 0 );
		if ( $id <= 0 ) {
			return '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'System', 'nova-core' ) . '</span>';
		}

		$user = get_userdata( $id );
		if ( false === $user ) {
			/* translators: %d: user ID */
			return esc_html( sprintf( __( 'Deleted user #%d', 'nova-core' ), $id ) );
		}

		return '<a href="' . esc_url( get_edit_user_link( $id ) ) . '">' . esc_html( $user->display_name ) . '</a>';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_event( $item ): string {
		$url = add_query_arg(
			[
				'page'  => 'nova-activity',
				'event' => (string) $item['event'],
			],
			admin_url( 'tools.php' )
		);

		return '<a href="' . esc_url( $url ) . '"><code>' . esc_html( (string) $item['event'] ) . '</code></a>';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_object( $item ): string {
		$type = (string) ( $item['object_type'] ?? '' );
		$id   = (int) ( $item['object_id'] ?? 0 );
		if ( '' === $type ) {
			return '<span aria-hidden="true">&mdash;</span>';
		}

		$label = $id > 0 ? $type . ' #' . $id : $type;
		$url   = '';

		if ( $id > 0 ) {
			if ( 'user' === $type ) {
				$url = get_userdata( $id ) ? (string) get_edit_user_link( $id ) : '';
			} elseif ( post_type_exists( $type ) && get_post( $id ) instanceof \WP_Post ) {
				$url = (string) get_edit_post_link( $id, 'raw' );
			}
		}

		if ( '' !== $url ) {
			return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}

		return esc_html( $label );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_summary( $item ): string {
		$out     = esc_html( (string) $item['summary'] );
		$context = json_decode( (string) ( $item['context'] ?? '' ), true );
		if ( is_array( $context ) && isset( $context['count'] ) && (int) $context['count'] > 1 ) {
			$out .= ' <strong>&times;' . (int) $context['count'] . '</strong>';
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_level( $item ): string {
		return '<span class="nova-activity-level nova-activity-level--' . esc_attr( sanitize_html_class( (string) $item['level'] ) ) . '">' . esc_html( (string) $item['level'] ) . '</span>';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}
}
