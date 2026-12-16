<?php
/**
 * Runs when the plugin is deleted from wp-admin or with `wp plugin uninstall` (I.uninstall).
 * The plugin itself is not loaded here, so load what removal needs.
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/Config.php';
require_once __DIR__ . '/includes/Schema.php';
require_once __DIR__ . '/includes/Importer.php';
require_once __DIR__ . '/includes/RedisBuffer.php';
require_once __DIR__ . '/includes/Flusher.php';
require_once __DIR__ . '/includes/Uninstaller.php';

LVC\uninstaller()->run();
