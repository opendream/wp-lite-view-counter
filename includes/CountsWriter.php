<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The only code that writes counts: views (counts, `_days`, `_months`) and clicks (`_targets`, `_click_days`,
 * `_click_months`) of one tally in one transaction (V25, V26, V32, V37, V5).
 * InnoDB assumed; on MyISAM the statements still run but are not atomic.
 */
final class CountsWriter {

	private \wpdb $db;

	private Schema $schema;

	public function __construct( \wpdb $db, Schema $schema ) {
		$this->db     = $db;
		$this->schema = $schema;
	}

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
			error_log(
				sprintf(
					'[lvc] write of %d posts%s failed, rolled back: %s',
					count( $tally->per_post() ),
					array() === $tally->per_target() ? '' : sprintf( ' and %d click targets', count( $tally->per_target() ) ),
					$error
				)
			);
			return false;
		}
		return true;
	}

	/** @return string[] */
	private function statements( Tally $tally ): array {
		$sql = array();
		if ( array() !== $tally->per_post() ) {
			$sql[] = $this->counts_sql( $tally->per_post() );
		}
		if ( array() !== $tally->per_day() ) {
			$sql[] = $this->history_sql( $this->schema->days_table(), 'day', $tally->per_day() );
			$sql[] = $this->history_sql( $this->schema->months_table(), 'month', $tally->per_month() );
		}
		if ( array() !== $tally->per_target() ) {
			$sql[] = $this->targets_sql( $tally->per_target() );
			$sql[] = $this->click_history_sql( $this->schema->click_days_table(), 'day', $tally->click_days() );
			$sql[] = $this->click_history_sql( $this->schema->click_months_table(), 'month', $tally->click_months() );
		}
		return $sql;
	}

	/**
	 * One statement for all posts (C8).
	 *
	 * @param array<int, int> $per_post
	 */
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

	/** @param array<string, array<int, int>> $per_period */
	private function history_sql( string $table, string $column, array $per_period ): string {
		$rows = array();
		foreach ( $per_period as $date => $per_post ) {
			foreach ( $per_post as $post_id => $views ) {
				$rows[] = sprintf( "(%d,'%s',%d)", $post_id, $date, $views );
			}
		}
		return "INSERT INTO `{$table}` (post_id, `{$column}`, views) VALUES " . implode( ',', $rows ) . ' ON DUPLICATE KEY UPDATE views = views + VALUES(views)';
	}

	/** @param array<string, array{kind: int, url: string, clicks: int}> $targets */
	private function targets_sql( array $targets ): string {
		$rows = array();
		foreach ( $targets as $hex => $t ) {
			$rows[] = sprintf( "(X'%s',%d,%s,%d)", $hex, $t['kind'], $this->db->prepare( '%s', $t['url'] ), $t['clicks'] );
		}
		return "INSERT INTO `{$this->schema->targets_table()}` (target, kind, url, clicks) VALUES " . implode( ',', $rows ) . ' ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)';
	}

	/** @param array<string, array<string, array<int, int>>> $per_period */
	private function click_history_sql( string $table, string $column, array $per_period ): string {
		$rows = array();
		foreach ( $per_period as $date => $per_target ) {
			foreach ( $per_target as $hex => $per_post ) {
				foreach ( $per_post as $post_id => $clicks ) {
					$rows[] = sprintf( "('%s',X'%s',%d,%d)", $date, $hex, $post_id, $clicks );
				}
			}
		}
		return "INSERT INTO `{$table}` (`{$column}`, target, post_id, clicks) VALUES " . implode( ',', $rows ) . ' ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)';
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
