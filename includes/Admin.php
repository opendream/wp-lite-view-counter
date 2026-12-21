<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** Sort choices of the Post views page (I.admin). */
enum Sort: string {
	case Total = 'total';
	case Title = 'title';
	case Date  = 'date';

	/** The WP_Query `orderby` value (V13 for Total). */
	public function orderby(): string {
		return match ( $this ) {
			self::Total => Ordering::ORDERBY,
			self::Title => 'title',
			self::Date  => 'date',
		};
	}

	public function default_order(): Order {
		return self::Title === $this ? Order::Asc : Order::Desc;
	}
}

enum Order: string {
	case Asc  = 'asc';
	case Desc = 'desc';
}

/** The views filter: all posts, posts with views, posts without views (a missing row counts as 0, V3). */
enum Has: string {
	case All  = 'all';
	case With = 'with';
	case None = 'none';
}

/**
 * Validated request of the Post views page: a param outside its I.admin allowlist
 * gets its default (V24).
 */
final class ViewsRequest {

	public const PER_PAGE   = 20;
	public const HAS_VAR    = 'lvc_has';
	public const TYPE_PARAM = 'lvc_type';

	public function __construct(
		public readonly Sort $sort,
		public readonly Order $order,
		public readonly Has $has,
		public readonly ?string $type,
		public readonly int $month,
		public readonly int $cat,
		public readonly string $search,
		public readonly int $paged
	) {}

	/**
	 * @param array<mixed>  $get
	 * @param string[]      $counted_types
	 */
	public static function parse( array $get, array $counted_types ): self {
		$text = static fn ( string $key ): ?string => isset( $get[ $key ] ) && is_string( $get[ $key ] ) ? $get[ $key ] : null;

		$sort  = Sort::tryFrom( (string) $text( 'orderby' ) ) ?? Sort::Total;
		$order = Order::tryFrom( (string) $text( 'order' ) ) ?? $sort->default_order();
		$has   = Has::tryFrom( (string) $text( self::HAS_VAR ) ) ?? Has::All;
		$type  = $text( self::TYPE_PARAM );
		$type  = null !== $type && in_array( $type, $counted_types, true ) ? $type : null;
		$month = $text( 'm' );
		$month = null !== $month && 1 === preg_match( '/^\d{6}$/', $month ) ? (int) $month : 0;
		$cat   = null !== $text( 'cat' ) ? absint( $text( 'cat' ) ) : 0;
		$s     = null !== $text( 's' ) ? trim( sanitize_text_field( wp_unslash( (string) $text( 's' ) ) ) ) : '';
		$paged = null !== $text( 'paged' ) ? max( 1, absint( $text( 'paged' ) ) ) : 1;

		return new self( $sort, $order, $has, $type, $month, $cat, $s, $paged );
	}

	/**
	 * WP_Query arguments. Not cached: the page must show counts as flushed now, and the
	 * `lvc_has` filter would otherwise be cached across flushes.
	 *
	 * @param string[] $counted_types
	 * @return array<string, mixed>
	 */
	public function query_args( array $counted_types ): array {
		$args = array(
			'post_type'           => null === $this->type ? $counted_types : array( $this->type ),
			'post_status'         => 'publish',
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $this->paged,
			'orderby'             => $this->sort->orderby(),
			'order'               => strtoupper( $this->order->value ),
			'ignore_sticky_posts' => true,
			'cache_results'       => false,
		);

		if ( Has::All !== $this->has ) {
			$args[ self::HAS_VAR ] = $this->has->value;
		}
		if ( $this->month > 0 ) {
			$args['m'] = $this->month;
		}
		if ( $this->cat > 0 ) {
			$args['cat'] = $this->cat;
		}
		if ( '' !== $this->search ) {
			$args['s']              = $this->search;
			$args['search_columns'] = array( 'post_title' );
		}

		return $args;
	}
}

/**
 * Dashboard > Post views (I.admin): a read-only list of counted posts with their views.
 * Writes nothing (V24).
 */
final class AdminPage {

	public const SLUG       = 'lvc-views';
	public const CAPABILITY = 'edit_others_posts';

	private \wpdb $db;

	private Schema $schema;

	private Config $config;

	public function __construct( \wpdb $db, Schema $schema, Config $config ) {
		$this->db     = $db;
		$this->schema = $schema;
		$this->config = $config;
	}

