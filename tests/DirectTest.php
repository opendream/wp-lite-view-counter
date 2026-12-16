<?php
declare(strict_types=1);

use LVC\Direct;
use LVC\Schema;

final class DirectTest extends WP_UnitTestCase {

	private const PROBE = 'wptests_lvc_direct_probe';

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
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
	}

	private function drop_probe(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::PROBE . '`' );
	}

	/** @return array{0: Direct, 1: string} writer and its table */
	private function writer( bool $generated ): array {
		global $wpdb;
		if ( $generated ) {
			return array( new Direct( $wpdb, LVC\schema() ), LVC\schema()->table() );
		}
		$schema = new Schema( $wpdb, self::PROBE );
		$this->assertTrue( $schema->install( false ) );
		$this->assertFalse( $schema->total_is_generated() );
		return array( new Direct( $wpdb, $schema ), self::PROBE );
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

		$this->assertTrue( $direct->add( 11 ) );
		$this->assertSame( array( 'initial_value' => '0', 'views' => '1', 'total' => '1' ), $this->row( $table, 11 ) );

		$this->assertTrue( $direct->add( 11 ) );
		$this->assertSame( array( 'initial_value' => '0', 'views' => '2', 'total' => '2' ), $this->row( $table, 11 ) );

		// Row seeded by an import: initial_value set, total kept in step (V5).
		$seed = $generated
			? "INSERT INTO `{$table}` (post_id, initial_value) VALUES (12, 40)"
			: "INSERT INTO `{$table}` (post_id, initial_value, total) VALUES (12, 40, 40)";
		$wpdb->query( $seed );
		$this->assertTrue( $direct->add( 12 ) );
		$this->assertTrue( $direct->add( 12 ) );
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

	/** @dataProvider modes */
	public function test_one_view_is_exactly_one_write( bool $generated ): void {
		[ $direct, $table ] = $this->writer( $generated );
		$direct->add( 20 ); // Warm the per-request column-mode cache.

		$writes = array();
		$spy    = static function ( string $q ) use ( &$writes ): string {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
				$writes[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$this->assertTrue( $direct->add( 21 ) );
		remove_filter( 'query', $spy );

		$this->assertCount( 1, $writes );
		$this->assertStringContainsString( "`{$table}`", $writes[0] );
		$this->assertStringNotContainsString( 'postmeta', $writes[0] );
		$this->assertStringNotContainsString( 'options', $writes[0] );
		$this->assertSame( array(), get_post_meta( 21 ) );
	}

	public function test_failed_write_returns_false_silently_and_logs(): void {
		$break = static fn ( string $q ): string => str_contains( $q, 'ON DUPLICATE KEY' ) ? 'INSERT INTO lvc_no_such_table (x) VALUES (1)' : $q;
		add_filter( 'query', $break );
		[ $direct ] = $this->writer( true );

		ob_start();
		$ok = $direct->add( 30 );
		$out = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertFalse( $ok );
		$this->assertSame( '', $out, 'no wpdb error HTML printed' );
		$this->assertStringContainsString( '[lvc] direct write failed for post 30', (string) file_get_contents( $this->log_file ) );
	}

	public function test_non_positive_id_writes_nothing(): void {
		global $wpdb;
		[ $direct, $table ] = $this->writer( true );
		$before = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );

		$this->assertFalse( $direct->add( 0 ) );
		$this->assertFalse( $direct->add( -5 ) );
		$this->assertSame( $before, $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) );
	}

	public function test_shared_instance(): void {
		$this->assertSame( LVC\direct(), LVC\direct() );
	}
}
