<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** A calendar day in the site timezone (C21): the one place that formats a day for Redis and SQL. */
final class Day {

	private function __construct( private string $ymd ) {
	}

	public static function today(): self {
		return new self( wp_date( 'Y-m-d' ) ?: gmdate( 'Y-m-d' ) );
	}

	/** Null unless it is a real date from year 1000 on (MySQL DATE range). */
	public static function from_key( string $ymd8 ): ?self {
		if ( 1 !== preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $ymd8, $m ) ) {
			return null;
		}
		if ( (int) $m[1] < 1000 || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return new self( "{$m[1]}-{$m[2]}-{$m[3]}" );
	}

	public static function from_sql( string $ymd ): ?self {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) ? self::from_key( $m[1] . $m[2] . $m[3] ) : null;
	}

	/** Null outside the years 1000 to 9999, where a day is not valid (see from_key). */
	public static function from_date( \DateTimeImmutable $date ): ?self {
		return self::from_sql( $date->format( 'Y-m-d' ) );
	}

	/** Midnight UTC, for date arithmetic that must not follow the server timezone. */
	public function date(): \DateTimeImmutable {
		return new \DateTimeImmutable( $this->ymd . ' 00:00:00', new \DateTimeZone( 'UTC' ) );
	}

	public function year(): int {
		return (int) substr( $this->ymd, 0, 4 );
	}

	public function month(): int {
		return (int) substr( $this->ymd, 5, 2 );
	}

	public function is_first_of_month(): bool {
		return '01' === substr( $this->ymd, 8, 2 );
	}

	public function is_last_of_month(): bool {
		return $this->ymd === $this->last_of_month()->ymd;
	}

	public function before( self $other ): bool {
		return $this->ymd < $other->ymd;
	}

	public function after( self $other ): bool {
		return $this->ymd > $other->ymd;
	}

	/** The day in the site language, such as `j M Y`. */
	public function format( string $format = 'j M Y' ): string {
		return (string) wp_date( $format, $this->date()->getTimestamp(), new \DateTimeZone( 'UTC' ) );
	}

	public function key(): string {
		return str_replace( '-', '', $this->ymd );
	}

	public function sql(): string {
		return $this->ymd;
	}

	public function month_sql(): string {
		return substr( $this->ymd, 0, 8 ) . '01';
	}

	public function first_of_month(): self {
		return new self( $this->month_sql() );
	}

	public function last_of_month(): self {
		return new self( gmdate( 'Y-m-t', (int) strtotime( $this->ymd . ' UTC' ) ) );
	}

	public function last_of_year(): self {
		return new self( substr( $this->ymd, 0, 4 ) . '-12-31' );
	}

	public function next_month(): self {
		return new self( gmdate( 'Y-m-01', (int) strtotime( $this->month_sql() . ' UTC +1 month' ) ) );
	}

	public function previous_month(): self {
		return new self( gmdate( 'Y-m-01', (int) strtotime( $this->month_sql() . ' UTC -1 month' ) ) );
	}
}
