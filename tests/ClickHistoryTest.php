<?php
declare(strict_types=1);

use LVC\ClickHistory;
use LVC\ClickKind;
use LVC\Day;
use LVC\HistoryRequest;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/** The per-post "Links and downloads clicked from this post" table (T26): ranges, one post, one SELECT, no writes (V24, V30, V36, V39). */
final class ClickHistoryTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const UPLOADS = 'http://example.org/wp-content/uploads/2026/12/';
	private const HEADING = 'Links and downloads clicked from this post';

	private int $post = 0;

	private int $other = 0;

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->post  = self::factory()->post->create( array( 'post_title' => 'Field notes', 'post_date' => '2025-03-14 00:00:00' ) );
		$this->other = self::factory()->post->create( array( 'post_title' => 'Other post' ) );
	}

	public function tear_down(): void {
		$_GET = $_REQUEST = array();
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private static function today(): Day {
		return Day::from_sql( '2026-12-21' ) ?? throw new LogicException( 'bad day' );
	}

	/**
	 * Seeds day and month rows for one target and source post, keeping V36 (month = sum of its days, target total = sum of days).
	 *
	 * @param array<string, int> $days Day => clicks.
	 */
	private function click( string $url, ClickKind $kind, array $days, int $post_id ): void {
		global $wpdb;
		$schema = LVC\schema();
		$hash   = md5( $url, true );
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->targets_table()}` (target, kind, url, clicks) VALUES (%s, %d, %s, %d) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)", $hash, $kind->value, $url, array_sum( $days ) ) );
		foreach ( $days as $day => $clicks ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->click_days_table()}` (target, post_id, `day`, clicks) VALUES (%s, %d, %s, %d) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)", $hash, $post_id, $day, $clicks ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$schema->click_months_table()}` (target, post_id, `month`, clicks) VALUES (%s, %d, %s, %d) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)", $hash, $post_id, substr( $day, 0, 7 ) . '-01', $clicks ) );
		}
	}

	private function fixture(): void {
		$this->click( self::UPLOADS . 'report.pdf', ClickKind::File, array( '2026-10-31' => 2, '2026-11-01' => 3, '2026-11-30' => 5, '2026-12-01' => 6, '2026-12-10' => 7 ), $this->post );
		$this->click( 'https://other.example/a/b', ClickKind::Link, array( '2026-11-15' => 4, '2026-12-11' => 20 ), $this->post );
		$this->click( self::UPLOADS . 'guide.zip', ClickKind::File, array( '2026-11-30' => 5, '2025-06-02' => 1 ), $this->post );
		// Clicks from another post and from no counted post must never show on this post's table.
		$this->click( 'https://other.example/a/b', ClickKind::Link, array( '2026-12-11' => 1000 ), $this->other );
		$this->click( self::UPLOADS . 'report.pdf', ClickKind::File, array( '2026-12-02' => 500 ), 0 );
	}

	/** @return array<int, array{string, int}> url, clicks */
	private function rows( array $get ): array {
		$request = HistoryRequest::parse( $get + array( 'lvc_post' => (string) $this->post ), array( 'post' ), self::today(), static fn (): ?Day => Day::from_sql( '2025-03-14' ) );
		$this->assertNotNull( $request );
		$rows = ( new ClickHistory( $GLOBALS['wpdb'], LVC\schema() ) )->rows( $this->post, $request->period );

		return array_map( static fn ( array $r ): array => array( basename( $r['url'] ), $r['clicks'] ), $rows );
	}

	private function admin_page( array $get ): string {
		set_current_screen( 'dashboard_page_lvc-views' );
		$_GET                   = $get;
		$_REQUEST               = $get;
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REQUEST_URI'] = '/wp-admin/index.php?page=lvc-views';
		ob_start();
		LVC\admin()->render();

		return (string) ob_get_clean();
	}

	private function save_queries(): void {
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$GLOBALS['wpdb']->queries = array();
	}

	public function test_daily_range_crossing_a_month_edge_sums_edge_days_and_whole_months(): void {
		$this->fixture();
		// 30 Nov – 10 Dec: both ends are partial months, so only day rows are read.
		$this->assertSame(
			array( array( 'report.pdf', 18 ), array( 'guide.zip', 5 ) ),
			$this->rows( array( 'lvc_view' => 'daily', 'lvc_from' => '2026-11-30', 'lvc_to' => '2026-12-10' ) )
		);
	}

	public function test_a_range_with_whole_months_in_the_middle_mixes_day_and_month_pieces(): void {
		$this->fixture();
		// 31 Oct – 11 Dec: partial Oct (31st), whole Nov, partial Dec (1st–11th).
		$this->assertSame(
			array( array( 'b', 24 ), array( 'report.pdf', 23 ), array( 'guide.zip', 5 ) ),
			$this->sorted( $this->rows( array( 'lvc_view' => 'daily', 'lvc_from' => '2026-10-31', 'lvc_to' => '2026-12-11' ) ) )
		);
	}

	public function test_monthly_tab_uses_whole_months(): void {
		$this->fixture();
		$this->assertSame(
			array( array( 'b', 24 ), array( 'report.pdf', 23 ), array( 'guide.zip', 5 ) ),
			$this->sorted( $this->rows( array( 'lvc_view' => 'monthly', 'lvc_from' => '2026-10', 'lvc_to' => '2026-12' ) ) )
		);
	}

	public function test_yearly_tab_sums_months_of_each_year_in_range(): void {
		$this->fixture();
		$this->assertSame(
			array( array( 'b', 24 ), array( 'report.pdf', 23 ), array( 'guide.zip', 6 ) ),
			$this->sorted( $this->rows( array( 'lvc_view' => 'yearly', 'lvc_from' => '2025', 'lvc_to' => '2026' ) ) )
		);
		$this->assertSame( array( array( 'guide.zip', 1 ) ), $this->rows( array( 'lvc_view' => 'yearly', 'lvc_from' => '2025', 'lvc_to' => '2025' ) ) );
	}

	public function test_rows_are_ordered_by_clicks_desc_then_target(): void {
		$this->fixture();
		$rows = $this->rows( array( 'lvc_view' => 'monthly', 'lvc_from' => '2026-10', 'lvc_to' => '2026-12' ) );
		$this->assertSame( array( 24, 23, 5 ), array_column( $rows, 1 ) );
		$this->click( 'https://tie.example/x', ClickKind::Link, array( '2026-12-02' => 5 ), $this->post );
		$this->click( 'https://tie2.example/y', ClickKind::Link, array( '2026-12-02' => 5 ), $this->post );
		$ties = array_values( array_filter( $this->rows( array( 'lvc_view' => 'monthly', 'lvc_from' => '2026-12', 'lvc_to' => '2026-12' ) ), static fn ( array $r ): bool => 5 === $r[1] ) );
		$this->assertCount( 2, $ties );
		$hash = static fn ( string $u ): string => md5( $u, true );
		$this->assertSame( $hash( 'https://tie.example/x' ) < $hash( 'https://tie2.example/y' ) ? 'x' : 'y', $ties[0][0], 'target breaks the tie' );
	}

	public function test_only_this_posts_clicks_count(): void {
		$this->fixture();
		$rows = $this->rows( array( 'lvc_view' => 'daily', 'lvc_from' => '2026-12-01', 'lvc_to' => '2026-12-31' ) );
		$this->assertSame( array( array( 'b', 20 ), array( 'report.pdf', 13 ) ), $rows, 'not the 1000 from another post, not the 500 from post 0' );
	}

	public function test_the_sums_match_the_stored_day_and_month_rows(): void {
		$this->fixture();
		global $wpdb;
		$schema = LVC\schema();
		$days   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(clicks) FROM `{$schema->click_days_table()}` WHERE post_id = %d", $this->post ) );
		$months = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(clicks) FROM `{$schema->click_months_table()}` WHERE post_id = %d", $this->post ) );
		$all    = array_sum( array_column( $this->rows( array( 'lvc_view' => 'yearly', 'lvc_from' => '2025', 'lvc_to' => '2026' ) ), 1 ) );
		$this->assertSame( $days, $months, 'V36' );
		$this->assertSame( $days, $all );
	}

	public function test_a_range_without_clicks_says_so_and_shows_no_table(): void {
		$this->fixture();
		$html = $this->admin_page( array( 'lvc_post' => (string) $this->post, 'lvc_view' => 'daily', 'lvc_from' => '2026-09-01', 'lvc_to' => '2026-09-30' ) );
		$this->assertStringContainsString( self::HEADING, $html );
		$this->assertStringContainsString( 'No clicks on links or downloads from this post in', $html );
		$this->assertStringNotContainsString( '<table class="widefat striped lvc-clicks-history"', $html );
	}

	public function test_the_table_shows_target_kind_and_clicks_with_the_clicks_page_display(): void {
		$this->fixture();
		$html = $this->admin_page( array( 'lvc_post' => (string) $this->post, 'lvc_view' => 'monthly', 'lvc_from' => '2026-10', 'lvc_to' => '2026-12' ) );
		$this->assertStringContainsString( self::HEADING, $html );
		$this->assertLessThan( strpos( $html, self::HEADING ), strpos( $html, 'lvc-history' ), 'below the views table' );
		preg_match( '#<table[^>]*lvc-clicks-history.*?</table>#s', $html, $table );
		$this->assertNotEmpty( $table );
		$this->assertStringContainsString( 'Clicks in Oct–Dec 2026', $table[0] );
		$this->assertStringContainsString( '<a href="http://example.org/wp-content/uploads/2026/12/report.pdf" title="http://example.org/wp-content/uploads/2026/12/report.pdf">report.pdf</a>', $table[0] );
		$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer">other.example/a/b</a>', $table[0] );
		preg_match_all( '#<tr><td class="lvc-target">.*?</td><td>(File|Link)</td><td class="lvc-num-col">(\d+)</td></tr>#s', $table[0], $m, PREG_SET_ORDER );
		$this->assertSame( array( array( 'Link', '24' ), array( 'File', '23' ), array( 'File', '5' ) ), array_map( static fn ( array $r ): array => array( $r[1], $r[2] ), $m ) );
	}

	public function test_a_hostile_url_is_escaped(): void {
		$url = 'https://evil.example/"><script>alert(1)</script>';
		$this->click( $url, ClickKind::Link, array( '2026-12-02' => 3 ), $this->post );
		$html = $this->admin_page( array( 'lvc_post' => (string) $this->post, 'lvc_view' => 'monthly', 'lvc_from' => '2026-12', 'lvc_to' => '2026-12' ) );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( 'evil.example', $html );
	}

	public function test_the_capped_daily_range_uses_the_capped_dates(): void {
		$this->fixture();
		// 2024-01-01 .. 2026-12-21 is cut to the 366 days ending 2026-12-21, so the 2025-06-02 click is out.
		$rows = $this->rows( array( 'lvc_view' => 'daily', 'lvc_from' => '2024-01-01', 'lvc_to' => '2026-12-21' ) );
		$this->assertNotContains( array( 'guide.zip', 6 ), $rows );
		$this->assertContains( array( 'guide.zip', 5 ), $rows );
	}

	public function test_a_page_load_runs_one_select_on_click_tables_and_v30_still_holds(): void {
		global $wpdb;
		$this->fixture();
		$schema = LVC\schema();
		$days   = $schema->days_table();
		$months = $schema->months_table();

		foreach ( array(
			'daily'   => array( 'lvc_view' => 'daily', 'lvc_from' => '2026-10-31', 'lvc_to' => '2026-12-11' ),
			'monthly' => array( 'lvc_view' => 'monthly', 'lvc_from' => '2025-01', 'lvc_to' => '2026-12' ),
			'yearly'  => array( 'lvc_view' => 'yearly', 'lvc_from' => '2020', 'lvc_to' => '2026' ),
			'capped'  => array( 'lvc_view' => 'daily', 'lvc_from' => '2024-01-01', 'lvc_to' => '2026-12-21' ),
		) as $tab => $get ) {
			$this->save_queries();
			$html = $this->admin_page( array( 'lvc_post' => (string) $this->post ) + $get );
			$sql  = array_column( $wpdb->queries, 0 );

			$this->assertStringContainsString( self::HEADING, $html, $tab );
			$on_clicks = array_values( array_filter( $sql, static fn ( string $q ): bool => str_contains( $q, "`{$schema->click_days_table()}`" ) || str_contains( $q, "`{$schema->click_months_table()}`" ) || str_contains( $q, "`{$schema->targets_table()}`" ) ) );
			$this->assertCount( 1, $on_clicks, "{$tab}: one statement on the click tables" );
			$this->assertMatchesRegularExpression( '/^\s*SELECT\b/i', $on_clicks[0] );
			$this->assertMatchesRegularExpression( '/post_id\s*=\s*' . $this->post . '\b/', $on_clicks[0], 'post_day / post_month prefix' );
			$on_history = array_filter( $sql, static fn ( string $q ): bool => str_contains( $q, "`{$days}`" ) || str_contains( $q, "`{$months}`" ) );
			$this->assertCount( 2, $on_history, "{$tab}: V30 unchanged" );
			$this->assertSame( array(), array_values( array_filter( $sql, static fn ( string $q ): bool => 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $q ) ) ), "{$tab}: no writes" );
		}
	}

	/** Orders rows by clicks desc then name, so tests do not depend on the tie hash. @param array<int, array{string, int}> $rows */
	private function sorted( array $rows ): array {
		usort( $rows, static fn ( array $a, array $b ): int => array( $b[1], $a[0] ) <=> array( $a[1], $b[0] ) );

		return $rows;
	}
}
