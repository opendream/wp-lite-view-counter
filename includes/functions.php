<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * Lifetime views of a post (I.read): `initial_value + views`, 0 when it has no row (V3).
 *
 * @param int $post_id 0 means the current post.
 */
function lvc_get_post_views( int $post_id = 0 ): int {
	if ( 0 === $post_id ) {
		$post_id = (int) get_the_ID();
	}
	return LVC\reader()->get( $post_id );
}

/**
 * Lifetime clicks of a file or link URL (I.clicks_read): 0 when unknown or not a valid URL.
 * The URL is normalised as a file and as a link (C27), so a file URL with a query still finds its row.
 * One query, none for an invalid URL.
 */
function lvc_get_clicks( string $url ): int {
	global $wpdb;

	$hashes = array();
	foreach ( array( LVC\ClickKind::File, LVC\ClickKind::Link ) as $kind ) {
		$normal = LVC\Target::normalise( $url, $kind );
		if ( null !== $normal ) {
			$hashes[ bin2hex( md5( $normal, true ) ) ] = true;
		}
	}
	if ( array() === $hashes ) {
		return 0;
	}
	$in = implode( ', ', array_map( static fn ( string $hex ): string => "X'{$hex}'", array_keys( $hashes ) ) );

	return (int) $wpdb->get_var( "SELECT COALESCE(SUM(clicks), 0) FROM `" . LVC\schema()->targets_table() . "` WHERE target IN ({$in})" );
}
