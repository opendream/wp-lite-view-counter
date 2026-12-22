<?php
declare(strict_types=1);

use LVC\Click;
use LVC\ClickField;
use LVC\ClickKind;
use LVC\Day;
use LVC\Field;
use LVC\Tally;
use LVC\Target;
use LVC\ViewField;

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
		$this->assertInstanceOf( ViewField::class, $decoded );
		$this->assertSame( 123, $decoded->post_id );
		$this->assertSame( '2026-12-22', $decoded->day->sql() );

		$legacy = Field::decode( '123' );
		$this->assertInstanceOf( ViewField::class, $legacy );
		$this->assertSame( 123, $legacy->post_id );
		$this->assertNull( $legacy->day, 'legacy v1 field: counts only' );
	}

	/** @dataProvider click_urls */
	public function test_click_field_round_trip( string $url, ClickKind $kind, string $prefix ): void {
		$day    = Day::from_key( '20261222' );
		$target = Target::stored( $kind, $url );
		$this->assertNotNull( $target );

		$field = Field::encode_click( new Click( $target, 45, $day ) );
		$this->assertSame( $prefix . '45:20261222:' . $url, $field );

		$decoded = Field::decode( $field );
		$this->assertInstanceOf( ClickField::class, $decoded );
		$this->assertSame( $kind, $decoded->kind );
		$this->assertSame( 45, $decoded->post_id );
		$this->assertSame( '20261222', $decoded->day->key() );
		$this->assertSame( $url, $decoded->url, 'colons in the URL survive' );

		$zero = Field::decode( $prefix . '0:20261222:' . $url );
		$this->assertInstanceOf( ClickField::class, $zero );
		$this->assertSame( 0, $zero->post_id, 'source post 0 = not a counted single' );
	}

	public static function click_urls(): array {
		return array(
			'plain link'     => array( 'https://example.com/a', ClickKind::Link, 'l:' ),
			'port and query' => array( 'https://example.com:8443/a?x=1:2&y=c:3', ClickKind::Link, 'l:' ),
			'colon in path'  => array( 'https://example.com/a:b:c', ClickKind::Link, 'l:' ),
			'percent'        => array( 'https://example.com/a%20b.html?q=%3A', ClickKind::Link, 'l:' ),
			'file'           => array( 'http://example.org/wp-content/uploads/2026/12/a.pdf', ClickKind::File, 'f:' ),
			'file with colon' => array( 'http://example.org/wp-content/uploads/a:b.pdf', ClickKind::File, 'f:' ),
		);
	}

	/** @dataProvider bad_click_fields */
	public function test_click_field_malformed( string $field ): void {
		$this->assertNull( Field::decode( $field ) );
	}

	public static function bad_click_fields(): array {
		return array(
			'no url'           => array( 'l:1:20261222' ),
			'empty url'        => array( 'l:1:20261222:' ),
			'bad post id'      => array( 'l:x:20261222:https://example.com/' ),
			'negative post id' => array( 'l:-1:20261222:https://example.com/' ),
			'no post id'       => array( 'l::20261222:https://example.com/' ),
			'bad day'          => array( 'l:1:20261340:https://example.com/' ),
			'dashed day'       => array( 'l:1:2026-12-22:https://example.com/' ),
			'not absolute'     => array( 'l:1:20261222:/a.pdf' ),
			'not normalised'   => array( 'l:1:20261222:HTTPS://Example.com/' ),
			'has fragment'     => array( 'l:1:20261222:https://example.com/#x' ),
			'too long'         => array( 'l:1:20261222:https://example.com/' . str_repeat( 'a', 2048 ) ),
			'upper L'          => array( 'L:1:20261222:https://example.com/' ),
			'old c prefix'     => array( 'c:1:20261222:https://example.com/' ),
			'unknown prefix'   => array( 'x:1:20261222:https://example.com/' ),
			'no prefix colon'  => array( 'l1:20261222:https://example.com/' ),
			'file with query'  => array( 'f:1:20261222:http://example.org/wp-content/uploads/a.pdf?x=1' ),
		);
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
