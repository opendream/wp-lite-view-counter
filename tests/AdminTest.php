<?php
declare(strict_types=1);

use LVC\Has;
use LVC\Order;
use LVC\Sort;
use LVC\ViewsRequest;

final class AdminTest extends WP_UnitTestCase {

	private function table(): string {
		return LVC\schema()->table();
	}

	private function seed( int $post_id, int $initial, int $views ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$this->table()}` (post_id, initial_value, views) VALUES (%d, %d, %d) ON DUPLICATE KEY UPDATE initial_value = VALUES(initial_value), views = VALUES(views)", $post_id, $initial, $views ) );
	}

	/** @return array<string, int> */
	private function fixture(): array {
		$ids = array();
		foreach ( array( 'Echo' => '01', 'Alpha' => '02', 'Bravo' => '03', 'Delta' => '04', 'Charlie' => '05' ) as $title => $month ) {
			$ids[ $title ] = self::factory()->post->create( array( 'post_title' => $title, 'post_date' => "2026-{$month}-10 00:00:00" ) );
		}
		$this->seed( $ids['Alpha'], 3, 2 );
		$this->seed( $ids['Bravo'], 0, 10 );
		$this->seed( $ids['Delta'], 5, 0 );
		return $ids;
	}

	/** @return string[] */
	private function titles( array $get, array $types = array( 'post' ) ): array {
		$request = ViewsRequest::parse( $get, $types );
		$query   = new WP_Query( $request->query_args( $types ) );

		return array_map( static fn ( WP_Post $p ) => $p->post_title, $query->posts );
	}

	private function render_page( array $get = array(), string $role = 'editor' ): string {
		$this->sign_in( $role );
		return $this->render_signed_in( $get );
	}

	private function sign_in( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		set_current_screen( 'dashboard_page_lvc-views' );
	}

	private function render_signed_in( array $get ): string {
		set_current_screen( 'dashboard_page_lvc-views' );
		$_GET                    = $get;
		$_REQUEST                = $get;
		$_SERVER['HTTP_HOST']    = 'example.org';
		$_SERVER['REQUEST_URI']  = '/wp-admin/index.php?page=lvc-views';
		ob_start();
		LVC\admin()->render();
		return (string) ob_get_clean();
	}

	protected function tearDown(): void {
		$_GET = $_REQUEST = array();
		parent::tearDown();
	}

	public function test_editor_gets_the_menu_entry_author_and_subscriber_do_not(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		global $submenu;

		foreach ( array( 'editor' => true, 'administrator' => true, 'author' => false, 'subscriber' => false ) as $role => $allowed ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$submenu = array();
			LVC\admin()->register_menu();
			$slugs   = array_column( $submenu['index.php'] ?? array(), 2 );
			$this->assertSame( $allowed, in_array( 'lvc-views', $slugs, true ), $role );
		}
	}

	public function test_page_prints_nothing_without_the_capability(): void {
		$this->assertSame( '', $this->render_page( array(), 'author' ) );
		$this->assertStringContainsString( 'Post views', $this->render_page( array(), 'editor' ) );
	}

	public function test_parse_keeps_valid_values(): void {
		$r = ViewsRequest::parse(
			array( 'orderby' => 'title', 'order' => 'desc', 'lvc_has' => 'with', 'lvc_type' => 'page', 'm' => '202603', 'cat' => '7', 's' => '  hello ', 'paged' => '3' ),
			array( 'post', 'page' )
		);

		$this->assertSame( array( Sort::Title, Order::Desc, Has::With, 'page', 202603, 7, 'hello', 3 ), array( $r->sort, $r->order, $r->has, $r->type, $r->month, $r->cat, $r->search, $r->paged ) );
	}

	public function test_parse_falls_back_to_defaults_for_garbage_arrays_and_uncounted_types(): void {
		$r = ViewsRequest::parse(
			array( 'orderby' => 'post_title; DROP', 'order' => array( 'x' ), 'lvc_has' => array( 'with' ), 'lvc_type' => 'attachment', 'm' => '2026-03', 'cat' => '-4abc', 's' => array( 'a' ), 'paged' => 'abc' ),
			array( 'post' )
		);

		$this->assertSame( array( Sort::Total, Order::Desc, Has::All, null, 0, 4, '', 1 ), array( $r->sort, $r->order, $r->has, $r->type, $r->month, $r->cat, $r->search, $r->paged ) );
		$this->assertSame( Order::Asc, ViewsRequest::parse( array( 'orderby' => 'title' ), array( 'post' ) )->order, 'title defaults to asc' );
	}

	public function test_sort_orders_rows_including_posts_without_a_row(): void {
		$this->fixture();

		$this->assertSame( array( 'Bravo', 'Delta', 'Alpha', 'Charlie', 'Echo' ), $this->titles( array() ), 'total desc, ties newest first' );
		$this->assertSame( array( 'Charlie', 'Echo', 'Delta', 'Alpha', 'Bravo' ), $this->titles( array( 'orderby' => 'total', 'order' => 'asc' ) ) );
		$this->assertSame( array( 'Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo' ), $this->titles( array( 'orderby' => 'title' ) ) );
		$this->assertSame( array( 'Echo', 'Delta', 'Charlie', 'Bravo', 'Alpha' ), $this->titles( array( 'orderby' => 'title', 'order' => 'desc' ) ) );
		$this->assertSame( array( 'Charlie', 'Delta', 'Bravo', 'Alpha', 'Echo' ), $this->titles( array( 'orderby' => 'date' ) ) );
		$this->assertSame( array( 'Echo', 'Alpha', 'Bravo', 'Delta', 'Charlie' ), $this->titles( array( 'orderby' => 'date', 'order' => 'asc' ) ) );
	}

	public function test_has_filter_treats_a_missing_row_and_a_zero_total_as_no_views(): void {
		$ids = $this->fixture();
		$this->seed( $ids['Echo'], 0, 0 );

		$this->assertEqualsCanonicalizing( array( 'Alpha', 'Bravo', 'Delta' ), $this->titles( array( 'lvc_has' => 'with' ) ) );
		$this->assertEqualsCanonicalizing( array( 'Charlie', 'Echo' ), $this->titles( array( 'lvc_has' => 'none' ) ) );
		$this->assertCount( 5, $this->titles( array( 'lvc_has' => 'all' ) ) );
	}

	public function test_type_month_category_and_search_filters(): void {
		$ids = $this->fixture();
		self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Foxtrot page', 'post_date' => '2026-03-20 00:00:00' ) );
		$cat  = self::factory()->category->create( array( 'name' => 'Lvc cat' ) );
		wp_set_post_categories( $ids['Alpha'], array( $cat ) );
		$both = array( 'post', 'page' );

		$this->assertSame( array( 'Foxtrot page' ), $this->titles( array( 'lvc_type' => 'page' ), $both ) );
		$this->assertCount( 6, $this->titles( array(), $both ) );
		$this->assertSame( array( 'Foxtrot page', 'Bravo' ), $this->titles( array( 'm' => '202603', 'orderby' => 'date' ), $both ) );
		$this->assertSame( array( 'Alpha' ), $this->titles( array( 'cat' => (string) $cat ) ) );
		$this->assertSame( array( 'Charlie' ), $this->titles( array( 's' => 'harl' ) ) );

		self::factory()->post->create( array( 'post_title' => 'Golf', 'post_content' => 'mentions Charlie' ) );
		$this->assertSame( array( 'Charlie' ), $this->titles( array( 's' => 'Charlie' ) ), 'search matches titles only' );
	}

	public function test_rows_show_imported_counted_and_total_with_zero_for_a_missing_row(): void {
		$this->fixture();
		$html = $this->render_page( array( 'orderby' => 'title' ) );

		$rows = array();
		preg_match_all( '#<tr[^>]*>(.*?)</tr>#s', $html, $trs );
		foreach ( $trs[1] as $tr ) {
			if ( ! preg_match( '#row-title[^>]*>([^<]+)<#', $tr, $title ) ) {
				continue;
			}
			preg_match_all( '#<td class=\'(?:imported|counted|total) column-[a-z]+\'[^>]*>([^<]*)</td>#', $tr, $cells );
			$rows[ $title[1] ] = $cells[1];
		}

		$this->assertSame( array( '3', '2', '5' ), $rows['Alpha'] );
		$this->assertSame( array( '0', '10', '10' ), $rows['Bravo'] );
		$this->assertSame( array( '0', '0', '0' ), $rows['Charlie'], 'missing row shows 0' );
		$this->assertSame( array( '5', '0', '5' ), $rows['Delta'] );
	}

	public function test_page_load_writes_nothing(): void {
		global $wpdb;
		$this->fixture();
		$write = '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i';

		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$this->sign_in( 'editor' );
		$wpdb->queries = array();
		$html          = $this->render_signed_in( array( 'lvc_has' => 'with', 's' => 'a' ) );
		$writes        = array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $sql ): bool => 1 === preg_match( $write, $sql ) );

		$this->assertStringContainsString( 'Post views', $html );
		$this->assertNotEmpty( $wpdb->queries, 'SAVEQUERIES recorded the page load' );
		$this->assertSame( array(), array_values( $writes ) );
	}

	public function test_view_links_count_all_with_and_none(): void {
		$ids = $this->fixture();
		$this->seed( $ids['Echo'], 0, 0 );
		self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$this->assertSame( array( 'all' => 5, 'with' => 3, 'none' => 2 ), LVC\admin()->counts( array( 'post' ) ) );

		$html = $this->render_page( array( 'lvc_has' => 'none' ) );
		$this->assertMatchesRegularExpression( '#All <span class="count">\(5\)</span>#', $html );
		$this->assertMatchesRegularExpression( '#With views <span class="count">\(3\)</span>#', $html );
		$this->assertMatchesRegularExpression( '#class="current"[^>]*>No views yet <span class="count">\(2\)</span>#', $html );
	}

	public function test_status_line_on_direct_shows_the_reason_and_no_flush_details(): void {
		$report = LVC\cli()->report();
		$this->assertSame( 'direct', $report['backend'], 'test environment runs the direct backend' );
		$this->assertNotNull( $report['direct_reason'] );

		$html = $this->render_page();

		$this->assertStringContainsString( 'Backend: direct (' . $report['direct_reason'] . ')', $html );
		$this->assertStringNotContainsString( 'next flush', $html );
		$this->assertStringNotContainsString( 'pending:', $html );
		$this->assertStringNotContainsString( 'flush every', $html );
		$this->assertStringNotContainsString( 'notice-info', $html, 'the reason is not a separate notice' );
	}

	public function test_no_counted_types_shows_a_notice_and_runs_no_posts_query(): void {
		global $wpdb;
		$this->fixture();
		add_filter( 'lvc_post_types', static fn (): array => array() );

		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		$this->sign_in( 'editor' );
		$wpdb->queries = array();
		$errors        = $wpdb->show_errors( false );
		$wpdb->last_error = '';
		$html          = $this->render_signed_in( array() );
		$wpdb->show_errors( $errors );
		$selects       = array_filter( array_column( $wpdb->queries, 0 ), fn ( string $sql ): bool => 1 === preg_match( '/^\s*SELECT\b.*\b' . preg_quote( $wpdb->posts, '/' ) . '\b/is', $sql ) );

		$this->assertStringContainsString( '<h1', $html );
		$this->assertStringContainsString( 'No post types are counted', $html );
		$this->assertStringContainsString( 'LVC_POST_TYPES', $html );
		$this->assertStringNotContainsString( 'wp-list-table', $html );
		$this->assertSame( array(), array_values( $selects ), 'no SELECT against the posts table' );
		$this->assertSame( '', $wpdb->last_error );
	}
}
