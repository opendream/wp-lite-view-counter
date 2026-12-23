<?php
declare(strict_types=1);

use LVC\Adapters\Powerkit;

$GLOBALS['lvc_test_language'] = false;
if ( ! function_exists( 'pll_current_language' ) ) {
	/** Stands in for Polylang. False, as in Polylang, when no language is set. */
	function pll_current_language(): string|false {
		return $GLOBALS['lvc_test_language'];
	}
}

/** Builds args the way Powerkit's Posts widget does and runs them through the adapter. */
final class PowerkitAdapterTest extends WP_UnitTestCase {

	/** @var int[] */
	private array $queries = array();

	public function set_up(): void {
		parent::set_up();
		$this->queries = array();
		add_filter( 'query', array( $this, 'record' ) );
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'record' ) );
		$GLOBALS['lvc_test_language'] = false;
		parent::tear_down();
	}

	public function record( string $q ): string {
		if ( str_contains( $q, LVC\schema()->table() ) && str_contains( $q, 'LEFT JOIN' ) ) {
			$this->queries[] = $q;
		}
		return $q;
	}

	private function views( int $post_id, int $total ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . LVC\schema()->table() . '` (post_id, views) VALUES (%d, %d)', $post_id, $total ) );
	}

	/** @return int[] ids, oldest first, one day apart, all within the last month */
	private function posts( int $n ): array {
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$ids[] = self::factory()->post->create( array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * ( 25 - $i ) ) ) );
		}
		return $ids;
	}

	/** @return array<string, mixed> args as the widget builds them */
	private static function widget_args( array $extra = array() ): array {
		return array_merge(
			array(
				'post_type'           => 'post',
				'posts_per_page'      => 3,
				'order'               => 'DESC',
				'no_found_rows'       => true,
				'post_status'         => 'publish',
				'ignore_sticky_posts' => true,
				'orderby'             => 'pk_post_views',
				'views_query'         => array( 'hide_empty' => false ),
			),
			$extra
		);
	}

	/** @return int[] what the widget would show */
	private static function shown( array $args ): array {
		$query = new WP_Query( apply_filters( Powerkit::FILTER, $args ) );
		return array_map( static fn ( WP_Post $p ): int => $p->ID, $query->posts );
	}

	public function test_hooked_and_core_never_names_powerkit(): void {
		$this->assertNotFalse( has_filter( Powerkit::FILTER ) );
		$root = dirname( __DIR__ );
		foreach ( array_merge( glob( $root . '/includes/*.php' ), array( $root . '/wp-lite-view-counter.php' ) ) as $file ) {
			$this->assertStringNotContainsStringIgnoringCase( 'powerkit', (string) file_get_contents( $file ), basename( $file ) . ' (C18)' );
		}
	}

	public function test_other_orderings_pass_through_unchanged(): void {
		$args = self::widget_args( array( 'orderby' => 'date' ) );
		$this->assertSame( $args, apply_filters( Powerkit::FILTER, $args ) );
		$this->assertSame( array(), $this->queries );
	}

	/** @dataProvider view_orders */
	public function test_ranks_by_total_then_date_including_posts_without_rows( string $orderby ): void {
		[ $a, $b, $c, $d ] = $this->posts( 4 );
		$this->views( $a, 50 );
		$this->views( $c, 10 );

		$this->assertSame( array( $a, $c, $d ), self::shown( self::widget_args( array( 'orderby' => $orderby ) ) ) );

		$filtered = apply_filters( Powerkit::FILTER, self::widget_args( array( 'orderby' => $orderby ) ) );
		$this->assertSame( 'post__in', $filtered['orderby'] );
		$this->assertArrayNotHasKey( 'views_query', $filtered );
	}

	public static function view_orders(): array {
		return array(
			'pk_post_views' => array( 'pk_post_views' ),
			'views'         => array( 'views' ),
			'post_views'    => array( 'post_views' ),
		);
	}

	public function test_ascending_order(): void {
		[ $a, $b, $c ] = $this->posts( 3 );
		$this->views( $a, 5 );
		$this->views( $b, 1 );
		$this->views( $c, 3 );
		$this->assertSame( array( $b, $c, $a ), self::shown( self::widget_args( array( 'order' => 'ASC' ) ) ) );
	}

	public function test_second_call_is_cached_for_15_minutes_and_ignores_exclusions_in_key(): void {
		[ $a, $b, $c ] = $this->posts( 3 );
		$this->views( $a, 9 );
		$this->views( $b, 5 );

		$this->assertSame( array( $a, $b, $c ), self::shown( self::widget_args() ) );
		$this->assertCount( 1, $this->queries );

		$this->views( $c, 100 ); // Not seen until the transient expires.
		wp_cache_flush(); // Drop WP_Query's own result cache; the transient (options table here) stays.
		$this->assertSame( array( $a, $b, $c ), self::shown( self::widget_args() ) );
		$this->assertSame( array( $b, $c ), self::shown( self::widget_args( array( 'post__not_in' => array( $a ) ) ) ) );
		$this->assertCount( 1, $this->queries, 'exclusions and repeat calls reuse the cached ranking' );

		$top = self::widget_args();
		unset( $top['views_query'] );
		$top['orderby'] = 'post_views';
		$key            = Powerkit::key( $top );
		$this->assertIsArray( get_transient( $key ) );
		$this->assertEqualsWithDelta( time() + 900, (int) get_option( '_transient_timeout_' . $key ), 5 );
	}

	/** Polylang limits each query to the page's language, so one language must not reuse another's ids. */
	public function test_each_language_has_its_own_cached_ranking(): void {
		[ $a, $b ] = $this->posts( 2 );
		$this->views( $a, 9 );
		$no_english_posts = static fn ( string $where ): string => 'en' === $GLOBALS['lvc_test_language'] ? $where . ' AND 1=0' : $where;
		add_filter( 'posts_where', $no_english_posts );

		$GLOBALS['lvc_test_language'] = 'en';
		$this->assertSame( array(), self::shown( self::widget_args() ) );
		$GLOBALS['lvc_test_language'] = 'th';
		$this->assertSame( array( $a, $b ), self::shown( self::widget_args() ) );
		$GLOBALS['lvc_test_language'] = 'en';
		$this->assertSame( array(), self::shown( self::widget_args() ) );
		$this->assertCount( 2, $this->queries, 'one ranking per language, each cached' );

		remove_filter( 'posts_where', $no_english_posts );
	}

	public function test_time_frame_stays_relative_text_and_limits_by_publish_date(): void {
		[ $recent ] = $this->posts( 1 );
		$old        = self::factory()->post->create( array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) ) );
		$this->views( $old, 1000 );
		$this->views( $recent, 1 );

		$frame = array( 'date_query' => array( array( 'column' => 'post_date_gmt', 'after' => '1 month ago' ) ) );
		$this->assertSame( array( $recent ), self::shown( self::widget_args( $frame ) ) );
		$this->assertSame( array( $old, $recent ), self::shown( self::widget_args() ) );
		$this->assertCount( 2, $this->queries, 'different frame, different key' );

		// Same frame text later = same key (no timestamp in it).
		self::shown( self::widget_args( $frame ) );
		$this->assertCount( 2, $this->queries );
	}

	public function test_exclusions_filled_from_spare_ids(): void {
		$ids = $this->posts( 6 );
		foreach ( $ids as $i => $id ) {
			$this->views( $id, 100 - $i );
		}
		$this->assertSame( array_slice( $ids, 3, 3 ), self::shown( self::widget_args( array( 'post__not_in' => array_slice( $ids, 0, 3 ) ) ) ) );
	}

	public function test_exclusions_using_up_full_list_run_uncached_query(): void {
		$ids = $this->posts( 25 ); // 3 + 20 cached, 2 more beyond.
		foreach ( $ids as $i => $id ) {
			$this->views( $id, 100 - $i );
		}
		$exclude = array_slice( $ids, 0, 22 );

		$filtered = apply_filters( Powerkit::FILTER, self::widget_args( array( 'post__not_in' => $exclude ) ) );
		$this->assertSame( 'post_views', $filtered['orderby'] );
		$this->assertSame( $exclude, $filtered['post__not_in'] );
		$this->assertArrayNotHasKey( 'views_query', $filtered );
		$this->assertSame( array_slice( $ids, 22, 3 ), self::shown( self::widget_args( array( 'post__not_in' => $exclude ) ) ) );
	}

	public function test_short_list_without_more_candidates_stays_cached(): void {
		[ $a, $b ] = $this->posts( 2 );
		$filtered  = apply_filters( Powerkit::FILTER, self::widget_args( array( 'post__not_in' => array( $a ) ) ) );
		$this->assertSame( array( $b ), $filtered['post__in'] );
	}

	public function test_nothing_qualifies_shows_nothing(): void {
		$filtered = apply_filters( Powerkit::FILTER, self::widget_args( array( 'post_type' => 'page' ) ) );
		$this->assertSame( array( 0 ), $filtered['post__in'] );
		$this->assertSame( array(), self::shown( self::widget_args( array( 'post_type' => 'page' ) ) ) );
	}
}
