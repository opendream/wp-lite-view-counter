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
 * The URL names one target (C27): a file under the uploads base with an allowed extension, else a link, so a
 * file URL with a query still finds its file and a link with a query is its own link.
 * One primary-key query, none for an invalid URL.
 */
function lvc_get_clicks( string $url ): int {
	global $wpdb;

	$target = LVC\Target::named( $url, LVC\UploadsDir::current(), LVC\config()->download_extensions() );
	if ( null === $target ) {
		return 0;
	}
	$hex = bin2hex( $target->hash() );

	return (int) $wpdb->get_var( 'SELECT clicks FROM `' . LVC\schema()->targets_table() . "` WHERE target = X'{$hex}'" );
}
