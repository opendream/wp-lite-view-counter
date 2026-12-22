<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** `direct` backend: one view is one transaction over counts, `_days` and `_months` (V8, V25). */
final class Direct {

	private CountsWriter $writer;

	public function __construct( CountsWriter $writer ) {
		$this->writer = $writer;
	}

	/** Adds one view on `$day`. Never prints or throws; false (and a log line) when the write fails. */
	public function add( int $post_id, Day $day ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$tally = new Tally();
		$tally->add( $post_id, $day, 1 );
		return $this->writer->write( $tally );
	}
}

function direct(): Direct {
	static $direct = null;

	return $direct ??= new Direct( counts_writer() );
}
