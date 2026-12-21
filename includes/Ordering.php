<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * `orderby=post_views` on WP_Query (I.query).
 *
 * Joins the counts table by primary key, so rows never multiply and no GROUP BY or
 * DISTINCT is needed (V13); a post without a row sorts as 0 (V3). Only `join` and
 * `orderby` change: touching `fields` would turn off WordPress's query cache.
 *
 * View-ordered queries get the `lvc_bucket` query var, which changes every flush interval,
 * so their object-cache key changes with it and cached rankings expire (V14).
 */
final class Ordering {

	public const ORDERBY    = 'post_views';
	public const BUCKET_VAR = 'lvc_bucket';

	private const ALIAS = 'lvc_views';

	private \wpdb $db;

	private Schema $schema;

	private Config $config;

	public function __construct( \wpdb $db, Schema $schema, Config $config ) {
		$this->db     = $db;
		$this->schema = $schema;
		$this->config = $config;
	}

	public static function applies( \WP_Query $query ): bool {
		return self::ORDERBY === $query->get( 'orderby' );
	}

	/** Current flush interval number. */
	public function bucket(): int {
		return intdiv( time(), $this->config->flush_interval() );
	}

	/** `pre_get_posts`: runs before WordPress builds the cache key from the query vars. */
	public function tag( \WP_Query $query ): void {
		if ( self::applies( $query ) ) {
			$query->set( self::BUCKET_VAR, $this->bucket() );
		}
	}

	/**
	 * `posts_clauses` filter.
	 *
	 * @param array<string, string> $clauses
	 * @return array<string, string>
	 */
	public function clauses( array $clauses, \WP_Query $query ): array {
		if ( ! self::applies( $query ) ) {
			return $clauses;
		}

		$table     = $this->schema->table();
		$posts     = $this->db->posts;
		$alias     = self::ALIAS;
		$direction = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';

		$clauses['join']    = ( $clauses['join'] ?? '' ) . " LEFT JOIN `{$table}` AS {$alias} ON {$alias}.post_id = {$posts}.ID";
		$clauses['orderby'] = "COALESCE({$alias}.total, 0) {$direction}, {$posts}.post_date DESC, {$posts}.ID DESC";

		return $clauses;
	}
}

function ordering(): Ordering {
	static $ordering = null;

	if ( null === $ordering ) {
		global $wpdb;
		$ordering = new Ordering( $wpdb, schema(), config() );
	}
	return $ordering;
}
