<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * A calendar day in the site timezone (C21). The one place that formats a day for Redis
 * (`YYYYMMDD`) and for SQL (`YYYY-MM-DD`, first of the month for `_months`).
 */
final class Day {

	private function __construct( private string $ymd ) {
	}

	/** Today in the site timezone (`wp_timezone()`), at the moment of the call. */
	public static function today(): self {
		return new self( wp_date( 'Y-m-d' ) ?: gmdate( 'Y-m-d' ) );
	}

	/** Parses the Redis form `YYYYMMDD`. Null unless it is a real date from year 1000 on (MySQL DATE range). */
	public static function from_key( string $ymd8 ): ?self {
		if ( 1 !== preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $ymd8, $m ) ) {
			return null;
		}
		if ( (int) $m[1] < 1000 || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return new self( "{$m[1]}-{$m[2]}-{$m[3]}" );
	}

	/** Parses `YYYY-MM-DD`. Null unless it is a real date from year 1000 on. */
	public static function from_sql( string $ymd ): ?self {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) ? self::from_key( $m[1] . $m[2] . $m[3] ) : null;
	}

	/** `YYYYMMDD`, the Redis field suffix. */
	public function key(): string {
		return str_replace( '-', '', $this->ymd );
	}

	/** `YYYY-MM-DD`, the `_days.day` value. */
	public function sql(): string {
		return $this->ymd;
	}

	/** `YYYY-MM-01`, the `_months.month` value. */
	public function month_sql(): string {
		return substr( $this->ymd, 0, 8 ) . '01';
	}
}
