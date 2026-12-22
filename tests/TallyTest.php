<?php
declare(strict_types=1);

use LVC\Day;
use LVC\Field;
use LVC\Tally;

final class TallyTest extends WP_UnitTestCase {

	private string $old_tz = '';

	public function set_up(): void {
		parent::set_up();
		$this->old_tz = (string) get_option( 'timezone_string' );
	}

	public function tear_down(): void {
		update_option( 'timezone_string', $this->old_tz );
		parent::tear_down();
	}

	public function test_day_formats(): void {
		$day = Day::from_key( '20261207' );

		$this->assertNotNull( $day );
		$this->assertSame( '20261207', $day->key() );
		$this->assertSame( '2026-12-07', $day->sql() );
		$this->assertSame( '2026-12-01', $day->month_sql() );
	}

	public function test_day_date_arithmetic(): void {
		$mid   = Day::from_key( '20280215' );
		$first = Day::from_key( '20261201' );
		$last  = Day::from_key( '20280229' );

		$this->assertSame( array( 2028, 2 ), array( $mid->year(), $mid->month() ) );
		$this->assertSame( array( false, false ), array( $mid->is_first_of_month(), $mid->is_last_of_month() ) );
		$this->assertSame( array( true, false ), array( $first->is_first_of_month(), $first->is_last_of_month() ) );
		$this->assertSame( array( false, true ), array( $last->is_first_of_month(), $last->is_last_of_month() ), 'leap day' );
		$this->assertTrue( $first->before( $mid ) );
		$this->assertTrue( $mid->after( $first ) );
		$this->assertFalse( $mid->before( $mid ) || $mid->after( $mid ) );
		$this->assertSame( '2028-12-31', $mid->last_of_year()->sql() );
		$this->assertSame( '2028-02-15', $mid->date()->format( 'Y-m-d' ) );
		$this->assertSame( '2028-02-16', Day::from_date( $mid->date()->modify( '+1 day' ) )->sql() );
		$this->assertNull( Day::from_date( new DateTimeImmutable( '0999-12-31' ) ) );
		$this->assertNull( Day::from_date( ( new DateTimeImmutable( '9999-12-31' ) )->modify( '+1 day' ) ) );
		$this->assertSame( '15 Feb 2028', $mid->format() );
		$this->assertSame( 'Tue 15 Feb', $mid->format( 'D j M' ) );
	}

	/** @dataProvider bad_keys */
	public function test_day_rejects_anything_but_a_real_date( string $key ): void {
		$this->assertNull( Day::from_key( $key ) );
	}

	public static function bad_keys(): array {
		return array(
			'empty'          => array( '' ),
			'short'          => array( '2026122' ),
			'long'           => array( '202612221' ),
			'dashes'         => array( '2026-12-22' ),
			'month 13'       => array( '20261301' ),
			'day 0'          => array( '20261200' ),
			'feb 30'         => array( '20260230' ),
			'feb 29 non-leap' => array( '20270229' ),
			'year 0'         => array( '00001201' ),
			'letters'        => array( 'abcdefgh' ),
		);
	}

	public function test_leap_day_is_real(): void {
		$this->assertSame( '2028-02-29', Day::from_key( '20280229' )?->sql() );
	}

	public function test_today_follows_the_site_timezone(): void {
		update_option( 'timezone_string', 'Pacific/Kiritimati' );
		$ahead = Day::today()->sql();
		update_option( 'timezone_string', 'Pacific/Pago_Pago' );
		$behind = Day::today()->sql();

		$this->assertSame( wp_date( 'Y-m-d', null, new DateTimeZone( 'Pacific/Kiritimati' ) ), $ahead );
		$this->assertSame( wp_date( 'Y-m-d', null, new DateTimeZone( 'Pacific/Pago_Pago' ) ), $behind );
		$this->assertGreaterThanOrEqual( $behind, $ahead );
	}

	public function test_field_round_trip_and_legacy(): void {
		$day = Day::from_key( '20261222' );

		$this->assertSame( '123:20261222', Field::encode( 123, $day ) );
		$decoded = Field::decode( '123:20261222' );
		$this->assertSame( 123, $decoded[0] );
		$this->assertSame( '2026-12-22', $decoded[1]->sql() );
		$this->assertSame( array( 123, null ), Field::decode( '123' ), 'legacy v1 field: counts only' );
	}

	/** @dataProvider bad_fields */
	public function test_field_malformed( string $field ): void {
		$this->assertNull( Field::decode( $field ) );
	}

	public static function bad_fields(): array {
		return array(
			'empty'          => array( '' ),
			'zero id'        => array( '0' ),
			'zero id, day'   => array( '0:20261222' ),
			'letters'        => array( 'abc' ),
			'negative'       => array( '-5' ),
			'colon only'     => array( ':' ),
			'no id'          => array( ':20261222' ),
			'no day'         => array( '12:' ),
			'bad day'        => array( '12:20261340' ),
			'dashed day'     => array( '12:2026-12-22' ),
			'extra part'     => array( '12:20261222:1' ),
			'decimal'        => array( '1.5' ),
			'space'          => array( ' 12' ),
		);
	}

	public function test_tally_sums_per_post_day_and_month(): void {
		$tally = new Tally();
		$this->assertTrue( $tally->is_empty() );

		$tally->add( 7, Day::from_key( '20261130' ), 2 );
		$tally->add( 7, Day::from_key( '20261201' ), 3 );
		$tally->add( 7, Day::from_key( '20261202' ), 1 );
		$tally->add( 8, Day::from_key( '20261201' ), 4 );
		$tally->add( 7, null, 10 );

		$this->assertFalse( $tally->is_empty() );
		$this->assertSame( array( 7 => 16, 8 => 4 ), $tally->per_post() );
		$this->assertSame(
			array(
				'2026-11-30' => array( 7 => 2 ),
				'2026-12-01' => array( 7 => 3, 8 => 4 ),
				'2026-12-02' => array( 7 => 1 ),
			),
			$tally->per_day()
		);
		$this->assertSame(
			array(
				'2026-11-01' => array( 7 => 2 ),
				'2026-12-01' => array( 7 => 4, 8 => 4 ),
			),
			$tally->per_month()
		);
	}

	public function test_legacy_only_tally_has_no_history(): void {
		$tally = new Tally();
		$tally->add( 5, null, 3 );

		$this->assertSame( array( 5 => 3 ), $tally->per_post() );
		$this->assertSame( array(), $tally->per_day() );
		$this->assertSame( array(), $tally->per_month() );
	}
}
