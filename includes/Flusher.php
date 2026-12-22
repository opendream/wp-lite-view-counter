<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Moves buffered Redis counts into MySQL `views` (I.cron, I.action).
 *
 * One run at a time under `lvc:flush_lock` (V10). A leftover `lvc:flushing` from a run that
 * stopped early is drained first, then `lvc:pending` is moved aside with RENAMENX and drained (V11).
 * Each batch of at most 500 fields (view and click fields alike) is one transaction over counts, `_days`, `_months`,
 * `_targets`, `_click_days` and `_click_months` (V26, V37); a failed
 * batch stops the run and leaves the rest for the next one (V12). A crash before the HDEL counts it twice (C10).
 */
final class Flusher {

	public const FLUSHING = 'lvc:flushing';
	public const LOCK     = 'lvc:flush_lock';
	public const LOCK_TTL = 300;
	public const BATCH    = 500;

	/** Deletes the lock only while it still holds this run's token, so an expired run cannot free a newer run's lock. */
	private const RELEASE = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";

	private Config $config;

	private RedisBuffer $buffer;

	private CountsWriter $writer;

	public function __construct( Config $config, RedisBuffer $buffer, CountsWriter $writer ) {
		$this->config = $config;
		$this->buffer = $buffer;
		$this->writer = $writer;
	}

	/**
	 * Runs one flush. Never throws.
	 *
	 * @return array<int, int>|null post_id → views added; null when no flush ran
	 *                              (backend not `redis`, Redis unusable, or another flush holds the lock).
	 */
	public function flush(): ?array {
		if ( 'redis' !== $this->config->backend() ) {
			return null;
		}
		$redis = $this->buffer->connection();
		if ( null === $redis ) {
			return null;
		}

		$token = bin2hex( random_bytes( 16 ) );
		try {
			if ( true !== $redis->set( self::LOCK, $token, array( 'nx', 'ex' => self::LOCK_TTL ) ) ) {
				return null;
			}
		} catch ( \RedisException $e ) {
			self::log( 'lock failed: ' . $e->getMessage() );
			return null;
		}

		$written = array();
		try {
			if ( $this->drain( $redis, $written ) && $this->move_pending_aside( $redis ) ) {
				$this->drain( $redis, $written );
			}
		} catch ( \RedisException $e ) {
			self::log( 'stopped: ' . $e->getMessage() );
		} finally {
			try {
				$redis->eval( self::RELEASE, array( self::LOCK, $token ), 1 );
			} catch ( \RedisException $e ) {
				// The lock expires on its own after LOCK_TTL.
				self::log( 'lock release failed: ' . $e->getMessage() );
			}
		}

		if ( array() !== $written ) {
			do_action( 'lvc_flushed', $written );
		}
		return $written;
	}

	/** RENAMENX pending → flushing. False when nothing is pending (RENAMENX would answer "no such key"). */
	private function move_pending_aside( \Redis $redis ): bool {
		if ( ! $redis->exists( RedisBuffer::PENDING ) ) {
			return false;
		}
		if ( true !== $redis->renameNx( RedisBuffer::PENDING, self::FLUSHING ) ) {
			self::log( 'RENAMENX failed: ' . ( $redis->getLastError() ?? 'lvc:flushing exists' ) );
			return false;
		}
		return true;
	}

	/**
	 * @param array<int, int> $written Totals added so far, keyed by post id; updated in place.
	 * @return bool True when `lvc:flushing` is fully drained.
	 */
	private function drain( \Redis $redis, array &$written ): bool {
		$all = $redis->hGetAll( self::FLUSHING );
		if ( ! is_array( $all ) ) {
			self::log( 'HGETALL failed: ' . ( $redis->getLastError() ?? 'unknown error' ) );
			return false;
		}

		$uploads    = UploadsDir::current();
		$extensions = $this->config->download_extensions();
		$valid      = array();
		$bad        = array();
		foreach ( $all as $field => $count ) {
			// phpredis returns numeric fields as int keys; Redis wants strings back.
			$field   = (string) $field;
			$count   = (string) $count;
			$decoded = ctype_digit( $count ) && (int) $count > 0 ? Field::decode( $field ) : null;
			$item    = $decoded instanceof ClickField ? self::click( $decoded, $uploads, $extensions ) : $decoded;
			if ( null !== $item ) {
				$valid[] = array( $field, $item, (int) $count );
			} else {
				$bad[] = $field;
			}
		}
		if ( array() !== $bad ) {
			self::log( 'dropped malformed fields: ' . implode( ', ', array_slice( $bad, 0, 10 ) ) );
			$redis->hDel( self::FLUSHING, ...$bad );
		}

		foreach ( array_chunk( $valid, self::BATCH ) as $batch ) {
			$tally = new Tally();
			foreach ( $batch as [ , $item, $n ] ) {
				if ( $item instanceof Click ) {
					$tally->add_click( $item, $n );
				} else {
					$tally->add( $item->post_id, $item->day, $n );
				}
			}
			if ( ! $this->writer->write( $tally ) ) {
				self::log( sprintf( 'batch of %d fields failed, rest left for the next run', count( $batch ) ) );
				return false;
			}
			if ( false === $redis->hDel( self::FLUSHING, ...array_column( $batch, 0 ) ) ) {
				// Already in MySQL: the next run would count this batch again (C10).
				self::log( 'HDEL failed after commit: ' . ( $redis->getLastError() ?? 'unknown error' ) );
				return false;
			}
			foreach ( $tally->per_post() as $post_id => $views ) {
				$written[ $post_id ] = ( $written[ $post_id ] ?? 0 ) + $views;
			}
		}
		return true;
	}

	/**
	 * A buffered click as a Click, without `is_file()`: the file may be gone, the click happened (V37).
	 *
	 * @param string[] $extensions
	 */
	private static function click( ClickField $field, UploadsDir $uploads, array $extensions ): ?Click {
		$target = Target::from_stored( $field->url, $uploads, $extensions );
		return null === $target ? null : new Click( $target, $field->post_id, $field->day );
	}

	private static function log( string $message ): void {
		error_log( '[lvc] flush: ' . $message );
	}
}

/**
 * @param array<string, array{interval: int, display: string}> $schedules
 * @return array<string, array{interval: int, display: string}>
 */
function cron_schedules( array $schedules ): array {
	$schedules['lvc_interval'] = array(
		'interval' => config()->flush_interval(),
		'display'  => 'Lite View Counter flush',
	);
	return $schedules;
}

/** Schedules `lvc_flush` when it is missing; writes the cron option only then. */
function schedule_flush(): void {
	if ( false === wp_next_scheduled( 'lvc_flush' ) ) {
		wp_schedule_event( time() + config()->flush_interval(), 'lvc_interval', 'lvc_flush' );
	}
}

function flusher(): Flusher {
	static $flusher = null;

	return $flusher ??= new Flusher( config(), redis_buffer(), counts_writer() );
}
