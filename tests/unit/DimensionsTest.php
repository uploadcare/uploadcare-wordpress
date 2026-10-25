<?php
/**
 * Output dimension prediction for transformation chains.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Uploadcare\WP\Delivery;

class DimensionsTest extends Unit_Test_Case {

	/**
	 * @dataProvider provide_cases
	 */
	public function test_apply_ops_to_dimensions( $ops, $expected ) {
		$this->assertSame( $expected, Delivery::apply_ops_to_dimensions( 1600, 1000, $ops ) );
	}

	public function provide_cases() {
		return array(
			'no ops'              => array( '', array( 1600, 1000 ) ),
			'ratio crop square'   => array( 'crop/1:1/center', array( 1000, 1000 ) ),
			'ratio crop wide'     => array( 'crop/16:9/center', array( 1600, 900 ) ),
			'face ratio crop'     => array( 'crop/face/1:1', array( 1000, 1000 ) ),
			'pixel crop'          => array( 'crop/800x800/center', array( 800, 800 ) ),
			'percent crop'        => array( 'crop/50px50p/center', array( 800, 500 ) ),
			'rotate 90 swaps'     => array( 'rotate/90', array( 1000, 1600 ) ),
			'rotate 180 keeps'    => array( 'rotate/180', array( 1600, 1000 ) ),
			'leading marker'      => array( '-/crop/1:1/center/-/grayscale', array( 1000, 1000 ) ),
			'scale crop exact'    => array( 'scale_crop/300x200/smart', array( 300, 200 ) ),
			'preview constrained' => array( 'preview/800x800', array( 800, 500 ) ),
		);
	}
}
