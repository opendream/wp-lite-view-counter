<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Inspects and drives the view counter (I.cli).
 *
 * Registered as `wp lvc` only when WP-CLI runs. The status data comes from report(), so it can
 * be checked without WP-CLI; the commands only format it.
 */
final class Cli {

	private Config $config;

	private RedisBuffer $buffer;

	private Flusher $flusher;

	private Importer $importer;

	private Schema $schema;

	private \wpdb $db;

	public function __construct( Config $config, RedisBuffer $buffer, Flusher $flusher, Importer $importer, Schema $schema, \wpdb $db ) {
		$this->config   = $config;
		$this->buffer   = $buffer;
		$this->flusher  = $flusher;
		$this->importer = $importer;
		$this->schema   = $schema;
		$this->db       = $db;
	}

	/**
	 * Shows the backend in use, why it is direct, buffered counts, the next flush and the table size.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lvc status
	 *
	 * @param string[]              $args       Unused.
	 * @param array<string, string> $assoc_args Unused.
	 */
	public function status( array $args = array(), array $assoc_args = array() ): void {
		$r = $this->report();

		\WP_CLI::line( 'backend: ' . $r['backend'] );
		if ( null !== $r['direct_reason'] ) {
			\WP_CLI::line( 'direct reason: ' . $r['direct_reason'] );
		}
		if ( null !== $r['redis_db'] ) {
			\WP_CLI::line( 'redis db: ' . $r['redis_db'] );
			\WP_CLI::line( 'maxmemory-policy: ' . ( $r['maxmemory_policy'] ?? 'unknown (CONFIG GET not allowed)' ) );
			\WP_CLI::line( sprintf( 'pending: %d posts, %d views', $r['pending_posts'], $r['pending_views'] ) );
			if ( $r['flushing_posts'] > 0 ) {
				\WP_CLI::line( sprintf( 'left from an earlier flush (lvc:flushing): %d posts, %d views', $r['flushing_posts'], $r['flushing_views'] ) );
			}
		}
		\WP_CLI::line( 'next flush: ' . ( null === $r['next_flush'] ? 'not scheduled' : gmdate( 'Y-m-d H:i:s', $r['next_flush'] ) . ' UTC' ) );
		\WP_CLI::line( 'table rows: ' . ( null === $r['rows'] ? 'table missing' : (string) $r['rows'] ) );

		foreach ( $r['warnings'] as $warning ) {
			\WP_CLI::warning( $warning );
		}
	}

	/**
	 * Runs one flush of buffered Redis counts into MySQL now.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lvc flush
	 *
	 * @param string[]              $args       Unused.
	 * @param array<string, string> $assoc_args Unused.
	 */
	public function flush( array $args = array(), array $assoc_args = array() ): void {
		if ( 'redis' !== $this->config->backend() ) {
			\WP_CLI::success( sprintf( 'Nothing to flush: backend is direct (%s).', (string) $this->config->direct_reason() ) );
			return;
		}
		$redis = $this->buffer->connection();
		if ( null === $redis ) {
			\WP_CLI::error( sprintf( 'Redis unusable: %s. Views are written with direct until it works.', (string) $this->buffer->reason() ) );
			return;
		}

		$written = $this->flusher->flush();
		if ( null === $written ) {
			\WP_CLI::warning( 'Another flush is running (lvc:flush_lock is held). Nothing done.' );
			return;
		}

		$left = $this->hash_size( $redis, Flusher::FLUSHING );
		if ( null !== $left && $left['posts'] > 0 ) {
			\WP_CLI::error( sprintf( 'Flush stopped early: %d posts left in lvc:flushing for the next run (%d views written). See the PHP error log.', $left['posts'], array_sum( $written ) ) );
			return;
		}
		\WP_CLI::success( sprintf( 'Flushed %d views for %d posts.', array_sum( $written ), count( $written ) ) );
	}

	/**
	 * Imports starting values into initial_value. Safe to run again; views are never changed.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Where to import from.
	 * ---
	 * options:
	 *   - pvc
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp lvc import pvc
	 *
	 * @param string[]              $args       Source name.
	 * @param array<string, string> $assoc_args Unused.
	 */
	public function import( array $args, array $assoc_args = array() ): void {
		$source = $args[0] ?? '';
		if ( 'pvc' !== $source ) {
			\WP_CLI::error( sprintf( 'Unknown import source "%s". Supported: pvc.', $source ) );
			return;
		}
		try {
			$count = $this->importer->pvc();
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
			return;
		}
		\WP_CLI::success( sprintf( 'Imported initial_value for %d posts from Post Views Counter.', $count ) );
	}

