<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * `redis` buffer (I.redis): one view is one `HINCRBY lvc:pending <id>:<YYYYMMDD> 1` (V8, V9), one click one HINCRBY on its click field (V32).
 *
 * Any failure (connect, AUTH, SELECT, a command returning false, a RedisException) makes `add()`
 * return false so the caller writes the view with `direct`; nothing is ever written before
 * SELECT succeeds, so counts never land in db 0. The connection is plain `connect()`, not
 * `pconnect()`: a pooled socket can be shared with the object cache, and our SELECT would move it.
 * One connection attempt per request: after a failure, later calls go straight to false.
 */
final class RedisBuffer {

	public const PENDING = 'lvc:pending';

	/** Seconds, for both connect and read, so a stalled server cannot hold a beacon request. */
	public const TIMEOUT = 1.0;

	private Config $config;

	/** @var callable(): \Redis */
	private $factory;

	private ?\Redis $redis = null;

	private bool $failed = false;

	private ?string $reason = null;

	/**
	 * @param (callable(): \Redis)|null $factory Makes an unconnected client; default `new \Redis()`.
	 */
	public function __construct( Config $config, ?callable $factory = null ) {
		$this->config  = $config;
		$this->factory = $factory ?? static fn (): \Redis => new \Redis();
	}

	public function add( int $post_id, Day $day ): bool {
		return $post_id > 0 && $this->increment( Field::encode( $post_id, $day ) );
	}

	/** One click is one `HINCRBY lvc:pending c:<post_id>:<YYYYMMDD>:<url> 1` (V32). */
	public function add_click( Click $click ): bool {
		return $click->post_id >= 0 && $this->increment( Field::encode_click( $click ) );
	}

	private function increment( string $field ): bool {
		$redis = $this->connection();
		if ( null === $redis ) {
			return false;
		}

		try {
			$result = $redis->hIncrBy( self::PENDING, $field, 1 );
		} catch ( \RedisException $e ) {
			$this->fail( 'HINCRBY failed: ' . $e->getMessage(), true );
			return false;
		}
		if ( false === $result ) {
			$this->fail( 'HINCRBY failed: ' . ( $redis->getLastError() ?? 'unknown error' ), true );
			return false;
		}
		return true;
	}

	/** Connected client on `LVC_REDIS_DB`, or null when Redis cannot be used this request. */
	public function connection(): ?\Redis {
		if ( null !== $this->redis ) {
			return $this->redis;
		}
		if ( $this->failed ) {
			return null;
		}
		if ( ! class_exists( 'Redis' ) ) {
			$this->fail( 'phpredis is not installed', false );
			return null;
		}

		$settings = $this->config->redis_connection();
		if ( null === $settings['host'] ) {
			$this->fail( 'no Redis host configured', false );
			return null;
		}
		$where = $settings['host'] . ':' . $settings['port'];
		$db    = $this->config->redis_db();

		try {
			$redis = ( $this->factory )();
			if ( ! $redis->connect( $settings['host'], $settings['port'], self::TIMEOUT ) ) {
				$this->fail( "connect to {$where} failed", true );
				return null;
			}
			$redis->setOption( \Redis::OPT_READ_TIMEOUT, self::TIMEOUT );
			if ( null !== $settings['password'] && ! $redis->auth( $settings['password'] ) ) {
				$this->fail( "AUTH to {$where} failed", true );
				$this->close( $redis );
				return null;
			}
			// Expected on hosts that allow only db 0 (C13): kept for `wp lvc status`, not logged per view.
			if ( ! $redis->select( $db ) ) {
				$this->fail( sprintf( 'SELECT %d on %s failed: %s', $db, $where, $redis->getLastError() ?? 'unknown error' ), false );
				$this->close( $redis );
				return null;
			}
		} catch ( \RedisException $e ) {
			$this->fail( "Redis {$where}: " . $e->getMessage(), true );
			return null;
		}

		return $this->redis = $redis;
	}

	/** Why the last Redis attempt this request failed; null when none failed. */
	public function reason(): ?string {
		return $this->reason;
	}

	private function fail( string $reason, bool $log ): void {
		if ( null !== $this->redis ) {
			$this->close( $this->redis );
		}
		$this->redis  = null;
		$this->failed = true;
		$this->reason = $reason;
		if ( $log ) {
			error_log( '[lvc] redis: ' . $reason . '; written with direct' );
		}
	}

	private function close( \Redis $redis ): void {
		try {
			$redis->close();
		} catch ( \RedisException $e ) {
			// Already gone; nothing to release.
			unset( $e );
		}
	}
}

function redis_buffer(): RedisBuffer {
	static $buffer = null;

	return $buffer ??= new RedisBuffer( config() );
}
