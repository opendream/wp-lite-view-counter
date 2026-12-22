<?php
/**
 * Plugin Name:       Lite View Counter
 * Description:       Counts single-post views and ranks posts by them, safe on busy cached sites.
 * Version:           0.4.0
 * Author:            Opendream
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-lite-view-counter
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const LVC_VERSION     = '0.4.0';
const LVC_PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/Config.php';
require_once __DIR__ . '/includes/Schema.php';
require_once __DIR__ . '/includes/Day.php';
require_once __DIR__ . '/includes/BrowserUrl.php';
require_once __DIR__ . '/includes/Click.php';
require_once __DIR__ . '/includes/Tally.php';
require_once __DIR__ . '/includes/CountsWriter.php';
require_once __DIR__ . '/includes/Importer.php';
require_once __DIR__ . '/includes/Direct.php';
require_once __DIR__ . '/includes/RedisBuffer.php';
require_once __DIR__ . '/includes/Recorder.php';
require_once __DIR__ . '/includes/Flusher.php';
require_once __DIR__ . '/includes/Read.php';
require_once __DIR__ . '/includes/Ordering.php';
require_once __DIR__ . '/includes/Period.php';
require_once __DIR__ . '/includes/PeriodViews.php';
require_once __DIR__ . '/includes/History.php';
require_once __DIR__ . '/includes/ClickHistory.php';
require_once __DIR__ . '/includes/PeriodBar.php';
require_once __DIR__ . '/includes/HistoryPage.php';
require_once __DIR__ . '/includes/Endpoint.php';
require_once __DIR__ . '/includes/Beacon.php';
require_once __DIR__ . '/includes/ClickEndpoint.php';
require_once __DIR__ . '/includes/ClickScript.php';
require_once __DIR__ . '/includes/Uninstaller.php';
require_once __DIR__ . '/includes/Cli.php';
require_once __DIR__ . '/includes/Admin.php';
require_once __DIR__ . '/includes/ClicksPage.php';
require_once __DIR__ . '/includes/functions.php';

// Integrations with themes and widget plugins (C18); each hooks only its own filters.
foreach ( glob( __DIR__ . '/adapters/*.php' ) ?: array() as $lvc_adapter ) {
	require_once $lvc_adapter;
}
unset( $lvc_adapter );

add_action( 'plugins_loaded', static fn () => LVC\schema()->ensure(), 1 );
add_filter( 'the_posts', static fn ( $posts ) => LVC\reader()->prime( $posts ), 10, 1 );
add_action( 'pre_get_posts', static fn ( WP_Query $query ) => LVC\ordering()->tag( $query ) );
add_action( 'admin_menu', static fn () => LVC\admin()->register_menu() );
add_action( 'admin_menu', static fn () => LVC\clicks_page()->register_menu() );
add_action( 'rest_api_init', static fn () => LVC\endpoint()->register_rest() );
add_action( 'wp_ajax_nopriv_' . LVC\Endpoint::AJAX_ACTION, static fn () => LVC\endpoint()->ajax() );
add_action( 'wp_ajax_' . LVC\Endpoint::AJAX_ACTION, static fn () => LVC\endpoint()->ajax() );
add_action( 'wp_footer', static fn () => LVC\beacon()->print() );
add_action( 'rest_api_init', static fn () => LVC\click_endpoint()->register_rest() );
add_action( 'wp_ajax_nopriv_' . LVC\ClickEndpoint::AJAX_ACTION, static fn () => LVC\click_endpoint()->ajax() );
add_action( 'wp_ajax_' . LVC\ClickEndpoint::AJAX_ACTION, static fn () => LVC\click_endpoint()->ajax() );
add_action( 'wp_footer', static fn () => LVC\click_script()->print() );
add_filter( 'cron_schedules', static fn ( $schedules ) => LVC\cron_schedules( (array) $schedules ) );
add_action( 'init', static fn () => LVC\schedule_flush() );
add_action( 'lvc_flush', static fn () => LVC\flusher()->flush() );
register_deactivation_hook( __FILE__, static fn () => wp_clear_scheduled_hook( 'lvc_flush' ) );
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'lvc', LVC\cli() );
}
add_filter( 'posts_clauses', static fn ( array $clauses, WP_Query $query ) => LVC\ordering()->clauses( $clauses, $query ), 10, 2 );
