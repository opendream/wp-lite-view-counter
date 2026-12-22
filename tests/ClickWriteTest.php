<?php
declare(strict_types=1);

use LVC\Click;
use LVC\ClickKind;
use LVC\Config;
use LVC\CountsWriter;
use LVC\Day;
use LVC\Direct;
use LVC\Flusher;
use LVC\Recorder;
use LVC\RedisBuffer;
use LVC\Tally;
use LVC\Target;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/** Click write path (T23): both backends, the flush, and the one-transaction rule (V32, V36, V37). */
final class ClickWriteTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const KEYS = array( RedisBuffer::PENDING, Flusher::FLUSHING, Flusher::LOCK );

	private Redis $own;

	private string $log_file = '';

	private string $old_log = '';

	/** @var array<int, array<int, int>> */
	private array $flushed = array();

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();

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
		$this->empty_plugin_tables();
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

	private static function flusher(): Flusher {
		global $wpdb;
		$config = self::config();
		return new Flusher( $config, new RedisBuffer( $config ), new CountsWriter( $wpdb, LVC\schema() ) );
	}

	private static function day( string $key ): Day {
		return Day::from_key( $key ) ?? throw new LogicException( "bad day {$key}" );
	}

	private static function uploads_url( string $path ): string {
		return wp_upload_dir( null, false )['baseurl'] . $path;
	}

	/** A link target, as the endpoint would build it. */
	private static function link( string $url ): Click {
		return self::click( $url, 0, '20261222' );
	}

	private static function click( string $url, int $post_id, string $day ): Click {
		$kind   = str_starts_with( $url, wp_upload_dir( null, false )['baseurl'] ) ? ClickKind::File : ClickKind::Link;
		$target = Target::stored( $kind, $url ) ?? throw new LogicException( "bad url {$url}" );
		return new Click( $target, $post_id, self::day( $day ) );
	}

	private function redis_recorder(): Recorder {
		$config = self::config();
		return new Recorder( $config, new RedisBuffer( $config ), LVC\direct() );
	}

	/** @return array<string, string> "<url>" => clicks */
	private function targets(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT kind, url, clicks FROM `' . LVC\schema()->targets_table() . '` ORDER BY url', ARRAY_A ) as $r ) {
			$out[ $r['url'] ] = $r['kind'] . ':' . $r['clicks'];
		}
		return $out;
	}

	/** @return string[] "<url>@<post>@<date>=<clicks>" */
	private function click_rows( string $table, string $column ): array {
		global $wpdb;
		$out  = array();
		$rows = $wpdb->get_results( "SELECT t.url, c.post_id, c.`{$column}` AS d, c.clicks FROM `{$table}` c JOIN `" . LVC\schema()->targets_table() . '` t ON t.target = c.target ORDER BY t.url, c.post_id, c.`' . $column . '`', ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$out[] = "{$r['url']}@{$r['post_id']}@{$r['d']}={$r['clicks']}";
		}
		return $out;
	}

	private function view_total( int $post_id ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT views FROM `' . LVC\schema()->table() . '` WHERE post_id = %d', $post_id ) );
	}

	private function log(): string {
		return (string) file_get_contents( $this->log_file );
	}

	/** Statements that write, as the query filter sees them. @return string[] */
	private function capture_writes( callable $run ): array {
		$queries = array();
		$spy     = static function ( string $q ) use ( &$queries ): string {
			if ( 1 === preg_match( '/^\s*(START TRANSACTION|COMMIT|ROLLBACK|INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
				$queries[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$run();
		remove_filter( 'query', $spy );
		return $queries;
	}

	public function test_direct_click_is_one_transaction_over_the_three_click_tables(): void {
		$schema = LVC\schema();
		$direct = LVC\direct();

		$queries = $this->capture_writes( fn () => $this->assertTrue( $direct->add_click( self::link( 'https://other.com/a?x=1' ) ) ) );

		$this->assertCount( 5, $queries );
		$this->assertSame( 'START TRANSACTION', $queries[0] );
		$this->assertStringStartsWith( 'INSERT INTO `' . $schema->targets_table() . '` ', $queries[1] );
		$this->assertStringStartsWith( 'INSERT INTO `' . $schema->click_days_table() . '` ', $queries[2] );
		$this->assertStringStartsWith( 'INSERT INTO `' . $schema->click_months_table() . '` ', $queries[3] );
		$this->assertSame( 'COMMIT', $queries[4] );
		$this->assertSame( array( 'https://other.com/a?x=1' => '2:1' ), $this->targets() );
		$this->assertSame( array( 'https://other.com/a?x=1@0@2026-12-22=1' ), $this->click_rows( $schema->click_days_table(), 'day' ) );
		$this->assertSame( array( 'https://other.com/a?x=1@0@2026-12-01=1' ), $this->click_rows( $schema->click_months_table(), 'month' ) );
		$this->assertSame( '0', $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM `' . $schema->table() . '`' ), 'view tables untouched' );
		$this->assertSame( '', $this->log() );
	}

	public function test_direct_clicks_add_up_per_source_post_and_day(): void {
		$schema = LVC\schema();
		$direct = LVC\direct();
		$file   = self::uploads_url( '/2026/12/gone.pdf' );

		$this->assertTrue( $direct->add_click( self::click( $file, 7, '20261130' ) ) );
		$this->assertTrue( $direct->add_click( self::click( $file, 7, '20261201' ) ) );
		$this->assertTrue( $direct->add_click( self::click( $file, 7, '20261201' ) ) );
		$this->assertTrue( $direct->add_click( self::click( $file, 0, '20261201' ) ) );
		$this->assertTrue( $direct->add_click( self::link( 'https://other.com/' ) ) );

		$this->assertSame( array( $file => '1:4', 'https://other.com/' => '2:1' ), $this->targets() );
		$this->assertSame(
			array( "{$file}@0@2026-12-01=1", "{$file}@7@2026-11-30=1", "{$file}@7@2026-12-01=2", 'https://other.com/@0@2026-12-22=1' ),
			$this->click_rows( $schema->click_days_table(), 'day' )
		);
		$this->assertSame(
			array( "{$file}@0@2026-12-01=1", "{$file}@7@2026-11-01=1", "{$file}@7@2026-12-01=2", 'https://other.com/@0@2026-12-01=1' ),
			$this->click_rows( $schema->click_months_table(), 'month' )
		);
		$this->assert_click_sums_hold( $schema );
	}

	public function test_url_is_stored_exactly_whatever_it_holds(): void {
		$url = "https://other.com/a%20b/%E0%B8%81/it's?q=%27x%27&r=%22y%22&s=50%25&t=\\n:{hash}";
		$this->assertTrue( LVC\direct()->add_click( self::link( $url ) ) );
		$this->assertTrue( LVC\direct()->add_click( self::link( $url ) ) );

		$this->assertSame( array( $url => '2:2' ), $this->targets() );
		$this->assertSame(
			'1',
			$GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM `' . LVC\schema()->targets_table() . '` WHERE target = UNHEX(\'' . md5( $url ) . '\')' ),
			'key is md5 of the URL'
		);
		$this->assert_click_sums_hold( LVC\schema() );
	}

	public function test_redis_click_is_one_hincrby_and_no_mysql_write(): void {
		$recorder = $this->redis_recorder();
		$click    = self::click( 'https://other.com/a:b?x=1', 45, '20261222' );

		$queries = $this->capture_writes( fn () => $this->assertTrue( $recorder->record_click( $click ) ) );
		$this->assertTrue( $recorder->record_click( $click ) );

		$this->assertSame( array(), $queries, 'zero MySQL writes (V32)' );
		$this->assertSame( array( 'l:45:20261222:https://other.com/a:b?x=1' => '2' ), $this->own->hGetAll( RedisBuffer::PENDING ) );
		$this->assertSame( array(), $this->targets() );
	}

	public function test_redis_failure_writes_the_click_direct(): void {
		$config   = self::config( array( 'LVC_REDIS_PORT' => 6399 ) );
		$recorder = new Recorder( $config, new RedisBuffer( $config ), LVC\direct() );

		ob_start();
		$ok  = $recorder->record_click( self::link( 'https://other.com/x' ) );
		$out = ob_get_clean();

		$this->assertTrue( $ok );
		$this->assertSame( '', $out );
		$this->assertSame( array( 'https://other.com/x' => '2:1' ), $this->targets() );
		$this->assertSame( 0, $this->own->exists( RedisBuffer::PENDING ) );
	}

	public function test_flush_writes_all_three_click_tables_and_no_view_rows(): void {
		$file     = self::uploads_url( '/2026/12/gone.pdf' );
		$recorder = $this->redis_recorder();
		$recorder->record_click( self::click( $file, 7, '20261201' ) );
		$recorder->record_click( self::click( $file, 7, '20261201' ) );
		$recorder->record_click( self::click( $file, 0, '20261130' ) );
		$recorder->record_click( self::link( 'https://other.com/x' ) );

		$this->assertSame( array(), self::flusher()->flush(), 'no views' );

		$schema = LVC\schema();
		$this->assertSame( array( $file => '1:3', 'https://other.com/x' => '2:1' ), $this->targets(), 'file with no file on disk: no is_file() at flush (V37)' );
		$this->assertSame(
			array( "{$file}@0@2026-11-30=1", "{$file}@7@2026-12-01=2", 'https://other.com/x@0@2026-12-22=1' ),
			$this->click_rows( $schema->click_days_table(), 'day' )
		);
		$this->assertSame(
			array( "{$file}@0@2026-11-01=1", "{$file}@7@2026-12-01=2", 'https://other.com/x@0@2026-12-01=1' ),
			$this->click_rows( $schema->click_months_table(), 'month' )
		);
		$this->assert_click_sums_hold( $schema );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
		$this->assertSame( array(), $this->flushed, 'lvc_flushed is for views (V37)' );
		$this->assertSame( '', $this->log() );
	}

	public function test_buffered_kind_survives_a_changed_extension_filter_and_uploads_url_before_the_flush(): void {
		$file     = self::uploads_url( '/2026/12/gone.pdf' );
		$recorder = $this->redis_recorder();
		$recorder->record_click( self::click( $file, 7, '20261201' ) );
		$recorder->record_click( self::link( 'https://other.com/x' ) );

		$no_pdf = static fn ( array $extensions ): array => array_values( array_diff( $extensions, array( 'pdf' ) ) );
		$moved  = static function ( array $dir ): array {
			$dir['baseurl'] = 'http://moved.example/media';
			return $dir;
		};
		add_filter( 'lvc_download_extensions', $no_pdf );
		add_filter( 'upload_dir', $moved );
		$this->assertSame( array(), self::flusher()->flush() );
		remove_filter( 'lvc_download_extensions', $no_pdf );
		remove_filter( 'upload_dir', $moved );

		$this->assertSame( array( $file => '1:1', 'https://other.com/x' => '2:1' ), $this->targets(), 'file stays kind 1, link kind 2' );
		$this->assertSame( '', $this->log() );
	}

	public function test_a_click_field_with_invalid_utf8_is_dropped_and_does_not_stick_the_batch(): void {
		$good = 'https://other.com/ok';
		$this->own->hIncrBy( RedisBuffer::PENDING, '821:20261222', 3 );
		$this->own->hIncrBy( RedisBuffer::PENDING, 'l:9:20261222:' . $good, 2 );
		$this->own->hIncrBy( RedisBuffer::PENDING, "l:9:20261222:https://other.com/bad\xFF", 1 );

		$this->assertSame( array( 821 => 3 ), self::flusher()->flush() );

		$this->assertSame( '3', $this->view_total( 821 ) );
		$this->assertSame( array( $good => '2:2' ), $this->targets() );
		$this->assertSame( 0, $this->own->exists( self::KEYS ), 'the bad field was HDEL\'d' );
		$this->assertStringContainsString( "dropped malformed fields: l:9:20261222:https://other.com/bad\xFF", $this->log() );

		$this->assertSame( array(), self::flusher()->flush(), 'second flush: nothing stuck' );
		$this->assertSame( '3', $this->view_total( 821 ) );
		$this->assertSame( array( $good => '2:2' ), $this->targets() );
	}

	public function test_sums_hold_after_mixed_flushes(): void {
		$recorder = $this->redis_recorder();
		$file     = self::uploads_url( '/2026/12/gone.pdf' );
		foreach ( array( '20261130', '20261201', '20261231', '20270101', '20261201' ) as $day ) {
			$recorder->record_click( self::click( $file, 11, $day ) );
			$recorder->record_click( self::click( 'https://other.com/p?a=1', 12, $day ) );
		}
		$recorder->record( 11 );
		$this->assertSame( array( 11 => 1 ), self::flusher()->flush() );

		$recorder->record_click( self::click( $file, 11, '20261201' ) );
		$recorder->record_click( self::click( $file, 0, '20270101' ) );
		LVC\direct()->add_click( self::click( 'https://other.com/p?a=1', 12, '20261201' ) );
		$this->assertSame( array(), self::flusher()->flush() );

		$this->assert_click_sums_hold( LVC\schema() );
		$this->assert_history_sums_hold( LVC\schema() );
		$this->assertSame( array( $file => '1:7', 'https://other.com/p?a=1' => '2:6' ), $this->targets() );
	}

	public function test_views_and_clicks_in_one_batch_commit_together(): void {
		$recorder = $this->redis_recorder();
		$recorder->record( 801 );
		$recorder->record( 801 );
		$recorder->record_click( self::link( 'https://other.com/x' ) );

		$queries = $this->capture_writes( fn () => $this->assertSame( array( 801 => 2 ), self::flusher()->flush() ) );

		$begin = array_keys( array_filter( $queries, static fn ( string $q ): bool => 'START TRANSACTION' === $q ) );
		$this->assertCount( 1, $begin, 'one batch, one transaction' );
		$this->assertCount( 8, $queries, 'start, 3 view upserts, 3 click upserts, commit' );
		$this->assertSame( 'COMMIT', end( $queries ) );
		$this->assertSame( '2', $this->view_total( 801 ) );
		$this->assertSame( array( 'https://other.com/x' => '2:1' ), $this->targets() );
		$this->assertSame( array( array( 801 => 2 ) ), $this->flushed, 'views only' );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
	}

	/** @dataProvider click_tables */
	public function test_failed_click_upsert_rolls_back_the_views_of_the_same_batch( string $fail ): void {
		$recorder = $this->redis_recorder();
		$recorder->record( 811 );
		$recorder->record( 812 );
		$recorder->record_click( self::link( 'https://other.com/x' ) );

		$schema = LVC\schema();
		$table  = array(
			'targets' => $schema->targets_table(),
			'days'    => $schema->click_days_table(),
			'months'  => $schema->click_months_table(),
		)[ $fail ];
		$break  = static fn ( string $q ): string => str_starts_with( ltrim( $q ), 'INSERT INTO `' . $table . '` ' ) ? 'INSERT INTO lvc_no_such_table (x) VALUES (1)' : $q;
		add_filter( 'query', $break );

		ob_start();
		$written = self::flusher()->flush();
		$out     = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertSame( '', $out );
		$this->assertSame( array(), $written );
		$this->assertSame( array(), $this->flushed );
		$this->assertNull( $this->view_total( 811 ), 'view rows rolled back with the click upsert' );
		$this->assertNull( $this->view_total( 812 ) );
		$this->assertSame( '0', $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM `' . $schema->days_table() . '`' ) );
		$this->assertSame( array(), $this->targets() );
		$this->assertSame( 3, (int) $this->own->hLen( Flusher::FLUSHING ), 'every field still buffered' );
		$this->assertStringContainsString( '[lvc] write of 2 posts and 1 click targets failed, rolled back', $this->log() );

		$this->assertSame( array( 811 => 1, 812 => 1 ), self::flusher()->flush(), 'next run writes it all' );
		$this->assertSame( array( 'https://other.com/x' => '2:1' ), $this->targets() );
		$this->assert_click_sums_hold( $schema );
		$this->assert_history_sums_hold( $schema );
	}

	public static function click_tables(): array {
		return array(
			'targets' => array( 'targets' ),
			'days'    => array( 'days' ),
			'months'  => array( 'months' ),
		);
	}

	public function test_direct_failure_rolls_back_every_click_table(): void {
		$schema = LVC\schema();
		$break  = static fn ( string $q ): string => str_starts_with( ltrim( $q ), 'INSERT INTO `' . $schema->click_months_table() . '` ' ) ? 'INSERT INTO lvc_no_such_table (x) VALUES (1)' : $q;
		add_filter( 'query', $break );

		ob_start();
		$ok  = LVC\direct()->add_click( self::link( 'https://other.com/x' ) );
		$out = ob_get_clean();
		remove_filter( 'query', $break );

		$this->assertFalse( $ok );
		$this->assertSame( '', $out );
		$this->assertSame( array(), $this->targets() );
		$this->assertSame( array(), $this->click_rows( $schema->click_days_table(), 'day' ) );
		$this->assertStringContainsString( '[lvc] write of 0 posts and 1 click targets failed, rolled back', $this->log() );
	}

	public function test_malformed_click_fields_are_dropped_and_logged_and_the_rest_is_flushed(): void {
		$good = 'https://other.com/ok';
		foreach ( array(
			'l:9:20261222:' . $good                    => 2,
			'c:9:20261222:' . $good                    => 1,
			'l:x:20261222:' . $good                    => 1,
			'l:9:20261340:' . $good                    => 1,
			'l:9:20261222:HTTPS://Other.com/ok'        => 1,
			'l:9:20261222:ftp://other.com/x'           => 1,
			'l:9:20261222:'                            => 1,
			'l:9:20261222:' . $good . '#frag'          => 1,
			'l:9:20261222:https://other.com/' . str_repeat( 'a', 2100 ) => 1,
			'l:-1:20261222:' . $good                   => 1,
			'813:20261222'                             => 4,
		) as $field => $n ) {
			$this->own->hIncrBy( RedisBuffer::PENDING, (string) $field, $n );
		}
		$this->own->hSet( RedisBuffer::PENDING, 'l:9:20261222:https://other.com/zero', '0' );

		$this->assertSame( array( 813 => 4 ), self::flusher()->flush() );

		$this->assertSame( array( $good => '2:2' ), $this->targets() );
		$this->assertSame( '4', $this->view_total( 813 ) );
		$this->assertSame( 0, $this->own->exists( self::KEYS ) );
		$this->assertStringContainsString( 'dropped malformed fields: ', $this->log() );
		$this->assertStringContainsString( 'l:x:20261222:' . $good, $this->log() );
		$this->assertStringContainsString( 'c:9:20261222:' . $good, $this->log(), 'the old prefix is unknown' );
	}

	public function test_a_flusher_stays_quiet_when_clicks_are_the_only_thing_pending(): void {
		$this->redis_recorder()->record_click( self::link( 'https://other.com/x' ) );

		$this->assertSame( array(), self::flusher()->flush() );

		$this->assertSame( array(), $this->flushed, 'no lvc_flushed for clicks alone' );
		$this->assertSame( array( 'https://other.com/x' => '2:1' ), $this->targets() );
	}

	public function test_tally_holds_clicks_apart_from_views(): void {
		$tally = new Tally();
		$this->assertTrue( $tally->is_empty() );

		$tally->add_click( self::link( 'https://other.com/x' ), 3 );
		$this->assertFalse( $tally->is_empty(), 'clicks alone make a write' );
		$this->assertSame( array(), $tally->per_post(), 'per_post stays views only' );
		$this->assertSame( array(), $tally->per_day() );

		$hex = bin2hex( md5( 'https://other.com/x', true ) );
		$this->assertSame( array( $hex => array( 'kind' => ClickKind::Link->value, 'url' => 'https://other.com/x', 'clicks' => 3 ) ), $tally->per_target() );
		$this->assertSame( array( '2026-12-22' => array( $hex => array( 0 => 3 ) ) ), $tally->click_days() );
		$this->assertSame( array( '2026-12-01' => array( $hex => array( 0 => 3 ) ) ), $tally->click_months() );
	}

	public function test_a_negative_source_post_writes_nothing(): void {
		$bad = new Click( self::link( 'https://other.com/x' )->target, -1, self::day( '20261222' ) );

		$this->assertFalse( LVC\direct()->add_click( $bad ) );
		$this->assertFalse( ( new RedisBuffer( self::config() ) )->add_click( $bad ) );
		$this->assertSame( array(), $this->targets() );
		$this->assertSame( 0, $this->own->exists( RedisBuffer::PENDING ) );
	}
}
