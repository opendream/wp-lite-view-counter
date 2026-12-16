<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * `direct` backend: one view is one upsert on the counts table (V8).
 *
 * In fallback mode `total` is a plain column, so the upsert sets it too (V5). It is assigned
 * before `views` so the result is the same whether the server applies assignments left to
 * right (MySQL) or from the old row (MariaDB SIMULTANEOUS_ASSIGNMENT).
 */
final class Direct {

	private \wpdb $db;

	private Schema $schema;

	public function __construct( \wpdb $db, Schema $schema ) {
		$this->db     = $db;
		$this->schema = $schema;
	}

	/** Adds one view. Never prints or throws; false (and a log line) when the write fails. */
	public function add( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$table = $this->schema->table();
		$sql   = $this->schema->total_is_generated()
			? "INSERT INTO `{$table}` (post_id, views) VALUES (%d, 1) ON DUPLICATE KEY UPDATE views = views + 1"
			: "INSERT INTO `{$table}` (post_id, views, total) VALUES (%d, 1, 1) ON DUPLICATE KEY UPDATE total = initial_value + views + 1, views = views + 1";

		$suppressed = $this->db->suppress_errors( true );
		$result     = $this->db->query( $this->db->prepare( $sql, $post_id ) );
		$error      = $this->db->last_error;
		$this->db->suppress_errors( $suppressed );

		if ( false === $result ) {
			error_log( sprintf( '[lvc] direct write failed for post %d: %s', $post_id, $error ) );
			return false;
		}
		return true;
	}
}

function direct(): Direct {
	static $direct = null;

	if ( null === $direct ) {
		global $wpdb;
		$direct = new Direct( $wpdb, schema() );
	}
	return $direct;
}
