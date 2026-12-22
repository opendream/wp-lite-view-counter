<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** Period views per post for the View counts list (V29): whole months from `_months`, partial-month edges from `_days`. */
final class PeriodViews {

	private Schema $schema;

	public function __construct( Schema $schema ) {
		$this->schema = $schema;
	}

	public function sql( Period $period ): string {
		$start = $period->start;
		$end   = $period->end;
		if ( null === $start || null === $end ) {
			throw new \LogicException( 'All time has no period query' );
		}

		$pieces = array();
		if ( Unit::Day !== $period->unit ) {
			$pieces[] = $this->months( $start, $end );
		} elseif ( $start->month_sql() === $end->month_sql() ) {
			$pieces[] = $this->is_first( $start ) && $this->is_last( $end )
				? $this->months( $start, $end )
				: $this->days( $start, $end );
		} else {
			$whole_from = $start->first_of_month();
			$whole_to   = $end->first_of_month();
			if ( ! $this->is_first( $start ) ) {
				$pieces[]   = $this->days( $start, $start->last_of_month() );
				$whole_from = $start->next_month();
			}
			if ( ! $this->is_last( $end ) ) {
				$pieces[] = $this->days( $end->first_of_month(), $end );
				$whole_to = $end->previous_month();
			}
			if ( $whole_from->sql() <= $whole_to->sql() ) {
				$pieces[] = $this->months( $whole_from, $whole_to );
			}
		}

		return 1 === count( $pieces )
			? $pieces[0]
			: 'SELECT post_id, SUM(v) AS v FROM (' . implode( ' UNION ALL ', $pieces ) . ') pieces GROUP BY post_id';
	}

	private function days( Day $from, Day $to ): string {
		return "SELECT post_id, SUM(views) AS v FROM `{$this->schema->days_table()}` WHERE `day` BETWEEN '{$from->sql()}' AND '{$to->sql()}' GROUP BY post_id";
	}

	private function months( Day $from, Day $to ): string {
		return "SELECT post_id, SUM(views) AS v FROM `{$this->schema->months_table()}` WHERE `month` BETWEEN '{$from->month_sql()}' AND '{$to->month_sql()}' GROUP BY post_id";
	}

	private function is_first( Day $day ): bool {
		return $day->sql() === $day->month_sql();
	}

	private function is_last( Day $day ): bool {
		return $day->sql() === $day->last_of_month()->sql();
	}
}
