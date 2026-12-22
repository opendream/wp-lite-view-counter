<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** The Redis hash field of one view bucket: `<post_id>:<YYYYMMDD>` (I.redis), or legacy `<post_id>`. */
final class Field {

	public static function encode( int $post_id, Day $day ): string {
		return $post_id . ':' . $day->key();
	}

	/** @return array{int, ?Day}|null */
	public static function decode( string $field ): ?array {
		$parts = explode( ':', $field, 2 );
		if ( ! ctype_digit( $parts[0] ) || (int) $parts[0] <= 0 ) {
			return null;
		}
		if ( 1 === count( $parts ) ) {
			return array( (int) $parts[0], null );
		}
		$day = Day::from_key( $parts[1] );
		return null === $day ? null : array( (int) $parts[0], $day );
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
