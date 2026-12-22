<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Period views per post for the View counts list (V29): the only code that reads history for the list.
 *
 * Whole months come from `_months`, only the partial-month edges of a Day range from `_days`
 * (Month and Year units never touch `_days`). Each piece is grouped by post before the pieces are added.
 * Bounds are DATE literals from Day, never from input.
 */
final class PeriodViews {

	private Schema $schema;

	public function __construct( Schema $schema ) {
		$this->schema = $schema;
	}

	/** A derived table `(post_id, v)`: one row per post that has views in the period. */
	public function sql( Period $period ): string {
		$start = $period->start;
		$end   = $period->end;
		if ( null === $start || null === $end ) {
			throw new \LogicException( 'All time has no period query' );
		}

		$pieces = array();
		if ( Unit::Day !== $period->unit ) {
			$pieces[] = $this->months( $start->month_sql(), $end->month_sql() );
		} elseif ( $start->month_sql() === $end->month_sql() ) {
			$pieces[] = $this->is_first( $start ) && $this->is_last( $end )
				? $this->months( $start->month_sql(), $end->month_sql() )
				: $this->days( $start->sql(), $end->sql() );
		} else {
			$whole_from = $start->month_sql();
			$whole_to   = $end->month_sql();
			if ( ! $this->is_first( $start ) ) {
				$pieces[]   = $this->days( $start->sql(), $this->month_end( $start ) );
				$whole_from = $this->next_month( $start );
			}
			if ( ! $this->is_last( $end ) ) {
				$pieces[] = $this->days( $end->month_sql(), $end->sql() );
				$whole_to = $this->previous_month( $end );
			}
			if ( $whole_from <= $whole_to ) {
				$pieces[] = $this->months( $whole_from, $whole_to );
			}
		}

		return 1 === count( $pieces )
			? $pieces[0]
			: 'SELECT post_id, SUM(v) AS v FROM (' . implode( ' UNION ALL ', $pieces ) . ') pieces GROUP BY post_id';
	}

	private function days( string $from, string $to ): string {
		return "SELECT post_id, SUM(views) AS v FROM `{$this->schema->days_table()}` WHERE `day` BETWEEN '{$from}' AND '{$to}' GROUP BY post_id";
	}

	private function months( string $from, string $to ): string {
		return "SELECT post_id, SUM(views) AS v FROM `{$this->schema->months_table()}` WHERE `month` BETWEEN '{$from}' AND '{$to}' GROUP BY post_id";
	}

	private function is_first( Day $day ): bool {
		return $day->sql() === $day->month_sql();
	}

	private function is_last( Day $day ): bool {
		return $day->sql() === $this->month_end( $day );
	}

	private function month_end( Day $day ): string {
		return gmdate( 'Y-m-t', (int) strtotime( $day->month_sql() . ' UTC' ) );
	}

	private function next_month( Day $day ): string {
		return gmdate( 'Y-m-01', (int) strtotime( $day->month_sql() . ' UTC +1 month' ) );
	}

	private function previous_month( Day $day ): string {
		return gmdate( 'Y-m-01', (int) strtotime( $day->month_sql() . ' UTC -1 month' ) );
	}
}

function period_views(): PeriodViews {
	static $views = null;

	if ( null === $views ) {
		$views = new PeriodViews( schema() );
	}
	return $views;
}
