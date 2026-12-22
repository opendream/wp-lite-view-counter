<?php
declare(strict_types=1);

use LVC\Config;
use LVC\CountsWriter;
use LVC\Day;
use LVC\Flusher;
use LVC\Recorder;
use LVC\RedisBuffer;
use LVC\Schema;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/**
 * Runs against the real Redis container (db 15) and MySQL. Redis state outlives the
 * WordPress transaction rollback, so every key is cleared around each test.
 */
final class FlushTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const PROBE = 'wptests_lvc_flush_probe';

	private const KEYS = array( RedisBuffer::PENDING, Flusher::FLUSHING, Flusher::LOCK );

	private Redis $own;

	private string $log_file = '';

	private string $old_log = '';

	/** @var array<int, array<int, int>> payloads of lvc_flushed */
	private array $flushed = array();

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_probe();

		$this->own = new Redis();
		$this->own->connect( self::host(), 6379, 1.0 );
		$this->own->select( 15 );
		$this->own->del( self::KEYS );

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$this->old_log  = (string) ini_set( 'error_log', $this->log_file );

		$this->flushed = array();
		add_action(
			'lvc_flushed',
			function ( array $counts ): void {
				$this->flushed[] = $counts;
			}
		);
	}

	public function tear_down(): void {
		$this->own->del( self::KEYS );
		$this->own->close();
		ini_set( 'error_log', $this->old_log );
		@unlink( $this->log_file );
		parent::tear_down();
		$this->drop_probe();
		$this->empty_plugin_tables();
	}

	private function drop_probe(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::PROBE . '`, `' . self::PROBE . '_days`, `' . self::PROBE . '_months`' );
	}

	/** The counts upsert of a batch (the days and months upserts of it use their own tables). */
	private static function is_counts_upsert( string $q ): bool {
		return str_starts_with( ltrim( $q ), 'INSERT INTO `' . LVC\schema()->table() . '` ' );
	}

	private static function host(): string {
		return getenv( 'LVC_TEST_REDIS_HOST' ) ?: 'redis';
	}

	/** @param array<string, mixed> $constants */
	private static function config( array $constants = array() ): Config {
		$constants += array(
			'LVC_BACKEND'    => 'redis',
			'LVC_REDIS_HOST' => self::host(),
		);
		return new Config( static fn ( string $name ): mixed => $constants[ $name ] ?? null, true );
	}

	/** @param array<string, mixed> $constants */
	private static function flusher( ?Schema $schema = null, array $constants = array() ): Flusher {
		global $wpdb;
		$config = self::config( $constants );
		return new Flusher( $config, new RedisBuffer( $config ), new CountsWriter( $wpdb, $schema ?? LVC\schema() ) );
	}

	/** @return array{initial_value: string, views: string, total: string}|null */
	private function row( int $post_id, ?string $table = null ): ?array {
		global $wpdb;
		$table ??= LVC\schema()->table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT initial_value, views, total FROM `{$table}` WHERE post_id = %d", $post_id ), ARRAY_A );
	}

	/** @param array<int|string, int> $counts field → views; a bare post id is a legacy v1 field */
	private function buffer( string $key, array $counts ): void {
		foreach ( $counts as $field => $n ) {
			$this->own->hIncrBy( $key, (string) $field, $n );
		}
	}

	private function log(): string {
		return (string) file_get_contents( $this->log_file );
	}

	/**
	 * Acceptance 3, V4, V5, V26: dated fields move into `views`, `_days` and `_months`, leave Redis,
	 * and `initial_value` is untouched.
	 *
	 * @dataProvider modes
	 */
	public function test_flush_moves_counts_into_views( bool $generated ): void {
		global $wpdb;
		$schema = LVC\schema();
		$table  = $schema->table();
		if ( ! $generated ) {
			$schema = new Schema( $wpdb, self::PROBE );
			$this->assertTrue( $schema->install( false ) );
			$table = self::PROBE;
		}
		$seed = $generated
			? "INSERT INTO `{$table}` (post_id, initial_value, views) VALUES (601, 40, 2)"
			: "INSERT INTO `{$table}` (post_id, initial_value, views, total) VALUES (601, 40, 2, 42)";
		$wpdb->query( $seed );
		$this->buffer( RedisBuffer::PENDING, array( '601:20261130' => 1, '601:20261201' => 2, '602:20261201' => 1 ) );

		$this->assertSame( array( 601 => 3, 602 => 1 ), self::flusher( $schema )->flush() );

		$this->assertSame( array( 'initial_value' => '40', 'views' => '5', 'total' => '45' ), $this->row( 601, $table ) );
		$this->assertSame( array( 'initial_value' => '0', 'views' => '1', 'total' => '1' ), $this->row( 602, $table ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE total <> initial_value + views" ) );
		$this->assertSame(
			array( '601@2026-11-30=1', '601@2026-12-01=2', '602@2026-12-01=1' ),
			$this->history( "{$table}_days", 'day' )
		);
		$this->assertSame(
			array( '601@2026-11-01=1', '601@2026-12-01=2', '602@2026-12-01=1' ),
			$this->history( "{$table}_months", 'month' )
		);
		$this->assert_history_sums_hold( $schema );
		$this->assertSame( 0, $this->own->exists( self::KEYS ), 'pending, flushing and lock all gone' );
		$this->assertSame( array( array( 601 => 3, 602 => 1 ) ), $this->flushed );
		$this->assertSame( '', $this->log() );
	}

	public static function modes(): array {
		return array(
			'generated total' => array( true ),
			'fallback total'  => array( false ),
		);
	}

	/** @return string[] `post@date=views` rows of a history table, in order */
	private function history( string $table, string $column ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT post_id, `{$column}` AS d, views FROM `{$table}` ORDER BY post_id, `{$column}`", ARRAY_A ) as $r ) {
			$out[] = "{$r['post_id']}@{$r['d']}={$r['views']}";
		}
		return $out;
	}

	/** V26: a legacy `<post_id>` field (buffered by v1) adds to `views` only; its dated twin adds to all three. */
	public function test_legacy_field_counts_toward_totals_only(): void {
		$this->buffer( RedisBuffer::PENDING, array( 701 => 3, '701:20261222' => 2, 702 => 4 ) );

		$this->assertSame( array( 701 => 5, 702 => 4 ), self::flusher()->flush() );

		$this->assertSame( '5', $this->row( 701 )['views'] );
		$this->assertSame( '4', $this->row( 702 )['views'] );
		$this->assertSame( array( '701@2026-12-22=2' ), $this->history( LVC\schema()->days_table(), 'day' ) );
		$this->assertSame( array( '701@2026-12-01=2' ), $this->history( LVC\schema()->months_table(), 'month' ) );
		$this->assert_history_sums_hold( LVC\schema() );
		$this->assertSame( array( array( 701 => 5, 702 => 4 ) ), $this->flushed );
		$this->assertSame( '', $this->log() );
	}

	/** C21: the day was fixed when the view was recorded, however late the flush runs. */
	public function test_day_comes_from_record_time_not_flush_time(): void {
		$config   = self::config();
		$old      = Day::from_key( '20250101' );
		$recorder = new Recorder( $config, new RedisBuffer( $config ), LVC\direct(), static fn (): Day => $old );
		$this->assertTrue( $recorder->record( 711 ) );
		$this->assertTrue( $recorder->record( 711 ) );

		$this->assertSame( array( 711 => 2 ), self::flusher()->flush() );

		$this->assertSame( array( '711@2025-01-01=2' ), $this->history( LVC\schema()->days_table(), 'day' ) );
		$this->assertSame( array( '711@2025-01-01=2' ), $this->history( LVC\schema()->months_table(), 'month' ) );
		$this->assertNotSame( '2025-01-01', Day::today()->sql(), 'the flush ran on a later day' );
	}

	/** V12, V26, C10: a failing history upsert rolls the batch back in all three tables and keeps the fields in Redis. */
	public function test_failed_history_write_leaves_no_partial_write_and_keeps_the_batch(): void {
		$this->buffer( RedisBuffer::PENDING, array( '721:20261201' => 2, '722:20261202' => 1, 723 => 5 ) );
		$break = static fn ( string $q ): string => str_starts_with( ltrim( $q ), 'INSERT INTO `' . LVC\schema()->days_table() . '` ' ) ? 'INSERT INTO lvc_no_such_table (x) VALUES (1)' : $q;
		add_filter( 'query', $break );

		ob_start();
		$written = self::flusher()->flush();
		$out     = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertSame( '', $out, 'no wpdb error HTML' );
		$this->assertSame( array(), $written );
		$this->assertSame( array(), $this->flushed, 'no action for a rolled-back batch' );
		foreach ( array( 721, 722, 723 ) as $id ) {
			$this->assertNull( $this->row( $id ), "counts untouched for {$id}" );
		}
		$this->assertSame( array(), $this->history( LVC\schema()->days_table(), 'day' ) );
		$this->assertSame( array(), $this->history( LVC\schema()->months_table(), 'month' ) );
		$this->assertSame( 3, (int) $this->own->hLen( Flusher::FLUSHING ), 'every field still buffered' );
		$this->assertSame( 0, $this->own->exists( Flusher::LOCK ) );
		$this->assertStringContainsString( '[lvc] write of 3 posts failed, rolled back', $this->log() );

		// The next run writes everything, once.
		$this->assertSame( array( 721 => 2, 722 => 1, 723 => 5 ), self::flusher()->flush() );
		$this->assertSame( '2', $this->row( 721 )['views'] );
		$this->assertSame( array( '721@2026-12-01=2', '722@2026-12-02=1' ), $this->history( LVC\schema()->days_table(), 'day' ) );
		$this->assert_history_sums_hold( LVC\schema() );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
	}

	/** V27: several days, months and posts in one run, plus a second run over the same rows. */
	public function test_history_sums_hold_across_months_and_runs(): void {
		$this->buffer(
			RedisBuffer::PENDING,
			array(
				'731:20261130' => 2,
				'731:20261201' => 3,
				'731:20261231' => 1,
				'731:20270101' => 4,
				'732:20261201' => 5,
				732            => 9,
			)
		);
		$this->assertSame( array( 731 => 10, 732 => 14 ), self::flusher()->flush() );

		$this->buffer( RedisBuffer::PENDING, array( '731:20261201' => 2, '733:20270101' => 1 ) );
		$this->assertSame( array( 731 => 2, 733 => 1 ), self::flusher()->flush() );

		$this->assertSame(
			array( '731@2026-11-30=2', '731@2026-12-01=5', '731@2026-12-31=1', '731@2027-01-01=4', '732@2026-12-01=5', '733@2027-01-01=1' ),
			$this->history( LVC\schema()->days_table(), 'day' )
		);
		$this->assertSame(
			array( '731@2026-11-01=2', '731@2026-12-01=6', '731@2027-01-01=4', '732@2026-12-01=5', '733@2027-01-01=1' ),
			$this->history( LVC\schema()->months_table(), 'month' )
		);
		$this->assert_history_sums_hold( LVC\schema() );
	}

	/** V10: another run holds the lock → nothing moves, and that run's lock survives. */
	public function test_held_lock_blocks_flush_and_is_not_released(): void {
		$this->own->set( Flusher::LOCK, 'other-run', array( 'ex' => 60 ) );
		$this->buffer( RedisBuffer::PENDING, array( 611 => 2 ) );

		$this->assertNull( self::flusher()->flush() );

		$this->assertSame( 'other-run', $this->own->get( Flusher::LOCK ) );
		$this->assertSame( '2', $this->own->hGet( RedisBuffer::PENDING, '611' ) );
		$this->assertSame( 0, $this->own->exists( Flusher::FLUSHING ) );
		$this->assertNull( $this->row( 611 ) );
		$this->assertSame( array(), $this->flushed );
	}

	/** V10: the lock is taken with SET NX EX 300 while the flush runs. */
	public function test_lock_is_held_during_the_write_with_ttl(): void {
		$this->buffer( RedisBuffer::PENDING, array( 612 => 1 ) );
		$seen = null;
		$spy  = function ( string $q ) use ( &$seen ): string {
			if ( self::is_counts_upsert( $q ) ) {
				$seen = $this->own->ttl( Flusher::LOCK );
			}
			return $q;
		};
		add_filter( 'query', $spy );
		self::flusher()->flush();
		remove_filter( 'query', $spy );

		$this->assertGreaterThan( 290, $seen );
		$this->assertLessThanOrEqual( 300, $seen );
		$this->assertSame( 0, $this->own->exists( Flusher::LOCK ) );
	}

	/** V10: a run whose lock expired mid-flush must not free the lock a newer run took. */
	public function test_release_keeps_a_newer_runs_lock(): void {
		$this->buffer( RedisBuffer::PENDING, array( 613 => 1 ) );
		$spy = function ( string $q ): string {
			if ( self::is_counts_upsert( $q ) ) {
				$this->own->set( Flusher::LOCK, 'newer-run', array( 'ex' => 60 ) );
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$this->assertSame( array( 613 => 1 ), self::flusher()->flush() );
		remove_filter( 'query', $spy );

		$this->assertSame( 'newer-run', $this->own->get( Flusher::LOCK ) );
	}

	/** V11: a leftover `lvc:flushing` is drained first, then pending is moved aside; totals sum per post. */
	public function test_leftover_flushing_is_processed_first(): void {
		$this->buffer( Flusher::FLUSHING, array( 621 => 5, 622 => 1 ) );
		$this->buffer( RedisBuffer::PENDING, array( 621 => 2, 623 => 4 ) );

		$order = array();
		$spy   = static function ( string $q ) use ( &$order ): string {
			if ( self::is_counts_upsert( $q ) ) {
				$order[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$this->assertSame( array( 621 => 7, 622 => 1, 623 => 4 ), self::flusher()->flush() );
		remove_filter( 'query', $spy );

		$this->assertCount( 2, $order );
		$this->assertStringContainsString( '(621,5)', $order[0], 'leftover first' );
		$this->assertStringContainsString( '(621,2)', $order[1] );
		$this->assertSame( '7', $this->row( 621 )['views'] );
		$this->assertSame( '4', $this->row( 623 )['views'] );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
		$this->assertSame( array( array( 621 => 7, 622 => 1, 623 => 4 ) ), $this->flushed, 'one action, summed' );
	}

	/** V11: views counted while a flush runs land in a fresh `lvc:pending`, not in the set being drained. */
	public function test_views_during_flush_wait_for_the_next_run(): void {
		$this->buffer( RedisBuffer::PENDING, array( 631 => 1 ) );
		$recorder = new RedisBuffer( self::config() );
		$hit      = false;
		$spy      = static function ( string $q ) use ( &$hit, $recorder ): string {
			if ( ! $hit && self::is_counts_upsert( $q ) ) {
				$hit = true;
				$recorder->add( 631, Day::from_key( '20261222' ) );
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$this->assertSame( array( 631 => 1 ), self::flusher()->flush() );
		remove_filter( 'query', $spy );

		$this->assertSame( '1', $this->own->hGet( RedisBuffer::PENDING, '631:20261222' ) );
		$this->assertSame( array( 631 => 1 ), self::flusher()->flush() );
		$this->assertSame( '2', $this->row( 631 )['views'] );
		$this->assertSame( array( '631@2026-12-22=1' ), $this->history( LVC\schema()->days_table(), 'day' ) );
	}

	/** V12: 1,200 fields → three transactions of at most 500 fields. */
	public function test_batches_of_500(): void {
		$counts = array();
		for ( $id = 10001; $id <= 11200; $id++ ) {
			$counts[ $id ] = 1 + $id % 3;
		}
		$this->buffer( RedisBuffer::PENDING, $counts );

		$sizes   = array();
		$commits = 0;
		$spy     = static function ( string $q ) use ( &$sizes, &$commits ): string {
			if ( self::is_counts_upsert( $q ) ) {
				$sizes[] = substr_count( $q, '),(' ) + 1;
			}
			$commits += (int) ( 'COMMIT' === $q );
			return $q;
		};
		add_filter( 'query', $spy );
		$written = self::flusher()->flush();
		remove_filter( 'query', $spy );

		$this->assertSame( array( 500, 500, 200 ), $sizes );
		$this->assertSame( 3, $commits, 'one transaction per batch (V26)' );
		ksort( $written );
		$this->assertSame( $counts, $written, 'post ids kept through batching' );
		$this->assertSame( (string) $counts[11200], $this->row( 11200 )['views'] );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
	}

	/** V12: batch 2 fails → batch 1 written and removed, the rest stays, lock freed; next run finishes. */
	public function test_failed_batch_stops_and_keeps_the_rest(): void {
		$counts = array();
		for ( $id = 20001; $id <= 21200; $id++ ) {
			$counts[ $id ] = 1;
		}
		$this->buffer( RedisBuffer::PENDING, $counts );

		$n     = 0;
		$break = static function ( string $q ) use ( &$n ): string {
			if ( self::is_counts_upsert( $q ) && 2 === ++$n ) {
				return 'INSERT INTO lvc_no_such_table (x) VALUES (1)';
			}
			return $q;
		};
		add_filter( 'query', $break );
		ob_start();
		$written = self::flusher()->flush();
		$out     = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertSame( '', $out, 'no wpdb error HTML' );
		$this->assertCount( 500, $written );
		$this->assertSame( 700, (int) $this->own->hLen( Flusher::FLUSHING ) );
		$this->assertSame( 0, $this->own->exists( RedisBuffer::PENDING ) );
		$this->assertSame( 0, $this->own->exists( Flusher::LOCK ), 'lock released' );
		$this->assertSame( array( $written ), $this->flushed, 'action fires for the rows written' );
		foreach ( array_keys( $written ) as $id ) {
			$this->assertFalse( $this->own->hExists( Flusher::FLUSHING, (string) $id ), "batch 1 post {$id} removed" );
			$this->assertSame( '1', $this->row( $id )['views'] );
		}
		$this->assertStringContainsString( '[lvc] write of 500 posts failed, rolled back', $this->log() );
		$this->assertStringContainsString( '[lvc] flush: batch of 500 fields failed, rest left for the next run', $this->log() );

		$again = (int) array_key_first( $written );
		$this->own->hIncrBy( RedisBuffer::PENDING, (string) $again, 1 );
		$second = self::flusher()->flush();
		$this->assertCount( 701, $second, '700 left over + 1 new view of a batch-1 post' );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
		$this->assertSame( '2', $this->row( $again )['views'] );
		$this->assertSame( '0', $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM `' . LVC\schema()->table() . '` WHERE post_id BETWEEN 20001 AND 21200 AND views <> 1 AND post_id <> ' . $again ) );
		$this->assertSame( '1200', $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM `' . LVC\schema()->table() . '` WHERE post_id BETWEEN 20001 AND 21200' ) );
	}

	public function test_nothing_buffered_writes_nothing_and_logs_nothing(): void {
		$writes = 0;
		$spy    = static function ( string $q ) use ( &$writes ): string {
			$writes += (int) ( 1 === preg_match( '/^\s*INSERT\b/i', $q ) );
			return $q;
		};
		add_filter( 'query', $spy );
		$this->assertSame( array(), self::flusher()->flush() );
		remove_filter( 'query', $spy );

		$this->assertSame( 0, $writes );
		$this->assertSame( array(), $this->flushed );
		$this->assertSame( 0, $this->own->exists( Flusher::LOCK ) );
		$this->assertSame( '', $this->log(), 'an idle interval is not an error' );
	}

	public function test_malformed_fields_are_dropped_and_logged(): void {
		$this->own->hSet( RedisBuffer::PENDING, 'abc', '3' );
		$this->own->hSet( RedisBuffer::PENDING, '641', '-2' );
		$this->own->hSet( RedisBuffer::PENDING, '642', '2' );
		$this->own->hSet( RedisBuffer::PENDING, '643:20261340', '1' );
		$this->own->hSet( RedisBuffer::PENDING, '644:2026-12-22', '1' );
		$this->own->hSet( RedisBuffer::PENDING, '645:20261222:1', '1' );
		$this->own->hSet( RedisBuffer::PENDING, '646:20261222', '2' );

		$this->assertSame( array( 642 => 2, 646 => 2 ), self::flusher()->flush() );

		foreach ( array( 641, 643, 644, 645 ) as $id ) {
			$this->assertNull( $this->row( $id ) );
		}
		$this->assertSame( array( '646@2026-12-22=2' ), $this->history( LVC\schema()->days_table(), 'day' ) );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
		$this->assertStringContainsString( 'dropped malformed fields: abc, 641, 643:20261340, 644:2026-12-22, 645:20261222:1', $this->log() );
	}

	public function test_no_flush_when_redis_is_unusable_or_backend_direct(): void {
		$this->buffer( RedisBuffer::PENDING, array( 651 => 1 ) );

		ob_start();
		$this->assertNull( self::flusher( null, array( 'LVC_REDIS_PORT' => 6399 ) )->flush() );
		$this->assertNull( self::flusher( null, array( 'LVC_BACKEND' => 'direct' ) )->flush() );
		$this->assertSame( '', ob_get_clean() );

		$this->assertSame( '1', $this->own->hGet( RedisBuffer::PENDING, '651' ) );
		$this->assertNull( $this->row( 651 ) );
	}

	public function test_redis_exception_mid_flush_releases_lock_and_never_throws(): void {
		$this->buffer( RedisBuffer::PENDING, array( 661 => 1 ) );
		$throwing = new class() extends Redis {
			public function hGetAll( string $key ): Redis|array|false {
				throw new RedisException( 'read error on connection' );
			}
		};
		global $wpdb;
		$config  = self::config();
		$flusher = new Flusher( $config, new RedisBuffer( $config, static fn (): Redis => $throwing ), new CountsWriter( $wpdb, LVC\schema() ) );

		$this->assertSame( array(), $flusher->flush() );

		$this->assertSame( 0, $this->own->exists( Flusher::LOCK ) );
		$this->assertSame( '1', $this->own->hGet( RedisBuffer::PENDING, '661' ) );
		$this->assertStringContainsString( '[lvc] flush: stopped: read error on connection', $this->log() );
	}

	/** I.cron: `lvc_flush` on `lvc_interval` (= flush interval), scheduled once. */
	public function test_cron_schedule_and_event(): void {
		$schedules = wp_get_schedules();
		$this->assertArrayHasKey( 'lvc_interval', $schedules );
		$this->assertSame( LVC\config()->flush_interval(), $schedules['lvc_interval']['interval'] );

		wp_clear_scheduled_hook( 'lvc_flush' );
		LVC\schedule_flush();
		$first = wp_next_scheduled( 'lvc_flush' );
		LVC\schedule_flush();

		$this->assertIsInt( $first );
		$this->assertSame( $first, wp_next_scheduled( 'lvc_flush' ) );
		$this->assertSame( 'lvc_interval', wp_get_schedule( 'lvc_flush' ) );
		$this->assertNotFalse( has_action( 'lvc_flush' ) );
		$this->assertNotFalse( has_action( 'init' ) );

		$events = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$events += count( $hooks['lvc_flush'] ?? array() );
		}
		$this->assertSame( 1, $events );
	}

	public function test_shared_instance(): void {
		$this->assertSame( LVC\flusher(), LVC\flusher() );
	}
}
