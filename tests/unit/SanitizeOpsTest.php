<?php
/**
 * Operation string sanitizing (path traversal, allowed characters).
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Uploadcare\WP\CDN_URL;

class SanitizeOpsTest extends Unit_Test_Case {

	/**
	 * @dataProvider provide_cases
	 */
	public function test_sanitize_ops( $input, $expected ) {
		$this->assertSame( $expected, CDN_URL::sanitize_ops( $input ) );
	}

	public function provide_cases() {
		return array(
			'leading and trailing markers' => array( '-/crop/1:1/center/-/enhance/50/', 'crop/1:1/center/-/enhance/50' ),
			'already clean'                => array( 'grayscale', 'grayscale' ),
			'path traversal stripped'      => array( '-/../../x/-/resize/10x/', 'x/-/resize/10x' ),
			'dot segment stripped'         => array( './resize/10x', 'resize/10x' ),
			'disallowed characters'        => array( 'resize/10x<script>"', 'resize/10xscript' ),
			'percent and commas kept'      => array( 'crop/50p,50p/30%,20%', 'crop/50p,50p/30%,20%' ),
			'empty'                        => array( '', '' ),
		);
	}

	public function test_builder_refuses_traversal_in_raw_op() {
		$uuid = 'd9363da5-8301-4d96-ad87-0ff9998843fb';
		$this->assertSame( "https://ucarecdn.com/$uuid/", CDN_URL::for( $uuid )->op( '../../evil' )->url() );
		$this->assertSame( "https://ucarecdn.com/$uuid/", CDN_URL::for( $uuid )->op( 'a//b' )->url() );
	}
}
