<?php
declare(strict_types=1);

use LVC\ClickKind;
use LVC\ClicksRequest;
use LVC\ClickSort;
use LVC\Order;
use LVC\Period;
use LVC\Unit;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/** Dashboard > Downloads & links (T25): list, filters, sort, period, read-only, lvc_get_clicks (V24, V29, V36, V39). */
final class ClicksAdminTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const UPLOADS = 'http://example.org/wp-content/uploads/2026/12/';

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
	}

	protected function tearDown(): void {
		$_GET = $_REQUEST = array();
		parent::tearDown();
	}

	private static function today(): LVC\Day {
		return LVC\Day::from_sql( '2026-12-21' ) ?? throw new LogicException( 'bad day' );
	}

	/**
	 * Seeds one target, adding to the totals so a target can be seeded from several posts (V36).
	 *
	 * @param array<string, int> $days Day => clicks.
	 */
	private function click( string $url, ClickKind $kind, array $days, int $post_id = 0 ): void {
		global $wpdb;
		$schema = LVC\schema();
		$hash   = md5( $url, true );
		$sum    = array_sum( $days );
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->targets_table()}` (target, kind, url, clicks) VALUES (%s, %d, %s, %d) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)", $hash, $kind->value, $url, $sum ) );
		foreach ( $days as $day => $clicks ) {
			$month = substr( $day, 0, 7 ) . '-01';
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->click_days_table()}` (target, post_id, `day`, clicks) VALUES (%s, %d, %s, %d) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)", $hash, $post_id, $day, $clicks ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->click_months_table()}` (target, post_id, `month`, clicks) VALUES (%s, %d, %s, %d) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)", $hash, $post_id, $month, $clicks ) );
		}
	}

	/** Three targets with days on both sides of a month edge. */
	private function fixture(): void {
		$this->click( self::UPLOADS . 'report.pdf', ClickKind::File, array( '2026-10-31' => 2, '2026-11-01' => 3, '2026-11-30' => 5, '2026-12-01' => 6, '2026-12-10' => 7 ) );
		$this->click( 'https://other.example/a/b', ClickKind::Link, array( '2026-11-15' => 4, '2026-12-11' => 200 ) );
		$this->click( self::UPLOADS . 'guide.zip', ClickKind::File, array( '2026-11-30' => 5 ) );
	}

	/** @return array<string, string>[] */
	private function rows( array $get, int $page = 1 ): array {
		$request = ClicksRequest::parse( $get, self::today() );
		return array_map( static fn ( object $row ): array => (array) $row, LVC\clicks_page()->rows( $request, $page ) );
	}

	/** @return string[] */
	private function urls( array $get, int $page = 1 ): array {
		return array_column( $this->rows( $get, $page ), 'url' );
	}

	private function render_page( array $get = array(), string $role = 'editor' ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		return $this->render_signed_in( $get );
	}

	private function render_signed_in( array $get ): string {
		set_current_screen( 'dashboard_page_lvc-clicks' );
		$_GET                   = $get;
		$_REQUEST               = $get;
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REQUEST_URI'] = '/wp-admin/index.php?page=lvc-clicks';
		ob_start();
		LVC\clicks_page()->render();
		return (string) ob_get_clean();
	}

	/** @return string[] */
	private function writes_during( callable $fn ): array {
		global $wpdb;
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$wpdb->queries = array();
		$fn();
		return array_values( array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP)\b/i', $sql ) ) );
	}

	public function test_editor_gets_the_menu_entry_author_and_subscriber_do_not(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		global $submenu;

		foreach ( array( 'editor' => true, 'administrator' => true, 'author' => false, 'subscriber' => false ) as $role => $allowed ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$submenu = array();
			LVC\clicks_page()->register_menu();
			$this->assertSame( $allowed, in_array( 'lvc-clicks', array_column( $submenu['index.php'] ?? array(), 2 ), true ), $role );
		}
	}

	public function test_page_prints_nothing_and_queries_nothing_without_the_capability(): void {
		global $wpdb;
		$this->fixture();
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$wpdb->queries = array();

		$this->assertSame( '', $this->render_page( array(), 'author' ) );
		$this->assertSame( array(), array_values( array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => str_contains( $sql, LVC\schema()->targets_table() ) ) ) );
		$this->assertStringContainsString( 'Downloads &amp; links', $this->render_page( array(), 'editor' ) );
	}

	public function test_default_list_is_all_time_most_clicked_first(): void {
		$this->fixture();

		$this->assertSame( array( 'https://other.example/a/b', self::UPLOADS . 'report.pdf', self::UPLOADS . 'guide.zip' ), $this->urls( array() ) );
		$this->assertSame( array( '204', '23', '5' ), array_column( $this->rows( array() ), 'clicks' ) );
	}

	public function test_kind_filter_and_view_link_counts(): void {
		$this->fixture();

		$this->assertSame( array( self::UPLOADS . 'report.pdf', self::UPLOADS . 'guide.zip' ), $this->urls( array( 'lvc_kind' => 'file' ) ) );
		$this->assertSame( array( 'https://other.example/a/b' ), $this->urls( array( 'lvc_kind' => 'link' ) ) );
		$this->assertCount( 3, $this->urls( array( 'lvc_kind' => 'all' ) ) );

		$html = $this->render_page( array( 'lvc_kind' => 'file' ) );
		$this->assertMatchesRegularExpression( '#<a href="[^"]*lvc_kind=file"[^>]*class="current"[^>]*>Files <span class="count">\(2\)</span>#', $html );
		$this->assertStringContainsString( 'Links <span class="count">(1)</span>', $html );
		$this->assertStringContainsString( 'All <span class="count">(3)</span>', $html );
	}

	public function test_view_link_counts_in_a_period_count_targets_clicked_in_it(): void {
		$this->fixture();

		$html = $this->render_page( array( 'lvc_period' => 'day', 'lvc_from' => '2026-11-30', 'lvc_to' => '2026-11-30' ) );

		$this->assertStringContainsString( 'All <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'Files <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'Links <span class="count">(0)</span>', $html );
	}

	public function test_search_matches_a_url_substring_with_percent_and_underscore_literal(): void {
		$this->click( 'https://x.example/50%_done', ClickKind::Link, array( '2026-11-01' => 1 ) );
		$this->click( 'https://x.example/50abc_done', ClickKind::Link, array( '2026-11-01' => 2 ) );
		$this->click( 'https://x.example/50abcXdone', ClickKind::Link, array( '2026-11-01' => 3 ) );

		$this->assertSame( array( 'https://x.example/50%_done' ), $this->urls( array( 's' => '50%_' ) ) );
		$this->assertSame( array( 'https://x.example/50abc_done', 'https://x.example/50%_done' ), $this->urls( array( 's' => '_done' ) ), 'underscore is not a wildcard' );
		$this->assertCount( 3, $this->urls( array( 's' => 'x.example' ) ) );
		$this->assertSame( array(), $this->urls( array( 's' => '%' . 'zzz' ) ) );
		$this->assertSame( array( 'https://x.example/50%_done' ), $this->urls( array( 's' => "50%_", 'lvc_kind' => 'link' ) ) );
	}

	/** B4: the list shows decoded file names; searching a name as shown, or as typed with `%XX`, finds its row. */
	public function test_B4_search_finds_encoded_urls_by_the_name_shown_or_typed(): void {
		$thai  = self::UPLOADS . rawurlencode( 'รายงาน ประจำปี.pdf' );
		$space = self::UPLOADS . 'my%20file.pdf';
		$paren = self::UPLOADS . 'a%281%29.pdf';
		$link  = 'https://news.example.com/%E0%B8%82%E0%B9%88%E0%B8%B2%E0%B8%A7/today';
		$this->click( $thai, ClickKind::File, array( '2026-11-01' => 4 ) );
		$this->click( $space, ClickKind::File, array( '2026-11-01' => 3 ) );
		$this->click( $paren, ClickKind::File, array( '2026-11-01' => 2 ) );
		$this->click( $link, ClickKind::Link, array( '2026-11-01' => 1 ) );

		$found = array(
			'รายงาน ประจำปี.pdf' => array( $thai ),
			'รายงาน'             => array( $thai ),
			'my file'            => array( $space ),
			'my%20file'          => array( $space ),
			'a(1).pdf'           => array( $paren ),
			'ข่าว/today'         => array( $link ),
			$thai                => array( $thai ),
		);
		foreach ( $found as $term => $want ) {
			$this->assertSame( $want, $this->urls( array( 's' => $term ) ), $term );
		}
		$this->assertStringContainsString( 'value="my%20file"', $this->render_page( array( 's' => 'my%20file' ) ), 'the box keeps the term as typed' );
	}

	/** B8: a link path keeps `()!'*` raw (V42), so a decoded name typed with them finds its row. */
	public function test_B8_search_finds_a_link_whose_path_keeps_parentheses_raw(): void {
		$link = 'https://th.wikipedia.org/wiki/' . rawurlencode( 'สยาม' ) . '_(' . rawurlencode( 'แก้ความกำกวม' ) . ')';
		$star = 'https://x.example/' . rawurlencode( 'ข่าว' ) . "!'*";
		$this->click( $link, ClickKind::Link, array( '2026-11-01' => 3 ) );
		$this->click( $star, ClickKind::Link, array( '2026-11-01' => 2 ) );

		$this->assertSame( $link, LVC\Target::named( 'https://th.wikipedia.org/wiki/สยาม_(แก้ความกำกวม)', LVC\UploadsDir::current(), array( 'pdf' ) )?->url, 'stored as the V42 serialiser stores it' );
		$found = array(
			'สยาม_(แก้ความกำกวม)' => array( $link ),
			'wiki/สยาม_('        => array( $link ),
			"ข่าว!'*"             => array( $star ),
		);
		foreach ( $found as $term => $want ) {
			$this->assertSame( $want, $this->urls( array( 's' => $term ) ), $term );
		}
	}

	public function test_all_time_sorts_ascending_descending_with_a_target_tie_break(): void {
		$this->fixture();
		$this->click( 'https://tie-one.example/', ClickKind::Link, array( '2026-11-01' => 5 ) );
		$this->click( 'https://tie-two.example/', ClickKind::Link, array( '2026-11-01' => 5 ) );

		$tied = array( 'https://tie-one.example/', 'https://tie-two.example/', self::UPLOADS . 'guide.zip' );
		usort( $tied, static fn ( string $a, string $b ): int => strcmp( md5( $a, true ), md5( $b, true ) ) );
		$this->assertSame( array_reverse( $tied ), array_slice( $this->urls( array( 'orderby' => 'clicks', 'order' => 'desc' ) ), 2 ), 'desc ties: target DESC' );
		$this->assertSame( $tied, array_slice( $this->urls( array( 'orderby' => 'clicks', 'order' => 'asc' ) ), 0, 3 ), 'asc ties: target ASC' );

		$by_url = $this->urls( array( 'orderby' => 'url' ) );
		$sorted = $by_url;
		sort( $sorted );
		$this->assertSame( $sorted, $by_url, 'url defaults to ascending' );
		$this->assertSame( array_reverse( $sorted ), $this->urls( array( 'orderby' => 'url', 'order' => 'desc' ) ) );
	}

	public function test_period_pieces_across_a_month_edge_match_the_day_rows(): void {
		global $wpdb;
		$this->fixture();
		$days = LVC\schema()->click_days_table();

		foreach ( array(
			array( '2026-11-01', '2026-12-10' ),
			array( '2026-11-30', '2026-12-01' ),
			array( '2026-10-31', '2026-11-30' ),
			array( '2026-10-15', '2026-12-31' ),
		) as [ $from, $to ] ) {
			$rows = $this->rows( array( 'lvc_period' => 'day', 'lvc_from' => $from, 'lvc_to' => $to ) );
			$this->assertNotSame( array(), $rows );
			foreach ( $rows as $row ) {
				$brute = (string) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(clicks) FROM `{$days}` WHERE target = %s AND `day` BETWEEN %s AND %s", md5( $row['url'], true ), $from, $to ) );
				$this->assertSame( $brute, (string) $row['period_clicks'], "{$row['url']} {$from}..{$to}" );
			}
		}
		$this->assertSame( array( 21, 5, 4 ), array_map( 'intval', array_column( $this->rows( array( 'lvc_period' => 'day', 'lvc_from' => '2026-11-01', 'lvc_to' => '2026-12-10' ) ), 'period_clicks' ) ) );
	}

	public function test_month_and_year_periods_read_whole_months(): void {
		$this->fixture();

		$month = $this->rows( array( 'lvc_period' => 'month', 'lvc_from' => '2026-11', 'lvc_to' => '2026-12' ) );
		$this->assertSame( array( 'https://other.example/a/b' => 204, self::UPLOADS . 'report.pdf' => 21, self::UPLOADS . 'guide.zip' => 5 ), array_map( 'intval', array_column( $month, 'period_clicks', 'url' ) ) );

		$year = $this->rows( array( 'lvc_period' => 'year', 'lvc_from' => '2026', 'lvc_to' => '2026' ) );
		$this->assertSame( array( '204', '23', '5' ), array_column( $year, 'period_clicks' ) );
	}

	public function test_period_list_only_holds_targets_clicked_in_the_range_and_shows_lifetime(): void {
		$this->fixture();

		$rows = $this->rows( array( 'lvc_period' => 'day', 'lvc_from' => '2026-12-11', 'lvc_to' => '2026-12-11' ) );

		$this->assertSame( array( 'https://other.example/a/b' ), array_column( $rows, 'url' ) );
		$this->assertSame( array( '200', '204' ), array( $rows[0]['period_clicks'], $rows[0]['clicks'] ) );
	}

	public function test_period_sort_directions_and_target_tie_break(): void {
		$this->fixture();
		$range = array( 'lvc_period' => 'day', 'lvc_from' => '2026-11-30', 'lvc_to' => '2026-11-30' );

		$tied = array( self::UPLOADS . 'report.pdf', self::UPLOADS . 'guide.zip' );
		usort( $tied, static fn ( string $a, string $b ): int => strcmp( md5( $a, true ), md5( $b, true ) ) );
		$this->assertSame( array_reverse( $tied ), $this->urls( $range ), 'default: period clicks DESC, ties target DESC' );
		$this->assertSame( $tied, $this->urls( $range + array( 'orderby' => 'period', 'order' => 'asc' ) ) );

		$wide = array( 'lvc_period' => 'day', 'lvc_from' => '2026-11-01', 'lvc_to' => '2026-12-10', 'orderby' => 'period' );
		$this->assertSame( array( self::UPLOADS . 'report.pdf', self::UPLOADS . 'guide.zip', 'https://other.example/a/b' ), $this->urls( $wide ) );
		$this->assertSame( array( 'https://other.example/a/b', self::UPLOADS . 'guide.zip', self::UPLOADS . 'report.pdf' ), $this->urls( $wide + array( 'order' => 'asc' ) ) );
		$this->assertSame( array( 'https://other.example/a/b', self::UPLOADS . 'report.pdf', self::UPLOADS . 'guide.zip' ), $this->urls( array( 'orderby' => 'clicks' ) + $wide ), 'lifetime sort inside a period' );
	}

	public function test_period_sort_with_all_time_falls_back_to_the_default_sort(): void {
		$r = ClicksRequest::parse( array( 'orderby' => 'period' ), self::today() );
		$this->assertSame( array( ClickSort::Clicks, Order::Desc ), array( $r->sort, $r->order ) );

		$r = ClicksRequest::parse( array( 'lvc_period' => 'month' ), self::today() );
		$this->assertSame( ClickSort::Period, $r->sort, 'period is the default inside a period' );
	}

	public function test_garbage_params_fall_back_to_defaults(): void {
		$r = ClicksRequest::parse(
			array( 'orderby' => 'url; DROP TABLE', 'order' => array( 'x' ), 'lvc_kind' => array( 'file' ), 's' => array( 'a' ), 'paged' => '-3', 'lvc_period' => 'week', 'lvc_from' => '2026-13-45', 'lvc_to' => 'x' ),
			self::today()
		);
		$this->assertSame( array( ClickSort::Clicks, Order::Desc, null, '', 1, Unit::All ), array( $r->sort, $r->order, $r->kind, $r->search, $r->paged, $r->period->unit ) );

		$this->assertSame( Order::Asc, ClicksRequest::parse( array( 'orderby' => 'url' ), self::today() )->order, 'url defaults to asc' );
		$this->assertNull( ClicksRequest::parse( array( 'lvc_kind' => 'FILE' ), self::today() )->kind );
		$this->assertSame( 1, ClicksRequest::parse( array( 'paged' => '0' ), self::today() )->paged );
		$this->assertSame( 4, ClicksRequest::parse( array( 'paged' => '4' ), self::today() )->paged );

		$bad = ClicksRequest::parse( array( 'lvc_period' => 'day', 'lvc_from' => 'nope', 'lvc_to' => '2026-12-01' ), self::today() );
		$this->assertEquals( Period::parse( Unit::Day, 'nope', '2026-12-01', self::today() ), $bad->period, 'a bad bound is handled by Period::parse' );
		$this->assertSame( array( '2026-12-01', '2026-12-21' ), array( $bad->period->from_param(), $bad->period->to_param() ) );
	}

	public function test_paging_covers_every_target_once_in_each_sort(): void {
		for ( $i = 1; $i <= 45; $i++ ) {
			$this->click( "https://many.example/{$i}", ClickKind::Link, array( '2026-11-01' => $i ) );
		}

		foreach ( array( array(), array( 'orderby' => 'url' ), array( 'orderby' => 'clicks', 'order' => 'asc' ), array( 'lvc_period' => 'month', 'lvc_from' => '2026-11', 'lvc_to' => '2026-11' ) ) as $get ) {
			$seen = array();
			foreach ( array( 1, 2, 3 ) as $page ) {
				array_push( $seen, ...$this->urls( $get, $page ) );
			}
			$expected = 45;
			$this->assertCount( $expected, array_unique( $seen ), wp_json_encode( $get ) . ' pages cover every target once' );
			$this->assertCount( $expected, $seen );
		}
	}

	public function test_empty_list_says_so(): void {
		$html = $this->render_page();

		$this->assertStringContainsString( 'No downloads or links match.', $html );
		$this->assertStringContainsString( 'No downloads or links match.', $this->render_page( array( 's' => 'nothing' ) ) );
	}

	public function test_rows_name_file_or_host_and_link_out_with_escaped_markup(): void {
		$this->click( self::UPLOADS . 'My%20Report.pdf', ClickKind::File, array( '2026-11-01' => 1 ) );
		$this->click( 'https://evil.example/p?a="><script>alert(1)</script>', ClickKind::Link, array( '2026-11-01' => 2 ) );

		$html = $this->render_page();

		$this->assertStringContainsString( '>My Report.pdf</a>', $html, 'file shows its decoded base name' );
		$this->assertStringContainsString( 'href="' . self::UPLOADS . 'My%20Report.pdf"', $html );
		$this->assertStringContainsString( 'title="' . self::UPLOADS . 'My%20Report.pdf"', $html );
		$this->assertMatchesRegularExpression( '#<a class="row-title" href="[^"]*evil\.example[^"]*" title="[^"]*" target="_blank" rel="noopener noreferrer">evil\.example/p</a>#', $html, 'link shows host and path, opens safely' );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringNotContainsString( '"><script', $html );
		$this->assertDoesNotMatchRegularExpression( '#<a[^>]*href="http://example\.org[^>]*rel=#', $html, 'file links carry no rel' );
	}

	public function test_headers_name_the_range_and_all_time_has_one_clicks_column(): void {
		$this->fixture();

		$period = $this->render_page( array( 'lvc_period' => 'month', 'lvc_from' => '2026-11', 'lvc_to' => '2026-12' ) );
		$this->assertStringContainsString( 'Clicks · Nov–Dec 2026', $period );
		$this->assertMatchesRegularExpression( '#<th[^>]*id=[\'"]clicks[\'"][^>]*>.*?Total#s', $period );
		$this->assertStringContainsString( 'lvc_period=month', $period );

		$all = $this->render_page();
		$this->assertStringNotContainsString( 'Clicks ·', $all );
		$this->assertMatchesRegularExpression( '#<th[^>]*id=[\'"]clicks[\'"][^>]*>.*?Clicks#s', $all );
		$this->assertStringContainsString( 'page=lvc-clicks', $all, 'period bar links stay on this page' );
		$this->assertStringNotContainsString( 'page=lvc-views', $all );
	}

	public function test_page_loads_write_nothing(): void {
		$this->fixture();
		$before = array( get_option( 'category_children', false ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$writes = $this->writes_during(
			function (): void {
				foreach ( array(
					array(),
					array( 'lvc_kind' => 'file', 's' => '50%_', 'orderby' => 'url', 'paged' => '9' ),
					array( 'lvc_period' => 'day', 'lvc_from' => '2026-11-01', 'lvc_to' => '2026-12-10' ),
					array( 'orderby' => array( 'x' ), 'lvc_period' => 'zzz' ),
				) as $get ) {
					$this->render_signed_in( $get );
				}
			}
		);

		$this->assertSame( array(), $writes );
		$this->assertSame( $before, array( get_option( 'category_children', false ) ) );
	}

	public function test_lvc_get_clicks_finds_files_with_a_query_and_links(): void {
		$this->fixture();

		$this->assertSame( 23, lvc_get_clicks( self::UPLOADS . 'report.pdf' ) );
		$this->assertSame( 23, lvc_get_clicks( self::UPLOADS . 'report.pdf?ver=3#top' ), 'a file URL with a query is the same target' );
		$this->assertSame( 23, lvc_get_clicks( 'HTTP://EXAMPLE.ORG/wp-content/uploads/2026/12/report.pdf' ), 'scheme and host are case-insensitive' );
		$this->assertSame( 204, lvc_get_clicks( 'https://other.example/a/b' ) );
		$this->assertSame( 204, lvc_get_clicks( 'https://OTHER.example/a/b#frag' ) );
	}

	public function test_lvc_get_clicks_counts_a_link_that_keeps_its_query(): void {
		$this->click( 'https://other.example/a?id=1', ClickKind::Link, array( '2026-11-01' => 9 ) );

		$this->assertSame( 9, lvc_get_clicks( 'https://other.example/a?id=1' ) );
		$this->assertSame( 0, lvc_get_clicks( 'https://other.example/a?id=2' ) );
		$this->assertSame( 0, lvc_get_clicks( 'https://other.example/a' ) );
	}

	public function test_lvc_get_clicks_is_zero_for_unknown_and_invalid_urls_without_a_query_for_invalid(): void {
		global $wpdb;
		$this->fixture();
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}

		$this->assertSame( 0, lvc_get_clicks( 'https://unknown.example/none' ) );
		$this->assertSame( 0, lvc_get_clicks( self::UPLOADS . 'missing.pdf' ) );

		$wpdb->queries = array();
		foreach ( array( '', 'not a url', '/relative/file.pdf', 'https://', 'ftp://x.example/a', 'https://x.example/' . str_repeat( 'a', 2100 ) ) as $bad ) {
			$this->assertSame( 0, lvc_get_clicks( $bad ), $bad );
		}
		$this->assertSame( array(), $wpdb->queries, 'an invalid URL runs no query' );

		$wpdb->queries = array();
		lvc_get_clicks( self::UPLOADS . 'report.pdf?ver=1' );
		$this->assertCount( 1, $wpdb->queries, 'a valid URL runs one query' );
	}

	/** B7: a URL names one target, so a link with a query does not add the clicks of the same link without it. */
	public function test_B7_lvc_get_clicks_reads_the_one_target_the_url_names(): void {
		global $wpdb;
		$this->click( 'https://ext.com/p', ClickKind::Link, array( '2026-11-01' => 3 ) );
		$this->click( 'https://ext.com/p?x=1', ClickKind::Link, array( '2026-11-01' => 5 ) );
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$wpdb->queries = array();

		$this->assertSame( 5, lvc_get_clicks( 'https://ext.com/p?x=1' ) );
		$this->assertSame( 3, lvc_get_clicks( 'https://ext.com/p' ) );
		$this->assertSame( 3, lvc_get_clicks( 'https://EXT.com:443/p#top' ), 'in V42 form' );
		$this->assertCount( 3, $wpdb->queries, 'one query per call' );
		$this->assertMatchesRegularExpression( "/WHERE target = X'[0-9a-f]{32}'\$/", (string) $wpdb->queries[0][0], 'a primary-key read' );
	}

	public function test_lvc_get_clicks_reads_a_file_by_its_canonical_url(): void {
		$this->click( self::UPLOADS . 'my%20file.pdf', ClickKind::File, array( '2026-11-01' => 4 ) );

		foreach ( array( 'my%20file.pdf', 'my file.pdf', 'my%20file.pdf?ver=2', 'm%79%20file.pdf' ) as $name ) {
			$this->assertSame( 4, lvc_get_clicks( self::UPLOADS . $name ), $name );
		}
		$this->assertSame( 4, lvc_get_clicks( 'https://example.org/wp-content/uploads/2026/12/my%20file.pdf' ), 'https maps to the base scheme' );
		$this->assertSame( 0, lvc_get_clicks( 'http://example.org:8080/wp-content/uploads/2026/12/my%20file.pdf' ), 'another port is not the file' );
	}
}
