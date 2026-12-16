<?php
/**
 * Browser-test switch (acceptance 8), loaded only on the e2e site.
 * With option `lvc_e2e_ajax` set: the plugin uses the ajax endpoint and anonymous REST is blocked
 * the way "Disable REST API" plugins block it (`rest_authentication_errors` → 401).
 */

defined( 'ABSPATH' ) || exit;

if ( get_option( 'lvc_e2e_ajax' ) ) {
	define( 'LVC_ENDPOINT', 'ajax' );
	add_filter(
		'rest_authentication_errors',
		static fn ( $result ) => null !== $result || is_user_logged_in()
			? $result
			: new WP_Error( 'rest_login_required', 'REST API restricted to authenticated users.', array( 'status' => 401 ) )
	);
}
