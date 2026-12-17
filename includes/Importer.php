<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Imports starting values into `initial_value` (V16). Never touches `views` (V4).
 *
 * Post Views Counter keeps lifetime totals in `{prefix}post_views` rows with `type = 4` and
 * `period = 'total'` (I.pvc). Another counter's table gives a post id column and a value column
 * (V23). Either way one `INSERT ... SELECT` copies values for posts of counted types that still
 * exist; reruns overwrite `initial_value` with the same numbers.
 */
final class Importer {

	private \wpdb $db;

	private Schema $schema;

	private string $pvc_table;

	private const IDENTIFIER = '/^[A-Za-z0-9_]{1,64}$/';

	public function __construct( \wpdb $db, Schema $schema, string $pvc_table ) {
		$this->db        = $db;
		$this->schema    = $schema;
		$this->pvc_table = $pvc_table;
	}

	public function pvc_table_exists(): bool {
		$suppressed = $this->db->suppress_errors( true );
		$column     = $this->db->get_row( "SHOW COLUMNS FROM `{$this->pvc_table}` LIKE 'count'" );
		$this->db->suppress_errors( $suppressed );

		return null !== $column;
	}

	/**
	 * Copies PVC lifetime totals into `initial_value`.
	 *
	 * @return int Number of posts imported.
	 * @throws \RuntimeException When the PVC table is missing or a query fails.
	 */
	public function pvc(): int {
		if ( ! $this->pvc_table_exists() ) {
			throw new \RuntimeException( sprintf( 'Post Views Counter table %s not found', $this->pvc_table ) );
		}

		$source = "FROM `{$this->pvc_table}` pv {$this->counted_posts( 'pv.id' )} WHERE pv.type = 4 AND pv.period = 'total'";
		return $this->copy( $source, 'pv.id', 'pv.count', 'PVC import' );
	}

	/**
	 * Copies another counter's values into `initial_value` (V23). The table name is used as given
	 * (prefix included). Rows with a NULL or negative value are skipped.
	 *
	 * @return int Number of posts imported.
	 * @throws \RuntimeException On a bad identifier (before any query), a missing table or column,
	 *                           or a failed query.
	 */
	public function table( string $table, string $id_column, string $value_column ): int {
		$names = array(
			'table name'   => $table,
			'id column'    => $id_column,
			'value column' => $value_column,
		);
		foreach ( $names as $label => $name ) {
			if ( 1 !== preg_match( self::IDENTIFIER, $name ) ) {
				throw new \RuntimeException( sprintf( 'Invalid %s "%s": use 1 to 64 letters, digits or underscores.', $label, $name ) );
			}
		}

		$suppressed = $this->db->suppress_errors( true );
		$columns    = $this->db->get_col( "SHOW COLUMNS FROM `{$table}`" );
		$this->db->suppress_errors( $suppressed );
		if ( array() === $columns ) {
			throw new \RuntimeException( sprintf( 'Table %s not found', $table ) );
		}
		$columns = array_map( 'strtolower', $columns );
		foreach ( array( $id_column, $value_column ) as $column ) {
			if ( ! in_array( strtolower( $column ), $columns, true ) ) {
				throw new \RuntimeException( sprintf( 'Column %s not found in table %s', $column, $table ) );
			}
		}

		$id     = "src.`{$id_column}`";
		$value  = "src.`{$value_column}`";
		$source = "FROM `{$table}` src {$this->counted_posts( $id )} WHERE {$value} IS NOT NULL AND {$value} >= 0";
		return $this->copy( $source, $id, $value, 'Table import' );
	}

	/** `JOIN` keeping only existing posts of counted types (V16). */
	private function counted_posts( string $id ): string {
		$types = config()->post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		return $this->db->prepare( "JOIN {$this->db->posts} p ON p.ID = {$id} AND p.post_type IN ({$in})", $types );
	}

	/**
	 * Runs `INSERT ... SELECT {$id}, {$value} {$source}` into `initial_value` (V4, V16).
	 *
	 * @return int Number of source rows copied.
	 * @throws \RuntimeException When a query fails.
	 */
	private function copy( string $source, string $id, string $value, string $label ): int {
		$table = $this->schema->table();
		// Target columns are qualified: a source table may have its own `views` or `total`.
		// Fallback mode: `total` is set before `initial_value` and reads only `views`, so the
		// result is the same under MySQL and MariaDB assignment order (V5; see Direct).
		$sql = $this->schema->total_is_generated()
			? "INSERT INTO `{$table}` (post_id, initial_value) SELECT {$id}, {$value} {$source} ON DUPLICATE KEY UPDATE `{$table}`.initial_value = {$value}"
			: "INSERT INTO `{$table}` (post_id, initial_value, total) SELECT {$id}, {$value}, {$value} {$source} ON DUPLICATE KEY UPDATE `{$table}`.total = {$value} + `{$table}`.views, `{$table}`.initial_value = {$value}";

		$suppressed = $this->db->suppress_errors( true );
		$result     = $this->db->query( $sql );
		$error      = $this->db->last_error;
		$imported   = false === $result ? null : $this->db->get_var( "SELECT COUNT(*) {$source}" );
		$this->db->suppress_errors( $suppressed );

		if ( false === $result || null === $imported ) {
			throw new \RuntimeException( sprintf( '%s failed: %s', $label, '' !== $error ? $error : $this->db->last_error ) );
		}
		return (int) $imported;
	}

	/**
	 * Install step (V22): seeds from PVC when its table exists. Missing table → nothing to do.
	 * Never throws; a failure is logged and returns false so the install marker stays unset (V15).
	 */
	public function seed(): bool {
		if ( ! $this->pvc_table_exists() ) {
			return true;
		}
		try {
			$this->pvc();
			return true;
		} catch ( \RuntimeException $e ) {
			error_log( '[lvc] install seed from PVC failed: ' . $e->getMessage() );
			return false;
		}
	}
}

function importer(): Importer {
	static $importer = null;

	if ( null === $importer ) {
		global $wpdb;
		$importer = new Importer( $wpdb, schema(), $wpdb->prefix . 'post_views' );
	}
	return $importer;
}