	/** `admin_menu` action. False when the user lacks the capability. */
	public function register_menu(): string|false {
		return add_dashboard_page(
			__( 'Post views', 'wp-lite-view-counter' ),
			__( 'Post views', 'wp-lite-view-counter' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * `posts_where` filter: the `lvc_has` views filter (I.admin).
	 *
	 * @param mixed $where
	 * @return mixed
	 */
	public function where( $where, \WP_Query $query ) {
		$has = Has::tryFrom( (string) $query->get( ViewsRequest::HAS_VAR ) );
		if ( null === $has || Has::All === $has || ! is_string( $where ) ) {
			return $where;
		}

		$not = Has::None === $has ? 'NOT ' : '';

		return $where . " AND {$this->db->posts}.ID {$not}IN (SELECT post_id FROM `{$this->schema->table()}` WHERE total > 0)";
	}

	/**
	 * Published posts of the counted types, and how many of them have views. Ignores the other filters.
	 *
	 * @param string[] $types
	 * @return array{all: int, with: int, none: int}
	 */
	public function counts( array $types ): array {
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sql   = $this->db->prepare(
			"SELECT COUNT(*) AS n, COALESCE(SUM(COALESCE(t.total, 0) > 0), 0) AS w FROM {$this->db->posts} p LEFT JOIN `{$this->schema->table()}` t ON t.post_id = p.ID WHERE p.post_status = 'publish' AND p.post_type IN ({$marks})",
			...$types
		);
		$row   = $this->db->get_row( (string) $sql, ARRAY_A );
		$all   = is_array( $row ) ? (int) $row['n'] : 0;
		$with  = is_array( $row ) ? (int) $row['w'] : 0;

		return array( 'all' => $all, 'with' => $with, 'none' => $all - $with );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once __DIR__ . '/ViewsTable.php';

		$types = $this->config->post_types();
		if ( array() === $types ) {
			echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Post views', 'wp-lite-view-counter' ) . '</h1><hr class="wp-header-end">';
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'No post types are counted. Set LVC_POST_TYPES or the lvc_post_types filter.', 'wp-lite-view-counter' ) . '</p></div></div>';
			return;
		}

		$request = ViewsRequest::parse( $_GET, $types );
		$table   = new ViewsTable( $request, $types, $this, $this->db, $this->schema );
		$table->prepare_items();

		echo '<style>.column-type{width:9em}.column-date{width:10em}.column-imported,.column-counted,.column-total{width:8em}.wp-list-table .column-imported,.wp-list-table .column-counted,.wp-list-table .column-total{text-align:right}.wp-list-table th.column-total a{display:flex;justify-content:flex-end}.lvc-status{margin:1em 0}</style>';
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Post views', 'wp-lite-view-counter' ) . '</h1><hr class="wp-header-end">';
		$this->status_line();
		$table->views();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		printf( '<input type="hidden" name="orderby" value="%s"><input type="hidden" name="order" value="%s">', esc_attr( $request->sort->value ), esc_attr( $request->order->value ) );
		if ( Has::All !== $request->has ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( ViewsRequest::HAS_VAR ), esc_attr( $request->has->value ) );
		}
		$table->search_box_html();
		$table->display();
		echo '</form></div>';
	}

	/** The same report as `wp lvc status`, as one paragraph and a notice per warning. */
	private function status_line(): void {
		$r = cli()->report();
		if ( 'direct' === $r['backend'] ) {
			$line = null === $r['direct_reason']
				? __( 'Backend: direct', 'wp-lite-view-counter' )
				/* translators: %s: why the direct backend is used */
				: sprintf( __( 'Backend: direct (%s)', 'wp-lite-view-counter' ), $r['direct_reason'] );
			echo '<p class="lvc-status">' . esc_html( $line ) . '</p>';
		} else {
			$parts = array(
				sprintf(
					/* translators: %s: backend name */
					__( 'Backend: %s', 'wp-lite-view-counter' ),
					$r['backend']
				),
				sprintf(
					/* translators: %d: seconds */
					__( 'flush every %d s', 'wp-lite-view-counter' ),
					$this->config->flush_interval()
				),
				sprintf(
					/* translators: 1: posts, 2: views */
					__( 'pending: %1$s posts, %2$s views', 'wp-lite-view-counter' ),
					number_format_i18n( $r['pending_posts'] ),
					number_format_i18n( $r['pending_views'] )
				),
				null === $r['next_flush']
					? __( 'next flush: not scheduled', 'wp-lite-view-counter' )
					/* translators: %s: date and time in the site timezone */
					: sprintf( __( 'next flush: %s', 'wp-lite-view-counter' ), (string) wp_date( 'Y-m-d H:i', $r['next_flush'] ) ),
			);
			echo '<p class="lvc-status">' . esc_html( implode( ' · ', $parts ) ) . '</p>';
		}
		foreach ( $r['warnings'] as $warning ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $warning ) . '</p></div>';
		}
	}
}

function admin(): AdminPage {
	static $admin = null;

	if ( null === $admin ) {
		global $wpdb;
		$admin = new AdminPage( $wpdb, schema(), config() );
	}
	return $admin;
}
