<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** `direct` backend: one view is one transaction over counts, `_days` and `_months` (V8, V25); one click is one transaction over
 * `_targets`, `_click_days` and `_click_months` (V32). */
final class Direct {

	private CountsWriter $writer;

	public function __construct( CountsWriter $writer ) {
		$this->writer = $writer;
	}

	public function add( int $post_id, Day $day ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$tally = new Tally();
		$tally->add( $post_id, $day, 1 );
		return $this->writer->write( $tally );
	}

	public function add_click( Click $click ): bool {
		if ( $click->post_id < 0 ) {
			return false;
		}

		$tally = new Tally();
		$tally->add_click( $click, 1 );
		return $this->writer->write( $tally );
	}
}

function direct(): Direct {
	static $direct = null;

	return $direct ??= new Direct( counts_writer() );
}
