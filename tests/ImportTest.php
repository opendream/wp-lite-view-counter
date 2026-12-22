<?php
declare(strict_types=1);

use LVC\Importer;
use LVC\Schema;

final class ImportTest extends WP_UnitTestCase {

	private const PROBE = 'wptests_lvc_import_probe';

	/** Another counter's table, named like ours: unqualified `views` or `total` would be ambiguous. */
	private const SRC = 'wptests_old_view_counts';

	private string $pvc = '';

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		// Real DDL, as in SchemaTest: probe and PVC tables must be visible to SHOW COLUMNS.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->pvc = $wpdb->prefix . 'post_views';
		$this->drop_tables();
		delete_option( Schema::OPTION );

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$this->old_log  = (string) ini_set( 'error_log', $this->log_file );
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->old_log );
		@unlink( $this->log_file );
		unregister_post_type( 'book' );
		// Roll back first: DDL commits the open transaction, which would keep this test's rows.
		parent::tear_down();
		$this->drop_tables();
		update_option( Schema::OPTION, Schema::VERSION );
	}

	private function drop_tables(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::PROBE . '`, `' . self::PROBE . '_days`, `' . self::PROBE . '_months`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::SRC . '`' );
		$wpdb->query( "DROP TABLE IF EXISTS `{$this->pvc}`" );
	}

	/** PVC's own table definition. */
	private function create_pvc(): void {
		global $wpdb;
		$wpdb->query(
			"CREATE TABLE `{$this->pvc}` (
				id bigint unsigned NOT NULL,
				type tinyint(1) unsigned NOT NULL,
				period varchar(8) NOT NULL,
				count bigint unsigned NOT NULL,
				PRIMARY KEY (type, period, id),
				UNIQUE INDEX id_type_period_count (id, type, period, count),
				INDEX type_period_count (type, period, count)
			)"
		);
	}

	private function pvc_row( int $id, int $count, int $type = 4, string $period = 'total' ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "REPLACE INTO `{$this->pvc}` (id, type, period, count) VALUES (%d, %d, %s, %d)", $id, $type, $period, $count ) );
	}

	/** @return array{0: Importer, 1: string} importer and its counts table */
	private function importer( bool $generated ): array {
		global $wpdb;
		$schema = new Schema( $wpdb, self::PROBE );
		$this->assertTrue( $schema->install( $generated ) );
		$this->assertSame( $generated, $schema->total_is_generated() );
		return array( new Importer( $wpdb, $schema, $this->pvc ), self::PROBE );
	}

	/** @return array<int, array{initial_value: string, views: string, total: string}> */
	private function rows( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT post_id, initial_value, views, total FROM `{$table}` ORDER BY post_id", ARRAY_A ) as $r ) {
			$out[ (int) $r['post_id'] ] = array( 'initial_value' => $r['initial_value'], 'views' => $r['views'], 'total' => $r['total'] );
		}
		return $out;
	}

	private function assert_total_invariant( string $table ): void {
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE total <> initial_value + views" ) );
	}

	public static function modes(): array {
		return array(
			'generated total' => array( true ),
			'fallback total'  => array( false ),
		);
	}

	/** @dataProvider modes */
	public function test_imports_counted_existing_posts_into_initial_value_only( bool $generated ): void {
		global $wpdb;
		register_post_type( 'book', array( 'public' => true ) );
		[ $importer, $table ] = $this->importer( $generated );
		$this->create_pvc();

		$a     = self::factory()->post->create();
		$b     = self::factory()->post->create();
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$book  = self::factory()->post->create( array( 'post_type' => 'book' ) );
		$gone  = $book + 1000;

		$this->pvc_row( $a, 100 );
		$this->pvc_row( $a, 5, 0, '20261216' ); // Daily row: not a lifetime total.
		$this->pvc_row( $a, 9, 4, '202612' );   // Wrong period.
		$this->pvc_row( $b, 50 );
		$this->pvc_row( $draft, 3 );
		$this->pvc_row( $page, 30 );
		$this->pvc_row( $book, 20 );
		$this->pvc_row( $gone, 10 );

		// b already has counted views; the import must not touch them (V4).
		$seed = $generated
			? "INSERT INTO `{$table}` (post_id, views) VALUES ({$b}, 7)"
			: "INSERT INTO `{$table}` (post_id, views, total) VALUES ({$b}, 7, 7)";
		$wpdb->query( $seed );

		$this->assertSame( 3, $importer->pvc() );
		$expected = array(
			$a     => array( 'initial_value' => '100', 'views' => '0', 'total' => '100' ),
			$b     => array( 'initial_value' => '50', 'views' => '7', 'total' => '57' ),
			$draft => array( 'initial_value' => '3', 'views' => '0', 'total' => '3' ),
		);
		$this->assertSame( $expected, $this->rows( $table ) );
		$this->assert_total_invariant( $table );

		// Rerun: same table (V16).
		$this->assertSame( 3, $importer->pvc() );
		$this->assertSame( $expected, $this->rows( $table ) );

		// New source numbers replace initial_value only; views stay.
		$this->pvc_row( $b, 80 );
		$this->assertSame( 3, $importer->pvc() );
		$this->assertSame( array( 'initial_value' => '80', 'views' => '7', 'total' => '87' ), $this->rows( $table )[ $b ] );
		$this->assert_total_invariant( $table );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	public function test_counted_types_follow_the_filter(): void {
		register_post_type( 'book', array( 'public' => true ) );
		[ $importer, $table ] = $this->importer( true );
		$this->create_pvc();
		$post = self::factory()->post->create();
		$book = self::factory()->post->create( array( 'post_type' => 'book' ) );
		$this->pvc_row( $post, 4 );
		$this->pvc_row( $book, 6 );

		$only_books = static fn (): array => array( 'book' );
		add_filter( 'lvc_post_types', $only_books );
		$imported = $importer->pvc();
		remove_filter( 'lvc_post_types', $only_books );

		$this->assertSame( 1, $imported );
		$this->assertSame( array( $book ), array_keys( $this->rows( $table ) ) );
	}

	public function test_missing_pvc_table_throws_and_seed_skips(): void {
		[ $importer, $table ] = $this->importer( true );

		$this->assertFalse( $importer->pvc_table_exists() );
		$this->assertTrue( $importer->seed(), 'no PVC table: nothing to seed, step succeeds (V22)' );
		$this->assertSame( array(), $this->rows( $table ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( "Post Views Counter table {$this->pvc} not found" );
		$importer->pvc();
	}

	/** Probe schema wired like the real factory: seed runs inside install. */
	private function seeding_schema( bool $generated = true ): Schema {
		global $wpdb;
		$schema = null;
		$schema = new Schema(
			$wpdb,
			self::PROBE,
			function () use ( &$schema, $wpdb ): bool {
				return ( new Importer( $wpdb, $schema, $this->pvc ) )->seed();
			}
		);
		return $schema;
	}

	public function test_fresh_install_seeds_then_saves_marker_and_never_reseeds(): void {
		$this->create_pvc();
		$post = self::factory()->post->create();
		$this->pvc_row( $post, 42 );

		$schema = $this->seeding_schema();
		$this->assertTrue( $schema->ensure() );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
		$this->assertSame( array( $post => array( 'initial_value' => '42', 'views' => '0', 'total' => '42' ) ), $this->rows( self::PROBE ) );

		// Marker saved: later installs do not import again (V22).
		$this->pvc_row( $post, 99 );
		$this->assertTrue( $this->seeding_schema()->ensure() );
		$this->assertSame( '42', $this->rows( self::PROBE )[ $post ]['initial_value'] );
	}

	/** V28: marker `1` + a PVC table holding other numbers → upgrade keeps `initial_value`, adds the history tables. */
	public function test_upgrade_from_marker_1_does_not_reseed_initial_value(): void {
		global $wpdb;
		$this->create_pvc();
		$post = self::factory()->post->create();
		$this->pvc_row( $post, 42 );
		$schema = $this->seeding_schema();
		$this->assertTrue( $schema->ensure() );
		$this->assertSame( '42', $this->rows( self::PROBE )[ $post ]['initial_value'] );

		// A v1 site: marker 1, no history tables, `initial_value` edited since, PVC table still there with other numbers.
		$wpdb->query( 'DROP TABLE `' . $schema->days_table() . '`, `' . $schema->months_table() . '`' );
		$wpdb->query( 'UPDATE `' . self::PROBE . "` SET initial_value = 77 WHERE post_id = {$post}" );
		$this->pvc_row( $post, 500 );
		update_option( Schema::OPTION, '1' );

		$this->assertTrue( $this->seeding_schema()->ensure() );

		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
		$this->assertSame( '77', $this->rows( self::PROBE )[ $post ]['initial_value'] );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $schema->days_table() . '`' ), 'days table exists, empty' );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $schema->months_table() . '`' ), 'months table exists, empty' );
	}

	/** V31: seed and imports write `initial_value` only, never history. */
	public function test_imports_and_seed_touch_no_history(): void {
		global $wpdb;
		$this->create_pvc();
		$this->create_src();
		$post = self::factory()->post->create();
		$this->pvc_row( $post, 42 );
		$this->src_row( $post, 12 );

		$schema = $this->seeding_schema();
		$this->assertTrue( $schema->ensure(), 'seed' );
		$importer = new Importer( $wpdb, $schema, $this->pvc );
		$this->assertSame( 1, $importer->pvc() );
		$this->assertSame( 1, $importer->table( self::SRC, 'post_id', 'total' ) );

		$this->assertSame( '12', $this->rows( self::PROBE )[ $post ]['initial_value'] );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $schema->days_table() . '`' ) );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $schema->months_table() . '`' ) );
	}

	/** @dataProvider modes */
	public function test_install_without_pvc_table_saves_marker( bool $generated ): void {
		$this->assertTrue( $this->seeding_schema()->install( $generated ) );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
		$this->assertSame( array(), $this->rows( self::PROBE ) );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	public function test_seed_failure_leaves_marker_unset_then_retries(): void {
		$this->create_pvc();
		$post = self::factory()->post->create();
		$this->pvc_row( $post, 42 );

		$break = static fn ( string $q ): string => str_starts_with( ltrim( $q ), 'INSERT INTO `' . self::PROBE . '`' ) && str_contains( $q, 'SELECT pv.id' )
			? 'INSERT INTO lvc_no_such_table (x) VALUES (1)'
			: $q;
		add_filter( 'query', $break );

		ob_start();
		$this->assertFalse( $this->seeding_schema()->ensure() );
		$this->assertSame( '', ob_get_clean(), 'no wpdb error HTML printed' );
		remove_filter( 'query', $break );

		$this->assertFalse( get_option( Schema::OPTION ) );
		$this->assertStringContainsString( '[lvc] install seed from PVC failed: PVC import failed:', (string) file_get_contents( $this->log_file ) );
		$this->assertSame( array(), $this->rows( self::PROBE ) );

		$this->assertTrue( $this->seeding_schema()->ensure(), 'next request retries' );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
		$this->assertSame( '42', $this->rows( self::PROBE )[ $post ]['initial_value'] );
	}

	private function create_src(): void {
		global $wpdb;
		$wpdb->query(
			'CREATE TABLE `' . self::SRC . '` (
				post_id bigint unsigned NOT NULL PRIMARY KEY,
				initial_value bigint NOT NULL DEFAULT 0,
				views bigint NOT NULL DEFAULT 0,
				total bigint NULL
			)'
		);
	}

	private function src_row( int $id, ?int $total ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . self::SRC . '` (post_id, views, total) VALUES (%d, 1, ' . ( null === $total ? 'NULL' : '%d' ) . ')', ...( null === $total ? array( $id ) : array( $id, $total ) ) ) );
	}

	/** @dataProvider modes */
	public function test_table_import_copies_value_column_into_initial_value_only( bool $generated ): void {
		global $wpdb;
		[ $importer, $table ] = $this->importer( $generated );
		$this->create_src();

		$a     = self::factory()->post->create();
		$b     = self::factory()->post->create();
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$null  = self::factory()->post->create();
		$neg   = self::factory()->post->create();
		$gone  = $neg + 1000;

		$this->src_row( $a, 100 );
		$this->src_row( $b, 50 );
		$this->src_row( $draft, 3 );
		$this->src_row( $page, 30 );  // Not a counted type.
		$this->src_row( $gone, 10 );  // Post no longer exists.
		$this->src_row( $null, null ); // V23: NULL skipped.
		$this->src_row( $neg, -5 );   // V23: below 0 skipped.

		$seed = $generated
			? "INSERT INTO `{$table}` (post_id, views) VALUES ({$b}, 7)"
			: "INSERT INTO `{$table}` (post_id, views, total) VALUES ({$b}, 7, 7)";
		$wpdb->query( $seed );

		$this->assertSame( 3, $importer->table( self::SRC, 'post_id', 'total' ) );
		$expected = array(
			$a     => array( 'initial_value' => '100', 'views' => '0', 'total' => '100' ),
			$b     => array( 'initial_value' => '50', 'views' => '7', 'total' => '57' ),
			$draft => array( 'initial_value' => '3', 'views' => '0', 'total' => '3' ),
		);
		$this->assertSame( $expected, $this->rows( $table ) );
		$this->assert_total_invariant( $table );

		// Rerun: same table (V16).
		$this->assertSame( 3, $importer->table( self::SRC, 'post_id', 'total' ) );
		$this->assertSame( $expected, $this->rows( $table ) );

		// New source value replaces initial_value only; views stay (V4).
		$this->src_row( $b, 80 );
		$this->assertSame( 3, $importer->table( self::SRC, 'post_id', 'total' ) );
		$this->assertSame( array( 'initial_value' => '80', 'views' => '7', 'total' => '87' ), $this->rows( $table )[ $b ] );
		$this->assert_total_invariant( $table );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	public static function bad_identifiers(): array {
		$ok = self::SRC;
		return array(
			'table with ;'        => array( "{$ok}; DROP TABLE x", 'post_id', 'total', 'table name' ),
			'table with -'        => array( 'old-counts', 'post_id', 'total', 'table name' ),
			'table with backtick' => array( "{$ok}`", 'post_id', 'total', 'table name' ),
			'table too long'      => array( str_repeat( 'a', 65 ), 'post_id', 'total', 'table name' ),
			'empty table'         => array( '', 'post_id', 'total', 'table name' ),
			'id column space'     => array( $ok, 'post id', 'total', 'id column' ),
			'value column dot'    => array( $ok, 'post_id', 'src.total', 'value column' ),
			'empty value column'  => array( $ok, 'post_id', '', 'value column' ),
		);
	}

	/** @dataProvider bad_identifiers */
	public function test_table_import_rejects_bad_identifiers_before_any_query( string $src, string $id, string $value, string $label ): void {
		[ $importer ] = $this->importer( true );
		$queries      = 0;
		$count        = static function ( string $q ) use ( &$queries ): string {
			++$queries;
			return $q;
		};
		add_filter( 'query', $count );
		try {
			$importer->table( $src, $id, $value );
			$this->fail( 'expected RuntimeException' );
		} catch ( RuntimeException $e ) {
			$this->assertStringStartsWith( "Invalid {$label} ", $e->getMessage() );
		} finally {
			remove_filter( 'query', $count );
		}
		$this->assertSame( 0, $queries, 'V23: error before any query' );
	}

	public function test_table_import_missing_table_or_column_errors_without_writes(): void {
		[ $importer, $table ] = $this->importer( true );
		$post = self::factory()->post->create();

		ob_start();
		try {
			$importer->table( 'wptests_no_such_table', 'post_id', 'total' );
			$this->fail( 'expected RuntimeException' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Table wptests_no_such_table not found', $e->getMessage() );
		}

		$this->create_src();
		$this->src_row( $post, 9 );
		$cases = array(
			array( 'post_id', 'count', 'Column count not found in table ' . self::SRC ),
			array( 'pos__id', 'total', 'Column pos__id not found in table ' . self::SRC ), // LIKE would match post_id.
		);
		foreach ( $cases as [ $id, $value, $message ] ) {
			try {
				$importer->table( self::SRC, $id, $value );
				$this->fail( "expected RuntimeException for {$id}/{$value}" );
			} catch ( RuntimeException $e ) {
				$this->assertSame( $message, $e->getMessage() );
			}
		}
		$this->assertSame( '', ob_get_clean(), 'no wpdb error HTML printed' );
		$this->assertSame( array(), $this->rows( $table ) );
	}

	public function test_table_import_column_names_are_case_insensitive(): void {
		[ $importer, $table ] = $this->importer( true );
		$this->create_src();
		$post = self::factory()->post->create();
		$this->src_row( $post, 12 );

		$this->assertSame( 1, $importer->table( self::SRC, 'POST_ID', 'Total' ) );
		$this->assertSame( '12', $this->rows( $table )[ $post ]['initial_value'] );
	}

	public function test_real_schema_factory_seeds_on_install(): void {
		global $wpdb;
		$this->create_pvc();
		$post = self::factory()->post->create();
		$this->pvc_row( $post, 17 );

		$this->assertTrue( LVC\schema()->ensure() );
		$this->assertSame( '17', $wpdb->get_var( $wpdb->prepare( 'SELECT initial_value FROM `' . LVC\schema()->table() . '` WHERE post_id = %d', $post ) ) );
		$this->assertSame( LVC\importer(), LVC\importer() );
	}
}
