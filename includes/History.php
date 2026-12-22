<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** The tabs of the per-post history (I.history). */
enum HistoryView: string {
	case Daily   = 'daily';
	case Monthly = 'monthly';
	case Yearly  = 'yearly';

	public function unit(): Unit {
		return match ( $this ) {
			self::Daily   => Unit::Day,
			self::Monthly => Unit::Month,
			self::Yearly  => Unit::Year,
		};
	}

	public static function for_unit( Unit $unit ): self {
		return match ( $unit ) {
			Unit::Month => self::Monthly,
			Unit::Year  => self::Yearly,
			default     => self::Daily,
		};
	}
}

/** A validated History request (I.history, V24); `parse` returns null for anything but a published counted post. */
final class HistoryRequest {

	public const POST_PARAM = 'lvc_post';
	public const VIEW_PARAM = 'lvc_view';
	public const BACK_PARAM = 'lvc_back';
	public const MAX_DAYS = 366;
	private const MAX_BACK = 1000;

	private function __construct(
		public readonly \WP_Post $post,
		public readonly HistoryView $view,
		public readonly Period $period,
		public readonly bool $capped,
		public readonly ViewsRequest $back
	) {}

	/**
	 * @param array<mixed>      $get
	 * @param string[]          $counted_types
	 * @param \Closure():?Day   $history_start
	 */
	public static function parse( array $get, array $counted_types, Day $today, \Closure $history_start ): ?self {
		$text = static fn ( string $key ): ?string => isset( $get[ $key ] ) && is_string( $get[ $key ] ) ? $get[ $key ] : null;

		$id = $text( self::POST_PARAM );
		if ( null === $id || 1 !== preg_match( '/^[1-9]\d{0,18}$/', $id ) ) {
			return null;
		}
		$post = get_post( (int) $id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! in_array( $post->post_type, $counted_types, true ) ) {
			return null;
		}

		$view = HistoryView::tryFrom( (string) $text( self::VIEW_PARAM ) ) ?? HistoryView::Daily;
		$from = $text( ViewsRequest::FROM_PARAM );
		$to   = $text( ViewsRequest::TO_PARAM );
		if ( ( null === $from || '' === $from ) && ( null === $to || '' === $to ) ) {
			$period = self::default_period( $view, $today, $history_start );
		} else {
			$period = Period::parse( $view->unit(), $from, $to, $today );
		}
		$capped = HistoryView::Daily === $view && $period->days() > self::MAX_DAYS;
		if ( $capped ) {
			$period = $period->last_days( self::MAX_DAYS );
		}

		$back = $text( self::BACK_PARAM );
		parse_str( null !== $back && strlen( $back ) <= self::MAX_BACK ? $back : '', $list );

		// parse_str() output is unslashed; ViewsRequest::parse() expects slashed request data.
		return new self( $post, $view, $period, $capped, ViewsRequest::parse( wp_slash( $list ), $counted_types, $today ) );
	}

	public static function default_period( HistoryView $view, Day $today, \Closure $history_start ): Period {
		$year = substr( $today->sql(), 0, 4 );

		return match ( $view ) {
			HistoryView::Daily   => Period::parse( Unit::Day, $today->month_sql(), gmdate( 'Y-m-t', (int) strtotime( $today->month_sql() . ' UTC' ) ), $today ),
			HistoryView::Monthly => Period::parse( Unit::Month, "{$year}-01", "{$year}-12", $today ),
			HistoryView::Yearly  => Period::parse( Unit::Year, substr( ( $history_start() ?? $today )->sql(), 0, 4 ), $year, $today ),
		};
	}

	public function back_query(): string {
		return http_build_query( $this->back->back_args() );
	}
}

/** Reads the history of one post (I.history): `rows` is one primary-key SELECT, `start` the only `MIN(day)` (V30). */
final class History {

	private \wpdb $db;

	private Schema $schema;

	private bool $started = false;

	private ?Day $start = null;

	public function __construct( \wpdb $db, Schema $schema ) {
		$this->db     = $db;
		$this->schema = $schema;
	}

	/**
	 * @return array<string, int>
	 */
	public function rows( int $post_id, Period $period ): array {
		if ( null === $period->start || null === $period->end ) {
			return array();
		}
		$days   = Unit::Day === $period->unit;
		$table  = $days ? $this->schema->days_table() : $this->schema->months_table();
		$column = $days ? 'day' : 'month';
		$from   = $days ? $period->start->sql() : $period->start->month_sql();
		$to     = $days ? $period->end->sql() : $period->end->month_sql();
		$query  = Unit::Year === $period->unit
			? $this->db->prepare( 'SELECT YEAR(`month`) AS bucket, SUM(views) AS views FROM %i WHERE post_id = %d AND `month` BETWEEN %s AND %s GROUP BY bucket', $table, $post_id, $from, $to )
			: $this->db->prepare( 'SELECT %i AS bucket, views FROM %i WHERE post_id = %d AND %i BETWEEN %s AND %s', $column, $table, $post_id, $column, $from, $to );

		$out = array();
		foreach ( (array) $this->db->get_results( $query, ARRAY_A ) as $row ) {
			$out[ (string) $row['bucket'] ] = (int) $row['views'];
		}

		return $out;
	}

	public function start(): ?Day {
		if ( ! $this->started ) {
			$min           = $this->db->get_var( "SELECT MIN(`day`) FROM `{$this->schema->days_table()}`" );
			$this->start   = is_string( $min ) ? Day::from_sql( $min ) : null;
			$this->started = true;
		}

		return $this->start;
	}
}