	/**
	 * @return array{
	 *     backend: string,
	 *     direct_reason: ?string,
	 *     redis_db: ?int,
	 *     maxmemory_policy: ?string,
	 *     pending_posts: int,
	 *     pending_views: int,
	 *     flushing_posts: int,
	 *     flushing_views: int,
	 *     next_flush: ?int,
	 *     rows: ?int,
	 *     warnings: string[]
	 * }
	 */
	public function report(): array {
		$r = array(
			'backend'          => $this->config->backend(),
			'direct_reason'    => $this->config->direct_reason(),
			'redis_db'         => null,
			'maxmemory_policy' => null,
			'pending_posts'    => 0,
			'pending_views'    => 0,
			'flushing_posts'   => 0,
			'flushing_views'   => 0,
			'next_flush'       => null,
			'rows'             => null,
			'warnings'         => array(),
		);

		if ( 'redis' === $r['backend'] ) {
			$redis = $this->buffer->connection();
			if ( null === $redis ) {
				// Configured for Redis, but every view would fall back (V9).
				$r['backend']       = 'direct';
				$r['direct_reason'] = 'Redis unusable: ' . (string) $this->buffer->reason();
				if ( str_starts_with( (string) $this->buffer->reason(), 'SELECT' ) ) {
					$r['warnings'][] = sprintf( 'This Redis server refuses db %d. Many managed hosts and Redis Cluster allow only db 0; every view goes direct there.', $this->config->redis_db() );
				}
			} else {
				$this->redis_report( $redis, $r );
			}
		}

		$next            = wp_next_scheduled( 'lvc_flush' );
		$r['next_flush'] = false === $next ? null : (int) $next;
		if ( $this->config->wp_cron_disabled() && 'redis' === $r['backend'] ) {
			$r['warnings'][] = 'DISABLE_WP_CRON is set: run "wp lvc flush" from system cron.';
		}

		$suppressed = $this->db->suppress_errors( true );
		$rows       = $this->db->get_var( "SELECT COUNT(*) FROM `{$this->schema->table()}`" );
		$this->db->suppress_errors( $suppressed );
		$r['rows'] = null === $rows ? null : (int) $rows;

		return $r;
	}

	/** @param array<string, mixed> $r Report, filled in place. */
	private function redis_report( \Redis $redis, array &$r ): void {
		$r['redis_db'] = $this->config->redis_db();

		foreach ( array( 'pending' => RedisBuffer::PENDING, 'flushing' => Flusher::FLUSHING ) as $name => $key ) {
			$size = $this->hash_size( $redis, $key );
			if ( null === $size ) {
				$r['warnings'][] = "Could not read {$key}.";
				continue;
			}
			$r[ "{$name}_posts" ] = $size['posts'];
			$r[ "{$name}_views" ] = $size['views'];
		}

		try {
			$policy = $redis->config( 'GET', 'maxmemory-policy' );
		} catch ( \RedisException $e ) {
			$policy = false;
		}
		if ( is_array( $policy ) && is_string( $policy['maxmemory-policy'] ?? null ) ) {
			$r['maxmemory_policy'] = $policy['maxmemory-policy'];
			if ( str_starts_with( $r['maxmemory_policy'], 'allkeys-' ) ) {
				$r['warnings'][] = sprintf( 'maxmemory-policy is %s: Redis may evict unflushed counts (they have no TTL). Use noeviction or a volatile-* policy.', $r['maxmemory_policy'] );
			}
		}
	}

	/** @return array{posts: int, views: int}|null */
	private function hash_size( \Redis $redis, string $key ): ?array {
		try {
			$values = $redis->hVals( $key );
		} catch ( \RedisException $e ) {
			return null;
		}
		if ( ! is_array( $values ) ) {
			return null;
		}
		return array(
			'posts' => count( $values ),
			'views' => array_sum( array_map( 'intval', $values ) ),
		);
	}
}

function cli(): Cli {
	global $wpdb;
	return new Cli( config(), redis_buffer(), flusher(), importer(), schema(), $wpdb );
}
