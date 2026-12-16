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
