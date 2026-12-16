<?php
declare(strict_types=1);

use LVC\Reader;

final class ReadTest extends WP_UnitTestCase {

	private function table(): string {
		return LVC\schema()->table();
	}

	private function seed( int $post_id, int $initial, int $views ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$this->table()}` (post_id, initial_value, views) VALUES (%d, %d, %d)", $post_id, $initial, $views ) );
	}

	/** Runs $fn and returns the SELECTs it sent to the counts table. */
	private function count_reads( callable $fn ): array {
		$table = $this->table();
		$reads = array();
		$spy   = static function ( string $q ) use ( &$reads, $table ): string {
			if ( str_contains( $q, $table ) && 1 === preg_match( '/^\s*SELECT\b/i', $q ) ) {
				$reads[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		try {
			$fn();
		} finally {
			remove_filter( 'query', $spy );
		}
		return $reads;
	}

	public function test_missing_row_reads_zero(): void {
		global $wpdb;
		$post_id = self::factory()->post->create();
		$reader  = new Reader( $wpdb, LVC\schema() );

		$this->assertSame( 0, $reader->get( $post_id ) );
		$this->assertSame( 0, lvc_get_post_views( $post_id ) );
		$this->assertSame( 0, $reader->get( 0 ) );
		$this->assertSame( 0, $reader->get( -3 ) );
	}

	public function test_reads_total_initial_plus_views(): void {
		$post_id = self::factory()->post->create();
		$this->seed( $post_id, 40, 2 );

		$this->assertSame( 42, lvc_get_post_views( $post_id ) );
	}

	public function test_zero_means_current_post(): void {
		$post_id = self::factory()->post->create();
		$this->seed( $post_id, 0, 7 );

		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( have_posts() );
		the_post();

		$this->assertSame( 7, lvc_get_post_views() );
		$this->assertSame( 7, lvc_get_post_views( 0 ) );
	}

	public function test_zero_without_current_post_reads_zero(): void {
		unset( $GLOBALS['post'] );
		$reads = $this->count_reads( fn () => $this->assertSame( 0, lvc_get_post_views() ) );
		$this->assertSame( array(), $reads );
	}

	public function test_query_loads_all_counts_in_one_select(): void {
		$ids = self::factory()->post->create_many( 5 );
		$this->seed( $ids[0], 10, 1 );
		$this->seed( $ids[2], 0, 5 );

		$query = null;
		$reads = $this->count_reads(
			static function () use ( &$query, $ids ): void {
				$query = new WP_Query( array( 'post__in' => $ids, 'posts_per_page' => 5, 'orderby' => 'post__in' ) );
			}
		);
		$this->assertCount( 5, $query->posts );
		$this->assertCount( 1, $reads );
		$this->assertMatchesRegularExpression( '/WHERE post_id IN \(\d+(,\d+){4}\)/', $reads[0] );

		$values = array();
		$reads  = $this->count_reads(
			static function () use ( &$values, $ids ): void {
				foreach ( $ids as $id ) {
					$values[] = lvc_get_post_views( $id );
				}
			}
		);
		$this->assertSame( array(), $reads, 'reads after priming hit the cache' );
		$this->assertSame( array( 11, 0, 5, 0, 0 ), $values );
	}

	public function test_non_counted_types_are_not_primed(): void {
		$ids   = self::factory()->post->create_many( 2, array( 'post_type' => 'page' ) );
		$reads = $this->count_reads( static fn () => new WP_Query( array( 'post_type' => 'page', 'post__in' => $ids ) ) );

		$this->assertSame( array(), $reads );
	}

	public function test_empty_query_reads_nothing(): void {
		$reads = $this->count_reads( static fn () => new WP_Query( array( 'post__in' => array( PHP_INT_MAX ) ) ) );

		$this->assertSame( array(), $reads );
	}

	public function test_read_failure_returns_zero_silently_and_logs(): void {
		global $wpdb;
		$log = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$old = (string) ini_set( 'error_log', $log );
		$schema = new LVC\Schema( $wpdb, 'wptests_lvc_no_such_table' );
		$reader = new Reader( $wpdb, $schema );

		ob_start();
		$value = $reader->get( 5 );
		$out   = ob_get_clean();
		ini_set( 'error_log', $old );
		$logged = (string) file_get_contents( $log );
		@unlink( $log );

		$this->assertSame( 0, $value );
		$this->assertSame( '', $out );
		$this->assertStringContainsString( '[lvc] read failed', $logged );
	}

	public function test_shared_instance(): void {
		$this->assertSame( LVC\reader(), LVC\reader() );
	}
}
