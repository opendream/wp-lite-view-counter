<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The range bar both admin pages use (I.admin Period, I.history): optional unit links, From/To
 * (date inputs for Day, select menus for Month and Year), previous, next and a jump button.
 * The caller says which request params every link and the form keep, and how a range becomes params.
 */
final class PeriodBar {

	public const CSS = '.lvc-period{margin:1em 0}.lvc-period-bar,.lvc-units,.lvc-range,.lvc-steps{display:flex;flex-wrap:wrap;align-items:center;gap:6px}.lvc-period-bar{gap:8px}.lvc-units{gap:0}.lvc-units .button{border-radius:0;margin-left:-1px}.lvc-units .button:first-child{border-radius:3px 0 0 3px;margin-left:0}.lvc-units .button:last-child{border-radius:0 3px 3px 0}.lvc-steps{gap:4px}.lvc-note{color:#50575e;margin:6px 0}.lvc-period .disabled{pointer-events:none;color:#a7aaad;border-color:#dcdcde}';

	/** @var array<string, string>|null `YYYY-MM` | `YYYY` => label, built on first use */
	private ?array $options = null;

	/**
	 * @param array<string, string>                    $base          Params every link and the form keep.
	 * @param \Closure(Period): array<string, string>  $range_args    A range as request params; its `lvc_from` and `lvc_to` are the range.
	 * @param array<string, array{string, bool}>       $units         Label => [URL, current]; empty = no unit links.
	 * @param \Closure():int                           $first_year    Earliest year the Month and Year menus offer; called at most once.
	 */
	public function __construct(
		private Period $period,
		private Day $today,
		private ?Day $history_start,
		private array $base,
		private \Closure $range_args,
		private \Closure $first_year,
		private array $units = array(),
		private ?Period $jump = null,
		private string $jump_label = '',
		private bool $jump_off_when_current = false
	) {}

	/** A link to the page with these params. add_query_arg() does not encode values, so each is encoded here. @param array<string, string> $args */
	public static function url( array $args ): string {
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'index.php' ) );
	}

	public function render(): void {

		echo '<div class="lvc-period-bar">';
		if ( array() !== $this->units ) {
			echo '<div class="lvc-units" role="group" aria-label="' . esc_attr__( 'Count views for', 'wp-lite-view-counter' ) . '">';
			foreach ( $this->units as $label => [ $url, $current ] ) {
				printf( '<a class="button%s" href="%s"%s>%s</a>', $current ? ' button-primary' : '', esc_url( $url ), $current ? ' aria-current="page"' : '', esc_html( $label ) );
			}
			echo '</div>';
		}

		if ( Unit::All !== $this->period->unit ) {
			$this->range_form();

			$previous = $this->period->shift( -1 );
			$next     = $this->period->shift( 1 );
			echo '<span class="lvc-steps">';
			echo $this->step( $previous, '‹', __( 'Previous', 'wp-lite-view-counter' ), null === $this->history_start || (string) $previous->end?->sql() < $this->history_start->sql() );
			echo $this->step( $next, '›', __( 'Next', 'wp-lite-view-counter' ), (string) $next->start?->sql() > $this->today->sql() );
			echo '</span>';
			if ( null !== $this->jump ) {
				$args = $this->base + ( $this->range_args )( $this->jump );
				if ( $this->jump_off_when_current && $this->jump->from_param() === $this->period->from_param() && $this->jump->to_param() === $this->period->to_param() ) {
					printf( '<span class="button disabled" aria-disabled="true">%s</span>', esc_html( $this->jump_label ) );
				} else {
					printf( '<a class="button" href="%s">%s</a>', esc_url( self::url( $args ) ), esc_html( $this->jump_label ) );
				}
			}
		}
		echo '</div>';
	}

	private function range_form(): void {
		$period = $this->period;
		$unit   = $period->unit;
		$args   = ( $this->range_args )( $period );

		echo '<form method="get" class="lvc-range" aria-label="' . esc_attr__( 'Range', 'wp-lite-view-counter' ) . '">';
		$fields = $this->base + array_diff_key( $args, array( ViewsRequest::FROM_PARAM => 1, ViewsRequest::TO_PARAM => 1 ) );
		foreach ( $fields as $name => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
		}
		$input = function ( string $name, string $label, string $value ) use ( $unit ): void {
			$id = esc_attr( 'lvc-' . $name );
			if ( Unit::Day === $unit ) {
				printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><input id="%1$s" type="date" max="%5$s" name="%3$s" value="%4$s" required>', $id, esc_html( $label ), esc_attr( $name ), esc_attr( $value ), esc_attr( $this->today->sql() ) );
				return;
			}
			printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select id="%1$s" name="%3$s">', $id, esc_html( $label ), esc_attr( $name ) );
			foreach ( $this->bound_options( $unit ) as $option => $text ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $option ), selected( $option, $value, false ), esc_html( $text ) );
			}
			echo '</select>';
		};
		echo '<span aria-hidden="true">' . esc_html__( 'From', 'wp-lite-view-counter' ) . '</span>';
		$input( ViewsRequest::FROM_PARAM, __( 'From', 'wp-lite-view-counter' ), (string) $period->from_param() );
		echo '<span aria-hidden="true">' . esc_html__( 'to', 'wp-lite-view-counter' ) . '</span>';
		$input( ViewsRequest::TO_PARAM, __( 'To', 'wp-lite-view-counter' ), (string) $period->to_param() );
		echo '<button type="submit" class="button">' . esc_html__( 'Go', 'wp-lite-view-counter' ) . '</button></form>';
	}

	/**
	 * Month and Year choices, oldest first, as `YYYY-MM` / `YYYY` => label: from the first year through
	 * this year (months: through this month). The chosen bounds are always included, even outside that.
	 *
	 * @return array<string, string>
	 */
	private function bound_options( Unit $unit ): array {
		if ( null !== $this->options ) {
			return $this->options;
		}
		$this_year = (int) substr( $this->today->sql(), 0, 4 );
		$values    = array();
		foreach ( range( min( $this_year, ( $this->first_year )() ), $this_year ) as $year ) {
			if ( Unit::Year === $unit ) {
				$values[] = (string) $year;
				continue;
			}
			foreach ( range( 1, 12 ) as $month ) {
				$value = sprintf( '%04d-%02d', $year, $month );
				if ( $value <= substr( $this->today->sql(), 0, 7 ) ) {
					$values[] = $value;
				}
			}
		}
		$values = array_values( array_unique( array_merge( $values, array_filter( array( (string) $this->period->from_param(), (string) $this->period->to_param() ) ) ) ) );
		sort( $values );

		$this->options = array();
		foreach ( $values as $value ) {
			$this->options[ $value ] = Unit::Year === $unit ? $value : (string) wp_date( 'F Y', (int) strtotime( $value . '-01 00:00:00 UTC' ), new \DateTimeZone( 'UTC' ) );
		}

		return $this->options;
	}

	private function step( Period $target, string $arrow, string $word, bool $disabled ): string {
		$label = $word . ': ' . $target->label();
		if ( $disabled ) {
			return sprintf( '<span class="button disabled" aria-disabled="true" aria-label="%1$s" title="%1$s">%2$s</span>', esc_attr( $label ), esc_html( $arrow ) );
		}
		return sprintf( '<a class="button" href="%s" aria-label="%3$s" title="%3$s">%2$s</a>', esc_url( self::url( $this->base + ( $this->range_args )( $target ) ) ), esc_html( $arrow ), esc_attr( $label ) );
	}
}
