<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** The per-post history page (I.history): reads through History only (V30), writes nothing (V24). */
final class HistoryPage {

	private const CSS = '.lvc-hist-head{margin:0 0 4px}.lvc-hist-meta{margin:4px 0;color:#50575e}.lvc-hist-total{margin:8px 0 12px;font-size:14px}.lvc-hist-total strong{font-size:20px;font-weight:600}.lvc-hist-tabs{margin:12px 0 0}.lvc-history{max-width:640px;margin-top:12px}.lvc-history th[scope=row]{width:38%;font-weight:400}.lvc-history td{vertical-align:middle}.lvc-bar{display:flex;align-items:center;gap:12px}.lvc-num{flex:0 0 56px;text-align:right;font-variant-numeric:tabular-nums}.lvc-track{flex:1 1 auto;display:flex;align-items:center;height:6px}.lvc-track span{display:block;height:6px;background:#2271b1;border-radius:1px}.lvc-nohistory th,.lvc-nohistory td,.lvc-muted{color:#646970}.lvc-muted{font-style:italic}.lvc-sum{margin:12px 0 4px}.lvc-clicked{margin:28px 0 8px}.lvc-clicks-history{max-width:640px}.lvc-clicks-history .lvc-target a{word-break:break-all}.lvc-num-col{text-align:right;font-variant-numeric:tabular-nums}';

	public function __construct(
		private HistoryRequest $request,
		private History $history,
		private ClickHistory $clicks,
		private Day $today
	) {}

	public function render(): void {
		$request = $this->request;
		$post    = $request->post;
		$start   = $this->history->start();
		$rows    = $this->buckets( $request->period, $start );
		$views   = $this->history->rows( $post->ID, $request->period );
		$counts  = reader()->breakdown( $post->ID );

		echo '<style>' . self::CSS . PeriodBar::CSS . '</style>';
		echo '<div class="wrap">';
		printf( '<p class="lvc-hist-head"><a class="lvc-back" href="%s">%s</a></p>', esc_url( $this->list_url() ), esc_html__( '‹ View counts', 'wp-lite-view-counter' ) );
		echo '<h1 class="wp-heading-inline">' . esc_html( '' === trim( $post->post_title ) ? __( '(no title)', 'wp-lite-view-counter' ) : $post->post_title ) . '</h1><hr class="wp-header-end">';
		$this->header( $post, $counts );
		$this->tabs();
		if ( $request->capped ) {
			echo '<div class="notice notice-info inline lvc-cap" role="status"><p>' . sprintf(
				/* translators: 1: the day limit, such as 366; 2: link to the Monthly tab */
				esc_html__( 'The Daily tab lists at most %1$s days, so this range was cut to the last %1$s days. For longer ranges use %2$s.', 'wp-lite-view-counter' ),
				esc_html( number_format_i18n( HistoryRequest::MAX_DAYS ) ),
				'<a href="' . esc_url( $this->tab_url( HistoryView::Monthly ) ) . '">' . esc_html__( 'Monthly', 'wp-lite-view-counter' ) . '</a>'
			) . '</p></div>';
		}
		$this->range_bar( $start );
		$sum = $this->table( $rows, $views, $start );
		$this->summary( $sum, $start, $counts );
		$this->clicked( $post->ID );
		echo '</div>';
	}

	/** @param array{initial_value: int, views: int, total: int} $counts */
	private function header( \WP_Post $post, array $counts ): void {
		$type = get_post_type_object( $post->post_type );
		$edit = get_edit_post_link( $post->ID );
		$meta = array();
		if ( null !== $edit ) {
			$meta[] = sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html__( 'Edit', 'wp-lite-view-counter' ) );
		}
		$meta[] = sprintf( '<a href="%s">%s</a>', esc_url( (string) get_permalink( $post ) ), esc_html__( 'View', 'wp-lite-view-counter' ) );

