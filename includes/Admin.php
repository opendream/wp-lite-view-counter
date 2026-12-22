<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** Sort choices of the View counts page (I.admin). */
enum Sort: string {
	case Total  = 'total';
	case Title  = 'title';
	case Date   = 'date';
	case Period = 'period';

	/** The WP_Query `orderby` value (V13 for Total). Period gets its ORDER BY from AdminPage::period_clauses, so `date` is only a placeholder. */
	public function orderby(): string {
		return match ( $this ) {
			self::Total => Ordering::ORDERBY,
			self::Title => 'title',
			self::Date, self::Period => 'date',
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
 * Validated request of the View counts page: a param outside its I.admin allowlist
 * gets its default (V24).
 */
final class ViewsRequest {

	public const PER_PAGE     = 20;
	public const HAS_VAR      = 'lvc_has';
	public const TYPE_PARAM   = 'lvc_type';
	public const PERIOD_PARAM = 'lvc_period';
	public const FROM_PARAM   = 'lvc_from';
	public const TO_PARAM     = 'lvc_to';

	public function __construct(
		public readonly Sort $sort,
		public readonly Order $order,
		public readonly Has $has,
		public readonly ?string $type,
		public readonly int $month,
		public readonly int $cat,
		public readonly string $search,
		public readonly int $paged,
		public readonly Period $period
	) {}

	/**
	 * @param array<mixed>  $get
	 * @param string[]      $counted_types
	 * @param Day           $today         Today in the site timezone; a parameter so tests can fix it.
	 */
	public static function parse( array $get, array $counted_types, Day $today ): self {
		$text = static fn ( string $key ): ?string => isset( $get[ $key ] ) && is_string( $get[ $key ] ) ? $get[ $key ] : null;

		$period = Period::parse( Unit::tryFrom( (string) $text( self::PERIOD_PARAM ) ) ?? Unit::All, $text( self::FROM_PARAM ), $text( self::TO_PARAM ), $today );
		$sort   = Sort::tryFrom( (string) $text( 'orderby' ) ) ?? self::default_sort( $period );
		$sort   = Sort::Period === $sort && Unit::All === $period->unit ? Sort::Total : $sort;
		$order = Order::tryFrom( (string) $text( 'order' ) ) ?? $sort->default_order();
		$has   = Has::tryFrom( (string) $text( self::HAS_VAR ) ) ?? Has::All;
		$type  = $text( self::TYPE_PARAM );
		$type  = null !== $type && in_array( $type, $counted_types, true ) ? $type : null;
		$month = $text( 'm' );
		$month = null !== $month && 1 === preg_match( '/^\d{4}(0[1-9]|1[0-2])$/', $month ) ? (int) $month : 0;
		$cat   = $text( 'cat' );
		$cat   = null !== $cat && 1 === preg_match( '/^\d+$/', $cat ) ? (int) $cat : 0;
		$s     = null !== $text( 's' ) ? trim( sanitize_text_field( wp_unslash( (string) $text( 's' ) ) ) ) : '';
		$paged = $text( 'paged' );
		$paged = null !== $paged && 1 === preg_match( '/^\d+$/', $paged ) ? max( 1, (int) $paged ) : 1;

		return new self( $sort, $order, $has, $type, $month, $cat, $s, $paged, $period );
	}

	private static function default_sort( Period $period ): Sort {
		return Unit::All === $period->unit ? Sort::Total : Sort::Period;
	}

	/** @return array<string, string> The period's URL arguments; none for All time. */
	public static function period_args( Period $period ): array {
		if ( Unit::All === $period->unit ) {
			return array();
		}
		return array(
			self::PERIOD_PARAM => $period->unit->value,
			self::FROM_PARAM   => (string) $period->from_param(),
			self::TO_PARAM     => (string) $period->to_param(),
		);
	}

	/**
	 * The request's non-default params as URL arguments (the list and hidden fields keep them across links).
	 *
	 * @return array<string, string>
	 */
	public function url_args(): array {
		return self::period_args( $this->period ) + $this->filter_args();
	}

	/** @return array<string, string> url_args() without the period: the views, type, month, category and search filters. */
	public function filter_args(): array {
		$args = array();
		if ( Has::All !== $this->has ) {
			$args[ self::HAS_VAR ] = $this->has->value;
		}
		if ( null !== $this->type ) {
			$args[ self::TYPE_PARAM ] = $this->type;
		}
		if ( $this->month > 0 ) {
			$args['m'] = (string) $this->month;
		}
		if ( $this->cat > 0 ) {
			$args['cat'] = (string) $this->cat;
		}
		if ( '' !== $this->search ) {
			$args['s'] = $this->search;
		}
		return $args;
	}

	/**
	 * The list state the History page carries in `lvc_back`: url_args() plus a non-default sort and page.
	 * Parsing it again gives an equal request.
	 *
	 * @return array<string, string>
	 */
	public function back_args(): array {
		$args = $this->url_args();
		if ( $this->sort !== self::default_sort( $this->period ) ) {
			$args['orderby'] = $this->sort->value;
		}
		if ( $this->order !== $this->sort->default_order() ) {
			$args['order'] = $this->order->value;
		}
		if ( $this->paged > 1 ) {
			$args['paged'] = (string) $this->paged;
		}

		return $args;
	}

	/**
	 * WP_Query arguments, except the category and views filters (AdminPage::list_query).
	 * Not cached: the page must show counts as flushed now.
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
			'orderby'             => Sort::Total === $this->sort ? $this->sort->orderby() : array(
				$this->sort->orderby() => strtoupper( $this->order->value ),
				'ID'                   => strtoupper( $this->order->value ),
			),
			'order'               => strtoupper( $this->order->value ),
			'ignore_sticky_posts' => true,
			'cache_results'       => false,
		);

		if ( $this->month > 0 ) {
			$args['m'] = $this->month;
		}
		if ( '' !== $this->search ) {
			$args['s']              = wp_slash( $this->search );
			$args['search_columns'] = array( 'post_title' );
		}

		return $args;
	}
}

/**
 * Dashboard > View counts (I.admin): a read-only list of counted posts with their views.
 * Writes nothing (V24).
 */
final class AdminPage {

	public const SLUG       = 'lvc-views';
	public const CAPABILITY = 'edit_others_posts';

	private \wpdb $db;

	private Schema $schema;

	private Config $config;

	private PeriodViews $period_views;

	public function __construct( \wpdb $db, Schema $schema, Config $config ) {
		$this->db           = $db;
		$this->schema       = $schema;
		$this->config       = $config;
		$this->period_views = new PeriodViews( $schema );
	}

	/** `admin_menu` action. False when the user lacks the capability. */
	public function register_menu(): string|false {
		return add_dashboard_page(
			__( 'View counts', 'wp-lite-view-counter' ),
			__( 'View counts', 'wp-lite-view-counter' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * The page's posts query. The views filter is attached to this query only, and the category
	 * is expanded here without `cat`, whose child lookup may write the `category_children` option (V24).
	 *
	 * @param string[] $types
	 */
	public function list_query( ViewsRequest $request, array $types ): \WP_Query {
		$args = $request->query_args( $types );
		if ( $request->cat > 0 ) {
			$args['category__in'] = $this->category_family( $request->cat );
		}

		$in_period = Unit::All !== $request->period->unit;
		$clause    = $in_period ? '' : $this->has_clause( $request->has );
		$query     = new \WP_Query();
		$filter    = static fn ( $where, \WP_Query $q ) => $q === $query && is_string( $where ) ? $where . $clause : $where;
		$periods   = fn ( $clauses, \WP_Query $q ) => $q === $query && is_array( $clauses ) ? $this->period_clauses( $clauses, $request ) : $clauses;
		add_filter( 'posts_where', $filter, 10, 2 );
		if ( $in_period ) {
			add_filter( 'posts_clauses', $periods, 20, 2 );
		}
		try {
			$query->query( $args );
		} finally {
			remove_filter( 'posts_where', $filter, 10 );
			remove_filter( 'posts_clauses', $periods, 20 );
		}

		return $query;
	}

	/**
	 * Period mode (V29): the period's grouped views joined once, selected as `lvc_period_views` so the
	 * column reads the row, filtered by `lvc_has` and (for Sort::Period) ordered with the V13 tie-break.
	 *
	 * @param array<string, string> $clauses
	 * @return array<string, string>
	 */
	private function period_clauses( array $clauses, ViewsRequest $request ): array {
		$posts = $this->db->posts;

		$clauses['join']   = ( $clauses['join'] ?? '' ) . " LEFT JOIN ({$this->period_views->sql( $request->period )}) lvc_p ON lvc_p.post_id = {$posts}.ID";
		$clauses['fields'] = ( $clauses['fields'] ?? '' ) . ', lvc_p.v AS lvc_period_views';
		if ( Has::With === $request->has ) {
			$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND COALESCE(lvc_p.v, 0) > 0';
		} elseif ( Has::None === $request->has ) {
			$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND lvc_p.post_id IS NULL';
		}
		if ( Sort::Period === $request->sort ) {
			$clauses['orderby'] = sprintf( 'COALESCE(lvc_p.v, 0) %s, %s.post_date DESC, %s.ID DESC', strtoupper( $request->order->value ), $posts, $posts );
		}

		return $clauses;
	}

	/** The category and its descendants, read-only. @return int[] */
	private function category_family( int $cat ): array {
		$parents = get_terms(
			array(
				'taxonomy'     => 'category',
				'fields'       => 'id=>parent',
				'hide_empty'   => false,
				'hierarchical' => false,
			)
		);
		$parents = is_array( $parents ) ? array_map( 'intval', $parents ) : array();
		$family  = array( $cat );
		do {
			$grew = false;
			foreach ( $parents as $id => $parent ) {
				if ( ! in_array( $id, $family, true ) && in_array( $parent, $family, true ) ) {
					$family[] = $id;
					$grew     = true;
				}
			}
		} while ( $grew );

		return $family;
	}

	private function has_clause( Has $has ): string {
		if ( Has::All === $has ) {
			return '';
		}
		$not = Has::None === $has ? 'NOT ' : '';

		return " AND {$this->db->posts}.ID {$not}IN (SELECT post_id FROM `{$this->schema->table()}` WHERE total > 0)";
	}

	/**
	 * Published posts of the counted types, and how many of them have views (in the period, when one is set).
	 * Ignores the other filters.
	 *
	 * @param string[] $types
	 * @return array{all: int, with: int, none: int}
	 */
	public function counts( array $types, Period $period ): array {
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		[ $source, $column ] = Unit::All === $period->unit
			? array( "`{$this->schema->table()}`", 't.total' )
			: array( '(' . $this->period_views->sql( $period ) . ')', 't.v' );
		$sql   = $this->db->prepare(
			"SELECT COUNT(*) AS n, COALESCE(SUM(COALESCE({$column}, 0) > 0), 0) AS w FROM {$this->db->posts} p LEFT JOIN {$source} t ON t.post_id = p.ID WHERE p.post_status = 'publish' AND p.post_type IN ({$marks})",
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
			echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'View counts', 'wp-lite-view-counter' ) . '</h1><hr class="wp-header-end">';
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'No post types are counted. Set LVC_POST_TYPES or the lvc_post_types filter.', 'wp-lite-view-counter' ) . '</p></div></div>';
			return;
		}

		$today   = Day::today();
		$history = new History( $this->db, $this->schema );
		$visit   = HistoryRequest::parse( $_GET, $types, $today, static fn (): ?Day => $history->start() );
		if ( null !== $visit ) {
			( new HistoryPage( $visit, $history, $today ) )->render();
			return;
		}

		$report  = cli()->report();
		$request = ViewsRequest::parse( $_GET, $types, $today );
		$table   = new ViewsTable( $request, $types, $this, $this->db, $today, null === $report['history_start'] ? null : Day::from_sql( $report['history_start'] ) );
		$table->prepare_items();

		echo '<style>.column-type{width:9em}.column-date{width:10em}.column-imported,.column-counted,.column-total{width:8em}.wp-list-table .column-imported,.wp-list-table .column-counted,.wp-list-table .column-total{text-align:right}.wp-list-table th.column-total a{display:flex;justify-content:flex-end}.lvc-status{margin:1em 0}.column-period{width:11em;text-align:right}.wp-list-table th.column-period a{display:flex;justify-content:flex-end}' . PeriodBar::CSS . '</style>';
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'View counts', 'wp-lite-view-counter' ) . '</h1><hr class="wp-header-end">';
		$this->status_line( $report );
		$table->period_bar();
		$table->views();
		echo '<form method="get">' . $this->hidden_fields( $request, array() );
		$table->search_box_html();
		$table->display();
		echo '</form>';
		$table->period_footer();
		echo '<form method="get" id="' . esc_attr( ViewsTable::PAGE_FORM ) . '">' . $this->hidden_fields( $request, array_filter( array( ViewsRequest::TYPE_PARAM => $request->type, 'm' => $request->month > 0 ? (string) $request->month : null, 'cat' => $request->cat > 0 ? (string) $request->cat : null, 's' => '' === $request->search ? null : $request->search ) ) ) . '</form></div>';
	}

	/**
	 * Hidden inputs that keep the page, sort and views filter across a form submit.
	 *
	 * @param array<string, string> $more
	 */
	private function hidden_fields( ViewsRequest $request, array $more ): string {
		$fields  = array(
			'page'    => self::SLUG,
			'orderby' => $request->sort->value,
			'order'   => $request->order->value,
		);
		if ( Has::All !== $request->has ) {
			$fields[ ViewsRequest::HAS_VAR ] = $request->has->value;
		}
		$fields += ViewsRequest::period_args( $request->period );
		$html    = '';
		foreach ( $fields + $more as $name => $value ) {
			$html .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
		}

		return $html;
	}

	/**
	 * The same report as `wp lvc status`, as one paragraph and a notice per warning.
	 *
	 * @param array<string, mixed> $r `cli()->report()`
	 */
	private function status_line( array $r ): void {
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
