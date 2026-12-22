<?php
declare(strict_types=1);

use LVC\Day;
use LVC\Period;
use LVC\Unit;

final class PeriodTest extends WP_UnitTestCase {

	private static function day( string $ymd ): Day {
		return Day::from_sql( $ymd ) ?? throw new LogicException( "bad day {$ymd}" );
	}

	private static function parse( Unit $unit, ?string $from, ?string $to ): Period {
		return Period::parse( $unit, $from, $to, self::day( '2026-12-21' ) );
	}

	/** @return array<string, array{Unit, ?string, ?string, string, string, string}> */
	public static function valid_ranges(): array {
		return array(
			'day range, one month'      => array( Unit::Day, '2026-12-01', '2026-12-15', '2026-12-01', '2026-12-15', '1–15 Dec 2026' ),
			'day range, two months'     => array( Unit::Day, '2026-11-28', '2026-12-03', '2026-11-28', '2026-12-03', '28 Nov – 3 Dec 2026' ),
			'day range, two years'      => array( Unit::Day, '2025-12-28', '2026-01-03', '2025-12-28', '2026-01-03', '28 Dec 2025 – 3 Jan 2026' ),
			'a single day'              => array( Unit::Day, '2026-12-21', '2026-12-21', '2026-12-21', '2026-12-21', '21 Dec 2026' ),
			'one month'                 => array( Unit::Month, '2026-12', '2026-12', '2026-12-01', '2026-12-31', 'Dec 2026' ),
			'month range'               => array( Unit::Month, '2026-09', '2026-12', '2026-09-01', '2026-12-31', 'Sep–Dec 2026' ),
			'month range, two years'    => array( Unit::Month, '2025-11', '2026-02', '2025-11-01', '2026-02-28', 'Nov 2025 – Feb 2026' ),
			'leap february ends on 29'  => array( Unit::Month, '2028-02', '2028-02', '2028-02-01', '2028-02-29', 'Feb 2028' ),
			'one year'                  => array( Unit::Year, '2026', '2026', '2026-01-01', '2026-12-31', '2026' ),
			'year range'                => array( Unit::Year, '2024', '2026', '2024-01-01', '2026-12-31', '2024–2026' ),
		);
	}

	/** @dataProvider valid_ranges */
	public function test_each_unit_parses_and_labels( Unit $unit, ?string $from, ?string $to, string $start, string $end, string $label ): void {
		$period = self::parse( $unit, $from, $to );

		$this->assertSame( $unit, $period->unit );
		$this->assertSame( array( $start, $end ), array( $period->start?->sql(), $period->end?->sql() ) );
		$this->assertSame( $label, $period->label() );
		$this->assertSame( $from, $period->from_param() );
		$this->assertSame( $to, $period->to_param() );
	}

	public function test_all_time_has_no_range(): void {
		foreach ( array( Period::all(), self::parse( Unit::All, '2026-01-01', '2026-02-01' ) ) as $period ) {
			$this->assertSame( Unit::All, $period->unit );
			$this->assertNull( $period->start );
			$this->assertNull( $period->end );
			$this->assertNull( $period->from_param() );
			$this->assertSame( '', $period->label() );
			$this->assertSame( $period, $period->shift( 1 ) );
		}
	}

	/** @return array<string, array{Unit, ?string}> */
	public static function garbage(): array {
		return array(
			'day: text'          => array( Unit::Day, 'yesterday' ),
			'day: not a date'    => array( Unit::Day, '2026-02-30' ),
			'day: month 13'      => array( Unit::Day, '2026-13-01' ),
			'day: unpadded'      => array( Unit::Day, '2026-1-5' ),
			'day: month form'    => array( Unit::Day, '2026-12' ),
			'day: before 1000'   => array( Unit::Day, '0999-01-01' ),
			'day: trailing text' => array( Unit::Day, '2026-12-01 junk' ),
			'month: month 13'    => array( Unit::Month, '2026-13' ),
			'month: unpadded'    => array( Unit::Month, '2026-1' ),
			'month: compact'     => array( Unit::Month, '202612' ),
			'month: day form'    => array( Unit::Month, '2026-12-01' ),
			'year: two digits'   => array( Unit::Year, '26' ),
			'year: text'         => array( Unit::Year, 'abcd' ),
			'year: before 1000'  => array( Unit::Year, '0999' ),
			'year: negative'     => array( Unit::Year, '-2026' ),
			'empty'              => array( Unit::Month, '' ),
		);
	}

	/** @dataProvider garbage */
	public function test_a_bad_or_missing_bound_is_the_current_period( Unit $unit, ?string $bad ): void {
		$current = Period::current( $unit, self::day( '2026-12-21' ) );

		$this->assertEquals( $current, self::parse( $unit, $bad, $bad ) );
		$this->assertEquals( $current, self::parse( $unit, null, null ) );
	}

