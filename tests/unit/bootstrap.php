<?php
/**
 * Unit test bootstrap: plain PHP, WordPress functions stubbed with Brain Monkey.
 *
 * @package Uploadcare
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

define( 'ABSPATH', '/tmp/wordpress/' );
define( 'UPLOADCARE_VERSION', '4.0.0' );
define( 'UPLOADCARE_PATH', dirname( __DIR__, 2 ) . '/' );
define( 'UPLOADCARE_URL', 'https://example.test/wp-content/plugins/uploadcare/' );
define( 'UPLOADCARE_UPLOADER_VERSION', '1.35.1' );
define( 'UPLOADCARE_VIDEO_PLAYER_VERSION', '0.5.1' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );

if ( ! class_exists( 'WP_Error' ) ) {
	// Minimal stand-in for unit tests.
	class WP_Error { // phpcs:ignore
		public $code;
		public $message;
		public function __construct( $code = '', $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
}

require_once UPLOADCARE_PATH . 'includes/class-cdn-url.php';
require_once UPLOADCARE_PATH . 'includes/class-settings.php';
require_once UPLOADCARE_PATH . 'includes/class-api-client.php';
require_once UPLOADCARE_PATH . 'includes/class-signed-delivery.php';
require_once UPLOADCARE_PATH . 'includes/class-webhooks.php';
require_once UPLOADCARE_PATH . 'includes/class-delivery.php';
require_once __DIR__ . '/class-unit-test-case.php';
