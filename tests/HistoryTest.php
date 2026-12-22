<?php
declare(strict_types=1);

use LVC\Day;
use LVC\History;
use LVC\HistoryPage;
use LVC\HistoryRequest;
use LVC\HistoryView;
use LVC\Period;
use LVC\Tally;
use LVC\Unit;
use LVC\ViewsRequest;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

final class HistoryTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private int $post = 0;

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->post = self::factory()->post->create( array( 'post_title' => 'Field notes', 'post_date' => '2025-03-14 00:00:00' ) );
		$this->days(
			$this->post,
			array(
				'2025-03-14' => 10,
				'2026-11-30' => 5,
				'2026-12-01' => 5,
				'2026-12-02' => 3,
				'2026-12-09' => 322,
				'2026-12-21' => 34,
			)
		);
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE `' . LVC\schema()->table() . '` SET initial_value = %d WHERE post_id = %d', 100, $this->post ) );
		$wpdb->query( 'COMMIT' );
	}

	public function tear_down(): void {
		$_GET = $_REQUEST = array();
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private static function today(): Day {
		return Day::from_sql( '2026-12-21' ) ?? throw new LogicException( 'bad day' );
	}

	/** @param array<string, int> $days */
	private function days( int $post_id, array $days ): void {
		global $wpdb;
		$tally = new Tally();
		foreach ( $days as $day => $views ) {
			$tally->add( $post_id, Day::from_sql( $day ), $views );
		}
		( new LVC\CountsWriter( $wpdb, LVC\schema() ) )->write( $tally );
	}

	private function request( array $get, ?Day $start = null, array $types = array( 'post' ) ): ?HistoryRequest {
		return HistoryRequest::parse( $get + array( 'lvc_post' => (string) $this->post ), $types, self::today(), static fn (): ?Day => $start );
	}

	private function history_start(): ?Day {
		return ( new History( $GLOBALS['wpdb'], LVC\schema() ) )->start();
	}

	private function page( array $get ): string {
		$request = $this->request( $get, $this->history_start() );
		$this->assertNotNull( $request );
		ob_start();
		( new HistoryPage( $request, new History( $GLOBALS['wpdb'], LVC\schema() ), new LVC\ClickHistory( $GLOBALS['wpdb'], LVC\schema() ), self::today() ) )->render();

		return (string) ob_get_clean();
	}

	private function admin_page( array $get, ?string $role = null ): string {
		if ( null !== $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		}
		set_current_screen( 'dashboard_page_lvc-views' );
		$_GET                   = $get;
		$_REQUEST               = $get;
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REQUEST_URI'] = '/wp-admin/index.php?page=lvc-views';
		ob_start();
		LVC\admin()->render();

		return (string) ob_get_clean();
	}

	/** @return array<int, array{string, string, string}> */
	private function rows( string $html ): array {
		preg_match( '#<table[^>]*lvc-history.*?</table>#s', $html, $table );
		preg_match_all( '#<tr([^>]*)>\s*<th scope="row">(.*?)</th>\s*<td>(.*?)</td>\s*</tr>#s', $table[0] ?? '', $m, PREG_SET_ORDER );

		return array_map( static fn ( array $r ): array => array( trim( html_entity_decode( strip_tags( $r[2] ) ) ), trim( strip_tags( $r[3] ) ), $r[1] ), $m );
	}

	/** @return string[] */
	private function hrefs( string $html, string $text ): array {
		preg_match_all( '#<a [^>]*href="([^"]*)"[^>]*>\s*' . preg_quote( $text, '#' ) . '#', $html, $m );

		return array_map( 'html_entity_decode', $m[1] );
	}

	/** @return array<string, mixed> */
	private function query_of( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );

		return $args;
	}

	private function save_queries(): void {
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$GLOBALS['wpdb']->queries = array();
	}

	public function test_each_tab_has_its_default_range(): void {
		$daily = $this->request( array() );
		$this->assertSame( HistoryView::Daily, $daily->view );
		$this->assertSame( array( Unit::Day, '2026-12-01', '2026-12-31' ), array( $daily->period->unit, $daily->period->start?->sql(), $daily->period->end?->sql() ) );

		$monthly = $this->request( array( 'lvc_view' => 'monthly' ) );
		$this->assertSame( array( Unit::Month, '2026-01-01', '2026-12-31' ), array( $monthly->period->unit, $monthly->period->start?->sql(), $monthly->period->end?->sql() ) );

		$start  = Day::from_sql( '2024-05-09' );
		$yearly = $this->request( array( 'lvc_view' => 'yearly' ), $start );
		$this->assertSame( array( Unit::Year, '2024-01-01', '2026-12-31' ), array( $yearly->period->unit, $yearly->period->start?->sql(), $yearly->period->end?->sql() ) );

		$none = $this->request( array( 'lvc_view' => 'yearly' ), null );
		$this->assertSame( array( '2026-01-01', '2026-12-31' ), array( $none->period->start?->sql(), $none->period->end?->sql() ), 'no history yet: the current year' );

		$this->assertSame( HistoryView::Daily, $this->request( array( 'lvc_view' => 'weekly' ) )->view, 'unknown tab is the default tab' );
		$this->assertSame( HistoryView::Daily, $this->request( array( 'lvc_view' => array( 'yearly' ) ) )->view );
	}

	public function test_given_bounds_use_the_period_rules(): void {
		$r = $this->request( array( 'lvc_view' => 'monthly', 'lvc_from' => '2026-09', 'lvc_to' => '2026-03' ) );
		$this->assertSame( array( '2026-03-01', '2026-09-30' ), array( $r->period->start?->sql(), $r->period->end?->sql() ), 'swapped' );

		$r = $this->request( array( 'lvc_view' => 'monthly', 'lvc_from' => '2026-09' ) );
		$this->assertSame( array( '2026-09-01', '2026-12-31' ), array( $r->period->start?->sql(), $r->period->end?->sql() ), 'missing bound = current month' );

		$r = $this->request( array( 'lvc_view' => 'daily', 'lvc_from' => 'nope', 'lvc_to' => '2026-02-31' ) );
		$this->assertSame( array( '2026-12-21', '2026-12-21' ), array( $r->period->start?->sql(), $r->period->end?->sql() ), 'invalid bounds = today' );
	}

	public function test_a_daily_range_over_366_days_is_cut_to_the_366_days_ending_at_to(): void {
		$r = $this->request( array( 'lvc_from' => '2025-01-01', 'lvc_to' => '2026-12-21' ) );
		$this->assertTrue( $r->capped );
		$this->assertSame( '2026-12-21', $r->period->end?->sql() );
		$this->assertSame( 365, (int) ( new DateTimeImmutable( (string) $r->period->start?->sql() ) )->diff( new DateTimeImmutable( '2026-12-21' ) )->days );

		$exact = $this->request( array( 'lvc_from' => '2025-12-21', 'lvc_to' => '2026-12-21' ) );
		$this->assertFalse( $exact->capped, '366 days is allowed' );
		$this->assertSame( '2025-12-21', $exact->period->start?->sql() );

		$this->assertFalse( $this->request( array( 'lvc_view' => 'monthly', 'lvc_from' => '2020-01', 'lvc_to' => '2026-12' ) )->capped, 'only the daily tab is capped' );
	}

	public function test_last_days_keeps_the_end_and_a_short_range_whole(): void {
		$p = Period::parse( Unit::Day, '2026-12-01', '2026-12-21', self::today() );
		$this->assertSame( '2026-12-15', $p->last_days( 7 )->start?->sql() );
		$this->assertSame( '2026-12-21', $p->last_days( 7 )->end?->sql() );
		$this->assertSame( '2026-12-01', $p->last_days( 366 )->start?->sql() );
	}

	public function test_a_bad_lvc_post_is_not_a_history_request(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );

		foreach ( array(
			'unpublished'      => (string) $draft,
			'uncounted type'   => (string) $page,
			'no such post'     => '99999999',
			'garbage'          => 'abc',
			'zero'             => '0',
			'negative'         => '-5',
			'trailing garbage' => $this->post . 'x',
			'array'            => array( (string) $this->post ),
			'empty'            => '',
		) as $name => $value ) {
			$this->assertNull( HistoryRequest::parse( array( 'lvc_post' => $value ), array( 'post' ), self::today(), static fn (): ?Day => null ), $name );
		}
		$this->assertNull( HistoryRequest::parse( array(), array( 'post' ), self::today(), static fn (): ?Day => null ), 'no lvc_post' );
		$this->assertNotNull( HistoryRequest::parse( array( 'lvc_post' => (string) $page ), array( 'post', 'page' ), self::today(), static fn (): ?Day => null ), 'a counted type works' );
	}

	public function test_a_bad_lvc_post_shows_the_list_and_runs_no_history_query(): void {
		global $wpdb;
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$days  = LVC\schema()->days_table();
		$months = LVC\schema()->months_table();

		foreach ( array( (string) $draft, 'abc' ) as $value ) {
			$this->save_queries();
			$html = $this->admin_page( array( 'lvc_post' => $value, 'lvc_view' => 'monthly' ) );

			$this->assertStringContainsString( 'wp-list-table', $html );
			$this->assertStringNotContainsString( 'lvc-history', $html );
			$on_history = array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => str_contains( $sql, $months ) || ( str_contains( $sql, $days ) && ! str_contains( $sql, 'MIN(' ) ) );
			$this->assertSame( array(), array_values( $on_history ), 'no history rows query' );
		}
	}

	public function test_a_user_without_the_capability_gets_no_page_and_no_query(): void {
		global $wpdb;
		$this->save_queries();
		$before = count( $wpdb->queries );
		$html   = $this->admin_page( array( 'lvc_post' => (string) $this->post ), 'author' );
		$mine   = array_slice( $wpdb->queries, $before );

		$this->assertSame( '', $html );
		$this->assertSame( array(), array_values( array_filter( array_column( $mine, 0 ), static fn ( string $sql ): bool => str_contains( $sql, 'lite_view_counts' ) ) ) );
	}

	public function test_rows_reads_one_map_per_unit_keyed_by_the_first_day_of_each_bucket(): void {
		global $wpdb;
		$history = new History( $wpdb, LVC\schema() );
		$today   = self::today();

		$this->assertSame(
			array( '2026-12-01' => 5, '2026-12-02' => 3, '2026-12-09' => 322, '2026-12-21' => 34 ),
			$history->rows( $this->post, Period::parse( Unit::Day, '2026-12-01', '2026-12-31', $today ) ),
			'missing days are absent'
		);
		$this->assertSame(
			array( '2026-11-01' => 5, '2026-12-01' => 364 ),
			$history->rows( $this->post, Period::parse( Unit::Month, '2026-09', '2026-12', $today ) )
		);
		$this->assertSame(
			array( '2025-01-01' => 10, '2026-01-01' => 369 ),
			$history->rows( $this->post, Period::parse( Unit::Year, '2024', '2026', $today ) )
		);
		$this->assertSame( array(), $history->rows( $this->post + 1, Period::parse( Unit::Year, '2024', '2026', $today ) ) );
		$this->assertSame( '2025-03-14', $history->start()?->sql() );
	}

	public function test_start_is_null_without_history(): void {
		global $wpdb;
		$this->empty_plugin_tables();
		$this->assertNull( ( new History( $wpdb, LVC\schema() ) )->start() );
	}

	public function test_the_cli_report_takes_the_history_start_from_history(): void {
		$this->assertSame( '2025-03-14', LVC\cli()->report()['history_start'] );
	}

	public function test_the_daily_tab_lists_every_day_of_the_range_with_zeros_and_a_sum(): void {
		$html = $this->page( array( 'lvc_from' => '2026-12-01', 'lvc_to' => '2026-12-10' ) );
		$rows = $this->rows( $html );

		$this->assertCount( 10, $rows );
		$this->assertSame( array( 'Tue 1 Dec 2026', '5' ), array( $rows[0][0], $rows[0][1] ) );
		$this->assertSame( array( 'Sat 5 Dec 2026', '0' ), array( $rows[4][0], $rows[4][1] ), 'zero is shown as 0' );
		$this->assertSame( '322', $rows[8][1] );
		$this->assertStringContainsString( 'width:100', $html, 'the largest day fills the bar' );
		$this->assertStringContainsString( '1–10 Dec 2026: 330 views', strip_tags( $html ) );
		$this->assertMatchesRegularExpression( '#<a [^>]*nav-tab-active[^>]*>Daily<#', $html );
	}

	public function test_the_default_daily_page_runs_to_today_and_never_lists_the_future(): void {
		$rows = $this->rows( $this->page( array() ) );

		$this->assertCount( 21, $rows );
		$this->assertSame( 'Mon 21 Dec 2026', $rows[20][0] );
		$this->assertSame( '34', $rows[20][1] );
	}

	public function test_the_monthly_tab_lists_months_and_marks_the_current_one_so_far(): void {
		$html = $this->page( array( 'lvc_view' => 'monthly' ) );
		$rows = $this->rows( $html );

		$this->assertCount( 12, $rows, 'January to December 2026' );
		$this->assertSame( array( 'January 2026', '0' ), array( $rows[0][0], $rows[0][1] ) );
		$this->assertSame( array( 'November 2026', '5' ), array( $rows[10][0], $rows[10][1] ) );
		$this->assertSame( array( 'December 2026 · so far', '364' ), array( $rows[11][0], $rows[11][1] ) );
		$this->assertStringContainsString( 'Jan–Dec 2026: 369 views', strip_tags( $html ) );
		$this->assertStringContainsString( '1 Jan – 21 Dec so far', strip_tags( $html ) );
		$this->assertMatchesRegularExpression( '#<a [^>]*nav-tab-active[^>]*>Monthly<#', $html );
	}

	public function test_the_yearly_tab_runs_from_the_history_start_year(): void {
		$html = $this->page( array( 'lvc_view' => 'yearly' ) );
		$rows = $this->rows( $html );

		$this->assertSame( array( array( '2025 · from 14 Mar', '10' ), array( '2026 · so far', '369' ) ), array_map( static fn ( array $r ): array => array( $r[0], $r[1] ), $rows ) );
		$this->assertStringContainsString( '2025–2026: 379 views', strip_tags( $html ) );
	}

	public function test_rows_before_history_are_greyed_and_not_counted(): void {
		$html = $this->page( array( 'lvc_view' => 'monthly', 'lvc_from' => '2025-01', 'lvc_to' => '2025-04' ) );
		$rows = $this->rows( $html );

		$this->assertSame( array( 'January 2025', 'no history' ), array( $rows[0][0], $rows[0][1] ) );
		$this->assertSame( array( 'February 2025', 'no history' ), array( $rows[1][0], $rows[1][1] ) );
		$this->assertStringContainsString( 'lvc-nohistory', $rows[0][2] );
		$this->assertSame( array( 'March 2025 · from 14 Mar', '10' ), array( $rows[2][0], $rows[2][1] ), 'the month that holds the start' );
		$this->assertSame( array( 'April 2025', '0' ), array( $rows[3][0], $rows[3][1] ) );
		$this->assertDoesNotMatchRegularExpression( '#lvc-nohistory[^>]*>\s*<th[^>]*>\s*<a#', $html, 'greyed rows have no link' );

		$daily = $this->rows( $this->page( array( 'lvc_from' => '2025-03-12', 'lvc_to' => '2025-03-15' ) ) );
		$this->assertSame( array( 'no history', 'no history', '10', '0' ), array_column( $daily, 1 ) );
		$this->assertStringContainsString( '12–15 Mar 2025: 10 views', strip_tags( $this->page( array( 'lvc_from' => '2025-03-12', 'lvc_to' => '2025-03-15' ) ) ) );
	}

	public function test_a_post_with_no_dated_views_shows_zero_rows_and_says_why(): void {
		$none = self::factory()->post->create( array( 'post_title' => 'Policy', 'post_date' => '2020-05-04 00:00:00' ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . LVC\schema()->table() . '` (post_id, initial_value) VALUES (%d, %d)', $none, 1204 ) );
		$wpdb->query( 'COMMIT' );

		$request = HistoryRequest::parse( array( 'lvc_post' => (string) $none, 'lvc_view' => 'monthly' ), array( 'post' ), self::today(), fn (): ?Day => $this->history_start() );
		ob_start();
		( new HistoryPage( $request, new History( $wpdb, LVC\schema() ), new LVC\ClickHistory( $wpdb, LVC\schema() ), self::today() ) )->render();
		$html = (string) ob_get_clean();

		$this->assertSame( array_fill( 0, 12, '0' ), array_column( $this->rows( $html ), 1 ) );
		$this->assertStringContainsString( 'Jan–Dec 2026: 0 views', strip_tags( $html ) );
		$this->assertStringContainsString( '1,204 imported', strip_tags( $html ) );
	}

	public function test_without_any_history_every_row_is_greyed(): void {
		$this->empty_plugin_tables();
		$html = $this->page( array( 'lvc_view' => 'monthly' ) );

		$this->assertSame( array_fill( 0, 12, 'no history' ), array_column( $this->rows( $html ), 1 ) );
		$this->assertStringContainsString( 'History has not started yet', strip_tags( $html ) );
	}

	public function test_the_cap_note_points_to_monthly(): void {
		$html = $this->page( array( 'lvc_from' => '2025-01-01', 'lvc_to' => '2026-12-21' ) );

		$this->assertCount( 366, $this->rows( $html ) );
		$this->assertMatchesRegularExpression( '#lvc-cap.*?366 days.*?href="[^"]*lvc_view=monthly#s', $html );
		$this->assertStringNotContainsString( 'lvc-cap', $this->page( array( 'lvc_from' => '2026-12-01', 'lvc_to' => '2026-12-21' ) ) );
	}

	public function test_the_header_names_the_post_and_splits_its_total(): void {
		$html = $this->page( array() );
		$text = strip_tags( $html );

		$this->assertStringContainsString( 'Field notes', $html );
		$this->assertStringContainsString( '479 total views', $text );
		$this->assertStringContainsString( '100 imported + 379 counted', $text );
		$this->assertStringContainsString( 'Post', $text );
		$this->assertStringContainsString( 'Published', $text );
		$this->assertMatchesRegularExpression( '#<a [^>]*href="[^"]*"[^>]*>Edit</a>#', $html );
		$this->assertMatchesRegularExpression( '#<a [^>]*href="[^"]*"[^>]*>View</a>#', $html );
	}

	public function test_the_undated_part_of_the_total_is_explained(): void {
		$text = strip_tags( $this->page( array( 'lvc_view' => 'monthly' ) ) );

		$this->assertStringContainsString( 'no dates', $text );
		$this->assertStringContainsString( '100 imported', $text );
		$this->assertStringContainsString( '14 Mar 2025', $text, 'history start' );
	}

	public function test_row_links_go_one_level_down_and_keep_lvc_back(): void {
		$back = http_build_query( array( 'lvc_period' => 'month', 'lvc_from' => '2026-09', 'lvc_to' => '2026-12', 'orderby' => 'title' ) );
		$html = $this->page( array( 'lvc_view' => 'monthly', 'lvc_back' => $back ) );

		$december = $this->query_of( $this->hrefs( $html, 'December 2026' )[0] );
		$this->assertSame( (string) $this->post, $december['lvc_post'] );
		$this->assertSame( 'daily', $december['lvc_view'] );
		$this->assertSame( '2026-12-01', $december['lvc_from'] );
		$this->assertSame( '2026-12-31', $december['lvc_to'], 'the whole month: rows stop at today, prev/next step by month' );
		$this->assertSame( 'lvc-views', $december['page'] );
		$back_args = $this->query_of( 'x?' . $december['lvc_back'] );
		$this->assertSame( array( 'lvc_period' => 'month', 'lvc_from' => '2026-09', 'lvc_to' => '2026-12', 'orderby' => 'title' ), $back_args );

		$march = $this->query_of( $this->hrefs( $this->page( array( 'lvc_view' => 'monthly', 'lvc_from' => '2026-02', 'lvc_to' => '2026-03' ) ), 'March 2026' )[0] );
		$this->assertSame( array( '2026-03-01', '2026-03-31' ), array( $march['lvc_from'], $march['lvc_to'] ), 'a past month ends on its last day' );

		$yearly = $this->query_of( $this->hrefs( $this->page( array( 'lvc_view' => 'yearly', 'lvc_back' => $back ) ), '2026' )[0] );
		$this->assertSame( array( 'monthly', '2026-01', '2026-12' ), array( $yearly['lvc_view'], $yearly['lvc_from'], $yearly['lvc_to'] ) );
		$this->assertSame( $back, $yearly['lvc_back'] );
	}

	public function test_tabs_range_form_and_steps_keep_lvc_back(): void {
		$back = http_build_query( array( 'lvc_has' => 'with', 's' => 'a b' ) );
		$html = $this->page( array( 'lvc_view' => 'monthly', 'lvc_from' => '2026-09', 'lvc_to' => '2026-12', 'lvc_back' => $back ) );

		foreach ( array( 'Daily' => 'daily', 'Monthly' => 'monthly', 'Yearly' => 'yearly' ) as $label => $view ) {
			$args = $this->query_of( $this->hrefs( $html, $label )[0] );
			$this->assertSame( $view, $args['lvc_view'] );
			$this->assertSame( $back, $args['lvc_back'], "{$label} tab" );
			$this->assertSame( (string) $this->post, $args['lvc_post'] );
			$this->assertArrayNotHasKey( 'lvc_from', $args, 'a tab opens on its own default range' );
		}
		$this->assertMatchesRegularExpression( '#<form method="get" class="lvc-range".*?name="lvc_back" value="' . preg_quote( esc_attr( $back ), '#' ) . '".*?</form>#s', $html );
		$this->assertMatchesRegularExpression( '#<form method="get" class="lvc-range".*?name="lvc_view" value="monthly".*?</form>#s', $html );
		$this->assertMatchesRegularExpression( '#<form method="get" class="lvc-range".*?name="lvc_post" value="' . $this->post . '".*?</form>#s', $html );
		$this->assertMatchesRegularExpression( '#<select id="lvc-lvc_from" name="lvc_from">.*?<option value="2026-09" selected=.selected.>September 2026</option>#s', $html );
		preg_match( '#<a [^>]*href="([^"]*)"[^>]*aria-label="Previous#', $html, $step );
		$previous = $this->query_of( html_entity_decode( $step[1] ) );
		$this->assertSame( array( '2026-05', '2026-08', 'monthly', $back ), array( $previous['lvc_from'], $previous['lvc_to'], $previous['lvc_view'], $previous['lvc_back'] ) );
	}

	public function test_the_default_daily_range_steps_by_whole_months(): void {
		$daily = $this->request( array() )->period;
		$this->assertSame( '1–30 Nov 2026', $daily->shift( -1 )->label(), 'board: Previous month 1–30 Nov' );
		$this->assertSame( '1–31 Jan 2027', $daily->shift( 1 )->label() );
	}

	public function test_the_daily_range_uses_date_inputs_and_the_jump_is_the_default_range(): void {
		$html = $this->page( array( 'lvc_from' => '2026-11-01', 'lvc_to' => '2026-11-15' ) );

		$this->assertMatchesRegularExpression( '#<input id="lvc-lvc_from" type="date"[^>]*name="lvc_from" value="2026-11-01"#', $html );
		$jump = $this->query_of( $this->hrefs( $html, 'This month' )[0] );
		$this->assertSame( array( '2026-12-01', '2026-12-31' ), array( $jump['lvc_from'], $jump['lvc_to'] ) );
	}

	public function test_back_restores_the_exact_list_state(): void {
		$list = array( 'lvc_period' => 'month', 'lvc_from' => '2026-09', 'lvc_to' => '2026-12', 'lvc_has' => 'with', 'orderby' => 'title', 'order' => 'desc', 's' => 'Field', 'lvc_type' => 'post' );
		$html = $this->admin_page( $list );
		$link = $this->hrefs( $html, 'History' );
		$this->assertNotEmpty( $link );
		$open = $this->query_of( $link[0] );
		$this->assertSame( 'monthly', $open['lvc_view'], 'the list period picks the tab' );
		$this->assertSame( array( '2026-09', '2026-12' ), array( $open['lvc_from'], $open['lvc_to'] ) );

		$page = $this->admin_page( $open );
		$this->assertStringContainsString( 'lvc-history', $page );
		$tab  = $this->query_of( $this->hrefs( $page, 'Yearly' )[0] );
		$back = $this->hrefs( $this->admin_page( $tab ), '‹ View counts' );
		$this->assertCount( 1, $back );
		$url = $this->query_of( $back[0] );

		$today = self::today();
		$types = array( 'post' );
		$this->assertEquals(
			ViewsRequest::parse( $list, $types, $today ),
			ViewsRequest::parse( $url, $types, $today ),
			'the list after two history clicks equals the list that was left'
		);
		$this->assertSame( 'lvc-views', $url['page'] );
		$this->assertArrayNotHasKey( 'lvc_post', $url );
	}

	public function test_back_args_round_trip_sort_and_page(): void {
		$types = array( 'post' );
		foreach ( array(
			array(),
			array( 'paged' => '3' ),
			array( 'orderby' => 'date', 'order' => 'asc', 'paged' => '2', 'cat' => '4', 'm' => '202601' ),
			array( 'lvc_period' => 'day', 'lvc_from' => '2026-12-01', 'lvc_to' => '2026-12-15', 'orderby' => 'total', 'order' => 'asc' ),
			array( 'lvc_period' => 'year', 'lvc_from' => '2024', 'lvc_to' => '2026', 'lvc_has' => 'none', 's' => 'a&b=c' ),
		) as $list ) {
			$request = ViewsRequest::parse( $list, $types, self::today() );
			$args    = $request->back_args();
			$this->assertEquals( $request, ViewsRequest::parse( $this->query_of( 'x?' . http_build_query( $args ) ), $types, self::today() ), http_build_query( $list ) );
		}
		$this->assertSame( array(), ViewsRequest::parse( array(), $types, self::today() )->back_args(), 'defaults add nothing' );
	}

	public function test_a_backslash_in_the_search_survives_the_round_trip(): void {
		$types   = array( 'post' );
		$list = ViewsRequest::parse( array( 's' => wp_slash( 'a\\b' ) ), $types, self::today() );
		$this->assertSame( 'a\\b', $list->search );

		$request = $this->request( array( 'lvc_back' => http_build_query( $list->back_args() ) ) );
		$this->assertSame( 'a\\b', $request?->back->search );
	}

	public function test_admin_urls_carry_the_page_and_encode_every_value(): void {
		$query = $this->query_of( LVC\AdminPage::url( array( 's' => 'a&b=c d', 'lvc_back' => 'x=1&y=2' ) ) );

		$this->assertSame( array( 'page' => 'lvc-views', 's' => 'a&b=c d', 'lvc_back' => 'x=1&y=2' ), $query );
		$this->assertSame( array( 'lvc_from' => '2026-09', 'lvc_to' => '2026-12' ), Period::parse( Unit::Month, '2026-09', '2026-12', self::today() )->args() );
		$this->assertSame( array(), Period::all()->args() );
	}

	public function test_from_back_defaults_anything_missing_or_too_long(): void {
		$types   = array( 'post' );
		$default = ViewsRequest::parse( array(), $types, self::today() );

		$this->assertEquals( $default, ViewsRequest::from_back( null, $types, self::today() ) );
		$this->assertEquals( $default, ViewsRequest::from_back( 'lvc_has=with&' . str_repeat( 'a', 1000 ), $types, self::today() ) );
		$this->assertSame( 'lvc_has=with', ViewsRequest::from_back( 'lvc_has=with', $types, self::today() )->back_param() );
	}

	public function test_garbage_lvc_back_gives_list_defaults_and_is_never_echoed(): void {
		$garbage = array(
			'lvc_period=zzz&orderby=evil_col&paged=-1&lvc_has=<script>alert(1)</script>',
			'"><script>alert(2)</script>',
			str_repeat( 'a=b&', 5000 ),
			'lvc_period[]=day&s[]=x',
		);
		foreach ( $garbage as $value ) {
			$request = $this->request( array( 'lvc_back' => $value ) );
			$this->assertNotNull( $request );
			$html = $this->page( array( 'lvc_back' => $value ) );

			$this->assertStringNotContainsString( '<script>alert', $html );
			$this->assertStringNotContainsString( 'evil_col', $html );
			$back = $this->hrefs( $html, '‹ View counts' );
			$this->assertSame( array( 'page' => 'lvc-views' ), $this->query_of( $back[0] ), 'list defaults' );
		}
		$array = $this->request( array( 'lvc_back' => array( 'lvc_has' => 'with' ) ) );
		$this->assertSame( array(), $array->back->back_args() );
		$this->assertSame( array(), $this->request( array() )->back->back_args() );

		$partly = $this->request( array( 'lvc_back' => 'lvc_has=with&orderby=evil' ) );
		$this->assertSame( array( 'lvc_has' => 'with' ), $partly->back->back_args(), 'valid parts survive, the rest is defaulted' );
		$this->assertSame( 'lvc_has=with', $partly->back->back_param() );
	}

	public function test_a_page_load_reads_history_with_at_most_two_selects_and_writes_nothing(): void {
		global $wpdb;
		$days   = LVC\schema()->days_table();
		$months = LVC\schema()->months_table();

		foreach ( array(
			'daily'   => array( 'lvc_view' => 'daily', 'lvc_from' => '2026-12-01', 'lvc_to' => '2026-12-21' ),
			'monthly' => array( 'lvc_view' => 'monthly', 'lvc_from' => '2025-01', 'lvc_to' => '2026-12' ),
			'yearly'  => array( 'lvc_view' => 'yearly', 'lvc_from' => '2020', 'lvc_to' => '2026' ),
			'capped'  => array( 'lvc_view' => 'daily', 'lvc_from' => '2024-01-01', 'lvc_to' => '2026-12-21' ),
		) as $tab => $get ) {
			$this->save_queries();
			$html = $this->admin_page( array( 'lvc_post' => (string) $this->post ) + $get );
			$sql  = array_column( $wpdb->queries, 0 );

			$this->assertStringContainsString( 'lvc-history', $html, $tab );
			$on_history = array_values( array_filter( $sql, static fn ( string $q ): bool => str_contains( $q, "`{$days}`" ) || str_contains( $q, "`{$months}`" ) ) );
			$this->assertCount( 2, $on_history, "{$tab}: rows and history start only" );
			$this->assertCount( 1, array_filter( $on_history, static fn ( string $q ): bool => str_contains( $q, 'MIN(' ) ), "{$tab}: one MIN(day)" );
			$rows = array_values( array_filter( $on_history, static fn ( string $q ): bool => ! str_contains( $q, 'MIN(' ) ) )[0];
			$this->assertMatchesRegularExpression( '/^\s*SELECT\b/i', $rows );
			$this->assertMatchesRegularExpression( '/post_id\s*=\s*' . $this->post . '\b/', $rows, 'primary key prefix' );
			$this->assertStringContainsString( 'daily' === $tab || 'capped' === $tab ? "`{$days}`" : "`{$months}`", $rows );
			$this->assertSame( array(), array_values( array_filter( $sql, static fn ( string $q ): bool => 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $q ) ) ), "{$tab}: no writes" );
		}
	}
}
