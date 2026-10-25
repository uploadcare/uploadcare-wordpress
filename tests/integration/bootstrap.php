<?php
/**
 * Integration test bootstrap: WordPress test suite (wp-phpunit) with the plugin loaded.
 *
 * @package Uploadcare
 */

$root = dirname( __DIR__, 2 );
require_once $root . '/vendor/autoload.php';

// wp-phpunit reads WP_PHPUNIT__TESTS_CONFIG; core's suite reads WP_TESTS_CONFIG_FILE_PATH.
foreach ( array( 'WP_PHPUNIT__TESTS_CONFIG', 'WP_TESTS_CONFIG_FILE_PATH' ) as $var ) {
	if ( ! getenv( $var ) ) {
		putenv( $var . '=' . __DIR__ . '/wp-tests-config.php' );
	}
}
if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $root . '/vendor/yoast/phpunit-polyfills' );
}

$tests_dir = getenv( 'WP_TESTS_DIR' ) ?: $root . '/vendor/wp-phpunit/wp-phpunit';
require_once $tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $root ) {
		require $root . '/uploadcare.php';
	}
);

require $tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/class-test-case.php';
