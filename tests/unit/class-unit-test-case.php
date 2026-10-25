<?php
/**
 * Base case: sets up Brain Monkey and common WordPress function stubs.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

abstract class Unit_Test_Case extends TestCase {

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
		Functions\stubs(
			array(
				'untrailingslashit'   => static function ( $s ) {
					return rtrim( (string) $s, '/\\' );
				},
				'wp_parse_url'        => static function ( $url, $component = -1 ) {
					return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				},
				'sanitize_file_name'  => static function ( $s ) {
					return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $s );
				},
				'sanitize_text_field' => static function ( $s ) {
					return trim( (string) $s );
				},
				'wp_cache_get'        => false,
				'wp_cache_set'        => true,
				'wp_constrain_dimensions' => static function ( $w, $h, $max_w = 0, $max_h = 0 ) {
					if ( ! $max_w && ! $max_h ) {
						return array( $w, $h );
					}
					$ratio = min( $max_w ? $max_w / $w : INF, $max_h ? $max_h / $h : INF );
					$ratio = min( 1, $ratio );
					return array( (int) round( $w * $ratio ), (int) round( $h * $ratio ) );
				},
			)
		);
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}
}
