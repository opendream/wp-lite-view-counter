<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The only code that writes view counts: counts, `_days` and `_months` in one transaction (V25, V26).
 *
 * Any failed statement rolls the whole write back, so the three tables never disagree (V27) and the
 * caller can keep the data and retry. InnoDB assumed; on MyISAM the statements still run but are not atomic.
 *
 * In fallback mode `total` is a plain column, so the counts upsert sets it too (V5). It is assigned
 * before `views` so the result is the same whether the server applies assignments left to right
 * (MySQL) or from the old row (MariaDB SIMULTANEOUS_ASSIGNMENT).
 */
final class CountsWriter {

	private \wpdb $db;

	private Schema $schema;

	public function __construct( \wpdb $db, Schema $schema ) {
		$this->db     = $db;
		$this->schema = $schema;
	}

	/** Never prints or throws. False (and a log line) when the write failed and was rolled back. */
	public function write( Tally $tally ): bool {
		if ( $tally->is_empty() ) {
			return true;
		}

		$suppressed = $this->db->suppress_errors( true );
		$error      = null;
		foreach ( array_merge( array( 'START TRANSACTION' ), $this->statements( $tally ), array( 'COMMIT' ) ) as $sql ) {
			if ( false === $this->db->query( $sql ) ) {
				$error = $this->db->last_error;
				$this->db->query( 'ROLLBACK' );
				break;
			}
		}
		$this->db->suppress_errors( $suppressed );

		if ( null !== $error ) {
			error_log( sprintf( '[lvc] write of %d posts failed, rolled back: %s', count( $tally->per_post() ), $error ) );
			return false;
		}
		return true;
	}

	/** @return string[] */
	private function statements( Tally $tally ): array {
		$sql = array( $this->counts_sql( $tally->per_post() ) );
		if ( array() !== $tally->per_day() ) {
			$sql[] = $this->history_sql( $this->schema->days_table(), 'day', $tally->per_day() );
			$sql[] = $this->history_sql( $this->schema->months_table(), 'month', $tally->per_month() );
		}
		return $sql;
	}

	/** One statement for all posts (C8). @param array<int, int> $per_post post_id → views to add */
	private function counts_sql( array $per_post ): string {
		$table     = $this->schema->table();
		$generated = $this->schema->total_is_generated();
		$rows      = array();
		foreach ( $per_post as $post_id => $views ) {
			$rows[] = $generated ? sprintf( '(%d,%d)', $post_id, $views ) : sprintf( '(%d,%d,%d)', $post_id, $views, $views );
		}
		return $generated
			? "INSERT INTO `{$table}` (post_id, views) VALUES " . implode( ',', $rows ) . ' ON DUPLICATE KEY UPDATE views = views + VALUES(views)'
			: "INSERT INTO `{$table}` (post_id, views, total) VALUES " . implode( ',', $rows ) . ' ON DUPLICATE KEY UPDATE total = initial_value + views + VALUES(views), views = views + VALUES(views)';
	}

	/**
	 * @param array<string, array<int, int>> $per_period `YYYY-MM-DD` → post_id → views; dates come from Day, never from input
	 */
	private function history_sql( string $table, string $column, array $per_period ): string {
		$rows = array();
		foreach ( $per_period as $date => $per_post ) {
			foreach ( $per_post as $post_id => $views ) {
				$rows[] = sprintf( "(%d,'%s',%d)", $post_id, $date, $views );
			}
		}
		return "INSERT INTO `{$table}` (post_id, `{$column}`, views) VALUES " . implode( ',', $rows ) . ' ON DUPLICATE KEY UPDATE views = views + VALUES(views)';
	}
}

function counts_writer(): CountsWriter {
	static $writer = null;

	if ( null === $writer ) {
		global $wpdb;
		$writer = new CountsWriter( $wpdb, schema() );
	}
	return $writer;
}
