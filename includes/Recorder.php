<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Writes one accepted view or click to the configured buffer (V8). With `redis` that is one HINCRBY and
 * no MySQL write; when Redis cannot take it, the view goes `direct` instead (V9).
 */
final class Recorder {

	private Config $config;

	private RedisBuffer $redis;

	private Direct $direct;

	/** @var \Closure(): Day */
	private \Closure $today;

	/** @param (\Closure(): Day)|null $today */
	public function __construct( Config $config, RedisBuffer $redis, Direct $direct, ?\Closure $today = null ) {
		$this->config = $config;
		$this->redis  = $redis;
		$this->direct = $direct;
		$this->today  = $today ?? Day::today( ... );
	}

	/** The day is fixed here, when the view happens, not when it is flushed (C21). */
	public function record( int $post_id ): bool {
		$day = ( $this->today )();
		if ( 'redis' === $this->config->backend() && $this->redis->add( $post_id, $day ) ) {
			return true;
		}
		return $this->direct->add( $post_id, $day );
	}

	/** The click carries its day, fixed when it happened (C21); same Redis-then-direct fallback as a view (V9). */
	public function record_click( Click $click ): bool {
		if ( 'redis' === $this->config->backend() && $this->redis->add_click( $click ) ) {
			return true;
		}
		return $this->direct->add_click( $click );
	}
}

function recorder(): Recorder {
	static $recorder = null;

	return $recorder ??= new Recorder( config(), redis_buffer(), direct() );
}
