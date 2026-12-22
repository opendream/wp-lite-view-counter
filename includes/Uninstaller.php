<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin removal (I.uninstall). Keeps every count and the history unless `LVC_DROP_TABLE_ON_UNINSTALL` is true (V20).
 *
 * Kept tables → the install marker stays too, so a reinstall does not seed from PVC again over
 * `initial_value` numbers replaced since (V22). Dropped tables (counts, `_days`, `_months`) → the marker and the Redis keys go
 * with it, so a reinstall creates the table and starts from nothing.
 */
final class Uninstaller {

	public const REDIS_KEYS = array( RedisBuffer::PENDING, Flusher::FLUSHING, Flusher::LOCK );

	private Config $config;

	private \wpdb $db;

	private Schema $schema;

	private RedisBuffer $buffer;

	public function __construct( Config $config, \wpdb $db, Schema $schema, RedisBuffer $buffer ) {
		$this->config = $config;
		$this->db     = $db;
		$this->schema = $schema;
		$this->buffer = $buffer;
	}

	/** @return bool True when the tables were dropped. */
	public function run(): bool {
		wp_clear_scheduled_hook( 'lvc_flush' );

		if ( ! $this->config->drop_table_on_uninstall() ) {
			return false;
		}

		$suppressed = $this->db->suppress_errors( true );
		$tables     = array( $this->schema->table(), $this->schema->days_table(), $this->schema->months_table() );
		$dropped    = $this->db->query( 'DROP TABLE IF EXISTS `' . implode( '`, `', $tables ) . '`' );
		$error      = $this->db->last_error;
		$this->db->suppress_errors( $suppressed );
		if ( false === $dropped ) {
			error_log( sprintf( '[lvc] uninstall: dropping %s failed: %s', implode( ', ', $tables ), $error ) );
			return false;
		}

		delete_option( Schema::OPTION );
		$this->delete_redis_keys();
		return true;
	}

	private function delete_redis_keys(): void {
		if ( 'redis' !== $this->config->backend() ) {
			return;
		}
		$redis = $this->buffer->connection();
		if ( null === $redis ) {
			return;
		}
		try {
			$redis->del( self::REDIS_KEYS );
		} catch ( \RedisException $e ) {
			error_log( '[lvc] uninstall: deleting Redis keys failed: ' . $e->getMessage() );
		}
	}
}

function uninstaller(): Uninstaller {
	global $wpdb;
	return new Uninstaller( config(), $wpdb, schema(), redis_buffer() );
}
