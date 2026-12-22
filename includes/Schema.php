<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the counts table, the two history tables `_days` and `_months` (C7) and the three click tables
 * `_targets`, `_click_days` and `_click_months` (C26), and records the install marker (I.schema, V15).
 *
 * `total` is a stored generated column where the server supports it; otherwise a
 * plain indexed column that every writer must keep equal to `initial_value + views` (V5).
 */
final class Schema {

	public const VERSION = '3';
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

	public function days_table(): string {
		return $this->table . '_days';
	}

	public function months_table(): string {
		return $this->table . '_months';
	}

	public function targets_table(): string {
		return $this->table . '_targets';
	}

	public function click_days_table(): string {
		return $this->table . '_click_days';
	}

	public function click_months_table(): string {
		return $this->table . '_click_months';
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
		$first_install = false === get_option( self::OPTION );

		$suppressed = $this->db->suppress_errors( true );
		$failed     = null;
		foreach ( array(
			$this->table          => $this->create_sql( $generated ),
			$this->days_table()   => $this->create_days_sql(),
			$this->months_table() => $this->create_months_sql(),
			$this->targets_table()      => $this->create_targets_sql(),
			$this->click_days_table()   => $this->create_click_days_sql(),
			$this->click_months_table() => $this->create_click_months_sql(),
		) as $name => $sql ) {
			$created = $this->db->query( $sql );
			if ( false === $created || ! $this->table_exists( $name ) ) {
				$failed = array( $name, $this->db->last_error );
				break;
			}
		}
		$this->db->suppress_errors( $suppressed );

		if ( null !== $failed ) {
			error_log( sprintf( '[lvc] schema install failed for %s: %s', $failed[0], '' !== $failed[1] ? $failed[1] : 'table missing after CREATE' ) );
			return false;
		}

		$this->generated = null;

		if ( $first_install && null !== $this->seed && true !== ( $this->seed )() ) {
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

	private function create_days_sql(): string {
		return "CREATE TABLE IF NOT EXISTS `{$this->days_table()}` (
			`day` DATE NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			views INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (post_id, `day`),
			KEY day_post (`day`, post_id, views)
		) {$this->db->get_charset_collate()}";
	}

	private function create_months_sql(): string {
		return "CREATE TABLE IF NOT EXISTS `{$this->months_table()}` (
			`month` DATE NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			views BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (post_id, `month`),
			KEY month_post (`month`, post_id, views)
		) {$this->db->get_charset_collate()}";
	}

	private function create_targets_sql(): string {
		return "CREATE TABLE IF NOT EXISTS `{$this->targets_table()}` (
			target BINARY(16) NOT NULL,
			kind TINYINT UNSIGNED NOT NULL,
			url VARCHAR(2048) NOT NULL,
			clicks BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (target),
			KEY clicks (clicks)
		) {$this->db->get_charset_collate()}";
	}

	private function create_click_days_sql(): string {
		return "CREATE TABLE IF NOT EXISTS `{$this->click_days_table()}` (
			`day` DATE NOT NULL,
			target BINARY(16) NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			clicks INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (target, post_id, `day`),
			KEY day_target (`day`, target, clicks),
			KEY post_day (post_id, `day`, target, clicks)
		) {$this->db->get_charset_collate()}";
	}

	private function create_click_months_sql(): string {
		return "CREATE TABLE IF NOT EXISTS `{$this->click_months_table()}` (
			`month` DATE NOT NULL,
			target BINARY(16) NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			clicks BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (target, post_id, `month`),
			KEY month_target (`month`, target, clicks),
			KEY post_month (post_id, `month`, target, clicks)
		) {$this->db->get_charset_collate()}";
	}

	/** Works for temporary tables too, which `SHOW TABLES` does not list. Any column will do: not every table has `post_id`. */
	private function table_exists( string $table ): bool {
		return null !== $this->db->get_row( "SHOW COLUMNS FROM `{$table}`" );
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
