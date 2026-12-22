<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** The unit of a period choice (I.admin, Period v1.1). */
enum Unit: string {
	case All   = 'all';
	case Day   = 'day';
	case Month = 'month';
	case Year  = 'year';
}

/**
 * A unit plus an inclusive day range: the first day of `from` to the last day of `to`, both in the unit.
 * Parsed once from the request; the list (I.admin) uses it now and the per-post history (I.history) reuses it.
 */
final class Period {

	private function __construct(
		public readonly Unit $unit,
		public readonly ?Day $start,
		public readonly ?Day $end
	) {}

	public static function all(): self {
		return new self( Unit::All, null, null );
	}

	/** The unit's period that contains `$today`: today, this month, this year. */
	public static function current( Unit $unit, Day $today ): self {
		return self::parse( $unit, null, null, $today );
	}

	/**
	 * `$from` and `$to` in the unit's form (`YYYY-MM-DD` | `YYYY-MM` | `YYYY`, real dates only).
	 * A missing or invalid bound becomes the current period's; `to` before `from` is swapped.
	 */
	public static function parse( Unit $unit, ?string $from, ?string $to, Day $today ): self {
		if ( Unit::All === $unit ) {
			return self::all();
		}
		$current = self::bound( $unit, self::param( $unit, $today ) ) ?? $today;
		$from    = self::bound( $unit, $from ) ?? $current;
		$to      = self::bound( $unit, $to ) ?? $current;
		if ( $to->sql() < $from->sql() ) {
			[ $from, $to ] = array( $to, $from );
		}
		return new self( $unit, $from, self::last_day( $unit, $to ) );
	}

	/** The range moved by its own length: 1–15 Dec → 16–30 Dec. Stays put past the supported years. */
	public function shift( int $dir ): self {
		if ( null === $this->start || null === $this->end ) {
			return $this;
		}
		$s = $this->date( $this->start );
		$e = $this->date( $this->end );
		if ( Unit::Day === $this->unit && ! ( '01' === $s->format( 'd' ) && $e->format( 't' ) === $e->format( 'd' ) ) ) {
			$days  = (int) $s->diff( $e )->days + 1;
			$start = $s->modify( sprintf( '%+d days', $dir * $days ) );
			$end   = $e->modify( sprintf( '%+d days', $dir * $days ) );
		} else {
			$step   = Unit::Year === $this->unit ? 12 : 1;
			$months = ( (int) $e->format( 'Y' ) - (int) $s->format( 'Y' ) ) * 12 + (int) $e->format( 'n' ) - (int) $s->format( 'n' ) + 1;
			$by     = sprintf( '%+d months', $dir * intdiv( $months, $step ) * $step );
			$start  = $s->modify( $by );
			$end    = $e->modify( 'first day of this month' )->modify( $by )->modify( 'last day of this month' );
		}
		$day_start = Day::from_sql( $start->format( 'Y-m-d' ) );
		$day_end   = Day::from_sql( $end->format( 'Y-m-d' ) );

		return null === $day_start || null === $day_end ? $this : new self( $this->unit, $day_start, $day_end );
	}

	/** The last `$n` days of a Day range, ending at `end`; the range itself when it is not longer (I.history cap). */
	public function last_days( int $n ): self {
		if ( Unit::Day !== $this->unit || null === $this->start || null === $this->end ) {
			return $this;
		}
		$start = $this->date( $this->end )->modify( sprintf( '-%d days', max( 0, $n - 1 ) ) );
		if ( $start <= $this->date( $this->start ) ) {
			return $this;
		}

		return new self( $this->unit, Day::from_sql( $start->format( 'Y-m-d' ) ) ?? $this->start, $this->end );
	}

	/** Calendar days from `start` to `end` inclusive; 0 for All. */
	public function days(): int {
		if ( null === $this->start || null === $this->end ) {
			return 0;
		}

		return (int) $this->date( $this->start )->diff( $this->date( $this->end ) )->days + 1;
	}

	/** `lvc_from` in the unit's form; null for All. */
	public function from_param(): ?string {
		return null === $this->start ? null : self::param( $this->unit, $this->start );
	}

	/** `lvc_to` in the unit's form; null for All. */
	public function to_param(): ?string {
		return null === $this->end ? null : self::param( $this->unit, $this->end );
	}

	/** `Dec 2026`, `Sep–Dec 2026`, `1–15 Dec 2026`, `28 Nov – 3 Dec 2026`, `2024–2026`. Empty for All. */
	public function label(): string {
		if ( null === $this->start || null === $this->end ) {
			return '';
		}
		$s = $this->date( $this->start );
		$e = $this->date( $this->end );
		$f = static fn ( \DateTimeImmutable $d, string $format ): string => (string) wp_date( $format, $d->getTimestamp(), new \DateTimeZone( 'UTC' ) );

		$same_year  = $s->format( 'Y' ) === $e->format( 'Y' );
		$same_month = $same_year && $s->format( 'm' ) === $e->format( 'm' );

		switch ( $this->unit ) {
			case Unit::Day:
				if ( $s == $e ) {
					return $f( $s, 'j M Y' );
				}
				if ( $same_month ) {
					return $f( $s, 'j' ) . '–' . $f( $e, 'j M Y' );
				}
				return $same_year
					? $f( $s, 'j M' ) . ' – ' . $f( $e, 'j M Y' )
					: $f( $s, 'j M Y' ) . ' – ' . $f( $e, 'j M Y' );
			case Unit::Month:
				if ( $same_month ) {
					return $f( $s, 'M Y' );
				}
				return $same_year
					? $f( $s, 'M' ) . '–' . $f( $e, 'M Y' )
					: $f( $s, 'M Y' ) . ' – ' . $f( $e, 'M Y' );
			default:
				return $same_year ? $s->format( 'Y' ) : $s->format( 'Y' ) . '–' . $e->format( 'Y' );
		}
	}

	/** The day in the site language, `j M Y` unless another `wp_date()` format is given. */
	public static function day_label( Day $day, string $format = 'j M Y' ): string {
		$date = new \DateTimeImmutable( $day->sql() . ' 00:00:00', new \DateTimeZone( 'UTC' ) );

		return (string) wp_date( $format, $date->getTimestamp(), new \DateTimeZone( 'UTC' ) );
	}

	private function date( Day $day ): \DateTimeImmutable {
		return new \DateTimeImmutable( $day->sql() . ' 00:00:00', new \DateTimeZone( 'UTC' ) );
	}

	private static function param( Unit $unit, Day $day ): string {
		return match ( $unit ) {
			Unit::Day   => $day->sql(),
			Unit::Month => substr( $day->sql(), 0, 7 ),
			default     => substr( $day->sql(), 0, 4 ),
		};
	}

	/** First day of the bound in its unit, or null when the text is not a real one. */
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

	/** Last day of the unit that starts at `$first`. */
	private static function last_day( Unit $unit, Day $first ): Day {
		$d    = new \DateTimeImmutable( $first->sql(), new \DateTimeZone( 'UTC' ) );
		$last = match ( $unit ) {
			Unit::Day   => $d,
			Unit::Month => $d->modify( 'last day of this month' ),
			default     => $d->modify( 'last day of december this year' ),
		};

		return Day::from_sql( $last->format( 'Y-m-d' ) ) ?? $first;
	}
}
