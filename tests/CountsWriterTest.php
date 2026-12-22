<?php
declare(strict_types=1);

use LVC\CountsWriter;
use LVC\Day;
use LVC\Schema;
use LVC\Tally;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/** V25, V26, V27: counts, `_days` and `_months` are written together or not at all. */
final class CountsWriterTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const PROBE = 'wptests_lvc_writer_probe';

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		// Real DDL for the fallback probe tables, as in SchemaTest.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_probe();

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$this->old_log  = (string) ini_set( 'error_log', $this->log_file );
	}

	public function tear_down(): void {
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

	/** @return array{0: CountsWriter, 1: Schema} */
	private function writer( bool $generated = true ): array {
		global $wpdb;
		if ( $generated ) {
			return array( new CountsWriter( $wpdb, LVC\schema() ), LVC\schema() );
		}
		$schema = new Schema( $wpdb, self::PROBE );
		$this->assertTrue( $schema->install( false ) );
		$this->assertFalse( $schema->total_is_generated() );
		return array( new CountsWriter( $wpdb, $schema ), $schema );
	}

	private static function day( string $ymd8 ): Day {
		return Day::from_key( $ymd8 ) ?? throw new LogicException( "bad day {$ymd8}" );
	}

	/** @return array<string, string> key → views, for one history table */
	private function history( string $table, string $column ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT post_id, `{$column}` AS d, views FROM `{$table}` ORDER BY post_id, `{$column}`", ARRAY_A ) as $r ) {
			$out[ $r['post_id'] . '@' . $r['d'] ] = $r['views'];
		}
		return $out;
	}

	/** @return array{counts: array<int, string>, days: array<string, string>, months: array<string, string>} */
	private function snapshot( Schema $schema ): array {
		global $wpdb;
		$counts = array();
		foreach ( (array) $wpdb->get_results( 'SELECT post_id, views FROM `' . $schema->table() . '` ORDER BY post_id', ARRAY_A ) as $r ) {
			$counts[ (int) $r['post_id'] ] = $r['views'];
		}
		return array(
			'counts' => $counts,
			'days'   => $this->history( $schema->days_table(), 'day' ),
			'months' => $this->history( $schema->months_table(), 'month' ),
		);
	}

	/** @dataProvider modes */
	public function test_write_adds_to_all_three_tables( bool $generated ): void {
		[ $writer, $schema ] = $this->writer( $generated );

		$tally = new Tally();
		$tally->add( 11, self::day( '20261130' ), 2 );
		$tally->add( 11, self::day( '20261201' ), 3 );
		$tally->add( 11, self::day( '20261202' ), 1 );
		$tally->add( 12, self::day( '20261201' ), 4 );
		$this->assertTrue( $writer->write( $tally ) );

		$this->assertSame(
			array(
				'counts' => array( 11 => '6', 12 => '4' ),
				'days'   => array(
					'11@2026-11-30' => '2',
					'11@2026-12-01' => '3',
					'11@2026-12-02' => '1',
					'12@2026-12-01' => '4',
				),
				'months' => array(
					'11@2026-11-01' => '2',
					'11@2026-12-01' => '4',
					'12@2026-12-01' => '4',
				),
			),
			$this->snapshot( $schema )
		);

		// A second write adds to the same rows.
		$again = new Tally();
		$again->add( 11, self::day( '20261201' ), 5 );
		$this->assertTrue( $writer->write( $again ) );
		$after = $this->snapshot( $schema );
		$this->assertSame( '11', $after['counts'][11] );
		$this->assertSame( '8', $after['days']['11@2026-12-01'] );
		$this->assertSame( '9', $after['months']['11@2026-12-01'] );
		$this->assert_history_sums_hold( $schema );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	public static function modes(): array {
		return array(
			'generated total' => array( true ),
			'fallback total'  => array( false ),
		);
	}

	/** V5 in fallback mode: the counts upsert keeps `total` equal to `initial_value + views`. */
	public function test_fallback_total_stays_in_step(): void {
		global $wpdb;
		[ $writer, $schema ] = $this->writer( false );
		$wpdb->query( 'INSERT INTO `' . $schema->table() . '` (post_id, initial_value, total) VALUES (12, 40, 40)' );

		$tally = new Tally();
		$tally->add( 12, self::day( '20261201' ), 2 );
		$tally->add( 13, self::day( '20261201' ), 1 );
		$this->assertTrue( $writer->write( $tally ) );

		$this->assertSame( '42', $wpdb->get_var( 'SELECT total FROM `' . $schema->table() . '` WHERE post_id = 12' ) );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT total FROM `' . $schema->table() . '` WHERE post_id = 13' ) );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $schema->table() . '` WHERE total <> initial_value + views' ) );
	}

	/** V26: a legacy field counts toward `views` only. */
	public function test_legacy_views_reach_counts_only(): void {
		[ $writer, $schema ] = $this->writer();

		$tally = new Tally();
		$tally->add( 21, null, 7 );
		$tally->add( 22, null, 1 );
		$tally->add( 22, self::day( '20261201' ), 2 );
		$this->assertTrue( $writer->write( $tally ) );

		$snapshot = $this->snapshot( $schema );
		$this->assertSame( array( 21 => '7', 22 => '3' ), $snapshot['counts'] );
		$this->assertSame( array( '22@2026-12-01' => '2' ), $snapshot['days'] );
		$this->assertSame( array( '22@2026-12-01' => '2' ), $snapshot['months'] );
		$this->assert_history_sums_hold( $schema );
	}

	public function test_legacy_only_write_leaves_history_empty(): void {
		[ $writer, $schema ] = $this->writer();

		$tally = new Tally();
		$tally->add( 21, null, 7 );
		$this->assertTrue( $writer->write( $tally ) );

		$snapshot = $this->snapshot( $schema );
		$this->assertSame( array( 21 => '7' ), $snapshot['counts'] );
		$this->assertSame( array(), $snapshot['days'] );
		$this->assertSame( array(), $snapshot['months'] );
	}

	public function test_empty_tally_writes_nothing(): void {
		[ $writer ] = $this->writer();
		$queries    = 0;
		$count      = static function ( string $q ) use ( &$queries ): string {
			++$queries;
			return $q;
		};
		add_filter( 'query', $count );
		$this->assertTrue( $writer->write( new Tally() ) );
		remove_filter( 'query', $count );

		$this->assertSame( 0, $queries );
	}

	/**
	 * V25, V26: whichever statement fails, nothing is kept in any table.
	 *
	 * @dataProvider failing_tables
	 */
	public function test_failure_rolls_back_every_table( string $fail ): void {
		[ $writer, $schema ] = $this->writer();

		// A committed baseline the failed write must not disturb.
		$base = new Tally();
		$base->add( 31, self::day( '20261201' ), 1 );
		$this->assertTrue( $writer->write( $base ) );
		$before = $this->snapshot( $schema );

		$tables = array(
			'counts' => $schema->table(),
			'days'   => $schema->days_table(),
			'months' => $schema->months_table(),
		);
		$break  = static fn ( string $q ): string => str_starts_with( $q, 'INSERT INTO `' . $tables[ $fail ] . '`' ) ? 'INSERT INTO lvc_no_such_table (x) VALUES (1)' : $q;
		add_filter( 'query', $break );

		$tally = new Tally();
		$tally->add( 31, self::day( '20261201' ), 5 );
		$tally->add( 32, self::day( '20261202' ), 2 );
		ob_start();
		$ok  = $writer->write( $tally );
		$out = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertFalse( $ok );
		$this->assertSame( '', $out, 'no wpdb error HTML printed' );
		$this->assertSame( $before, $this->snapshot( $schema ), 'no partial write in any table' );
		$this->assertStringContainsString( '[lvc] write of 2 posts failed, rolled back', (string) file_get_contents( $this->log_file ) );

		// The connection is usable again and a retry succeeds in full.
		$this->assertTrue( $writer->write( $tally ) );
		$after = $this->snapshot( $schema );
		$this->assertSame( array( 31 => '6', 32 => '2' ), $after['counts'] );
		$this->assert_history_sums_hold( $schema );
	}

	public static function failing_tables(): array {
		return array(
			'counts upsert fails' => array( 'counts' ),
			'days upsert fails'   => array( 'days' ),
			'months upsert fails' => array( 'months' ),
		);
	}

	/**
	 * V25: a failing START TRANSACTION or COMMIT is a failed write, with nothing kept.
	 *
	 * @dataProvider control_statements
	 */
	public function test_failed_transaction_control_writes_nothing( string $statement ): void {
		[ $writer, $schema ] = $this->writer();
		$break = static fn ( string $q ): string => $statement === $q ? "{$statement} lvc broken" : $q;
		add_filter( 'query', $break );

		ob_start();
		$tally = new Tally();
		$tally->add( 41, self::day( '20261201' ), 1 );
		$ok  = $writer->write( $tally );
		$out = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertFalse( $ok );
		$this->assertSame( '', $out );
		$this->assertSame( array( 'counts' => array(), 'days' => array(), 'months' => array() ), $this->snapshot( $schema ) );
	}

	public static function control_statements(): array {
		return array(
			'start' => array( 'START TRANSACTION' ),
			'commit' => array( 'COMMIT' ),
		);
	}

	public function test_shared_instance(): void {
		$this->assertSame( LVC\counts_writer(), LVC\counts_writer() );
	}
}