	public function test_current_is_today_this_month_this_year(): void {
		$today = self::day( '2026-12-21' );

		$this->assertSame( '21 Dec 2026', Period::current( Unit::Day, $today )->label() );
		$this->assertSame( 'Dec 2026', Period::current( Unit::Month, $today )->label() );
		$this->assertSame( '2026', Period::current( Unit::Year, $today )->label() );
	}

	public function test_one_good_bound_keeps_it_and_the_other_is_current(): void {
		$p = self::parse( Unit::Month, '2026-09', 'junk' );
		$this->assertSame( 'Sep–Dec 2026', $p->label() );

		$p = self::parse( Unit::Month, null, '2026-11' );
		$this->assertSame( 'Nov–Dec 2026', $p->label(), 'missing from = this month; to before it is swapped' );
	}

	public function test_to_before_from_swaps(): void {
		foreach ( array(
			array( Unit::Day, '2026-12-15', '2026-12-01', '1–15 Dec 2026' ),
			array( Unit::Month, '2026-12', '2026-09', 'Sep–Dec 2026' ),
			array( Unit::Year, '2026', '2024', '2024–2026' ),
		) as [ $unit, $from, $to, $label ] ) {
			$period = self::parse( $unit, $from, $to );
			$this->assertSame( $label, $period->label() );
			$this->assertSame( $to, $period->from_param() );
			$this->assertSame( $from, $period->to_param() );
		}
	}

	public function test_shift_moves_by_the_ranges_own_length(): void {
		$shift = static fn ( Unit $unit, string $from, string $to, int $dir ): string => self::parse( $unit, $from, $to )->shift( $dir )->label();

		$this->assertSame( '16–30 Nov 2026', $shift( Unit::Day, '2026-12-01', '2026-12-15', -1 ) );
		$this->assertSame( '16–30 Dec 2026', $shift( Unit::Day, '2026-12-01', '2026-12-15', 1 ) );
		$this->assertSame( '30 Nov 2026', $shift( Unit::Day, '2026-12-01', '2026-12-01', -1 ) );
		$this->assertSame( 'May–Aug 2026', $shift( Unit::Month, '2026-09', '2026-12', -1 ) );
		$this->assertSame( 'Jan–Apr 2027', $shift( Unit::Month, '2026-09', '2026-12', 1 ) );
		$this->assertSame( 'Nov 2026', $shift( Unit::Month, '2026-12', '2026-12', -1 ) );
		$this->assertSame( 'Feb 2027', $shift( Unit::Month, '2027-01', '2027-01', 1 ) );
		$this->assertSame( '2021–2023', $shift( Unit::Year, '2024', '2026', -1 ) );
		$this->assertSame( '2027', $shift( Unit::Year, '2026', '2026', 1 ) );
		$this->assertSame( '1–31 Dec 2026', $shift( Unit::Day, '2026-11-01', '2026-11-30', 1 ) );
		$this->assertSame( '1–30 Nov 2026', $shift( Unit::Day, '2026-12-01', '2026-12-31', -1 ) );
		$this->assertSame( '1–28 Feb 2027', $shift( Unit::Day, '2027-01-01', '2027-01-31', 1 ) );
		$this->assertSame( $shift( Unit::Day, '2026-04-01', '2026-06-30', 1 ), self::parse( Unit::Day, '2026-07-01', '2026-09-30' )->label() );
	}

	public function test_shift_stops_at_the_supported_years(): void {
		$first = self::parse( Unit::Year, '1000', '1000' );
		$last  = self::parse( Unit::Year, '9999', '9999' );

		$this->assertEquals( $first, $first->shift( -1 ) );
		$this->assertEquals( $last, $last->shift( 1 ) );
	}

	public function test_counted_range_clamps_to_the_history_start_and_today(): void {
		$today = self::day( '2026-12-21' );
		$start = self::day( '2026-03-14' );
		$year  = self::parse( Unit::Year, '2026', '2026' );

		$range = $year->counted_range( $start, $today );
		$this->assertSame( array( '2026-03-14', '2026-12-21', true, true, false ), array( $range->first->sql(), $range->last->sql(), $range->before_history, $range->so_far, $range->is_empty() ) );

		$range = $year->counted_range( null, $today );
		$this->assertSame( array( '2026-01-01', '2026-12-21', false, true ), array( $range->first->sql(), $range->last->sql(), $range->before_history, $range->so_far ), 'no history start: no lower clamp' );

		$past = self::parse( Unit::Month, '2026-04', '2026-05' )->counted_range( $start, $today );
		$this->assertSame( array( '2026-04-01', '2026-05-31', false, false ), array( $past->first->sql(), $past->last->sql(), $past->before_history, $past->so_far ) );

		$this->assertTrue( self::parse( Unit::Month, '2026-01', '2026-02' )->counted_range( $start, $today )->is_empty(), 'ends before history began' );
		$this->assertTrue( self::parse( Unit::Month, '2027-01', '2027-01' )->counted_range( $start, $today )->is_empty(), 'starts after today' );
	}

	public function test_all_time_has_no_counted_range(): void {
		$this->expectException( LogicException::class );
		Period::all()->counted_range( null, self::day( '2026-12-21' ) );
	}
}
