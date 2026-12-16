<?php
declare(strict_types=1);

use LVC\Ordering;

final class OrderingTest extends WP_UnitTestCase {

	private function table(): string {
		return LVC\schema()->table();
	}

	private function seed( int $post_id, int $initial, int $views ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$this->table()}` (post_id, initial_value, views) VALUES (%d, %d, %d) ON DUPLICATE KEY UPDATE initial_value = VALUES(initial_value), views = VALUES(views)", $post_id, $initial, $views ) );
	}

	/**
	 * Posts with distinct dates: a (5, oldest+1), b (10), c (no row), d (5, newer than a), e (no row, oldest).
	 *
	 * @return array<string, int>
	 */
	private function fixture(): array {
		$dates = array(
			'e' => '2026-01-01 00:00:00',
			'a' => '2026-02-01 00:00:00',
			'b' => '2026-03-01 00:00:00',
			'd' => '2026-04-01 00:00:00',
			'c' => '2026-05-01 00:00:00',
		);
		$ids   = array();
		foreach ( $dates as $name => $date ) {
			$ids[ $name ] = self::factory()->post->create( array( 'post_date' => $date ) );
		}
		$this->seed( $ids['a'], 3, 2 );
		$this->seed( $ids['b'], 0, 10 );
		$this->seed( $ids['d'], 5, 0 );
		return $ids;
	}

	/** @param array<string, mixed> $args */
	private function view_query( array $ids, array $args = array() ): WP_Query {
		return new WP_Query(
			array_merge(
				array(
					'post__in'       => array_values( $ids ),
					'posts_per_page' => -1,
					'orderby'        => 'post_views',
				),
				$args
			)
		);
	}

	/** @return string[] fixture names in result order */
	private function names( WP_Query $query, array $ids ): array {
		$by_id = array_flip( $ids );
		return array_map( static fn ( WP_Post $p ) => $by_id[ $p->ID ], $query->posts );
	}

	public function test_desc_by_total_then_newest_first_including_missing_rows(): void {
		$ids   = $this->fixture();
		$query = $this->view_query( $ids );

		$this->assertSame( array( 'b', 'd', 'a', 'c', 'e' ), $this->names( $query, $ids ) );
	}

	public function test_asc_applies_to_views_only_ties_stay_newest_first(): void {
		$ids   = $this->fixture();
		$query = $this->view_query( $ids, array( 'order' => 'ASC' ) );

		$this->assertSame( array( 'c', 'e', 'd', 'a', 'b' ), $this->names( $query, $ids ) );
	}

	public function test_unknown_order_means_desc(): void {
		$ids   = $this->fixture();
		$query = $this->view_query( $ids, array( 'order' => 'sideways' ) );

		$this->assertSame( array( 'b', 'd', 'a', 'c', 'e' ), $this->names( $query, $ids ) );
	}

	public function test_sql_left_joins_and_adds_no_group_by_or_distinct(): void {
		$ids   = $this->fixture();
		$query = $this->view_query( $ids );
		$sql   = $query->request;

		$this->assertStringContainsString( "LEFT JOIN `{$this->table()}` AS lvc_views ON lvc_views.post_id = ", $sql );
		$this->assertStringContainsString( 'ORDER BY COALESCE(lvc_views.total, 0) DESC, ', $sql );
		$this->assertDoesNotMatchRegularExpression( '/GROUP BY|DISTINCT/i', $sql );
	}

	public function test_works_with_group_by_wordpress_adds_itself(): void {
		global $wpdb;
		$ids  = $this->fixture();
		$cats = self::factory()->category->create_many( 2 );
		foreach ( $ids as $id ) {
			wp_set_post_categories( $id, $cats );
		}

		$query = $this->view_query( $ids, array( 'category__in' => $cats ) );

		$this->assertSame( '', $wpdb->last_error );
		$this->assertStringContainsString( 'GROUP BY', $query->request );
		$this->assertSame( array( 'b', 'd', 'a', 'c', 'e' ), $this->names( $query, $ids ) );
	}

	public function test_other_queries_are_untouched(): void {
		$ids   = $this->fixture();
		$query = new WP_Query( array( 'post__in' => array_values( $ids ), 'orderby' => 'date' ) );

		$this->assertStringNotContainsString( 'lvc_views', $query->request );
		$this->assertSame( '', $query->get( Ordering::BUCKET_VAR ) );
	}

	public function test_view_ordered_query_gets_current_bucket(): void {
		$ids    = $this->fixture();
		$before = intdiv( time(), LVC\config()->flush_interval() );
		$query  = $this->view_query( $ids );
		$after  = intdiv( time(), LVC\config()->flush_interval() );

		$this->assertContains( $query->get( Ordering::BUCKET_VAR ), array( $before, $after ) );
	}

	public function test_new_flush_interval_means_new_cache_key(): void {
		global $wpdb;
		$ids = $this->fixture();

		$selects = array();
		$spy     = static function ( string $q ) use ( &$selects, $wpdb ): string {
			if ( str_contains( $q, 'lvc_views' ) && str_contains( $q, $wpdb->posts ) ) {
				$selects[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );

		$first = $this->view_query( $ids );
		$this->assertCount( 1, $selects );

		// Counts change in the counts table only; WordPress does not know.
		$this->seed( $ids['e'], 0, 100 );

		$same_bucket = $this->view_query( $ids );
		$this->assertCount( 1, $selects, 'same bucket is served from the query cache' );
		$this->assertSame( $this->names( $first, $ids ), $this->names( $same_bucket, $ids ) );

		add_filter( 'lvc_flush_interval', static fn () => PHP_INT_MAX );
		$new_bucket = $this->view_query( $ids );
		remove_filter( 'query', $spy );

		$this->assertNotSame( $first->get( Ordering::BUCKET_VAR ), $new_bucket->get( Ordering::BUCKET_VAR ) );
		$this->assertCount( 2, $selects, 'new bucket misses the cache' );
		$this->assertSame( array( 'e', 'b', 'd', 'a', 'c' ), $this->names( $new_bucket, $ids ) );
	}

	public function test_shared_instance(): void {
		$this->assertSame( LVC\ordering(), LVC\ordering() );
	}
}
