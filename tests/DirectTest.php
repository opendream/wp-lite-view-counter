<?php
declare(strict_types=1);

use LVC\CountsWriter;
use LVC\Day;
use LVC\Direct;
use LVC\Schema;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

final class DirectTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const DAY = '20261222';

	private const PROBE = 'wptests_lvc_direct_probe';

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		// Real DDL for the fallback probe table, as in SchemaTest.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_probe();

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$this->old_log  = (string) ini_set( 'error_log', $this->log_file );
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->old_log );
		@unlink( $this->log_file );
		// Roll back first: DDL commits the open transaction, which would keep this test's rows.
		parent::tear_down();
		$this->drop_probe();
		$this->empty_plugin_tables();
	}

	private function drop_probe(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::PROBE . '`, `' . self::PROBE . '_days`, `' . self::PROBE . '_months`' );
	}

	private static function day(): Day {
		return Day::from_key( self::DAY ) ?? throw new LogicException( 'bad day' );
	}

	/** @return array{0: Direct, 1: string} writer and its table */
	private function writer( bool $generated ): array {
		global $wpdb;
		if ( $generated ) {
			return array( new Direct( new CountsWriter( $wpdb, LVC\schema() ) ), LVC\schema()->table() );
		}
		$schema = new Schema( $wpdb, self::PROBE );
		$this->assertTrue( $schema->install( false ) );
		$this->assertFalse( $schema->total_is_generated() );
		return array( new Direct( new CountsWriter( $wpdb, $schema ) ), self::PROBE );
	}

	/** @return array{initial_value: string, views: string, total: string}|null */
	private function row( string $table, int $post_id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT initial_value, views, total FROM `{$table}` WHERE post_id = %d", $post_id ), ARRAY_A );
	}

	/** @dataProvider modes */
	public function test_total_stays_initial_plus_views( bool $generated ): void {
		global $wpdb;
		[ $direct, $table ] = $this->writer( $generated );

		$this->assertTrue( $direct->add( 11, self::day() ) );
		$this->assertSame( array( 'initial_value' => '0', 'views' => '1', 'total' => '1' ), $this->row( $table, 11 ) );

		$this->assertTrue( $direct->add( 11, self::day() ) );
		$this->assertSame( array( 'initial_value' => '0', 'views' => '2', 'total' => '2' ), $this->row( $table, 11 ) );

		// Row seeded by an import: initial_value set, total kept in step (V5).
		$seed = $generated
			? "INSERT INTO `{$table}` (post_id, initial_value) VALUES (12, 40)"
			: "INSERT INTO `{$table}` (post_id, initial_value, total) VALUES (12, 40, 40)";
		$wpdb->query( $seed );
		$this->assertTrue( $direct->add( 12, self::day() ) );
		$this->assertTrue( $direct->add( 12, self::day() ) );
		$this->assertSame( array( 'initial_value' => '40', 'views' => '2', 'total' => '42' ), $this->row( $table, 12 ) );

		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE total <> initial_value + views" ) );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	public static function modes(): array {
		return array(
			'generated total' => array( true ),
			'fallback total'  => array( false ),
		);
	}

	/** V8, V25: one view is one transaction of three upserts (counts, days, months) and nothing else. */
	public function test_one_view_is_one_transaction_of_three_upserts(): void {
		[ $direct, $table ] = $this->writer( true );
		$direct->add( 20, self::day() ); // Warm the per-request column-mode cache.

		$queries = array();
		$spy     = static function ( string $q ) use ( &$queries ): string {
			if ( 1 === preg_match( '/^\s*(START TRANSACTION|COMMIT|ROLLBACK|INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
				$queries[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$this->assertTrue( $direct->add( 21, self::day() ) );
		remove_filter( 'query', $spy );

		$this->assertCount( 5, $queries );
		$this->assertSame( 'START TRANSACTION', $queries[0] );
		$this->assertStringStartsWith( "INSERT INTO `{$table}` ", $queries[1] );
		$this->assertStringStartsWith( "INSERT INTO `{$table}_days` ", $queries[2] );
		$this->assertStringStartsWith( "INSERT INTO `{$table}_months` ", $queries[3] );
		$this->assertSame( 'COMMIT', $queries[4] );
		$this->assertStringNotContainsString( 'postmeta', implode( ' ', $queries ) );
		$this->assertStringNotContainsString( 'options', implode( ' ', $queries ) );
		$this->assertSame( array(), get_post_meta( 21 ) );
	}

	/** @dataProvider modes */
	public function test_view_lands_on_its_day_and_month( bool $generated ): void {
		global $wpdb;
		[ $direct, $table ] = $this->writer( $generated );

		$this->assertTrue( $direct->add( 50, self::day() ) );
		$this->assertTrue( $direct->add( 50, self::day() ) );
		$this->assertTrue( $direct->add( 50, Day::from_key( '20261130' ) ) );

		$this->assertSame(
			array(
				array( '2026-11-30', '1' ),
				array( '2026-12-22', '2' ),
			),
			array_map( 'array_values', (array) $wpdb->get_results( "SELECT `day`, views FROM `{$table}_days` WHERE post_id = 50 ORDER BY `day`", ARRAY_A ) )
		);
		$this->assertSame(
			array(
				array( '2026-11-01', '1' ),
				array( '2026-12-01', '2' ),
			),
			array_map( 'array_values', (array) $wpdb->get_results( "SELECT `month`, views FROM `{$table}_months` WHERE post_id = 50 ORDER BY `month`", ARRAY_A ) )
		);
		$this->assertSame( '3', $this->row( $table, 50 )['views'] );
	}

	/** V25: a failed write leaves nothing in any table, returns false and prints nothing. */
	public function test_failed_write_returns_false_silently_and_logs(): void {
		global $wpdb;
		$break = static fn ( string $q ): string => str_contains( $q, '_months`' ) && str_starts_with( $q, 'INSERT' ) ? 'INSERT INTO lvc_no_such_table (x) VALUES (1)' : $q;
		add_filter( 'query', $break );
		[ $direct, $table ] = $this->writer( true );

		ob_start();
		$ok  = $direct->add( 30, self::day() );
		$out = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertFalse( $ok );
		$this->assertSame( '', $out, 'no wpdb error HTML printed' );
		$this->assertStringContainsString( '[lvc] write of 1 posts failed, rolled back', (string) file_get_contents( $this->log_file ) );
		$this->assertNull( $this->row( $table, 30 ), 'counts upsert rolled back with the months upsert' );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}_days` WHERE post_id = 30" ) );
	}

	public function test_non_positive_id_writes_nothing(): void {
		global $wpdb;
		[ $direct, $table ] = $this->writer( true );
		$before = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );

		$this->assertFalse( $direct->add( 0, self::day() ) );
		$this->assertFalse( $direct->add( -5, self::day() ) );
		$this->assertSame( $before, $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) );
	}

	public function test_shared_instance(): void {
		$this->assertSame( LVC\direct(), LVC\direct() );
	}
}
