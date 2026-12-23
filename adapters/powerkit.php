<?php
declare(strict_types=1);

namespace LVC\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Powerkit "Posts" widget ordered by views (I.powerkit, C18).
 *
 * The widget's query cannot be cached as is: its time frame becomes a new timestamp every second.
 * Here the top `N + 20` ids are ranked once per 15 minutes, keyed on the widget args with the time
 * frame still relative text (`'after' => '1 month ago'`), and the widget fetches only those ids.
 * A relative time frame means "published in that window, ranked by lifetime views" (C15).
 * Powerkit's own `pk_post_views` ordering is never queried.
 */
final class Powerkit {

	public const FILTER = 'powerkit_widget_featured_posts_args';

	/** Spare ids so "avoid duplicate" exclusions can usually still fill the widget. */
	public const SPARE = 20;

	public const TTL = 15 * MINUTE_IN_SECONDS;

	public const PREFIX = 'lvc_pk_top_';

	private const VIEW_ORDERS = array( 'pk_post_views', 'views', 'post_views' );

	/**
	 * @param array<string, mixed> $args Widget WP_Query args.
	 * @return array<string, mixed>
	 */
	public function filter( array $args ): array {
		if ( ! in_array( $args['orderby'] ?? '', self::VIEW_ORDERS, true ) ) {
			return $args;
		}
		$per_page = max( 1, (int) ( $args['posts_per_page'] ?? 5 ) );
		$exclude  = array_map( 'intval', (array) ( $args['post__not_in'] ?? array() ) );

		$ranked = $this->ranked_ids( $args, $per_page );
		$ids    = array_slice( array_values( array_diff( $ranked, $exclude ) ), 0, $per_page );

		if ( count( $ids ) < $per_page && count( $ranked ) >= $per_page + self::SPARE ) {
			// Exclusions used up the cached list, but more posts may qualify: rank them uncached.
			$args['orderby'] = 'post_views';
			unset( $args['views_query'] );
			return $args;
		}

		return array(
			'post_type'           => $args['post_type'] ?? 'post',
			'post_status'         => 'publish',
			'post__in'            => array() !== $ids ? $ids : array( 0 ),
			'orderby'             => 'post__in',
			'posts_per_page'      => $per_page,
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		);
	}

	/**
	 * Top `$per_page + SPARE` ids, cached per widget configuration.
	 *
	 * @param array<string, mixed> $args
	 * @return int[]
	 */
	private function ranked_ids( array $args, int $per_page ): array {
		$top = $args;
		unset( $top['post__not_in'], $top['views_query'] );
		$top['orderby'] = 'post_views';

		$key = self::key( $top );
		$ids = get_transient( $key );
		if ( is_array( $ids ) ) {
			return array_map( 'intval', $ids );
		}

		$query = new \WP_Query(
			array_merge(
				$top,
				array(
					'posts_per_page'   => $per_page + self::SPARE,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => false,
				)
			)
		);
		$ids = array_map( 'intval', $query->posts );
		set_transient( $key, $ids, self::TTL );
		return $ids;
	}

	/**
	 * Includes Polylang's page language, because Polylang limits the ranking query to it.
	 *
	 * @param array<string, mixed> $top Widget args without exclusions.
	 */
	public static function key( array $top ): string {
		$language = function_exists( 'pll_current_language' ) ? (string) pll_current_language() : '';
		return self::PREFIX . md5( $language . wp_json_encode( $top ) );
	}
}

add_filter( Powerkit::FILTER, static fn ( $args ) => is_array( $args ) ? ( new Powerkit() )->filter( $args ) : $args );
