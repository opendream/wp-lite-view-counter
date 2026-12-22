<?php
declare(strict_types=1);

use LVC\Cli;
use LVC\Config;
use LVC\CountsWriter;
use LVC\Flusher;
use LVC\Importer;
use LVC\RedisBuffer;

require_once __DIR__ . '/stubs/wp-cli.php';
require_once __DIR__ . '/support/IsolatesPluginTables.php';

/** Real Redis (db 15) and MySQL; WP_CLI output captured by the stub. */
final class CliTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const KEYS = array( RedisBuffer::PENDING, Flusher::FLUSHING, Flusher::LOCK );

	private Redis $own;

	private string $policy = 'noeviction';

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		$this->own = new Redis();
		$this->own->connect( self::host(), 6379, 1.0 );
		$this->own->select( 15 );
		$this->own->del( self::KEYS );
		$this->policy = (string) $this->own->config( 'GET', 'maxmemory-policy' )['maxmemory-policy'];
		WP_CLI::$out  = array();

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$this->old_log  = (string) ini_set( 'error_log', $this->log_file );
	}

	public function tear_down(): void {
		$this->own->config( 'SET', 'maxmemory-policy', $this->policy );
		$this->own->del( self::KEYS );
		$this->own->close();
		ini_set( 'error_log', $this->old_log );
		@unlink( $this->log_file );
		wp_clear_scheduled_hook( 'lvc_flush' );
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private static function host(): string {
		return getenv( 'LVC_TEST_REDIS_HOST' ) ?: 'redis';
	}

	/** @param array<string, mixed> $constants */
	private static function cli( array $constants = array( 'LVC_BACKEND' => 'redis' ) ): Cli {
		global $wpdb;
		$constants += array( 'LVC_REDIS_HOST' => self::host() );
		$config     = new Config( static fn ( string $n ): mixed => $constants[ $n ] ?? null, true );
		$buffer     = new RedisBuffer( $config );
		return new Cli( $config, $buffer, new Flusher( $config, $buffer, new CountsWriter( $wpdb, LVC\schema() ) ), LVC\importer(), LVC\schema(), $wpdb );
	}

	/** @return string[] lines of one kind */
	private static function out( string $kind ): array {
		$lines = array();
		foreach ( WP_CLI::$out as [ $k, $m ] ) {
			if ( $k === $kind ) {
				$lines[] = $m;
			}
		}
		return $lines;
	}

	/** Runs a command; returns the error message, or null when it did not error. */
	private static function cli_error( callable $command ): ?string {
		try {
			$command();
			return null;
		} catch ( WP_CLI_Stub_Exit $e ) {
			return $e->getMessage();
		}
	}

	private function table_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . LVC\schema()->table() . '`' );
	}

	public function test_status_redis_shows_pending_leftover_next_flush_and_rows(): void {
		global $wpdb;
		$this->own->hMSet( RedisBuffer::PENDING, array( '5:20261221' => 1, '5:20261222' => 2, '6' => 4, 'abc' => 9 ) );
		$this->own->hMSet( Flusher::FLUSHING, array( '7:20261222' => 2 ) );
		$wpdb->query( 'INSERT INTO `' . LVC\schema()->table() . '` (post_id, views) VALUES (900001, 1)' );
		wp_clear_scheduled_hook( 'lvc_flush' );
		wp_schedule_single_event( 1893456000, 'lvc_flush' ); // 2030-01-01 00:00:00 UTC

		$cli = self::cli();
		$r   = $cli->report();
		$this->assertSame( 'redis', $r['backend'] );
		$this->assertNull( $r['direct_reason'] );
		$this->assertSame( 15, $r['redis_db'] );
		$this->assertSame( array( 2, 7, 1, 2 ), array( $r['pending_posts'], $r['pending_views'], $r['flushing_posts'], $r['flushing_views'] ) );
		$this->assertSame( 1893456000, $r['next_flush'] );
		$this->assertSame( $this->table_rows(), $r['rows'] );
		$this->assertSame( 'noeviction', $r['maxmemory_policy'] );
		$this->assertSame( array(), $r['warnings'] );

		$cli->status();
		$lines = self::out( 'line' );
		$this->assertContains( 'backend: redis', $lines );
		$this->assertContains( 'redis db: 15', $lines );
		$this->assertContains( 'maxmemory-policy: noeviction', $lines );
		$this->assertContains( 'pending: 2 posts, 7 views', $lines );
		$this->assertContains( 'left from an earlier flush (lvc:flushing): 1 posts, 2 views', $lines );
		$this->assertContains( 'next flush: 2030-01-01 00:00:00 UTC', $lines );
		$this->assertContains( 'table rows: ' . $this->table_rows(), $lines );
		$this->assertSame( array(), self::out( 'warning' ) );
	}

	public function test_status_shows_history_start(): void {
		global $wpdb;
		$this->assertNull( self::cli()->report()['history_start'] );
		self::cli()->status();
		$this->assertContains( 'history start: none yet', self::out( 'line' ) );

		$days = LVC\schema()->days_table();
		$wpdb->query( "INSERT INTO `{$days}` (`day`, post_id, views) VALUES ('2026-12-10', 5, 2), ('2026-12-01', 6, 1), ('2026-12-22', 5, 1)" );
		WP_CLI::$out = array();

		$this->assertSame( '2026-12-01', self::cli()->report()['history_start'] );
		self::cli()->status();
		$this->assertContains( 'history start: 2026-12-01', self::out( 'line' ) );
	}

	public function test_status_shows_click_target_count(): void {
		global $wpdb;
		$this->assertSame( 0, self::cli()->report()['click_targets'] );
		self::cli()->status();
		$this->assertContains( 'click targets: 0', self::out( 'line' ) );

		$wpdb->query( 'INSERT INTO `' . LVC\schema()->targets_table() . "` (target, kind, url, clicks) VALUES (UNHEX(MD5('a')), 2, 'https://other.com/a', 3), (UNHEX(MD5('b')), 1, 'http://example.org/b.pdf', 1)" );
		WP_CLI::$out = array();

		$this->assertSame( 2, self::cli()->report()['click_targets'] );
		self::cli()->status();
		$this->assertContains( 'click targets: 2', self::out( 'line' ) );
	}

	public function test_history_start_is_null_when_the_days_table_is_missing(): void {
		global $wpdb;
		$schema = new LVC\Schema( $wpdb, 'wptests_lvc_cli_missing' );
		$config = new Config( static fn ( string $n ): mixed => 'LVC_BACKEND' === $n ? 'direct' : null, true );
		$buffer = new RedisBuffer( $config );
		$cli    = new Cli( $config, $buffer, new Flusher( $config, $buffer, new CountsWriter( $wpdb, $schema ) ), LVC\importer(), $schema, $wpdb );

		ob_start();
		$r = $cli->report();
		$this->assertSame( '', ob_get_clean(), 'no wpdb error HTML' );
		$this->assertNull( $r['history_start'] );
		$this->assertNull( $r['rows'] );
		$this->assertNull( $r['click_targets'] );
	}

	public function test_status_warns_on_allkeys_policy(): void {
		$this->own->config( 'SET', 'maxmemory-policy', 'allkeys-lru' );

		self::cli()->status();

		$this->assertContains( 'maxmemory-policy: allkeys-lru', self::out( 'line' ) );
		$this->assertCount( 1, self::out( 'warning' ) );
		$this->assertStringContainsString( 'maxmemory-policy is allkeys-lru: Redis may evict unflushed counts', self::out( 'warning' )[0] );
	}

	public function test_status_direct_by_config(): void {
		wp_clear_scheduled_hook( 'lvc_flush' ); // init scheduled it; check the "not scheduled" line.
		self::cli( array( 'LVC_BACKEND' => 'direct' ) )->status();

		$lines = self::out( 'line' );
		$this->assertContains( 'backend: direct', $lines );
		$this->assertContains( 'direct reason: LVC_BACKEND is direct', $lines );
		$this->assertSame( array(), preg_grep( '/^(redis db|pending|maxmemory)/', $lines ) );
		$this->assertContains( 'next flush: not scheduled', $lines );
	}

	public function test_status_shows_select_refusal_as_direct_with_db0_hint(): void {
		$r = self::cli( array( 'LVC_BACKEND' => 'redis', 'LVC_REDIS_DB' => 99 ) )->report();

		$this->assertSame( 'direct', $r['backend'] );
		$this->assertStringStartsWith( 'Redis unusable: SELECT 99 on ' . self::host() . ':6379 failed', (string) $r['direct_reason'] );
		$this->assertNull( $r['redis_db'] );
		$this->assertCount( 1, $r['warnings'] );
		$this->assertStringContainsString( 'refuses db 99', $r['warnings'][0] );
	}

	public function test_status_unreachable_redis(): void {
		$r = self::cli( array( 'LVC_BACKEND' => 'redis', 'LVC_REDIS_HOST' => '127.0.0.1', 'LVC_REDIS_PORT' => 1 ) )->report();

		$this->assertSame( 'direct', $r['backend'] );
		$this->assertStringStartsWith( 'Redis unusable: ', (string) $r['direct_reason'] );
		$this->assertStringContainsString( '127.0.0.1:1', (string) $r['direct_reason'] );
		$this->assertSame( array(), $r['warnings'] );
	}

	public function test_status_warns_when_wp_cron_disabled_on_redis_only(): void {
		$this->assertSame( array( 'DISABLE_WP_CRON is set: run "wp lvc flush" from system cron.' ), self::cli( array( 'LVC_BACKEND' => 'redis', 'DISABLE_WP_CRON' => true ) )->report()['warnings'] );
		$this->assertSame( array(), self::cli( array( 'LVC_BACKEND' => 'direct', 'DISABLE_WP_CRON' => true ) )->report()['warnings'] );
	}

	public function test_flush_moves_counts_and_reports(): void {
		$a = self::factory()->post->create();
		$b = self::factory()->post->create();
		$this->own->hMSet( RedisBuffer::PENDING, array( (string) $a => 3, (string) $b => 2 ) );

		self::cli()->flush();

		$this->assertSame( array( 'Flushed 5 views for 2 posts.' ), self::out( 'success' ) );
		global $wpdb;
		$views = $wpdb->get_col( $wpdb->prepare( 'SELECT views FROM `' . LVC\schema()->table() . '` WHERE post_id IN (%d, %d) ORDER BY post_id', $a, $b ) );
		$this->assertSame( array( '3', '2' ), $views );
		$this->assertSame( 0, (int) $this->own->exists( RedisBuffer::PENDING, Flusher::FLUSHING ) );
	}

	public function test_flush_direct_backend_is_a_no_op_success(): void {
		self::cli( array( 'LVC_BACKEND' => 'direct' ) )->flush();
		$this->assertSame( array( 'Nothing to flush: backend is direct (LVC_BACKEND is direct).' ), self::out( 'success' ) );
	}

	public function test_flush_with_unusable_redis_errors(): void {
		$error = self::cli_error( static fn () => self::cli( array( 'LVC_BACKEND' => 'redis', 'LVC_REDIS_DB' => 99 ) )->flush() );
		$this->assertNotNull( $error );
		$this->assertStringStartsWith( 'Redis unusable: SELECT 99', $error );
	}

	public function test_flush_while_locked_warns_and_leaves_counts(): void {
		$this->own->hSet( RedisBuffer::PENDING, '5', 1 );
		$this->own->set( Flusher::LOCK, 'someone-else' );

		$this->assertNull( self::cli_error( static fn () => self::cli()->flush() ) );
		$this->assertSame( array( 'Another flush is running (lvc:flush_lock is held). Nothing done.' ), self::out( 'warning' ) );
		$this->assertSame( '1', $this->own->hGet( RedisBuffer::PENDING, '5' ) );
	}

	public function test_flush_stopped_early_errors_with_leftover(): void {
		$this->own->hSet( RedisBuffer::PENDING, '5', 1 );
		$break = static fn ( string $q ): string => str_contains( $q, 'ON DUPLICATE KEY UPDATE views = views + VALUES(views)' ) ? 'INSERT INTO lvc_no_such_table (x) VALUES (1)' : $q;
		add_filter( 'query', $break );
		$error = self::cli_error( static fn () => self::cli()->flush() );
		remove_filter( 'query', $break );

		$this->assertSame( 'Flush stopped early: 1 posts left in lvc:flushing for the next run (0 views written). See the PHP error log.', $error );
		$this->assertSame( '1', $this->own->hGet( Flusher::FLUSHING, '5' ) );
	}

	public function test_import_rejects_unknown_source(): void {
		$this->assertSame( 'Unknown import source "csv". Supported: pvc, table.', self::cli_error( static fn () => self::cli()->import( array( 'csv' ) ) ) );
		$this->assertSame( 'Unknown import source "". Supported: pvc, table.', self::cli_error( static fn () => self::cli()->import( array() ) ) );
	}

	public function test_import_pvc_without_table_errors(): void {
		global $wpdb;
		$this->assertSame( "Post Views Counter table {$wpdb->prefix}post_views not found", self::cli_error( static fn () => self::cli()->import( array( 'pvc' ) ) ) );
	}

	public function test_import_table_needs_table_and_both_columns(): void {
		$usage = 'Usage: wp lvc import table <table> --id-column=<column> --value-column=<column>';
		$calls = array(
			array( array( 'table' ), array( 'id-column' => 'post_id', 'value-column' => 'total' ) ),
			array( array( 'table', 'old' ), array( 'value-column' => 'total' ) ),
			array( array( 'table', 'old' ), array( 'id-column' => 'post_id' ) ),
			array( array( 'table', 'old' ), array( 'id-column' => true, 'value-column' => 'total' ) ), // Bare --id-column.
		);
		foreach ( $calls as [ $args, $assoc ] ) {
			$this->assertSame( $usage, self::cli_error( static fn () => self::cli()->import( $args, $assoc ) ) );
		}
	}

	public function test_import_table_bad_identifier_errors(): void {
		$error = self::cli_error( static fn () => self::cli()->import( array( 'table', 'old;x' ), array( 'id-column' => 'post_id', 'value-column' => 'total' ) ) );
		$this->assertStringStartsWith( 'Invalid table name "old;x"', (string) $error );
	}

	public function test_import_table_reports_count(): void {
		global $wpdb;
		$wpdb->query( 'CREATE TEMPORARY TABLE wptests_old_view_counts (post_id bigint unsigned NOT NULL PRIMARY KEY, views bigint NOT NULL, total bigint NULL)' );
		$post = self::factory()->post->create();
		$wpdb->query( $wpdb->prepare( 'INSERT INTO wptests_old_view_counts VALUES (%d, 4, 44)', $post ) );

		self::cli()->import( array( 'table', 'wptests_old_view_counts' ), array( 'id-column' => 'post_id', 'value-column' => 'total' ) );
		$wpdb->query( 'DROP TEMPORARY TABLE wptests_old_view_counts' );

		$this->assertSame( array( 'Imported initial_value for 1 posts from table wptests_old_view_counts.' ), self::out( 'success' ) );
		$this->assertSame( '44', $wpdb->get_var( $wpdb->prepare( 'SELECT initial_value FROM `' . LVC\schema()->table() . '` WHERE post_id = %d', $post ) ) );
	}

	public function test_import_pvc_reports_count(): void {
		global $wpdb;
		$wpdb->query( "CREATE TEMPORARY TABLE `{$wpdb->prefix}post_views` (id bigint unsigned NOT NULL, type tinyint(1) unsigned NOT NULL, period varchar(8) NOT NULL, count bigint unsigned NOT NULL, PRIMARY KEY (type, period, id))" );
		$post = self::factory()->post->create();
		$wpdb->query( $wpdb->prepare( "INSERT INTO `{$wpdb->prefix}post_views` VALUES (%d, 4, 'total', 33)", $post ) );

		self::cli()->import( array( 'pvc' ) );
		$wpdb->query( "DROP TEMPORARY TABLE `{$wpdb->prefix}post_views`" );

		$this->assertSame( array( 'Imported initial_value for 1 posts from Post Views Counter.' ), self::out( 'success' ) );
		$this->assertSame( '33', $wpdb->get_var( $wpdb->prepare( 'SELECT initial_value FROM `' . LVC\schema()->table() . '` WHERE post_id = %d', $post ) ) );
	}
}
