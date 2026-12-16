<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Reads display counts (I.read) from MySQL only (C11).
 *
 * Counts for a whole query load in one `SELECT ... WHERE post_id IN (...)` from the
 * `the_posts` filter, then single reads hit the per-request cache (V19). A missing row is 0 (V3).
 */
final class Reader {

	private \wpdb $db;

	private Schema $schema;

	/** @var array<int, int> post_id => total, missing rows cached as 0 */
	private array $cache = array();

	public function __construct( \wpdb $db, Schema $schema ) {
		$this->db     = $db;
		$this->schema = $schema;
	}

	public function get( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}
		if ( ! isset( $this->cache[ $post_id ] ) ) {
			$this->load( array( $post_id ) );
		}
		return $this->cache[ $post_id ];
	}

	/**
	 * `the_posts` filter: loads counts for the query's posts of counted types in one SELECT.
	 *
	 * @param mixed $posts
	 * @return mixed the posts, unchanged
	 */
	public function prime( $posts ) {
		if ( ! is_array( $posts ) ) {
			return $posts;
		}

		$types = config()->post_types();
		$ids   = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && $post->ID > 0 && in_array( $post->post_type, $types, true ) && ! isset( $this->cache[ $post->ID ] ) ) {
				$ids[ $post->ID ] = $post->ID;
			}
		}
		if ( array() !== $ids ) {
			$this->load( array_values( $ids ) );
		}
		return $posts;
	}

	/** @param int[] $ids positive, not yet cached */
	private function load( array $ids ): void {
		foreach ( $ids as $id ) {
			$this->cache[ $id ] = 0;
		}

		$table      = $this->schema->table();
		$list       = implode( ',', array_map( 'intval', $ids ) );
		$suppressed = $this->db->suppress_errors( true );
		$rows       = $this->db->get_results( "SELECT post_id, total FROM `{$table}` WHERE post_id IN ({$list})", ARRAY_A );
		$error      = $this->db->last_error;
		$this->db->suppress_errors( $suppressed );

		if ( '' !== $error ) {
			error_log( sprintf( '[lvc] read failed: %s', $error ) );
		}
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$this->cache[ (int) $row['post_id'] ] = (int) $row['total'];
		}
	}
}

function reader(): Reader {
	static $reader = null;

	if ( null === $reader ) {
		global $wpdb;
		$reader = new Reader( $wpdb, schema() );
	}
	return $reader;
}
