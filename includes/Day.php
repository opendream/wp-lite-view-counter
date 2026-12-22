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

	public function next_month(): self {
		return new self( gmdate( 'Y-m-01', (int) strtotime( $this->month_sql() . ' UTC +1 month' ) ) );
	}

	public function previous_month(): self {
		return new self( gmdate( 'Y-m-01', (int) strtotime( $this->month_sql() . ' UTC -1 month' ) ) );
	}
}
