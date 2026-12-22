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

/** A decoded click field. The URL is normalised (C27); its kind is not in the field (see `Target::from_stored`). */
final class ClickField {

	public function __construct(
		public readonly int $post_id,
		public readonly Day $day,
		public readonly string $url
	) {
	}
}

/**
 * The Redis hash field (I.redis): a view bucket `<post_id>:<YYYYMMDD>` (or legacy `<post_id>`), or a click
 * `c:<post_id>:<YYYYMMDD>:<url>`, the URL last because it may hold colons.
 */
final class Field {

	public static function encode( int $post_id, Day $day ): string {
		return $post_id . ':' . $day->key();
	}

	public static function encode_click( Click $click ): string {
		return 'c:' . $click->post_id . ':' . $click->day->key() . ':' . $click->target->url;
	}

	public static function decode( string $field ): ViewField|ClickField|null {
		if ( str_starts_with( $field, 'c:' ) ) {
			return self::decode_click( substr( $field, 2 ) );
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

	private static function decode_click( string $rest ): ?ClickField {
		$parts = explode( ':', $rest, 3 );
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		$day = Day::from_key( $parts[1] );
		$url = $parts[2];
		if ( null === $day || Target::normalise( $url, ClickKind::Link ) !== $url ) {
			return null;
		}
		return new ClickField( (int) $parts[0], $day, $url );
	}
}

/** View counts for one write: per post, per day and per month (V25, V26). */
final class Tally {

	/** @var array<int, int> */
	private array $posts = array();

	/** @var array<string, array<int, int>> */
	private array $days = array();

	/** @var array<string, array<int, int>> */
	private array $months = array();

	public function add( int $post_id, ?Day $day, int $views ): void {
		$this->posts[ $post_id ] = ( $this->posts[ $post_id ] ?? 0 ) + $views;
		if ( null !== $day ) {
			$this->days[ $day->sql() ][ $post_id ]             = ( $this->days[ $day->sql() ][ $post_id ] ?? 0 ) + $views;
			$this->months[ $day->month_sql() ][ $post_id ] = ( $this->months[ $day->month_sql() ][ $post_id ] ?? 0 ) + $views;
		}
	}

	/** @return array<int, int> */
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

	public function is_empty(): bool {
		return array() === $this->posts;
	}
}
