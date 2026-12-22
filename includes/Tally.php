<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** A decoded view field: `post_id`, and the day unless it is a legacy v1 field. */
final class ViewField {

	public function __construct(
		public readonly int $post_id,
		public readonly ?Day $day
	) {
	}
}

/** A decoded click field. The kind is the field's prefix; the URL is normalised for it (C27). */
final class ClickField {

	public function __construct(
		public readonly ClickKind $kind,
		public readonly int $post_id,
		public readonly Day $day,
		public readonly string $url
	) {
	}
}

/**
 * The Redis hash field (I.redis): a view bucket `<post_id>:<YYYYMMDD>` (or legacy `<post_id>`), or a click
 * `f:<post_id>:<YYYYMMDD>:<url>` (file) or `l:…` (link), the URL last because it may hold colons.
 */
final class Field {

	public static function encode( int $post_id, Day $day ): string {
		return $post_id . ':' . $day->key();
	}

	public static function encode_click( Click $click ): string {
		$prefix = ClickKind::File === $click->target->kind ? 'f:' : 'l:';
		return $prefix . $click->post_id . ':' . $click->day->key() . ':' . $click->target->url;
	}

	public static function decode( string $field ): ViewField|ClickField|null {
		$kind = match ( substr( $field, 0, 2 ) ) {
			'f:'    => ClickKind::File,
			'l:'    => ClickKind::Link,
			default => null,
		};
		if ( null !== $kind ) {
			return self::decode_click( $kind, substr( $field, 2 ) );
		}

		$parts = explode( ':', $field, 2 );
		if ( ! ctype_digit( $parts[0] ) || (int) $parts[0] <= 0 ) {
			return null;
		}
		if ( 1 === count( $parts ) ) {
			return new ViewField( (int) $parts[0], null );
		}
		$day = Day::from_key( $parts[1] );
		return null === $day ? null : new ViewField( (int) $parts[0], $day );
	}

	private static function decode_click( ClickKind $kind, string $rest ): ?ClickField {
		$parts = explode( ':', $rest, 3 );
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		$day = Day::from_key( $parts[1] );
		$url = $parts[2];
		if ( null === $day || null === Target::stored( $kind, $url ) ) {
			return null;
		}
		return new ClickField( $kind, (int) $parts[0], $day, $url );
	}
}

/** Counts for one write: views per post, per day and per month (V25, V26); clicks per target, per day and per month (V32, V36). */
final class Tally {

	/** @var array<int, int> */
	private array $posts = array();

	/** @var array<string, array<int, int>> */
	private array $days = array();

	/** @var array<string, array<int, int>> */
	private array $months = array();

	/** @var array<string, array{kind: int, url: string, clicks: int}> keyed by the hex of the target hash */
	private array $targets = array();

	/** @var array<string, array<string, array<int, int>>> day → target hex → source post → clicks */
	private array $click_days = array();

	/** @var array<string, array<string, array<int, int>>> first day of month → target hex → source post → clicks */
	private array $click_months = array();

	public function add( int $post_id, ?Day $day, int $views ): void {
		$this->posts[ $post_id ] = ( $this->posts[ $post_id ] ?? 0 ) + $views;
		if ( null !== $day ) {
			$this->days[ $day->sql() ][ $post_id ]             = ( $this->days[ $day->sql() ][ $post_id ] ?? 0 ) + $views;
			$this->months[ $day->month_sql() ][ $post_id ] = ( $this->months[ $day->month_sql() ][ $post_id ] ?? 0 ) + $views;
		}
	}

	public function add_click( Click $click, int $n ): void {
		$hex = bin2hex( $click->target->hash() );
		$day = $click->day;
		$this->targets[ $hex ]                                                 ??= array(
			'kind'   => $click->target->kind->value,
			'url'    => $click->target->url,
			'clicks' => 0,
		);
		$this->targets[ $hex ]['clicks']                                       += $n;
		$this->click_days[ $day->sql() ][ $hex ][ $click->post_id ]             = ( $this->click_days[ $day->sql() ][ $hex ][ $click->post_id ] ?? 0 ) + $n;
		$this->click_months[ $day->month_sql() ][ $hex ][ $click->post_id ]     = ( $this->click_months[ $day->month_sql() ][ $hex ][ $click->post_id ] ?? 0 ) + $n;
	}

	/** Views only, so `lvc_flushed` keeps meaning views (V37). @return array<int, int> */
	public function per_post(): array {
		return $this->posts;
	}

	/** @return array<string, array<int, int>> */
	public function per_day(): array {
		return $this->days;
	}

	/** @return array<string, array<int, int>> */
	public function per_month(): array {
		return $this->months;
	}

	/** @return array<string, array{kind: int, url: string, clicks: int}> */
	public function per_target(): array {
		return $this->targets;
	}

	/** @return array<string, array<string, array<int, int>>> */
	public function click_days(): array {
		return $this->click_days;
	}

	/** @return array<string, array<string, array<int, int>>> */
	public function click_months(): array {
		return $this->click_months;
	}

	public function is_empty(): bool {
		return array() === $this->posts && array() === $this->targets;
	}
}
