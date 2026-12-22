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

	/** The tab that opens for a list period; All time → Daily, whose range is then the default. */
	public static function for_unit( Unit $unit ): self {
		return match ( $unit ) {
			Unit::Month => self::Monthly,
			Unit::Year  => self::Yearly,
			default     => self::Daily,
		};
	}
}

/**
 * A validated History request (I.history, V24), parsed once. `parse` returns null when the request is not
 * for a published post of a counted type, so the caller shows the list and reads no history.
 */
final class HistoryRequest {

	public const POST_PARAM = 'lvc_post';
	public const VIEW_PARAM = 'lvc_view';
	public const BACK_PARAM = 'lvc_back';
	/** Most days the Daily tab lists (I.history). */
	public const MAX_DAYS = 366;
	/** Longest `lvc_back` read; a real list state is far shorter. */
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
	 * @param \Closure():?Day   $history_start Called only when a default range needs it, after the post checks.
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

		return new self( $post, $view, $period, $capped, ViewsRequest::parse( $list, $counted_types, $today ) );
	}

	/** Daily: this calendar month (rows stop at today). Monthly: this year. Yearly: the history start year through this year. */
	public static function default_period( HistoryView $view, Day $today, \Closure $history_start ): Period {
		$year = substr( $today->sql(), 0, 4 );

		return match ( $view ) {
			HistoryView::Daily   => Period::parse( Unit::Day, $today->month_sql(), gmdate( 'Y-m-t', (int) strtotime( $today->month_sql() . ' UTC' ) ), $today ),
			HistoryView::Monthly => Period::parse( Unit::Month, "{$year}-01", "{$year}-12", $today ),
			HistoryView::Yearly  => Period::parse( Unit::Year, substr( ( $history_start() ?? $today )->sql(), 0, 4 ), $year, $today ),
		};
	}

	/** The list's state as one query string, re-serialised from the parsed request (never the raw input). */
	public function back_query(): string {
		return http_build_query( $this->back->back_args() );
	}
}

/**
 * Reads the history of one post (I.history). The only code that does, apart from PeriodViews for the list.
 * V30: `rows` is one SELECT on the primary key, `start` is the only `MIN(day)` query.
 */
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
	 * Views per bucket in the period: `YYYY-MM-DD` (Day), `YYYY-MM-01` (Month) or `YYYY` (Year) => views.
	 * A bucket without a row is absent (read it as 0).
	 *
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
		$select = match ( $period->unit ) {
			Unit::Year => "SELECT YEAR(`month`) AS bucket, SUM(views) AS views FROM `{$table}` WHERE post_id = %d AND `month` BETWEEN %s AND %s GROUP BY bucket",
			default    => "SELECT `{$column}` AS bucket, views FROM `{$table}` WHERE post_id = %d AND `{$column}` BETWEEN %s AND %s",
		};

		$out = array();
		foreach ( (array) $this->db->get_results( $this->db->prepare( $select, $post_id, $from, $to ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$out[ (string) $row['bucket'] ] = (int) $row['views'];
		}

		return $out;
	}

	/** The first day with a per-day count (`MIN(day)`), null when history has no rows yet. Asked once. */
	public function start(): ?Day {
		if ( ! $this->started ) {
			$min           = $this->db->get_var( "SELECT MIN(`day`) FROM `{$this->schema->days_table()}`" );
			$this->start   = is_string( $min ) ? Day::from_sql( $min ) : null;
			$this->started = true;
		}

		return $this->start;
	}
}
