<?php
/**
 * Uninstall: removes settings (including API keys), logs, the sync queue and scheduled tasks.
 * Media links are kept unless the admin opted in under Settings → Advanced.
 *
 * @package Uploadcare
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-uninstaller.php';

\Uploadcare\WP\Uninstaller::run();
