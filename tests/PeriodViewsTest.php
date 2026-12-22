<?php
declare(strict_types=1);

use LVC\Day;
use LVC\Has;
use LVC\Period;
use LVC\Sort;
use LVC\Unit;
use LVC\ViewsRequest;

/** T21: the View counts list in period mode (I.admin, V24, V29, C23). */
final class PeriodViewsTest extends WP_UnitTestCase {

	private static function today(): Day {
		return Day::from_sql( '2026-12-21' ) ?? throw new LogicException( 'bad day' );
	}

	/** Rows for `_days` and the matching `_months`, as the writer would leave them. @param array<string, int> $days */
	private function history( int $post_id, array $days ): void {
		global $wpdb;
		$schema = LVC\schema();
		foreach ( $days as $day => $views ) {
			$month = substr( $day, 0, 7 ) . '-01';
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->days_table()}` (post_id, `day`, views) VALUES (%d, %s, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views)", $post_id, $day, $views ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->months_table()}` (post_id, `month`, views) VALUES (%d, %s, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views)", $post_id, $month, $views ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->table()}` (post_id, views) VALUES (%d, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views)", $post_id, $views ) );
		}
	}

	private function request( array $get ): ViewsRequest {
		return ViewsRequest::parse( $get, array( 'post' ), self::today() );
	}

	/** @return array<string, string> title → period views as the list shows them */
	private function list_views( array $get ): array {
		$query = LVC\admin()->list_query( $this->request( $get ), array( 'post' ) );
		$out   = array();
		foreach ( $query->posts as $post ) {
			$out[ $post->post_title ] = (string) $post->lvc_period_views;
		}
		return $out;
	}

	/** @return string[] */
	private function titles( array $get ): array {
		return array_keys( $this->list_views( $get ) );
	}

	private function post( string $title, string $date = '2026-01-05 00:00:00' ): int {
		return self::factory()->post->create( array( 'post_title' => $title, 'post_date' => $date ) );
	}

	/** Views of one post by the period query, and by summing the day rows. @return array{string, string} */
	private function both_ways( int $post_id, Period $period ): array {
		global $wpdb;
		$sql   = ( new LVC\PeriodViews( LVC\schema() ) )->sql( $period );
		$days  = LVC\schema()->days_table();
		$brute = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(views), 0) FROM `{$days}` WHERE post_id = %d AND `day` BETWEEN %s AND %s", $post_id, $period->start?->sql(), $period->end?->sql() ) );

		return array( (string) ( $wpdb->get_var( "SELECT v FROM ({$sql}) x WHERE post_id = {$post_id}" ) ?? 0 ), (string) $brute );
	}

	public function test_day_range_across_a_month_edge_sums_the_day_rows(): void {
		$a = $this->post( 'A' );
		$this->history( $a, array( '2026-10-19' => 100, '2026-10-20' => 1, '2026-10-31' => 2, '2026-11-01' => 3, '2026-11-15' => 4, '2026-11-30' => 5, '2026-12-01' => 6, '2026-12-10' => 7, '2026-12-11' => 200 ) );

		foreach ( array(
			'within a month'                => array( '2026-11-10', '2026-11-20' ),
			'a whole month'                 => array( '2026-11-01', '2026-11-30' ),
			'across one edge'               => array( '2026-11-30', '2026-12-10' ),
			'head and tail, no whole month' => array( '2026-11-15', '2026-12-10' ),
			'head, whole month, tail'       => array( '2026-10-20', '2026-12-10' ),
			'starts on the first'           => array( '2026-11-01', '2026-12-10' ),
			'ends on the last'              => array( '2026-10-20', '2026-11-30' ),
			'only whole months'             => array( '2026-10-01', '2026-12-31' ),
			'one day'                       => array( '2026-10-31', '2026-10-31' ),
		) as $name => [ $from, $to ] ) {
			[ $got, $expected ] = $this->both_ways( $a, Period::parse( Unit::Day, $from, $to, self::today() ) );
			$this->assertSame( $expected, $got, $name );
		}
		$this->assertSame( array( '28', '28' ), $this->both_ways( $a, Period::parse( Unit::Day, '2026-10-20', '2026-12-10', self::today() ) ) );
	}

	public function test_month_and_year_units_sum_months(): void {
		$a = $this->post( 'A' );
		$this->history( $a, array( '2025-12-31' => 1, '2026-01-01' => 10, '2026-09-15' => 20, '2026-12-31' => 40, '2027-01-01' => 1000 ) );

		$this->assertSame( array( '70', '70' ), $this->both_ways( $a, Period::parse( Unit::Month, '2026-01', '2026-12', self::today() ) ) );
		$this->assertSame( array( '70', '70' ), $this->both_ways( $a, Period::parse( Unit::Year, '2026', '2026', self::today() ) ) );
		$this->assertSame( array( '20', '20' ), $this->both_ways( $a, Period::parse( Unit::Month, '2026-09', '2026-09', self::today() ) ) );
	}

	public function test_month_and_year_pages_never_read_the_days_table(): void {
		global $wpdb;
		$a = $this->post( 'A' );
		$this->history( $a, array( '2026-11-30' => 5, '2026-12-01' => 6 ) );
		$days = LVC\schema()->days_table();

		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		foreach ( array(
			array( 'lvc_period' => 'month', 'lvc_from' => '2026-11', 'lvc_to' => '2026-12' ),
			array( 'lvc_period' => 'year', 'lvc_from' => '2026', 'lvc_to' => '2026' ),
			array( 'lvc_period' => 'day', 'lvc_from' => '2026-11-01', 'lvc_to' => '2026-12-31' ),
		) as $get ) {
			$wpdb->queries = array();
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$_GET = $get;
			ob_start();
			LVC\admin()->render();
			$html = (string) ob_get_clean();
			$_GET = array();

			$this->assertStringContainsString( '11', $html );
			$on_days = array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => str_contains( $sql, "`{$days}`" ) && ! str_contains( $sql, 'MIN(' ) );
			$this->assertSame( array(), array_values( $on_days ), $get['lvc_period'] . ' page reads whole months only' );
		}
	}

	public function test_a_day_page_reads_days_for_the_edges_only(): void {
		global $wpdb;
		$this->post( 'A' );
		$days = LVC\schema()->days_table();
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$wpdb->queries = array();
		$this->list_views( array( 'lvc_period' => 'day', 'lvc_from' => '2026-10-20', 'lvc_to' => '2026-12-10' ) );

		$on_days = array_values( array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => str_contains( $sql, "`{$days}`" ) ) );
		$this->assertCount( 1, $on_days );
		$this->assertSame( 2, substr_count( $on_days[0], "`{$days}`" ), 'head and tail pieces' );
		$this->assertStringContainsString( "BETWEEN '2026-10-20' AND '2026-10-31'", $on_days[0] );
		$this->assertStringContainsString( "BETWEEN '2026-12-01' AND '2026-12-10'", $on_days[0] );
		$this->assertStringContainsString( "BETWEEN '2026-11-01' AND '2026-11-01'", $on_days[0] );
	}

	/** @return array<string, int> */
	private function fixture(): array {
		$ids = array(
			'Alpha' => $this->post( 'Alpha', '2026-01-10 00:00:00' ),
			'Bravo' => $this->post( 'Bravo', '2026-02-10 00:00:00' ),
			'Cedar' => $this->post( 'Cedar', '2026-03-10 00:00:00' ),
			'Delta' => $this->post( 'Delta', '2026-04-10 00:00:00' ),
			'Echo'  => $this->post( 'Echo', '2026-05-10 00:00:00' ),
		);
		$this->history( $ids['Alpha'], array( '2026-12-01' => 5, '2026-11-20' => 70 ) );
		$this->history( $ids['Bravo'], array( '2026-12-02' => 9 ) );
		$this->history( $ids['Cedar'], array( '2026-12-03' => 9 ) );
		$this->history( $ids['Delta'], array( '2026-10-01' => 50 ) );

		return $ids;
	}

	private const DEC = array( 'lvc_period' => 'month', 'lvc_from' => '2026-12', 'lvc_to' => '2026-12' );

	public function test_period_sort_is_by_period_views_with_the_date_then_id_tie_break(): void {
		$ids = $this->fixture();

		$this->assertSame( array( 'Cedar' => '9', 'Bravo' => '9', 'Alpha' => '5', 'Echo' => '', 'Delta' => '' ), $this->list_views( self::DEC ), 'default sort; Cedar is newer than Bravo' );
		$this->assertSame( array( 'Cedar', 'Bravo', 'Alpha', 'Echo', 'Delta' ), $this->titles( self::DEC + array( 'orderby' => 'period', 'order' => 'desc' ) ) );
		$this->assertSame( array( 'Echo', 'Delta', 'Alpha', 'Cedar', 'Bravo' ), $this->titles( self::DEC + array( 'orderby' => 'period', 'order' => 'asc' ) ), 'ties keep post_date DESC; zero views sort as 0' );

		// Same date: the larger ID first.
		$twin_a = $this->post( 'TwinA', '2026-06-01 00:00:00' );
		$twin_b = $this->post( 'TwinB', '2026-06-01 00:00:00' );
		$this->history( $twin_a, array( '2026-12-05' => 1 ) );
		$this->history( $twin_b, array( '2026-12-05' => 1 ) );
		$this->assertGreaterThan( $twin_a, $twin_b );
		$this->assertSame( array( 'TwinB', 'TwinA' ), array_slice( $this->titles( self::DEC + array( 'orderby' => 'period', 'order' => 'asc' ) ), 2, 2 ), 'equal date, ID DESC' );
		$this->assertSame( array( 'TwinB', 'TwinA' ), array_slice( $this->titles( self::DEC ), 3, 2 ) );
		unset( $ids );
	}

	public function test_the_other_sorts_still_work_in_period_mode_and_the_total_sort_is_lifetime(): void {
		$this->fixture();

		$this->assertSame( array( 'Alpha', 'Bravo', 'Cedar', 'Delta', 'Echo' ), $this->titles( self::DEC + array( 'orderby' => 'title' ) ) );
		$this->assertSame( array( 'Echo', 'Delta', 'Cedar', 'Bravo', 'Alpha' ), $this->titles( self::DEC + array( 'orderby' => 'date' ) ) );
		$this->assertSame( array( 'Alpha', 'Delta', 'Cedar', 'Bravo', 'Echo' ), $this->titles( self::DEC + array( 'orderby' => 'total' ) ), 'lifetime: 75, 50, 9, 9, 0' );
	}

	public function test_orderby_period_without_a_period_is_the_default_sort(): void {
		$all = $this->request( array( 'orderby' => 'period' ) );
		$this->assertSame( Sort::Total, $all->sort );
		$this->assertSame( Sort::Total, $this->request( array( 'orderby' => 'period', 'lvc_period' => 'all' ) )->sort );
		$this->assertSame( Sort::Total, $this->request( array( 'orderby' => 'period', 'lvc_period' => 'weekly' ) )->sort, 'unknown unit is All' );

		$this->assertSame( Sort::Period, $this->request( self::DEC )->sort, 'default when a period is set' );
		$this->assertSame( Sort::Total, $this->request( self::DEC + array( 'orderby' => 'total' ) )->sort );
		$this->assertSame( Sort::Period, $this->request( self::DEC + array( 'orderby' => 'junk' ) )->sort );
		$this->assertSame( Sort::Period, $this->request( self::DEC + array( 'orderby' => array( 'period' ) ) )->sort, 'an array is garbage' );
	}

	public function test_has_with_and_none_follow_the_range(): void {
		$this->fixture();

		$this->assertSame( array( 'Cedar', 'Bravo', 'Alpha' ), $this->titles( self::DEC + array( 'lvc_has' => 'with' ) ) );
		$this->assertSame( array( 'Echo', 'Delta' ), $this->titles( self::DEC + array( 'lvc_has' => 'none' ) ), 'Delta has views, but in October' );
		$this->assertSame( array( 'Delta' ), $this->titles( array( 'lvc_period' => 'month', 'lvc_from' => '2026-10', 'lvc_to' => '2026-10', 'lvc_has' => 'with' ) ) );

		$this->assertSame( array( 'all' => 5, 'with' => 3, 'none' => 2 ), LVC\admin()->counts( array( 'post' ), $this->request( self::DEC )->period ) );
		$this->assertSame( array( 'all' => 5, 'with' => 4, 'none' => 1 ), LVC\admin()->counts( array( 'post' ), $this->request( array( 'lvc_period' => 'year', 'lvc_from' => '2026', 'lvc_to' => '2026' ) )->period ) );
		$this->assertSame( array( 'all' => 5, 'with' => 0, 'none' => 5 ), LVC\admin()->counts( array( 'post' ), $this->request( array( 'lvc_period' => 'year', 'lvc_from' => '2025', 'lvc_to' => '2025' ) )->period ) );
	}

	public function test_has_filter_combines_with_the_other_filters_and_paging(): void {
		$this->fixture();
		$query = LVC\admin()->list_query( $this->request( self::DEC + array( 'lvc_has' => 'with', 's' => 'a' ) ), array( 'post' ) );

		$this->assertSame( array( 'Cedar', 'Bravo', 'Alpha' ), array_map( static fn ( WP_Post $p ) => $p->post_title, $query->posts ) );
		$this->assertSame( 3, $query->found_posts );
		$this->assertSame( array( 'Echo' ), $this->titles( self::DEC + array( 'lvc_has' => 'none', 'm' => '202605' ) ) );
	}

	public function test_the_period_column_comes_from_the_row_not_a_query_per_post(): void {
		global $wpdb;
		$this->fixture();
		$days = LVC\schema()->days_table();
		$this->assertSame( array( 'Cedar' => '9', 'Bravo' => '9', 'Alpha' => '5', 'Echo' => '', 'Delta' => '' ), $this->list_views( self::DEC ), 'null for a post without views in range' );

		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'dashboard_page_lvc-views' );
		$_GET                   = self::DEC;
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REQUEST_URI'] = '/wp-admin/index.php?page=lvc-views';
		$wpdb->queries          = array();
		ob_start();
		LVC\admin()->render();
		$html = (string) ob_get_clean();
		$_GET = array();

		$this->assertMatchesRegularExpression( '#<th[^>]*column-period[^>]*>.*Views · Dec 2026#s', $html );
		$this->assertDoesNotMatchRegularExpression( '#<th[^>]*column-(imported|counted)#', $html );
		$this->assertMatchesRegularExpression( '#Cedar.*?column-period[^>]*>9<.*?Bravo.*?column-period[^>]*>9<.*?Alpha.*?column-period[^>]*>5<.*?Echo.*?column-period[^>]*>0<#s', $html );
		$this->assertMatchesRegularExpression( '#With views in Dec 2026 <span class="count">\(3\)</span>#', $html );
		$this->assertMatchesRegularExpression( '#No views in Dec 2026 <span class="count">\(2\)</span>#', $html );
		$on_history = array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => ( str_contains( $sql, "`{$days}`" ) || str_contains( $sql, LVC\schema()->months_table() ) ) && ! str_contains( $sql, 'MIN(' ) );
		$this->assertCount( 2, $on_history, 'the list and the view-link counts: two derived scans, none per row' );
	}

	public function test_a_period_page_load_writes_nothing(): void {
		global $wpdb;
		$this->fixture();
		$write = '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i';
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}

		foreach ( array(
			self::DEC,
			array( 'lvc_period' => 'day', 'lvc_from' => '2026-11-15', 'lvc_to' => '2026-12-10', 'lvc_has' => 'none', 'orderby' => 'period', 'order' => 'asc' ),
			array( 'lvc_period' => 'year', 'lvc_from' => 'x', 'lvc_to' => '2026; DROP TABLE x', 's' => 'a' ),
		) as $get ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			set_current_screen( 'dashboard_page_lvc-views' );
			$_GET                   = $get;
			$_SERVER['HTTP_HOST']   = 'example.org';
			$_SERVER['REQUEST_URI'] = '/wp-admin/index.php?page=lvc-views';
			$wpdb->queries          = array();
			ob_start();
			LVC\admin()->render();
			$html = (string) ob_get_clean();
			$_GET = array();

			$this->assertStringContainsString( 'Views · ', $html );
			$this->assertNotEmpty( $wpdb->queries );
			$writes = array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => 1 === preg_match( $write, $sql ) );
			$this->assertSame( array(), array_values( $writes ), wp_json_encode( $get ) );
			$this->assertStringNotContainsString( 'DROP TABLE', implode( ' ', array_column( $wpdb->queries, 0 ) ) );
		}
	}

	public function test_all_time_keeps_todays_columns_and_lifetime_has_filter(): void {
		$this->fixture();
		$html = $this->render( array() );

		$this->assertMatchesRegularExpression( '#column-imported#', $html );
		$this->assertDoesNotMatchRegularExpression( '#<th[^>]*column-period#', $html );
		$this->assertStringNotContainsString( 'class="lvc-range"', $html, 'no From/To for All time' );
	}

	/** @param array<string, string> $get */
	private function render( array $get ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'dashboard_page_lvc-views' );
		$_GET                   = $get;
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REQUEST_URI'] = '/wp-admin/index.php?page=lvc-views';
		ob_start();
		LVC\admin()->render();
		$html = (string) ob_get_clean();
		$_GET = array();

		return $html;
	}

	public function test_the_bar_links_keep_filters_and_shift_the_range(): void {
		$this->fixture();
		$html = $this->render( array( 'lvc_period' => 'day', 'lvc_from' => '2026-12-01', 'lvc_to' => '2026-12-15', 'lvc_type' => 'post', 's' => 'a', 'paged' => '2' ) );

		$this->assertStringContainsString( 'aria-label="Previous: 16–30 Nov 2026"', $html );
		$this->assertStringContainsString( 'aria-label="Next: 16–30 Dec 2026"', $html );
		$this->assertMatchesRegularExpression( '#href="[^"]*lvc_from=2026-11-16[^"]*lvc_to=2026-11-30[^"]*"[^>]*aria-label="Previous#', $html );
		$this->assertDoesNotMatchRegularExpression( '#href="[^"]*paged=[^"]*"[^>]*aria-label="(Previous|Next)#', $html, 'prev and next return to page 1' );
		$today = LVC\Day::today()->sql();
		$this->assertMatchesRegularExpression( "#href=\"[^\"]*lvc_from={$today}[^\"]*lvc_to={$today}[^\"]*\"[^>]*>Today<#", $html );
		$this->assertMatchesRegularExpression( '#href="[^"]*lvc_period=month[^"]*"[^>]*>Month<#', $html );
		$this->assertMatchesRegularExpression( '#<input[^>]*name="lvc_from"[^>]*value="2026-12-01"#', $html );
		$this->assertMatchesRegularExpression( '#<input id="lvc-lvc_from" type="date"#', $html );
		$this->assertMatchesRegularExpression( '#<input type="hidden" name="s" value="a">#', $html, 'the range form keeps the search' );
	}

	public function test_next_is_disabled_past_today_and_previous_before_history(): void {
		$a       = $this->post( 'A' );
		$now     = Period::current( Unit::Month, LVC\Day::today() );
		$get     = array( 'lvc_period' => 'month', 'lvc_from' => (string) $now->from_param(), 'lvc_to' => (string) $now->to_param() );
		$next    = $now->shift( 1 )->label();
		$earlier = $now->shift( -1 )->label();

		$html = $this->render( $get );
		$this->assertMatchesRegularExpression( '#<span class="button disabled"[^>]*aria-label="Next: ' . preg_quote( $next, '#' ) . '"#', $html );
		$this->assertMatchesRegularExpression( '#<span class="button disabled"[^>]*aria-label="Previous: ' . preg_quote( $earlier, '#' ) . '"#', $html, 'no history yet' );
		$this->assertStringContainsString( 'Per-period counts have not started yet. Imported counts have no dates.', $html );

		$this->history( $a, array( '2026-01-15' => 3 ) );
		$html = $this->render( $get );
		$this->assertMatchesRegularExpression( '#<a class="button" href="[^"]*"[^>]*aria-label="Previous: ' . preg_quote( $earlier, '#' ) . '"#', $html );
		$this->assertStringContainsString( 'Per-period counts start on 15 Jan 2026. Imported counts have no dates.', $html );
		$this->assertStringNotContainsString( 'earlier views are not dated', $html );

		$html = $this->render( array( 'lvc_period' => 'year', 'lvc_from' => '2024', 'lvc_to' => '2026' ) );
		$this->assertStringContainsString( 'Range starts before history began on 15 Jan 2026; earlier views are not dated.', $html );
		$this->assertMatchesRegularExpression( '#<span class="button disabled"[^>]*aria-label="Previous: 2021–2023"#', $html );
	}

	public function test_history_row_action_keeps_the_list_params(): void {
		$this->fixture();
		$html = $this->render( self::DEC + array( 'orderby' => 'title' ) );

		$this->assertMatchesRegularExpression( '#<span class=.history.><a href="[^"]*lvc_post=\d+[^"]*lvc_period=month[^"]*lvc_from=2026-12[^"]*">History</a>#', $html );
		$this->assertMatchesRegularExpression( '#<span class=.history.><a href="[^"]*orderby=title#', $html );
		$this->assertMatchesRegularExpression( '#<span class=.history.><a href="[^"]*lvc_post=\d+#', $this->render( array() ), 'also on the all-time list' );
	}

	public function test_garbage_period_params_render_the_current_period(): void {
		$this->fixture();
		$label = Period::current( Unit::Day, LVC\Day::today() )->label();
		$html  = $this->render( array( 'lvc_period' => 'day', 'lvc_from' => 'nope', 'lvc_to' => '2026-02-31' ) );

		$this->assertStringContainsString( 'Views · ' . $label, $html );
		$this->assertStringContainsString( 'With views in ' . $label, $html );
		$this->assertDoesNotMatchRegularExpression( '#<th[^>]*column-period#', $this->render( array( 'lvc_period' => array( 'day' ) ) ), 'an array param is All time' );
	}
}
