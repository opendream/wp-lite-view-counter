<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** The unit of a period choice (I.admin). */
enum Unit: string {
	case All   = 'all';
	case Day   = 'day';
	case Month = 'month';
	case Year  = 'year';
}

/** The days of a period that can hold counts: from the history start to today (I.history). */
final class CountedRange {

	public function __construct(
		public readonly Day $first,
		public readonly Day $last,
		public readonly bool $before_history,
		public readonly bool $so_far
	) {}

	public function is_empty(): bool {
		return $this->first->after( $this->last );
	}
}

/** A unit plus an inclusive day range, parsed once; the list (I.admin) and the history (I.history) use it. */
final class Period {

	public const FROM_PARAM = 'lvc_from';
	public const TO_PARAM   = 'lvc_to';

	private function __construct(
		public readonly Unit $unit,
		public readonly ?Day $start,
		public readonly ?Day $end
	) {}

	public static function all(): self {
		return new self( Unit::All, null, null );
	}

	public static function current( Unit $unit, Day $today ): self {
		return self::parse( $unit, null, null, $today );
	}

	public static function parse( Unit $unit, ?string $from, ?string $to, Day $today ): self {
		if ( Unit::All === $unit ) {
			return self::all();
		}
		$current = self::bound( $unit, self::param( $unit, $today ) ) ?? $today;
		$from    = self::bound( $unit, $from ) ?? $current;
		$to      = self::bound( $unit, $to ) ?? $current;
		if ( $to->before( $from ) ) {
			[ $from, $to ] = array( $to, $from );
		}
		return new self( $unit, $from, self::last_day( $unit, $to ) );
	}

	/** The period of `$unit` that runs from the bucket holding `$from` to the one holding `$to`. */
	public static function between( Unit $unit, Day $from, Day $to, Day $today ): self {
		return self::parse( $unit, self::param( $unit, $from ), self::param( $unit, $to ), $today );
	}

	public function shift( int $dir ): self {
		if ( null === $this->start || null === $this->end ) {
			return $this;
		}
		$s = $this->start->date();
		$e = $this->end->date();
		if ( Unit::Day === $this->unit && ! ( $this->start->is_first_of_month() && $this->end->is_last_of_month() ) ) {
			$days  = $this->days();
			$start = $s->modify( sprintf( '%+d days', $dir * $days ) );
			$end   = $e->modify( sprintf( '%+d days', $dir * $days ) );
		} else {
			$step   = Unit::Year === $this->unit ? 12 : 1;
			$months = ( $this->end->year() - $this->start->year() ) * 12 + $this->end->month() - $this->start->month() + 1;
			$by     = sprintf( '%+d months', $dir * intdiv( $months, $step ) * $step );
			$start  = $s->modify( $by );
			$end    = $e->modify( 'first day of this month' )->modify( $by )->modify( 'last day of this month' );
		}
		$day_start = Day::from_date( $start );
		$day_end   = Day::from_date( $end );

		return null === $day_start || null === $day_end ? $this : new self( $this->unit, $day_start, $day_end );
	}

	public function last_days( int $n ): self {
		if ( Unit::Day !== $this->unit || null === $this->start || null === $this->end ) {
			return $this;
		}
		$start = Day::from_date( $this->end->date()->modify( sprintf( '-%d days', max( 0, $n - 1 ) ) ) );
		if ( null === $start || ! $start->after( $this->start ) ) {
			return $this;
		}

		return new self( $this->unit, $start, $this->end );
	}

	public function days(): int {
		if ( null === $this->start || null === $this->end ) {
			return 0;
		}

		return (int) $this->start->date()->diff( $this->end->date() )->days + 1;
	}

	public function from_param(): ?string {
		return null === $this->start ? null : self::param( $this->unit, $this->start );
	}

	public function to_param(): ?string {
		return null === $this->end ? null : self::param( $this->unit, $this->end );
	}

	/**
	 * The period clamped to the history start (when there is one) and to today.
	 * Not for all time, which has no days.
	 */
	public function counted_range( ?Day $history_start, Day $today ): CountedRange {
		if ( null === $this->start || null === $this->end ) {
			throw new \LogicException( 'All time has no counted range' );
		}
		$before_history = null !== $history_start && $this->start->before( $history_start );
		$so_far         = $this->end->after( $today );

		return new CountedRange( $before_history ? $history_start : $this->start, $so_far ? $today : $this->end, $before_history, $so_far );
	}

	/** @return array<string, string> The range as URL arguments; empty for all time. */
	public function args(): array {
		return null === $this->start ? array() : array(
			self::FROM_PARAM => (string) $this->from_param(),
			self::TO_PARAM   => (string) $this->to_param(),
		);
	}

	public function label(): string {
		if ( null === $this->start || null === $this->end ) {
			return '';
		}
		$s = $this->start;
		$e = $this->end;

		$same_year  = $s->year() === $e->year();
		$same_month = $same_year && $s->month() === $e->month();

		switch ( $this->unit ) {
			case Unit::Day:
				if ( ! $s->before( $e ) ) {
					return $s->format( 'j M Y' );
				}
				if ( $same_month ) {
					return $s->format( 'j' ) . '–' . $e->format( 'j M Y' );
				}
				return $same_year
					? $s->format( 'j M' ) . ' – ' . $e->format( 'j M Y' )
					: $s->format( 'j M Y' ) . ' – ' . $e->format( 'j M Y' );
			case Unit::Month:
				if ( $same_month ) {
					return $s->format( 'M Y' );
				}
				return $same_year
					? $s->format( 'M' ) . '–' . $e->format( 'M Y' )
					: $s->format( 'M Y' ) . ' – ' . $e->format( 'M Y' );
			default:
				return $same_year ? (string) $s->year() : $s->year() . '–' . $e->year();
		}
	}

	private static function param( Unit $unit, Day $day ): string {
		return match ( $unit ) {
			Unit::Day   => $day->sql(),
			Unit::Month => sprintf( '%04d-%02d', $day->year(), $day->month() ),
			default     => sprintf( '%04d', $day->year() ),
		};
	}

	private static function bound( Unit $unit, ?string $text ): ?Day {
		if ( null === $text ) {
			return null;
		}
		return match ( $unit ) {
			Unit::Day   => Day::from_sql( $text ),
			Unit::Month => 1 === preg_match( '/^\d{4}-\d{2}$/', $text ) ? Day::from_sql( $text . '-01' ) : null,
			default     => 1 === preg_match( '/^\d{4}$/', $text ) ? Day::from_sql( $text . '-01-01' ) : null,
		};
	}

	private static function last_day( Unit $unit, Day $first ): Day {
		return match ( $unit ) {
			Unit::Day   => $first,
			Unit::Month => $first->last_of_month(),
			default     => $first->last_of_year(),
		};
	}
}
