<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Imports starting values into `initial_value` (V16). Never touches `views` (V4).
 *
 * Post Views Counter keeps lifetime totals in `{prefix}post_views` rows with `type = 4` and
 * `period = 'total'` (I.pvc). One `INSERT ... SELECT` copies them for posts of counted types
 * that still exist; reruns overwrite `initial_value` with the same numbers.
 */
final class Importer {

	private \wpdb $db;

	private Schema $schema;

	private string $pvc_table;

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

		$types  = config()->post_types();
		$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$source = $this->db->prepare(
			"FROM `{$this->pvc_table}` pv
			JOIN {$this->db->posts} p ON p.ID = pv.id AND p.post_type IN ({$in})
			WHERE pv.type = 4 AND pv.period = 'total'",
			$types
		);

		$table = $this->schema->table();
		// Fallback mode: `total` is set before `initial_value` and reads only `views`, so the
		// result is the same under MySQL and MariaDB assignment order (V5; see Direct).
		$sql = $this->schema->total_is_generated()
			? "INSERT INTO `{$table}` (post_id, initial_value) SELECT pv.id, pv.count {$source} ON DUPLICATE KEY UPDATE initial_value = pv.count"
			: "INSERT INTO `{$table}` (post_id, initial_value, total) SELECT pv.id, pv.count, pv.count {$source} ON DUPLICATE KEY UPDATE total = pv.count + views, initial_value = pv.count";

		$suppressed = $this->db->suppress_errors( true );
		$result     = $this->db->query( $sql );
		$error      = $this->db->last_error;
		$imported   = false === $result ? null : $this->db->get_var( "SELECT COUNT(*) {$source}" );
		$this->db->suppress_errors( $suppressed );

		if ( false === $result || null === $imported ) {
			throw new \RuntimeException( sprintf( 'PVC import failed: %s', '' !== $error ? $error : $this->db->last_error ) );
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
