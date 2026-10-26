<?php
/**
 * Plugin Name:       Uploadcare
 * Plugin URI:        https://uploadcare.com/docs/integrations/wordpress/
 * Description:       The complete infrastructure behind every file on your WordPress site: upload, store, transform and deliver media from one plugin.
 * Version:           4.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Uploadcare
 * Author URI:        https://uploadcare.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       uploadcare
 * Domain Path:       /languages
 *
 * @package Uploadcare
 */

defined( 'ABSPATH' ) || exit;

define( 'UPLOADCARE_VERSION', '4.0.0' );
define( 'UPLOADCARE_FILE', __FILE__ );
define( 'UPLOADCARE_PATH', plugin_dir_path( __FILE__ ) );
define( 'UPLOADCARE_URL', plugin_dir_url( __FILE__ ) );
define( 'UPLOADCARE_BASENAME', plugin_basename( __FILE__ ) );
define( 'UPLOADCARE_UPLOADER_VERSION', '1.35.1' );
define( 'UPLOADCARE_VIDEO_PLAYER_VERSION', '0.5.1' );

require_once UPLOADCARE_PATH . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( 'Uploadcare\WP\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Uploadcare\WP\Plugin', 'deactivate' ) );

/**
 * Main plugin accessor.
 *
 * @return \Uploadcare\WP\Plugin
 */
function uploadcare() {
	return \Uploadcare\WP\Plugin::instance();
}

uploadcare();
