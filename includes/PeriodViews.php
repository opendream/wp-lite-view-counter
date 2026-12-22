<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Period counts per key for the admin lists (V29): whole months from the months table, partial-month edges
 * from the days table. One builder for both lists: views per `post_id`, clicks per `target`.
 */
final class PeriodViews {

	public function __construct(
		private string $days_table,
		private string $months_table,
		private string $key,
		private string $count
	) {}

	/** Views per post (I.admin). */
	public static function views( Schema $schema ): self {
		return new self( $schema->days_table(), $schema->months_table(), 'post_id', 'views' );
	}

	/** Clicks per target (I.clicks_admin). */
	public static function clicks( Schema $schema ): self {
		return new self( $schema->click_days_table(), $schema->click_months_table(), 'target', 'clicks' );
	}

	/** @param int|null $post_id Only the clicks or views of this source post (served by `post_day` / `post_month`). */
	public function sql( Period $period, ?int $post_id = null ): string {
		$start = $period->start;
		$end   = $period->end;
		if ( null === $start || null === $end ) {
			throw new \LogicException( 'All time has no period query' );
		}

		$pieces = array();
		if ( Unit::Day !== $period->unit ) {
			$pieces[] = $this->months( $start, $end, $post_id );
		} elseif ( $start->month_sql() === $end->month_sql() ) {
			$pieces[] = $start->is_first_of_month() && $end->is_last_of_month()
				? $this->months( $start, $end, $post_id )
				: $this->days( $start, $end, $post_id );
		} else {
			$whole_from = $start->first_of_month();
			$whole_to   = $end->first_of_month();
			if ( ! $start->is_first_of_month() ) {
				$pieces[]   = $this->days( $start, $start->last_of_month(), $post_id );
				$whole_from = $start->next_month();
			}
			if ( ! $end->is_last_of_month() ) {
				$pieces[] = $this->days( $end->first_of_month(), $end, $post_id );
				$whole_to = $end->previous_month();
			}
			if ( ! $whole_from->after( $whole_to ) ) {
				$pieces[] = $this->months( $whole_from, $whole_to, $post_id );
			}
		}

		return 1 === count( $pieces )
			? $pieces[0]
			: "SELECT {$this->key}, SUM(v) AS v FROM (" . implode( ' UNION ALL ', $pieces ) . ") pieces GROUP BY {$this->key}";
	}

	private function days( Day $from, Day $to, ?int $post_id ): string {
		return "SELECT {$this->key}, SUM({$this->count}) AS v FROM `{$this->days_table}` WHERE `day` BETWEEN '{$from->sql()}' AND '{$to->sql()}'{$this->post_clause( $post_id )} GROUP BY {$this->key}";
	}

	private function months( Day $from, Day $to, ?int $post_id ): string {
		return "SELECT {$this->key}, SUM({$this->count}) AS v FROM `{$this->months_table}` WHERE `month` BETWEEN '{$from->month_sql()}' AND '{$to->month_sql()}'{$this->post_clause( $post_id )} GROUP BY {$this->key}";
	}

	private function post_clause( ?int $post_id ): string {
		return null === $post_id ? '' : ' AND post_id = ' . $post_id;
	}
}
