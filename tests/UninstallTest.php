<?php
declare(strict_types=1);

use LVC\Config;
use LVC\RedisBuffer;
use LVC\Schema;
use LVC\Uninstaller;

final class UninstallTest extends WP_UnitTestCase {

	private const PROBE = 'wptests_lvc_uninstall_probe';

	private Redis $own;

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
		// Real DDL: DROP TABLE must act on a real table, as in SchemaTest.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_probe();

		$this->own = new Redis();
		$this->own->connect( self::host(), 6379, 1.0 );
		$this->own->select( 15 );
		$this->own->del( Uninstaller::REDIS_KEYS );

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$this->old_log  = (string) ini_set( 'error_log', $this->log_file );
	}

	public function tear_down(): void {
		$this->own->del( Uninstaller::REDIS_KEYS );
		$this->own->close();
		ini_set( 'error_log', $this->old_log );
		@unlink( $this->log_file );
		parent::tear_down();
		$this->drop_probe();
		update_option( Schema::OPTION, Schema::VERSION );
	}

	private function drop_probe(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . self::PROBE . '`, `' . self::PROBE . '_days`, `' . self::PROBE . '_months`, `' . self::PROBE . '_targets`, `' . self::PROBE . '_click_days`, `' . self::PROBE . '_click_months`' );
	}

	private static function host(): string {
		return getenv( 'LVC_TEST_REDIS_HOST' ) ?: 'redis';
	}

	/** Installed probe table with one row, pending Redis counts and a scheduled flush. */
	private function uninstaller( mixed $drop ): Uninstaller {
		global $wpdb;
		$constants = array(
			'LVC_BACKEND'                 => 'redis',
			'LVC_REDIS_HOST'              => self::host(),
			'LVC_DROP_TABLE_ON_UNINSTALL' => $drop,
		);
		$config = new Config( static fn ( string $n ): mixed => $constants[ $n ] ?? null, true );
		$schema = new Schema( $wpdb, self::PROBE );
		$this->assertTrue( $schema->install() );
		$wpdb->query( 'INSERT INTO `' . self::PROBE . '` (post_id, initial_value, views) VALUES (5, 40, 2)' );
		$wpdb->query( 'INSERT INTO `' . self::PROBE . "_days` (`day`, post_id, views) VALUES ('2026-12-22', 5, 2)" );
		$wpdb->query( 'INSERT INTO `' . self::PROBE . "_months` (`month`, post_id, views) VALUES ('2026-12-01', 5, 2)" );
		$wpdb->query( 'INSERT INTO `' . self::PROBE . "_targets` (target, kind, url, clicks) VALUES (UNHEX(MD5('a')), 2, 'https://other.com/a', 1)" );
		$wpdb->query( 'INSERT INTO `' . self::PROBE . "_click_days` (`day`, target, post_id, clicks) VALUES ('2026-12-22', UNHEX(MD5('a')), 5, 1)" );
		$wpdb->query( 'INSERT INTO `' . self::PROBE . "_click_months` (`month`, target, post_id, clicks) VALUES ('2026-12-01', UNHEX(MD5('a')), 5, 1)" );
		$this->own->hSet( RedisBuffer::PENDING, '5', 3 );
		wp_schedule_event( time() + 60, 'lvc_interval', 'lvc_flush' );

		return new Uninstaller( $config, $wpdb, $schema, new RedisBuffer( $config ) );
	}

	private function probe_exists( string $suffix = '' ): bool {
		global $wpdb;
		$table = self::PROBE . $suffix;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/** @return array<string, array{0: mixed}> */
	public static function keep_values(): array {
		return array(
			'undefined'      => array( null ),
			'false'          => array( false ),
			'string "false"' => array( 'false' ),
			'0'              => array( 0 ),
			'garbage'        => array( 'yes please' ),
		);
	}

	/** @dataProvider keep_values */
	public function test_keeps_table_rows_marker_and_buffer_by_default( mixed $drop ): void {
		global $wpdb;
		$uninstaller = $this->uninstaller( $drop );

		$this->assertFalse( $uninstaller->run() );

		$this->assertTrue( $this->probe_exists() );
		$this->assertSame( '42', $wpdb->get_var( 'SELECT total FROM `' . self::PROBE . '` WHERE post_id = 5' ) );
		$this->assertSame( '2', $wpdb->get_var( 'SELECT views FROM `' . self::PROBE . '_days` WHERE post_id = 5' ), 'history kept too (V20)' );
		$this->assertSame( '2', $wpdb->get_var( 'SELECT views FROM `' . self::PROBE . '_months` WHERE post_id = 5' ) );
		foreach ( array( '_targets', '_click_days', '_click_months' ) as $suffix ) {
			$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::PROBE . "{$suffix}`" ), "{$suffix} kept (V40)" );
		}
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ), 'marker kept: reinstall does not reseed (V22)' );
		$this->assertSame( '3', $this->own->hGet( RedisBuffer::PENDING, '5' ) );
		$this->assertFalse( wp_next_scheduled( 'lvc_flush' ) );
	}

	/** @return array<string, array{0: mixed}> */
	public static function drop_values(): array {
		return array(
			'true'          => array( true ),
			'1'             => array( 1 ),
			'string "true"' => array( 'true' ),
		);
	}

	/** @dataProvider drop_values */
	public function test_drops_table_marker_and_redis_keys_when_asked( mixed $drop ): void {
		$uninstaller = $this->uninstaller( $drop );
		$this->own->hSet( 'lvc:flushing', '6', 1 );
		$this->own->set( 'lvc:flush_lock', 'x' );

		$this->assertTrue( $uninstaller->run() );

		$this->assertFalse( $this->probe_exists() );
		$this->assertFalse( $this->probe_exists( '_days' ) );
		$this->assertFalse( $this->probe_exists( '_months' ) );
		$this->assertFalse( $this->probe_exists( '_targets' ), 'six tables dropped (V40)' );
		$this->assertFalse( $this->probe_exists( '_click_days' ) );
		$this->assertFalse( $this->probe_exists( '_click_months' ) );
		$this->assertFalse( get_option( Schema::OPTION ) );
		$this->assertSame( 0, (int) $this->own->exists( Uninstaller::REDIS_KEYS ) );
		$this->assertFalse( wp_next_scheduled( 'lvc_flush' ) );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	public function test_failed_drop_keeps_marker_and_logs(): void {
		$uninstaller = $this->uninstaller( true );
		$break       = static fn ( string $q ): string => str_starts_with( $q, 'DROP TABLE IF EXISTS `' . self::PROBE ) ? 'DROP TABLE lvc broken syntax' : $q;
		add_filter( 'query', $break );
		ob_start();
		$this->assertFalse( $uninstaller->run() );
		$this->assertSame( '', ob_get_clean() );
		remove_filter( 'query', $break );

		$this->assertTrue( $this->probe_exists() );
		$this->assertTrue( $this->probe_exists( '_days' ) );
		$this->assertTrue( $this->probe_exists( '_months' ) );
		$this->assertTrue( $this->probe_exists( '_targets' ) );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
		$this->assertSame( '3', $this->own->hGet( RedisBuffer::PENDING, '5' ) );
		$this->assertStringContainsString( '[lvc] uninstall: dropping ' . self::PROBE . ', ' . self::PROBE . '_days, ' . self::PROBE . '_months, ' . self::PROBE . '_targets, ' . self::PROBE . '_click_days, ' . self::PROBE . '_click_months failed', (string) file_get_contents( $this->log_file ) );
	}
}
