<?php
declare(strict_types=1);

use LVC\Config;
use LVC\Day;
use LVC\Endpoint;
use LVC\Recorder;
use LVC\RedisBuffer;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/**
 * Runs against the real Redis container. Config is built from a lookup, never from constants,
 * so the shared `config()` stays `direct` for the rest of the suite.
 */
final class RedisBufferTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	/** The pinned day of every recorded view (C21). */
	private const DAY = '20261222';

	private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	private Redis $own;

	private Redis $cache;

	private string $log_file = '';

	private string $old_log = '';

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		$this->own   = self::client( 15 );
		$this->cache = self::client( 0 );
		$this->own->del( RedisBuffer::PENDING );

		$this->log_file = (string) tempnam( sys_get_temp_dir(), 'lvc' );
		$this->old_log  = (string) ini_set( 'error_log', $this->log_file );
	}

	public function tear_down(): void {
		$this->own->del( RedisBuffer::PENDING );
		$this->own->close();
		$this->cache->close();
		ini_set( 'error_log', $this->old_log );
		@unlink( $this->log_file );
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private static function host(): string {
		return getenv( 'LVC_TEST_REDIS_HOST' ) ?: 'redis';
	}

	private static function client( int $db ): Redis {
		$redis = new Redis();
		$redis->connect( self::host(), 6379, 1.0 );
		$redis->select( $db );
		return $redis;
	}

	/** @param array<string, mixed> $constants */
	private static function config( array $constants = array() ): Config {
		$constants += array(
			'LVC_BACKEND'    => 'redis',
			'LVC_REDIS_HOST' => self::host(),
		);
		return new Config( static fn ( string $name ): mixed => $constants[ $name ] ?? null, true );
	}

	private static function day( string $key = self::DAY ): Day {
		return Day::from_key( $key ) ?? throw new LogicException( "bad day {$key}" );
	}

	private static function recorder( Config $config, RedisBuffer $buffer, string $day = self::DAY ): Recorder {
		return new Recorder( $config, $buffer, LVC\direct(), static fn (): Day => self::day( $day ) );
	}

	private function day_views( int $post_id, string $table ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT views FROM `{$table}` WHERE post_id = %d", $post_id ) );
	}

	private function mysql_views( int $post_id ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT views FROM `' . LVC\schema()->table() . '` WHERE post_id = %d', $post_id ) );
	}

	private function pending( int $post_id, string $day = self::DAY ): mixed {
		return $this->own->hGet( RedisBuffer::PENDING, "{$post_id}:{$day}" );
	}

	private function hincrby_calls(): int {
		$stats = $this->own->info( 'commandstats' );
		$line  = (string) ( $stats['cmdstat_hincrby'] ?? '' );
		return 1 === preg_match( '/calls=(\d+)/', $line, $m ) ? (int) $m[1] : 0;
	}

	/** @return string[] */
	private function lvc_keys_in_db0(): array {
		$keys = $this->cache->keys( 'lvc:*' );
		return is_array( $keys ) ? $keys : array();
	}

	public function test_view_is_one_hincrby_in_own_db_and_no_mysql_write(): void {
		$config   = self::config();
		$recorder = self::recorder( $config, new RedisBuffer( $config ) );
		$this->assertSame( 'redis', $config->backend() );

		$writes = array();
		$spy    = static function ( string $q ) use ( &$writes ): string {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
				$writes[] = $q;
			}
			return $q;
		};
		$calls = $this->hincrby_calls();
		add_filter( 'query', $spy );
		$this->assertTrue( $recorder->record( 501 ) );
		remove_filter( 'query', $spy );

		$this->assertSame( $calls + 1, $this->hincrby_calls(), 'exactly one buffer write' );
		$this->assertSame( '1', $this->pending( 501 ) );
		$this->assertSame( array( '501:' . self::DAY ), $this->own->hKeys( RedisBuffer::PENDING ), 'one field: post and day' );
		$this->assertSame( array(), $writes, 'no MySQL write with the redis backend (V8)' );
		$this->assertNull( $this->mysql_views( 501 ) );
		$this->assertSame( array(), $this->lvc_keys_in_db0() );

		$this->assertTrue( $recorder->record( 501 ) );
		$this->assertSame( '2', $this->pending( 501 ), 'connection reused within the request' );
		$this->assertSame( '', (string) file_get_contents( $this->log_file ) );
	}

	/** C21: with no pinned clock the day is today in the site timezone, taken when the view is recorded. */
	public function test_recorder_defaults_to_the_site_timezone_day(): void {
		$config   = self::config();
		$recorder = new Recorder( $config, new RedisBuffer( $config ), LVC\direct() );

		$this->assertTrue( $recorder->record( 520 ) );

		$this->assertSame( array( '520:' . Day::today()->key() ), $this->own->hKeys( RedisBuffer::PENDING ) );
	}

	/** Acceptance 4: object caches run FLUSHDB on their own db; counts live elsewhere. */
	public function test_counts_survive_flushdb_on_object_cache_db(): void {
		$buffer = new RedisBuffer( self::config() );
		$this->assertTrue( $buffer->add( 502, self::day() ) );
		$this->assertTrue( $buffer->add( 502, self::day() ) );

		$this->assertTrue( $this->cache->flushDB() );

		$this->assertSame( '2', $this->pending( 502 ) );
	}

	public function test_db_follows_lvc_redis_db(): void {
		$other = self::client( 14 );
		$other->del( RedisBuffer::PENDING );

		$this->assertTrue( ( new RedisBuffer( self::config( array( 'LVC_REDIS_DB' => 14 ) ) ) )->add( 503, self::day() ) );

		$this->assertSame( '1', $other->hGet( RedisBuffer::PENDING, '503:' . self::DAY ) );
		$this->assertFalse( $this->pending( 503 ) );
		$other->del( RedisBuffer::PENDING );
		$other->close();
	}

	/**
	 * Acceptance 5, V9: Redis unusable → the view is written direct, never a 500, nothing in db 0.
	 *
	 * @dataProvider failures
	 */
	public function test_redis_failure_writes_direct_and_leaves_db0_alone( string $case, array $constants, bool $logged ): void {
		if ( 'wrong type' === $case ) {
			$this->own->set( RedisBuffer::PENDING, 'not a hash' );
		}
		$this->cache->set( 'marker', '1' );
		$db0_size = $this->cache->dbSize();

		$config   = self::config( $constants );
		$buffer   = new RedisBuffer( $config );
		$recorder = self::recorder( $config, $buffer );

		ob_start();
		$ok  = $recorder->record( 510 );
		$out = ob_get_clean();

		$this->assertTrue( $ok );
		$this->assertSame( '', $out, 'nothing printed' );
		$this->assertSame( '1', $this->mysql_views( 510 ), 'view written direct' );
		$this->assertSame( '1', $this->day_views( 510, LVC\schema()->days_table() ), 'with its day (V25)' );
		$this->assertSame( '1', $this->day_views( 510, LVC\schema()->months_table() ), 'and its month (V25)' );
		$this->assertSame( $db0_size, $this->cache->dbSize(), 'db 0 unchanged' );
		$this->assertSame( array(), $this->lvc_keys_in_db0() );
		if ( 'wrong type' !== $case ) {
			$this->assertSame( 0, $this->own->exists( RedisBuffer::PENDING ) );
		}
		$this->assertNotNull( $buffer->reason() );

		$log = (string) file_get_contents( $this->log_file );
		if ( $logged ) {
			$this->assertStringContainsString( '[lvc] redis: ', $log );
		} else {
			$this->assertSame( '', $log, 'expected setup (db-0-only host) is not logged per view' );
		}
		$this->cache->del( 'marker' );
	}

	public static function failures(): array {
		return array(
			'unreachable'   => array( 'unreachable', array( 'LVC_REDIS_PORT' => 6399 ), true ),
			'select fails'  => array( 'select fails', array( 'LVC_REDIS_DB' => 99 ), false ),
			'auth fails'    => array( 'auth fails', array( 'LVC_REDIS_PASSWORD' => 'wrong' ), true ),
			'wrong type'    => array( 'wrong type', array(), true ),
		);
	}

	public function test_select_failure_reason_names_the_db(): void {
		$buffer = new RedisBuffer( self::config( array( 'LVC_REDIS_DB' => 99 ) ) );

		$this->assertFalse( $buffer->add( 511, self::day() ) );
		$this->assertStringContainsString( 'SELECT 99', (string) $buffer->reason() );
	}

	public function test_exception_mid_command_writes_direct(): void {
		$throwing = new class() extends Redis {
			public function hIncrBy( string $key, string $field, int $value ): Redis|int|false {
				throw new RedisException( 'read error on connection' );
			}
		};
		$config   = self::config();
		$buffer   = new RedisBuffer( $config, static fn (): Redis => $throwing );
		$recorder = self::recorder( $config, $buffer );

		ob_start();
		$this->assertTrue( $recorder->record( 512 ) );
		$this->assertSame( '', ob_get_clean() );

		$this->assertSame( '1', $this->mysql_views( 512 ) );
		$this->assertStringContainsString( 'read error on connection', (string) $buffer->reason() );
		$this->assertStringContainsString( '[lvc] redis: HINCRBY failed', (string) file_get_contents( $this->log_file ) );
	}

	public function test_failed_connect_is_not_retried_in_the_same_request(): void {
		$made   = 0;
		$buffer = new RedisBuffer(
			self::config( array( 'LVC_REDIS_PORT' => 6399 ) ),
			static function () use ( &$made ): Redis {
				++$made;
				return new Redis();
			}
		);

		$this->assertFalse( $buffer->add( 513, self::day() ) );
		$this->assertFalse( $buffer->add( 513, self::day() ) );
		$this->assertSame( 1, $made );
	}

	/** V21: a db clash with the object cache makes no Redis connection; the view goes direct. */
	public function test_object_cache_db_clash_writes_direct_without_connecting(): void {
		$config = self::config( array( 'WP_REDIS_HOST' => self::host(), 'LVC_REDIS_DB' => 0 ) );
		$made   = 0;
		$buffer = new RedisBuffer(
			$config,
			static function () use ( &$made ): Redis {
				++$made;
				return new Redis();
			}
		);
		$db0_size = $this->cache->dbSize();

		$this->assertSame( 'direct', $config->backend() );
		$this->assertStringContainsString( 'object-cache database', (string) $config->direct_reason() );
		$this->assertTrue( self::recorder( $config, $buffer )->record( 515 ) );
		$this->assertSame( 0, $made );
		$this->assertSame( '1', $this->mysql_views( 515 ) );
		$this->assertSame( $db0_size, $this->cache->dbSize() );
	}

	public function test_direct_backend_never_touches_redis(): void {
		$config = self::config( array( 'LVC_BACKEND' => 'direct' ) );
		$made   = 0;
		$buffer = new RedisBuffer(
			$config,
			static function () use ( &$made ): Redis {
				++$made;
				return new Redis();
			}
		);

		$this->assertTrue( self::recorder( $config, $buffer )->record( 514 ) );
		$this->assertSame( 0, $made );
		$this->assertSame( '1', $this->mysql_views( 514 ) );
	}

	public function test_endpoint_with_redis_backend_answers_204_and_buffers_one(): void {
		$id       = self::factory()->post->create();
		$config   = self::config();
		$recorder = self::recorder( $config, new RedisBuffer( $config ) );
		$endpoint = new Endpoint( $config, static fn ( int $post_id ): bool => $recorder->record( $post_id ) );

		$this->assertSame( 204, $endpoint->answer( $id, self::BROWSER ) );
		$this->assertSame( '1', $this->pending( $id ) );
		$this->assertNull( $this->mysql_views( $id ) );

		$this->assertSame( 404, $endpoint->answer( $id + 1000, self::BROWSER ) );
		$this->assertSame( 204, $endpoint->answer( $id, 'curl/8.4.0' ) );
		$this->assertSame( '1', $this->pending( $id ), 'bot and 404 add nothing' );
	}

	public function test_shared_instances(): void {
		$this->assertSame( LVC\redis_buffer(), LVC\redis_buffer() );
		$this->assertSame( LVC\recorder(), LVC\recorder() );
	}
}
