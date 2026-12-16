<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the counts table (C7) and records the install marker (I.schema, V15).
 *
 * `total` is a stored generated column where the server supports it; otherwise a
 * plain indexed column that every writer must keep equal to `initial_value + views` (V5).
 */
final class Schema {

	public const VERSION = '1';
	public const OPTION  = 'lvc_schema_version';

	private \wpdb $db;

	private string $table;

	private ?bool $generated = null;

	/** @var (\Closure(): bool)|null Install step after CREATE (V22); false keeps the marker unset. */
	private ?\Closure $seed;

	public function __construct( \wpdb $db, string $table, ?\Closure $seed = null ) {
		$this->db    = $db;
		$this->table = $table;
		$this->seed  = $seed;
	}

	public function table(): string {
		return $this->table;
	}

	/** Installs unless the saved marker already matches. Hooked on `plugins_loaded`. */
	public function ensure(): bool {
		if ( self::VERSION === get_option( self::OPTION ) ) {
			return true;
		}
		return $this->install();
	}

	/**
	 * Idempotent install. Saves the marker only when every step succeeds; on failure logs
	 * and leaves the marker unset so the next request retries.
	 *
	 * @param bool|null $generated Force the column mode; null detects it from the server version.
	 */
	public function install( ?bool $generated = null ): bool {
		$generated ??= self::supports_generated_columns( (string) $this->db->db_server_info() );

		$suppressed = $this->db->suppress_errors( true );
		$created    = $this->db->query( $this->create_sql( $generated ) );
		$error      = $this->db->last_error;
		$exists     = false !== $created && $this->table_exists();
		$this->db->suppress_errors( $suppressed );

		if ( ! $exists ) {
			error_log( sprintf( '[lvc] schema install failed for %s: %s', $this->table, '' !== $error ? $error : 'table missing after CREATE' ) );
			return false;
		}

		$this->generated = null;

		if ( null !== $this->seed && true !== ( $this->seed )() ) {
			return false;
		}

		return update_option( self::OPTION, self::VERSION, true ) || self::VERSION === get_option( self::OPTION );
	}

	/** Whether `total` is generated, read from the live table so writers know whether to set it (V5). */
	public function total_is_generated(): bool {
		if ( null === $this->generated ) {
			$column          = $this->db->get_row( "SHOW COLUMNS FROM `{$this->table}` LIKE 'total'", ARRAY_A );
			$this->generated = is_array( $column ) && false !== stripos( (string) ( $column['Extra'] ?? '' ), 'GENERATED' );
		}
		return $this->generated;
	}

	/** MySQL 5.7+ or MariaDB 10.2+, from a server info string such as `8.0.36` or `5.5.5-10.6.12-MariaDB`. */
	public static function supports_generated_columns( string $server_info ): bool {
		if ( 1 === preg_match( '/(\d+\.\d+(?:\.\d+)?)[^-]*-MariaDB/i', $server_info, $m ) ) {
			return version_compare( $m[1], '10.2', '>=' );
		}
		if ( 1 === preg_match( '/^(\d+\.\d+(?:\.\d+)?)/', $server_info, $m ) ) {
			return version_compare( $m[1], '5.7', '>=' );
		}
		return false;
	}

	private function create_sql( bool $generated ): string {
		$total = $generated
			? 'total BIGINT UNSIGNED AS (initial_value + views) STORED'
			: 'total BIGINT UNSIGNED NOT NULL DEFAULT 0';

		return "CREATE TABLE IF NOT EXISTS `{$this->table}` (
			post_id BIGINT UNSIGNED NOT NULL,
			initial_value BIGINT UNSIGNED NOT NULL DEFAULT 0,
			views BIGINT UNSIGNED NOT NULL DEFAULT 0,
			{$total},
			PRIMARY KEY  (post_id),
			KEY total (total)
		) {$this->db->get_charset_collate()}";
	}

	/** Works for temporary tables too, which `SHOW TABLES` does not list. */
	private function table_exists(): bool {
		return null !== $this->db->get_row( "SHOW COLUMNS FROM `{$this->table}` LIKE 'post_id'" );
	}
}

function schema(): Schema {
	static $schema = null;

	if ( null === $schema ) {
		global $wpdb;
		$schema = new Schema( $wpdb, config()->table( $wpdb->prefix ), static fn (): bool => importer()->seed() );
	}
	return $schema;
}
