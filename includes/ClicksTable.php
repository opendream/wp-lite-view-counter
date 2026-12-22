<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The list on Dashboard > Downloads & links. Loaded only by ClicksPage::render(), after core's
 * WP_List_Table is available.
 */
final class ClicksTable extends \WP_List_Table {

	public const PAGE_FORM = 'lvc-clicks-page-form';

	private ClicksRequest $request;

	private ClicksPage $page;

	private Day $today;

	private ?Day $history_start;

	public function __construct( ClicksRequest $request, ClicksPage $page, Day $today, ?Day $history_start ) {
		parent::__construct( array( 'singular' => 'lvc-target', 'plural' => 'lvc-targets', 'ajax' => false ) );
		$this->request       = $request;
		$this->page          = $page;
		$this->today         = $today;
		$this->history_start = $history_start;
	}

	public function prepare_items(): void {
		$total = $this->page->total( $this->request );
		$pages = max( 1, (int) ceil( $total / ClicksRequest::PER_PAGE ) );
		$this->set_pagination_args( array( 'total_items' => $total, 'per_page' => ClicksRequest::PER_PAGE ) );
		$this->items           = $this->page->rows( $this->request, min( $this->request->paged, $pages ) );
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'target' );
	}

	/** @return array<string, string> */
	public function get_columns(): array {
		$head = array(
			'target' => __( 'Target', 'wp-lite-view-counter' ),
			'kind'   => __( 'Kind', 'wp-lite-view-counter' ),
		);
		if ( $this->request->in_period() ) {
			return $head + array(
				/* translators: %s: the period, such as "Sep–Dec 2026" */
				'period' => sprintf( __( 'Clicks · %s', 'wp-lite-view-counter' ), $this->request->period->label() ),
				'clicks' => __( 'Total', 'wp-lite-view-counter' ),
			);
		}
		return $head + array( 'clicks' => __( 'Clicks', 'wp-lite-view-counter' ) );
	}

	/** @return array<string, array<int, mixed>> */
	protected function get_sortable_columns(): array {
		$columns = array( 'target' => array( 'url', false ) );
		if ( $this->request->in_period() ) {
			$columns['period'] = array( 'period', true, '', '', 'desc' );
		}
		$columns['clicks'] = array( 'clicks', true, '', '', 'desc' );

		return $columns;
	}

	/** @return array<string, string> */
	protected function get_views(): array {
		$counts = $this->page->counts( $this->request->period );
		$keep   = ViewsRequest::period_args( $this->request->period );
		$labels = array(
			'all'  => __( 'All', 'wp-lite-view-counter' ),
			'file' => __( 'Files', 'wp-lite-view-counter' ),
			'link' => __( 'Links', 'wp-lite-view-counter' ),
		);
		$views  = array();
		foreach ( $labels as $key => $label ) {
			$url           = ClicksPage::url( 'all' === $key ? $keep : array( ClicksRequest::KIND_PARAM => $key ) + $keep );
			$current       = ClicksRequest::kind_value( $this->request->kind ) === $key ? ' class="current" aria-current="page"' : '';
			$views[ $key ] = sprintf( '<a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( $url ), $current, esc_html( $label ), esc_html( number_format_i18n( $counts[ $key ] ) ) );
		}
		return $views;
	}

	/** @return array<string, string> */
	private function bar_args(): array {
		$args = array( 'page' => ClicksPage::SLUG );
		if ( ClickSort::Url === $this->request->sort ) {
			$args['orderby'] = $this->request->sort->value;
			$args['order']   = $this->request->order->value;
		}
		return $args + $this->request->filter_args();
	}

	public function period_bar(): void {
		$period = $this->request->period;
		$base   = $this->bar_args();
		$units  = array();
		foreach ( array(
			Unit::All->value   => __( 'All time', 'wp-lite-view-counter' ),
			Unit::Day->value   => __( 'Day', 'wp-lite-view-counter' ),
			Unit::Month->value => __( 'Month', 'wp-lite-view-counter' ),
			Unit::Year->value  => __( 'Year', 'wp-lite-view-counter' ),
		) as $value => $label ) {
			$args            = Unit::All->value === $value ? $base : $base + array( ViewsRequest::PERIOD_PARAM => $value );
			$units[ $label ] = array( ClicksPage::url( $args ), $period->unit->value === $value );
		}
		$jump = array(
			Unit::Day->value   => __( 'Today', 'wp-lite-view-counter' ),
			Unit::Month->value => __( 'This month', 'wp-lite-view-counter' ),
			Unit::Year->value  => __( 'This year', 'wp-lite-view-counter' ),
		);

		echo '<div class="lvc-period">';
		( new PeriodBar(
			$period,
			$this->today,
			$this->history_start,
			$base,
			ViewsRequest::period_args( ... ),
			fn (): int => null === $this->history_start ? $this->today->year() : min( $this->today->year(), $this->history_start->year() ),
			$units,
			$this->request->in_period() ? Period::current( $period->unit, $this->today ) : null,
			$jump[ $period->unit->value ] ?? '',
			false,
			ClicksPage::SLUG
		) )->render();
		if ( $this->request->in_period() ) {
			echo '<p class="lvc-note">' . esc_html(
				null === $this->history_start
					? __( 'No clicks have been counted yet.', 'wp-lite-view-counter' )
					/* translators: %s: a date such as "1 Jan 2026" */
					: sprintf( __( 'Per-period click counts start on %s.', 'wp-lite-view-counter' ), $this->history_start->format() )
			) . '</p>';
		}
		echo '</div>';
	}

	public function search_box_html(): void {
		printf(
			'<p class="search-box"><label class="screen-reader-text" for="lvc-search">%1$s</label><input type="search" id="lvc-search" name="s" value="%2$s"> <input type="submit" class="button" value="%1$s"></p>',
			esc_attr__( 'Search URLs', 'wp-lite-view-counter' ),
			esc_attr( $this->request->search )
		);
	}

	/** @param string $which */
	protected function display_tablenav( $which ): void {
		echo '<div class="tablenav ' . esc_attr( $which ) . '">';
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
		esc_html_e( 'No downloads or links match.', 'wp-lite-view-counter' );
	}

	/** @param object{kind: string, url: string, clicks: string, period_clicks: string} $item */
	protected function column_target( $item ): string {
		$url    = (string) $item->url;
		$parts  = wp_parse_url( $url );
		$is_file = ClickKind::File->value === (int) $item->kind;
		$path   = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
		if ( $is_file ) {
			$name = basename( rawurldecode( $path ) );
			$text = '' === $name ? $url : $name;
			$rel  = '';
		} else {
			$host = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
			$text = '' === $host ? $url : $host . $path;
			$rel  = ' target="_blank" rel="noopener noreferrer"';
		}

		return sprintf( '<strong><a class="row-title" href="%s" title="%s"%s>%s</a></strong>', esc_url( $url, array( 'http', 'https' ) ), esc_attr( $url ), $rel, esc_html( $text ) );
	}

	/** @param object{kind: string} $item */
	protected function column_kind( $item ): string {
		return esc_html( ClickKind::File->value === (int) $item->kind ? __( 'File', 'wp-lite-view-counter' ) : __( 'Link', 'wp-lite-view-counter' ) );
	}

	/** @param object{period_clicks: string} $item */
	protected function column_period( $item ): string {
		return esc_html( number_format_i18n( (int) $item->period_clicks ) );
	}

	/** @param object{clicks: string} $item */
	protected function column_clicks( $item ): string {
		return esc_html( number_format_i18n( (int) $item->clicks ) );
	}
}
