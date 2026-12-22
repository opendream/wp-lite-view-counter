<?php
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

$lvc_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
if ( ! $lvc_tests_dir ) {
	fwrite( STDERR, "WP_PHPUNIT__DIR is not set; run tests through composer.\n" );
	exit( 1 );
}

require $lvc_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/wp-lite-view-counter.php';
	}
);

require $lvc_tests_dir . '/includes/bootstrap.php';

foreach ( array( LVC\schema()->table(), LVC\schema()->days_table(), LVC\schema()->months_table(), LVC\schema()->targets_table(), LVC\schema()->click_days_table(), LVC\schema()->click_months_table() ) as $lvc_table ) {
	$GLOBALS['wpdb']->query( "TRUNCATE TABLE `{$lvc_table}`" );
}
unset( $lvc_table );
