<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The list on Dashboard > View counts. Loaded only by AdminPage::render(), after core's
 * WP_List_Table is available.
 */
final class ViewsTable extends \WP_List_Table {

	public const PAGE_FORM = 'lvc-page-form';

	private ViewsRequest $request;

	/** @var string[] */
	private array $types;

	private AdminPage $page;

	private \wpdb $db;

	private Day $today;

	private ?Day $history_start;

	/**
	 * @param string[] $types         Counted post types.
	 * @param Day|null $history_start First day with a per-day count (`MIN(day)`), null when there is none yet.
	 */
	public function __construct( ViewsRequest $request, array $types, AdminPage $page, \wpdb $db, Day $today, ?Day $history_start ) {
		parent::__construct( array( 'singular' => 'lvc-post', 'plural' => 'lvc-posts', 'ajax' => false ) );
		$this->request = $request;
		$this->types   = $types;
		$this->page    = $page;
		$this->db      = $db;
		$this->today   = $today;
		$this->history_start = $history_start;
	}

	private function in_period(): bool {
		return Unit::All !== $this->request->period->unit;
	}

	public function prepare_items(): void {
		$query       = $this->page->list_query( $this->request, $this->types );
		$this->items = $query->posts;
		$this->set_pagination_args(
			array(
				'total_items' => (int) $query->found_posts,
				'per_page'    => ViewsRequest::PER_PAGE,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );
	}

	/** @return array<string, string> */
	public function get_columns(): array {
		$head = array(
			'title' => __( 'Title', 'wp-lite-view-counter' ),
			'type'  => __( 'Type', 'wp-lite-view-counter' ),
			'date'  => __( 'Published', 'wp-lite-view-counter' ),
		);
		$tail = array( 'total' => __( 'Total', 'wp-lite-view-counter' ) );
		if ( $this->in_period() ) {
			/* translators: %s: the period, such as "Sep–Dec 2026" */
			return $head + array( 'period' => sprintf( __( 'Views · %s', 'wp-lite-view-counter' ), $this->request->period->label() ) ) + $tail;
		}
		return $head + array(
			'imported' => __( 'Imported', 'wp-lite-view-counter' ),
			'counted'  => __( 'Counted', 'wp-lite-view-counter' ),
		) + $tail;
	}

	/** @return array<string, array<int, mixed>> */
	protected function get_sortable_columns(): array {
		$columns = array(
			'title' => array( 'title', false ),
			'date'  => array( 'date', true ),
		);
		if ( $this->in_period() ) {
			$columns['period'] = array( 'period', true, '', '', 'desc' );
		}
		$columns['total'] = array( 'total', true, '', '', 'desc' );

		return $columns;
	}

	/** @return array<string, string> */
	protected function get_views(): array {
		$counts  = $this->page->counts( $this->types, $this->request->period );
		$range   = $this->request->period->label();
		$labels  = $this->in_period()
			? array(
				Has::All->value  => __( 'All', 'wp-lite-view-counter' ),
				/* translators: %s: the period, such as "Sep–Dec 2026" */
				Has::With->value => sprintf( __( 'With views in %s', 'wp-lite-view-counter' ), $range ),
				/* translators: %s: the period, such as "Sep–Dec 2026" */
				Has::None->value => sprintf( __( 'No views in %s', 'wp-lite-view-counter' ), $range ),
			)
			: array(
				Has::All->value  => __( 'All', 'wp-lite-view-counter' ),
				Has::With->value => __( 'With views', 'wp-lite-view-counter' ),
				Has::None->value => __( 'No views yet', 'wp-lite-view-counter' ),
			);
		$keep    = array_intersect_key( $this->request->url_args(), array_flip( array( ViewsRequest::PERIOD_PARAM, ViewsRequest::FROM_PARAM, ViewsRequest::TO_PARAM ) ) );
		$views   = array();
		foreach ( $labels as $key => $label ) {
			$url          = Has::All->value === $key
				? add_query_arg( array( 'page' => AdminPage::SLUG ) + $keep, admin_url( 'index.php' ) )
				: add_query_arg( array( 'page' => AdminPage::SLUG, ViewsRequest::HAS_VAR => $key ) + $keep, admin_url( 'index.php' ) );
			$current      = $this->request->has->value === $key ? ' class="current" aria-current="page"' : '';
			$views[ $key ] = sprintf( '<a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( $url ), $current, esc_html( $label ), esc_html( number_format_i18n( $counts[ $key ] ) ) );
		}
		return $views;
	}

	/** URL arguments that keep the filters and a Title or Date sort while the period changes; Total and Period sorts follow the unit's default. @return array<string, string> */
	private function bar_args(): array {
		$args = array( 'page' => AdminPage::SLUG );
		if ( in_array( $this->request->sort, array( Sort::Title, Sort::Date ), true ) ) {
			$args['orderby'] = $this->request->sort->value;
			$args['order']   = $this->request->order->value;
		}
		return $args + $this->request->url_args(
			array(
				ViewsRequest::PERIOD_PARAM => null,
				ViewsRequest::FROM_PARAM   => null,
				ViewsRequest::TO_PARAM     => null,
			)
		);
	}

	/** @return array<string, string> */
	private function period_args( Period $period ): array {
		return array(
			ViewsRequest::PERIOD_PARAM => $period->unit->value,
			ViewsRequest::FROM_PARAM   => (string) $period->from_param(),
			ViewsRequest::TO_PARAM     => (string) $period->to_param(),
		);
	}

	/** The period choice and its notes (I.admin, Period v1.1): unit, range, previous, next, jump. */
	public function period_bar(): void {
		$period = $this->request->period;
		$base   = $this->bar_args();
		$index  = admin_url( 'index.php' );

		echo '<div class="lvc-period"><div class="lvc-period-bar">';
		echo '<div class="lvc-units" role="group" aria-label="' . esc_attr__( 'Count views for', 'wp-lite-view-counter' ) . '">';
		$units = array(
			Unit::All->value   => __( 'All time', 'wp-lite-view-counter' ),
			Unit::Day->value   => __( 'Day', 'wp-lite-view-counter' ),
			Unit::Month->value => __( 'Month', 'wp-lite-view-counter' ),
			Unit::Year->value  => __( 'Year', 'wp-lite-view-counter' ),
		);
		foreach ( $units as $value => $label ) {
			$args    = Unit::All->value === $value ? $base : $base + array( ViewsRequest::PERIOD_PARAM => $value );
			$current = $period->unit->value === $value;
			printf(
				'<a class="button%s" href="%s"%s>%s</a>',
				$current ? ' button-primary' : '',
				esc_url( add_query_arg( $args, $index ) ),
				$current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</div>';

		if ( $this->in_period() ) {
			$this->range_form( $period, $base );

			$previous = $period->shift( -1 );
			$next     = $period->shift( 1 );
			echo '<span class="lvc-steps">';
			echo $this->step( $previous, '‹', __( 'Previous', 'wp-lite-view-counter' ), null === $this->history_start || (string) $previous->end?->sql() < $this->history_start->sql(), $base );
			echo $this->step( $next, '›', __( 'Next', 'wp-lite-view-counter' ), (string) $next->start?->sql() > $this->today->sql(), $base );
			echo '</span>';
			$jump = array(
				Unit::Day->value   => __( 'Today', 'wp-lite-view-counter' ),
				Unit::Month->value => __( 'This month', 'wp-lite-view-counter' ),
				Unit::Year->value  => __( 'This year', 'wp-lite-view-counter' ),
			);
			printf( '<a class="button" href="%s">%s</a>', esc_url( add_query_arg( $base + $this->period_args( Period::current( $period->unit, $this->today ) ), $index ) ), esc_html( $jump[ $period->unit->value ] ) );
		}
		echo '</div>';
		$this->period_notes();
		echo '</div>';
	}

	/** @param array<string, string> $base */
	private function range_form( Period $period, array $base ): void {
		$unit = $period->unit;
		echo '<form method="get" class="lvc-range" aria-label="' . esc_attr__( 'Range', 'wp-lite-view-counter' ) . '">';
		foreach ( $base + array( ViewsRequest::PERIOD_PARAM => $unit->value ) as $name => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
		}
		$input = function ( string $name, string $label, string $value ) use ( $unit ): void {
			$id = esc_attr( 'lvc-' . $name );
			if ( Unit::Day === $unit ) {
				printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><input id="%1$s" type="date" max="%5$s" name="%3$s" value="%4$s" required>', $id, esc_html( $label ), esc_attr( $name ), esc_attr( $value ), esc_attr( $this->today->sql() ) );
				return;
			}
			printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select id="%1$s" name="%3$s">', $id, esc_html( $label ), esc_attr( $name ) );
			foreach ( $this->bound_options( $unit, array( (string) $this->request->period->from_param(), (string) $this->request->period->to_param() ) ) as $option => $text ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $option ), selected( $option, $value, false ), esc_html( $text ) );
			}
			echo '</select>';
		};
		echo '<span aria-hidden="true">' . esc_html__( 'From', 'wp-lite-view-counter' ) . '</span>';
		$input( ViewsRequest::FROM_PARAM, __( 'From', 'wp-lite-view-counter' ), (string) $period->from_param() );
		echo '<span aria-hidden="true">' . esc_html__( 'to', 'wp-lite-view-counter' ) . '</span>';
		$input( ViewsRequest::TO_PARAM, __( 'To', 'wp-lite-view-counter' ), (string) $period->to_param() );
		echo '<button type="submit" class="button">' . esc_html__( 'Go', 'wp-lite-view-counter' ) . '</button></form>';
	}

	/**
	 * Month and Year choices, oldest first, as `YYYY-MM` / `YYYY` => label. Years run from the earlier of
	 * the history start and the first published counted post, through this year (months: through this month);
	 * the chosen bounds are always included, even outside that.
	 *
	 * @param string[] $chosen
	 * @return array<string, string>
	 */
	private function bound_options( Unit $unit, array $chosen ): array {
		$first = (int) substr( $this->today->sql(), 0, 4 );
		if ( null !== $this->history_start ) {
			$first = min( $first, (int) substr( $this->history_start->sql(), 0, 4 ) );
		}
		$marks = array_fill( 0, count( $this->types ), '%s' );
		$post  = $this->db->get_var( $this->db->prepare( "SELECT MIN(post_date) FROM {$this->db->posts} WHERE post_status = 'publish' AND post_type IN (" . implode( ',', $marks ) . ')', ...$this->types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( is_string( $post ) && 1 === preg_match( '/^(\d{4})-/', $post, $m ) && (int) $m[1] > 0 ) {
			$first = min( $first, (int) $m[1] );
		}

		$values = array();
		foreach ( range( $first, (int) substr( $this->today->sql(), 0, 4 ) ) as $year ) {
			if ( Unit::Year === $unit ) {
				$values[] = (string) $year;
				continue;
			}
			foreach ( range( 1, 12 ) as $month ) {
				$value = sprintf( '%04d-%02d', $year, $month );
				if ( $value <= substr( $this->today->sql(), 0, 7 ) ) {
					$values[] = $value;
				}
			}
		}
		$values = array_values( array_unique( array_merge( $values, array_filter( $chosen ) ) ) );
		sort( $values );

		$options = array();
		foreach ( $values as $value ) {
			$options[ $value ] = Unit::Year === $unit ? $value : (string) wp_date( 'F Y', (int) strtotime( $value . '-01 00:00:00 UTC' ), new \DateTimeZone( 'UTC' ) );
		}

		return $options;
	}

	/** Names the range and the site timezone; only with a period (I.admin). */
	public function period_footer(): void {
		$period = $this->request->period;
		if ( ! $this->in_period() || null === $period->start || null === $period->end ) {
			return;
		}
		$partial = $period->end->sql() > $this->today->sql();
		$last    = $partial ? $this->today : $period->end;
		$first   = $period->start->sql() > $last->sql() ? $last : $period->start;
		$zone    = wp_timezone_string();
		if ( str_contains( $zone, '/' ) ) {
			$name = str_replace( '_', ' ', (string) substr( (string) strrchr( $zone, '/' ), 1 ) );
		} elseif ( 1 === preg_match( '/^([+-])(\d{2}):(\d{2})$/', $zone, $m ) ) {
			$name = '+00:00' === $zone ? 'UTC' : 'UTC' . $m[1] . (int) $m[2] . ( '00' === $m[3] ? '' : ':' . $m[3] );
		} else {
			$name = 'UTC';
		}

		echo '<p class="lvc-note lvc-footer">' . esc_html(
			sprintf(
				/* translators: 1: the period, such as "Sep–Dec 2026"; 2: first day; 3: last day; 4: " (so far)" when the range reaches past today; 5: the site timezone, such as "Bangkok" or "UTC+7" */
				__( 'Views · %1$s = views counted %2$s – %3$s%4$s, %5$s time.', 'wp-lite-view-counter' ),
				$period->label(),
				Period::day_label( $first ),
				Period::day_label( $last ),
				$partial ? __( ' (so far)', 'wp-lite-view-counter' ) : '',
				$name
			)
		) . '</p>';
	}

	/** @param array<string, string> $base */
	private function step( Period $target, string $arrow, string $word, bool $disabled, array $base ): string {
		$label = $word . ': ' . $target->label();
		if ( $disabled ) {
			return sprintf( '<span class="button disabled" aria-disabled="true" aria-label="%1$s" title="%1$s">%2$s</span>', esc_attr( $label ), esc_html( $arrow ) );
		}
		return sprintf( '<a class="button" href="%s" aria-label="%3$s" title="%3$s">%2$s</a>', esc_url( add_query_arg( $base + $this->period_args( $target ), admin_url( 'index.php' ) ) ), esc_html( $arrow ), esc_attr( $label ) );
	}

	private function period_notes(): void {
		$start = $this->history_start;
		if ( ! $this->in_period() ) {
			return;
		}
		echo '<p class="lvc-note">' . esc_html(
			null === $start
				? __( 'Per-period counts have not started yet. Imported counts have no dates.', 'wp-lite-view-counter' )
				/* translators: %s: a date such as "1 Jan 2026" */
				: sprintf( __( 'Per-period counts start on %s. Imported counts have no dates.', 'wp-lite-view-counter' ), Period::day_label( $start ) )
		) . '</p>';
		$first = $this->request->period->start;
		if ( null !== $first && null !== $start && $first->sql() < $start->sql() ) {
			echo '<div class="notice notice-info inline" role="status"><p>' . esc_html(
				/* translators: %s: a date such as "1 Jan 2026" */
				sprintf( __( 'Range starts before history began on %s; earlier views are not dated. Total still includes every view.', 'wp-lite-view-counter' ), Period::day_label( $start ) )
			) . '</p></div>';
		}
	}

	public function search_box_html(): void {
		printf(
			'<p class="search-box"><label class="screen-reader-text" for="lvc-search">%1$s</label><input type="search" id="lvc-search" name="s" value="%2$s"> <input type="submit" class="button" value="%1$s"></p>',
			esc_attr__( 'Search posts', 'wp-lite-view-counter' ),
			esc_attr( $this->request->search )
		);
	}

	/** @param string $which */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';
		if ( count( $this->types ) > 1 ) {
			echo '<select name="' . esc_attr( ViewsRequest::TYPE_PARAM ) . '"><option value="">' . esc_html__( 'All types', 'wp-lite-view-counter' ) . '</option>';
			foreach ( $this->types as $type ) {
				$object = get_post_type_object( $type );
				printf( '<option value="%s"%s>%s</option>', esc_attr( $type ), selected( $this->request->type, $type, false ), esc_html( null === $object ? $type : $object->labels->name ) );
			}
			echo '</select>';
		}
		$this->months_select();
		if ( in_array( 'post', $this->types, true ) ) {
			wp_dropdown_categories(
				array(
					'show_option_all' => __( 'All categories', 'wp-lite-view-counter' ),
					'hide_empty'      => 0,
					'hierarchical'    => true,
					'name'            => 'cat',
					'selected'        => $this->request->cat,
				)
			);
		}
		echo '<input type="submit" class="button" value="' . esc_attr__( 'Filter', 'wp-lite-view-counter' ) . '"></div>';
	}

	/** @param string $which */
	protected function display_tablenav( $which ): void {
		echo '<div class="tablenav ' . esc_attr( $which ) . '">';
		$this->extra_tablenav( $which );
		ob_start();
		$this->pagination( $which );
		echo preg_replace( "/name='paged'/", "name='paged' form='" . self::PAGE_FORM . "'", (string) ob_get_clean() );
		echo '</div>';
	}

	/** Current page from the validated request; core's version reads $_REQUEST. */
	public function get_pagenum(): int {
		$pages = (int) ( $this->_pagination_args['total_pages'] ?? 0 );

		return $pages > 0 ? min( $this->request->paged, $pages ) : $this->request->paged;
	}

	public function no_items(): void {
		esc_html_e( 'No posts match.', 'wp-lite-view-counter' );
	}

	/** @param \WP_Post $item */
	protected function column_title( $item ): string {
		$title   = '' === trim( $item->post_title ) ? __( '(no title)', 'wp-lite-view-counter' ) : $item->post_title;
		$edit    = get_edit_post_link( $item->ID );
		$heading = null === $edit ? esc_html( $title ) : sprintf( '<a class="row-title" href="%s">%s</a>', esc_url( $edit ), esc_html( $title ) );

		return '<strong>' . $heading . '</strong>';
	}

	/**
	 * Edit and View links, with the one small-screen toggle button row_actions() adds.
	 *
	 * @param \WP_Post $item
	 * @param string   $column_name
	 * @param string   $primary
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $column_name !== $primary ) {
			return '';
		}
		$actions = array();
		$edit    = get_edit_post_link( $item->ID );
		if ( null !== $edit ) {
			$actions['edit'] = sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html__( 'Edit', 'wp-lite-view-counter' ) );
		}
		$actions['view'] = sprintf( '<a href="%s">%s</a>', esc_url( (string) get_permalink( $item ) ), esc_html__( 'View', 'wp-lite-view-counter' ) );
		$history         = array( 'page' => AdminPage::SLUG, 'lvc_post' => (string) $item->ID, 'orderby' => $this->request->sort->value, 'order' => $this->request->order->value ) + $this->request->url_args();
		if ( $this->request->paged > 1 ) {
			$history['paged'] = (string) $this->request->paged;
		}
		$actions['history'] = sprintf( '<a href="%s">%s</a>', esc_url( add_query_arg( $history, admin_url( 'index.php' ) ) ), esc_html__( 'History', 'wp-lite-view-counter' ) );

		return $this->row_actions( $actions );
	}

	/** @param \WP_Post $item */
	protected function column_type( $item ): string {
		$object = get_post_type_object( $item->post_type );

		return esc_html( null === $object ? $item->post_type : $object->labels->singular_name );
	}

	/** @param \WP_Post $item */
	protected function column_date( $item ): string {
		return esc_html( mysql2date( get_option( 'date_format' ), $item->post_date ) );
	}

	/** @param \WP_Post $item */
	protected function column_imported( $item ): string {
		return esc_html( number_format_i18n( reader()->breakdown( $item->ID )['initial_value'] ) );
	}

	/** @param \WP_Post $item */
	protected function column_counted( $item ): string {
		return esc_html( number_format_i18n( reader()->breakdown( $item->ID )['views'] ) );
	}

	/** @param \WP_Post $item */
	protected function column_period( $item ): string {
		return esc_html( number_format_i18n( (int) ( $item->lvc_period_views ?? 0 ) ) );
	}

	/** @param \WP_Post $item */
	protected function column_total( $item ): string {
		return esc_html( number_format_i18n( reader()->breakdown( $item->ID )['total'] ) );
	}

	/** Publish months of the counted types, newest first. */
	private function months_select(): void {
		global $wp_locale;

		$marks  = implode( ',', array_fill( 0, count( $this->types ), '%s' ) );
		$months = $this->db->get_results(
			$this->db->prepare(
				"SELECT DISTINCT YEAR(post_date) AS y, MONTH(post_date) AS m FROM {$this->db->posts} WHERE post_status = 'publish' AND post_type IN ({$marks}) ORDER BY y DESC, m DESC",
				...$this->types
			)
		);
		if ( ! is_array( $months ) || array() === $months ) {
			return;
		}
		echo '<select name="m"><option value="0">' . esc_html__( 'All dates', 'wp-lite-view-counter' ) . '</option>';
		foreach ( $months as $row ) {
			$value = sprintf( '%04d%02d', (int) $row->y, (int) $row->m );
			printf(
				'<option value="%s"%s>%s %d</option>',
				esc_attr( $value ),
				selected( (string) $this->request->month, $value, false ),
				esc_html( $wp_locale->get_month( (int) $row->m ) ),
				(int) $row->y
			);
		}
		echo '</select>';
	}
}