		echo '<p class="lvc-hist-meta">' . implode( ' | ', $meta ) . ' <span aria-hidden="true">·</span> ' . esc_html( null === $type ? $post->post_type : $type->labels->singular_name )
			. ' <span aria-hidden="true">·</span> ' . esc_html(
				/* translators: %s: the publish date */
				sprintf( __( 'Published %s', 'wp-lite-view-counter' ), mysql2date( get_option( 'date_format' ), $post->post_date ) )
			) . '</p>';
		printf(
			'<p class="lvc-hist-total"><strong>%s</strong> <span>%s</span> <span class="lvc-note">%s</span></p>',
			esc_html( number_format_i18n( $counts['total'] ) ),
			esc_html__( 'total views', 'wp-lite-view-counter' ),
			esc_html(
				/* translators: 1: imported views, 2: counted views */
				sprintf( __( '= %1$s imported + %2$s counted', 'wp-lite-view-counter' ), number_format_i18n( $counts['initial_value'] ), number_format_i18n( $counts['views'] ) )
			)
		);
	}

	private function tabs(): void {
		echo '<nav class="nav-tab-wrapper lvc-hist-tabs" aria-label="' . esc_attr__( 'History granularity', 'wp-lite-view-counter' ) . '">';
		foreach ( array(
			HistoryView::Daily->value   => __( 'Daily', 'wp-lite-view-counter' ),
			HistoryView::Monthly->value => __( 'Monthly', 'wp-lite-view-counter' ),
			HistoryView::Yearly->value  => __( 'Yearly', 'wp-lite-view-counter' ),
		) as $value => $label ) {
			$current = $this->request->view->value === $value;
			printf(
				'<a class="nav-tab%s" href="%s"%s>%s</a>',
				$current ? ' nav-tab-active' : '',
				esc_url( $this->tab_url( HistoryView::from( $value ) ) ),
				$current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	private function range_bar( ?Day $start ): void {
		$request = $this->request;
		$jump    = array(
			HistoryView::Daily->value   => __( 'This month', 'wp-lite-view-counter' ),
			HistoryView::Monthly->value => __( 'This year', 'wp-lite-view-counter' ),
			HistoryView::Yearly->value  => __( 'All years', 'wp-lite-view-counter' ),
		);
		$post    = $request->post;

		echo '<div class="lvc-period">';
		( new PeriodBar(
			$request->period,
			$this->today,
			$start,
			$this->link_args() + array( HistoryRequest::VIEW_PARAM => $request->view->value ),
			static fn ( Period $p ): array => $p->args(),
			function () use ( $start, $post ): int {
				$year = $this->today->year();
				$year = min( $year, (int) substr( $post->post_date, 0, 4 ) ?: $year );

				return null === $start ? $year : min( $year, $start->year() );
			},
			array(),
			HistoryRequest::default_period( $request->view, $this->today, static fn (): ?Day => $start ),
			$jump[ $request->view->value ],
			true
		) )->render();
		echo '</div>';
	}

	/**
	 * @return array<int, array{first: Day, last: Day}>
	 */
	private function buckets( Period $period, ?Day $start ): array {
		if ( null === $period->start || null === $period->end ) {
			return array();
		}
		$out   = array();
		$until = $period->counted_range( null, $this->today )->last;
		$step  = match ( $period->unit ) {
			Unit::Day   => '+1 day',
			Unit::Month => '+1 month',
			default     => '+1 year',
		};
		for ( $first = $period->start; null !== $first && ! $first->after( $until ); $first = Day::from_date( $first->date()->modify( $step ) ) ) {
			$last  = match ( $period->unit ) {
				Unit::Day   => $first,
				Unit::Month => $first->last_of_month(),
				default     => $first->last_of_year(),
			};
			$out[] = array( 'first' => $first, 'last' => $last );
		}

		return $out;
	}

	/**
	 * @param array<int, array{first: Day, last: Day}> $rows
	 * @param array<string, int>                                    $views
	 */
	private function table( array $rows, array $views, ?Day $start ): int {
		$unit  = $this->request->period->unit;
		$heads = array(
			Unit::Day->value   => __( 'Day', 'wp-lite-view-counter' ),
			Unit::Month->value => __( 'Month', 'wp-lite-view-counter' ),
			Unit::Year->value  => __( 'Year', 'wp-lite-view-counter' ),
		);
		if ( array() === $rows ) {
			echo '<p class="lvc-note">' . esc_html__( 'This range has not started yet.', 'wp-lite-view-counter' ) . '</p>';
			return 0;
		}
		$max = 0;
		foreach ( $rows as $row ) {
			$max = max( $max, $views[ $row['first']->sql() ] ?? 0 );
		}

		echo '<table class="widefat striped lvc-history"><thead><tr><th scope="col">' . esc_html( $heads[ $unit->value ] ) . '</th><th scope="col">' . esc_html__( 'Views', 'wp-lite-view-counter' ) . '</th></tr></thead><tbody>';
		$sum = 0;
		foreach ( $rows as $row ) {
			$empty = null === $start || $row['last']->before( $start );
			if ( $empty ) {
				printf( '<tr class="lvc-nohistory"><th scope="row">%s</th><td><span class="lvc-muted">%s</span></td></tr>', esc_html( $this->label( $row, null ) ), esc_html__( 'no history', 'wp-lite-view-counter' ) );
				continue;
			}
			$count = $views[ $row['first']->sql() ] ?? 0;
			$sum  += $count;
			$label_html = esc_html( $this->label( $row, $start ) );
			$link  = $this->row_url( $row );
			if ( null !== $link ) {
				$label_html = sprintf( '<a href="%s" title="%s">%s</a>', esc_url( $link[0] ), esc_attr( $link[1] ), $label_html );
			}
			printf(
				'<tr><th scope="row">%s</th><td><div class="lvc-bar"><span class="lvc-num">%s</span><span class="lvc-track" aria-hidden="true">%s</span></div></td></tr>',
				$label_html,
				esc_html( number_format_i18n( $count ) ),
				$count > 0 && $max > 0 ? sprintf( '<span style="width:%s%%"></span>', esc_attr( number_format( $count / $max * 100, 1, '.', '' ) ) ) : ''
			);
		}
		echo '</tbody></table>';

		return $sum;
	}

	/** @param array{first: Day, last: Day} $row */
	private function label( array $row, ?Day $start ): string {
		$text = match ( $this->request->period->unit ) {
			Unit::Day   => $row['first']->format( 'D j M Y' ),
			Unit::Month => $row['first']->format( 'F Y' ),
			default     => (string) $row['first']->year(),
		};
		if ( Unit::Day === $this->request->period->unit ) {
			return $text;
		}
		if ( null !== $start && $row['first']->before( $start ) && ! $start->after( $row['last'] ) ) {
			return $text . ' · ' . sprintf(
				/* translators: %s: a day such as "21 Dec" */
				__( 'from %s', 'wp-lite-view-counter' ),
				$start->format( 'j M' )
			);
		}
		if ( $row['last']->after( $this->today ) ) {
			return $text . ' · ' . __( 'so far', 'wp-lite-view-counter' );
		}

		return $text;
	}

	/**
	 * @param array{first: Day, last: Day} $row
	 * @return array{string, string}|null
	 */
	private function row_url( array $row ): ?array {
		switch ( $this->request->view ) {
			case HistoryView::Monthly:
				$period = Period::between( Unit::Day, $row['first'], $row['last'], $this->today );
				$view   = HistoryView::Daily;
				$word   = __( 'Daily', 'wp-lite-view-counter' );
				break;
			case HistoryView::Yearly:
				$period = Period::between( Unit::Month, $row['first'], $row['last'], $this->today );
				$view   = HistoryView::Monthly;
				$word   = __( 'Monthly', 'wp-lite-view-counter' );
				break;
			default:
				return null;
		}

		return array(
			AdminPage::url( $this->link_args() + array( HistoryRequest::VIEW_PARAM => $view->value ) + $period->args() ),
			$word . ', ' . $period->label(),
		);
	}

	/** The targets clicked from this post in the tab's range (I.history v1.2). */
	private function clicked( int $post_id ): void {
		$period = $this->request->period;
		$rows   = $this->clicks->rows( $post_id, $period );

		echo '<h2 class="lvc-clicked">' . esc_html__( 'Links and downloads clicked from this post', 'wp-lite-view-counter' ) . '</h2>';
		if ( array() === $rows ) {
			echo '<p class="lvc-note lvc-clicked-none">' . esc_html(
				/* translators: %s: the range, such as "Sep–Dec 2026" */
				sprintf( __( 'No clicks on links or downloads from this post in %s.', 'wp-lite-view-counter' ), $period->label() )
			) . '</p>';
			return;
		}

		echo '<table class="widefat striped lvc-clicks-history"><thead><tr><th scope="col">' . esc_html__( 'Target', 'wp-lite-view-counter' ) . '</th><th scope="col">' . esc_html__( 'Kind', 'wp-lite-view-counter' ) . '</th><th scope="col" class="lvc-num-col">' . esc_html(
			/* translators: %s: the range, such as "Sep–Dec 2026" */
			sprintf( __( 'Clicks in %s', 'wp-lite-view-counter' ), $period->label() )
		) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			printf(
				'<tr><td class="lvc-target">%s</td><td>%s</td><td class="lvc-num-col">%s</td></tr>',
				TargetLabel::html( $row['kind'], $row['url'], false ),
				esc_html( TargetLabel::kind_name( $row['kind'] ) ),
				esc_html( number_format_i18n( $row['clicks'] ) )
			);
		}
		echo '</tbody></table>';
	}

	/** @param array{initial_value: int, views: int, total: int} $counts */
	private function summary( int $sum, ?Day $start, array $counts ): void {
		$period = $this->request->period;
		$note   = '';
		if ( null !== $start ) {
			$range = $period->counted_range( $start, $this->today );
			if ( ! $range->is_empty() && ( $range->before_history || $range->so_far ) ) {
				$same = $range->first->year() === $range->last->year();
				$fmt  = static fn ( Day $d ): string => $d->format( $same ? 'j M' : 'j M Y' );
				$note = ' (' . $fmt( $range->first ) . ' – ' . $fmt( $range->last ) . ( $range->so_far ? ' ' . __( 'so far', 'wp-lite-view-counter' ) : '' ) . ')';
			}
		}
		echo '<p class="lvc-sum"><strong>' . esc_html(
			/* translators: 1: the range, such as "Sep–Dec 2026"; 2: number of views */
			sprintf( __( '%1$s: %2$s views', 'wp-lite-view-counter' ), $period->label(), number_format_i18n( $sum ) )
		) . '</strong>' . esc_html( $note ) . '</p>';

		$imported = number_format_i18n( $counts['initial_value'] );
		echo '<p class="lvc-note lvc-undated">' . esc_html(
			null === $start
				/* translators: 1: total views, 2: imported views, 3: counted views */
				? sprintf( __( 'History has not started yet. All %1$s views in the total have no dates: %2$s imported and %3$s counted.', 'wp-lite-view-counter' ), number_format_i18n( $counts['total'] ), $imported, number_format_i18n( $counts['views'] ) )
				/* translators: 1: imported views, 2: a date such as "1 Jan 2026" */
				: sprintf( __( '%1$s imported views have no dates, and neither do views counted before history began on %2$s. Both are in the total but not in this table.', 'wp-lite-view-counter' ), $imported, $start->format() )
		) . '</p>';
	}

	/** @return array<string, string> */
	private function link_args(): array {
		return array( 'page' => AdminPage::SLUG, HistoryRequest::POST_PARAM => (string) $this->request->post->ID )
			+ array_filter( array( ViewsRequest::BACK_PARAM => $this->request->back->back_param() ) );
	}

	private function tab_url( HistoryView $view ): string {
		return AdminPage::url( $this->link_args() + array( HistoryRequest::VIEW_PARAM => $view->value ) );
	}

	private function list_url(): string {
		return AdminPage::url( $this->request->back->back_args() );
	}
}
