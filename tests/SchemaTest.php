<?php
declare(strict_types=1);

use LVC\Schema;

final class SchemaTest extends WP_UnitTestCase {

	private const TABLE = 'wptests_lvc_schema_probe';

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
		// Real DDL, so the probe table is visible to SHOW COLUMNS and its metadata is real.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_probe();
		delete_option( Schema::OPTION );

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
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::TABLE . '`, `' . self::TABLE . '_days`, `' . self::TABLE . '_months`' );
	}

	private function schema(): Schema {
		global $wpdb;
		return new Schema( $wpdb, self::TABLE );
	}

	/** @return array<string, array<string, string>> */
	private function columns(): array {
		global $wpdb;
		$out        = array();
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = $wpdb->get_results( 'SHOW COLUMNS FROM `' . self::TABLE . '`', ARRAY_A );
		$wpdb->suppress_errors( $suppressed );
		foreach ( (array) $rows as $col ) {
			$out[ $col['Field'] ] = $col;
		}
		return $out;
	}

	private function has_index_on_total(): bool {
		global $wpdb;
		return array() !== (array) $wpdb->get_results( 'SHOW INDEX FROM `' . self::TABLE . "` WHERE Column_name = 'total'" );
	}

	public function test_installs_on_plugins_loaded_with_real_table(): void {
		global $wpdb;

		$this->assertGreaterThan( 0, did_action( 'plugins_loaded' ) );
		$this->assertSame( $wpdb->prefix . 'lite_view_counts', LVC\schema()->table() );
		$this->assertContains( LVC\schema()->table(), $wpdb->get_col( 'SHOW TABLES' ), 'bootstrap created the real table' );
		$this->assertTrue( LVC\schema()->total_is_generated(), 'MySQL 8 harness uses the generated column' );
		$this->assertTrue( LVC\schema()->ensure() );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
	}

	/** @return array<string, array<string, string>> */
	private function columns_of( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A ) as $col ) {
			$out[ $col['Field'] ] = $col;
		}
		return $out;
	}

	/** @return array<string, string[]> index name → columns in order */
	private function indexes_of( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A ) as $i ) {
			$out[ $i['Key_name'] ][ (int) $i['Seq_in_index'] ] = $i['Column_name'];
		}
		return array_map( static function ( array $cols ): array {
			ksort( $cols );
			return array_values( $cols );
		}, $out );
	}

	/** C7, V15: install creates the counts table and both history tables, named after the counts table. */
	public function test_install_creates_history_tables(): void {
		$schema = $this->schema();

		$this->assertSame( self::TABLE . '_days', $schema->days_table() );
		$this->assertSame( self::TABLE . '_months', $schema->months_table() );
		$this->assertTrue( $schema->install() );
		$this->assertSame( '2', Schema::VERSION );

		$days = $this->columns_of( $schema->days_table() );
		$this->assertSame( array( 'day', 'post_id', 'views' ), array_keys( $days ) );
		$this->assertSame( 'date', $days['day']['Type'] );
		$this->assertSame( 'bigint unsigned', $days['post_id']['Type'] );
		$this->assertSame( 'int unsigned', $days['views']['Type'] );
		$this->assertSame(
			array( 'PRIMARY' => array( 'post_id', 'day' ), 'day_post' => array( 'day', 'post_id', 'views' ) ),
			$this->indexes_of( $schema->days_table() )
		);

		$months = $this->columns_of( $schema->months_table() );
		$this->assertSame( array( 'month', 'post_id', 'views' ), array_keys( $months ) );
		$this->assertSame( 'date', $months['month']['Type'] );
		$this->assertSame( 'bigint unsigned', $months['post_id']['Type'] );
		$this->assertSame( 'bigint unsigned', $months['views']['Type'] );
		$this->assertSame(
			array( 'PRIMARY' => array( 'post_id', 'month' ), 'month_post' => array( 'month', 'post_id', 'views' ) ),
			$this->indexes_of( $schema->months_table() )
		);
	}

	public function test_real_schema_has_history_tables(): void {
		global $wpdb;
		$tables = $wpdb->get_col( 'SHOW TABLES' );

		$this->assertContains( LVC\schema()->days_table(), $tables );
		$this->assertContains( LVC\schema()->months_table(), $tables );
		$this->assertSame( $wpdb->prefix . 'lite_view_counts_days', LVC\schema()->days_table() );
	}

	/** V28: marker `1` (v1 install) → upgrade creates the history tables, keeps rows, and never runs the seed. */
	public function test_upgrade_from_marker_1_creates_tables_without_seeding(): void {
		global $wpdb;
		$seeded = 0;
		$schema = new Schema(
			$wpdb,
			self::TABLE,
			static function () use ( &$seeded ): bool {
				++$seeded;
				return true;
			}
		);
		$this->assertTrue( $schema->install() );
		$this->assertSame( 1, $seeded, 'fresh install (marker unset) seeds' );

		// Back to a v1 site: no history tables, marker 1, counted rows present.
		$wpdb->query( 'DROP TABLE `' . $schema->days_table() . '`, `' . $schema->months_table() . '`' );
		$wpdb->query( 'INSERT INTO `' . self::TABLE . '` (post_id, initial_value, views) VALUES (9, 40, 2)' );
		update_option( Schema::OPTION, '1' );

		$this->assertTrue( $schema->ensure() );

		$this->assertSame( 1, $seeded, 'upgrade never seeds' );
		$this->assertSame( '2', get_option( Schema::OPTION ) );
		$this->assertSame( '42', $wpdb->get_var( 'SELECT total FROM `' . self::TABLE . '` WHERE post_id = 9' ) );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $schema->days_table() . '`' ) );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $schema->months_table() . '`' ) );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	/** V15: the marker waits for every table; a failing history table is retried next request. */
	public function test_history_table_failure_leaves_marker_unset_then_retries(): void {
		$break = static fn ( string $q ): string => str_contains( $q, self::TABLE . '_months' ) && str_starts_with( ltrim( $q ), 'CREATE' )
			? 'CREATE TABLE `' . self::TABLE . '_months` (broken'
			: $q;
		add_filter( 'query', $break );

		ob_start();
		$this->assertFalse( $this->schema()->ensure() );
		$this->assertSame( '', ob_get_clean(), 'no wpdb error HTML printed' );
		$this->assertFalse( get_option( Schema::OPTION ) );
		$this->assertStringContainsString( '[lvc] schema install failed for ' . self::TABLE . '_months', (string) file_get_contents( $this->log_file ) );

		remove_filter( 'query', $break );
		$this->assertTrue( $this->schema()->ensure() );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
	}

	public function test_generated_install_keeps_total_equal_to_sum(): void {
		global $wpdb;
		$schema = $this->schema();

		$this->assertTrue( $schema->install( true ) );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );

		$cols = $this->columns();
		$this->assertSame( array( 'post_id', 'initial_value', 'views', 'total' ), array_keys( $cols ) );
		$this->assertSame( 'PRI', $cols['post_id']['Key'] );
		$this->assertStringContainsStringIgnoringCase( 'GENERATED', $cols['total']['Extra'] );
		$this->assertTrue( $this->has_index_on_total() );
		$this->assertTrue( $schema->total_is_generated() );

		$wpdb->query( 'INSERT INTO `' . self::TABLE . '` (post_id, initial_value, views) VALUES (7, 40, 2)' );
		$wpdb->query( 'UPDATE `' . self::TABLE . '` SET views = views + 5 WHERE post_id = 7' );
		$this->assertSame( '47', $wpdb->get_var( 'SELECT total FROM `' . self::TABLE . '` WHERE post_id = 7' ) );

		$wpdb->query( 'INSERT INTO `' . self::TABLE . '` (post_id) VALUES (8)' );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT total FROM `' . self::TABLE . '` WHERE post_id = 8' ) );
	}

	public function test_fallback_install_has_plain_indexed_total(): void {
		$schema = $this->schema();

		$this->assertTrue( $schema->install( false ) );

		$cols = $this->columns();
		$this->assertStringNotContainsStringIgnoringCase( 'GENERATED', $cols['total']['Extra'] );
		$this->assertSame( '0', $cols['total']['Default'] );
		$this->assertTrue( $this->has_index_on_total() );
		$this->assertFalse( $schema->total_is_generated() );
	}

	public function test_rerun_is_idempotent_and_keeps_rows(): void {
		global $wpdb;
		$schema = $this->schema();

		$this->assertTrue( $schema->install() );
		$wpdb->query( 'INSERT INTO `' . self::TABLE . '` (post_id, views) VALUES (3, 9)' );

		delete_option( Schema::OPTION );
		$this->assertTrue( $schema->install() );
		$this->assertTrue( $schema->ensure() );
		$this->assertSame( '9', $wpdb->get_var( 'SELECT total FROM `' . self::TABLE . '` WHERE post_id = 3' ) );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	public function test_forced_create_failure_leaves_version_unset_then_retries(): void {
		$break = static fn ( string $q ): string => str_contains( $q, self::TABLE ) && str_starts_with( ltrim( $q ), 'CREATE' )
			? 'CREATE TABLE `' . self::TABLE . '` (broken'
			: $q;
		add_filter( 'query', $break );

		ob_start();
		$this->assertFalse( $this->schema()->ensure() );
		$this->assertSame( '', ob_get_clean(), 'no wpdb error HTML printed' );
		$this->assertFalse( get_option( Schema::OPTION ) );
		$this->assertStringContainsString( '[lvc] schema install failed for ' . self::TABLE, (string) file_get_contents( $this->log_file ) );
		$this->assertSame( array(), $this->columns() );

		remove_filter( 'query', $break );
		$this->assertTrue( $this->schema()->ensure(), 'next request retries' );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
	}

	public function test_ensure_skips_ddl_when_marker_matches(): void {
		update_option( Schema::OPTION, Schema::VERSION );
		$ddl   = 0;
		$count = static function ( string $q ) use ( &$ddl ): string {
			if ( str_starts_with( ltrim( $q ), 'CREATE' ) ) {
				++$ddl;
			}
			return $q;
		};
		add_filter( 'query', $count );

		$this->assertTrue( $this->schema()->ensure() );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $ddl );
	}

	/** @dataProvider server_versions */
	public function test_supports_generated_columns( string $info, bool $expected ): void {
		$this->assertSame( $expected, Schema::supports_generated_columns( $info ) );
	}

	public static function server_versions(): array {
		return array(
			'mysql 8.0'             => array( '8.0.36', true ),
			'mysql 5.7.44'          => array( '5.7.44', true ),
			'mysql 5.7.44-log'      => array( '5.7.44-log', true ),
			'mysql 5.6'             => array( '5.6.51', false ),
			'mariadb prefixed 10.6' => array( '5.5.5-10.6.12-MariaDB', true ),
			'mariadb prefixed 10.1' => array( '5.5.5-10.1.48-MariaDB', false ),
			'mariadb 10.1'          => array( '10.1.48-MariaDB', false ),
			'mariadb 10.2'          => array( '10.2.44-MariaDB-1:10.2.44+maria~bionic', true ),
			'mariadb 11'            => array( '11.4.2-MariaDB-ubu2404', true ),
			'garbage'               => array( 'unknown', false ),
		);
	}

	public function test_table_name_override(): void {
		$cfg = static fn ( array $c ): LVC\Config => new LVC\Config( static fn ( string $n ): mixed => $c[ $n ] ?? null, false );

		$this->assertSame( 'wp_lite_view_counts', $cfg( array() )->table( 'wp_' ) );
		$this->assertSame( 'my_counts', $cfg( array( 'LVC_TABLE' => 'my_counts' ) )->table( 'wp_' ) );
		$this->assertSame( 'wp_lite_view_counts', $cfg( array( 'LVC_TABLE' => 'bad`; DROP' ) )->table( 'wp_' ) );
	}
}
