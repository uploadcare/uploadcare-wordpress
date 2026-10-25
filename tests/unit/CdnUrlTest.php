<?php
/**
 * CDN URL builder and parser.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Uploadcare\WP\CDN_URL;

class CdnUrlTest extends Unit_Test_Case {

	const UUID = 'd9363da5-8301-4d96-ad87-0ff9998843fb';

	public function test_builds_plain_url() {
		$this->assertSame( 'https://ucarecdn.com/' . self::UUID . '/', CDN_URL::for( self::UUID )->url() );
	}

	public function test_chains_operations_and_appends_filename() {
		$url = CDN_URL::for( self::UUID )->resize( 300 )->quality( 'smart' )->format( 'auto' )->url( 'a b.jpg' );
		$this->assertSame( 'https://ucarecdn.com/' . self::UUID . '/-/resize/300x/-/quality/smart/-/format/auto/a-b.jpg', $url );
	}

	public function test_custom_base() {
		$this->assertSame( 'https://cdn.example.com/' . self::UUID . '/-/preview/100x100/', CDN_URL::for( self::UUID, 'https://cdn.example.com/' )->preview( 100, 100 )->url() );
	}

	public function test_dimensions_are_clamped_to_cdn_limit() {
		$this->assertSame( 'https://ucarecdn.com/' . self::UUID . '/-/resize/5000x/', CDN_URL::for( self::UUID )->resize( 9000 )->url() );
	}

	public function test_scale_crop_with_named_and_focal_gravity() {
		$this->assertStringContainsString( '/-/scale_crop/150x150/smart/', CDN_URL::for( self::UUID )->scale_crop( 150, 150, 'smart' )->url() );
		$this->assertStringContainsString( '/-/scale_crop/150x150/30p,70p/', CDN_URL::for( self::UUID )->scale_crop( 150, 150, '30p,70p' )->url() );
	}

	public function test_scale_crop_rejects_injected_gravity() {
		$url = CDN_URL::for( self::UUID )->scale_crop( 10, 10, 'smart/-/overlay/x' )->url();
		$this->assertStringContainsString( '/-/scale_crop/10x10/center/', $url );
		$this->assertStringNotContainsString( 'overlay', $url );
	}

	public function test_raw_keeps_commas_inside_arguments() {
		$url = CDN_URL::for( self::UUID )->raw( '-/crop/200x200/10,10/-/scale_crop/100x100/50p,50p/' )->url();
		$this->assertSame( 'https://ucarecdn.com/' . self::UUID . '/-/crop/200x200/10,10/-/scale_crop/100x100/50p,50p/', $url );
	}

	public function test_unsupported_format_falls_back_to_auto() {
		$this->assertStringContainsString( '/-/format/auto/', CDN_URL::for( self::UUID )->format( 'avif' )->url() );
	}

	/**
	 * @dataProvider provide_split_cases
	 */
	public function test_split( $url, $ops, $filename ) {
		$parts = CDN_URL::split( $url );
		$this->assertSame( strtolower( self::UUID ), $parts['uuid'] );
		$this->assertSame( $ops, $parts['ops'] );
		$this->assertSame( $filename, $parts['filename'] );
	}

	public function provide_split_cases() {
		$u = self::UUID;
		return array(
			'bare'            => array( "https://ucarecdn.com/$u/", array(), '' ),
			'filename only'   => array( "https://ucarecdn.com/$u/photo.jpg", array(), 'photo.jpg' ),
			'ops'             => array( "https://ucarecdn.com/$u/-/preview/", array( 'preview' ), '' ),
			'ops + filename'  => array( "https://ucarecdn.com/$u/-/resize/300x/-/quality/smart/photo.jpg", array( 'resize/300x', 'quality/smart' ), 'photo.jpg' ),
			'subdomain host'  => array( "https://1s4oyld5dc.ucarecd.net/$u/-/crop/1:1/center/", array( 'crop/1:1/center' ), '' ),
		);
	}

	public function test_split_rejects_non_cdn_urls() {
		$this->assertNull( CDN_URL::split( 'https://example.com/not-a-uuid/photo.jpg' ) );
		$this->assertNull( CDN_URL::split( '' ) );
	}

	public function test_parse_round_trip_and_without() {
		$url = 'https://ucarecdn.com/' . self::UUID . '/-/resize/300x/-/quality/smart/';
		$this->assertSame( $url, CDN_URL::parse( $url )->url() );
		$this->assertSame( 'https://ucarecdn.com/' . self::UUID . '/-/quality/smart/', CDN_URL::parse( $url )->without( 'resize' )->url() );
	}

	public function test_is_cdn_url() {
		$u = self::UUID;
		$this->assertTrue( CDN_URL::is_cdn_url( "https://ucarecdn.com/$u/" ) );
		$this->assertTrue( CDN_URL::is_cdn_url( "https://1s4oyld5dc.ucarecd.net/$u/" ) );
		$this->assertTrue( CDN_URL::is_cdn_url( "https://cdn.example.com/$u/", 'https://cdn.example.com' ) );
		$this->assertFalse( CDN_URL::is_cdn_url( "https://evil.example.com/$u/" ) );
	}

	public function test_is_uploadcare_host() {
		$this->assertTrue( CDN_URL::is_uploadcare_host( 'ucarecdn.com' ) );
		$this->assertTrue( CDN_URL::is_uploadcare_host( '2ta6v1zvst.ucarecd.net' ) );
		$this->assertFalse( CDN_URL::is_uploadcare_host( 'cdn.example.com' ) );
		$this->assertFalse( CDN_URL::is_uploadcare_host( 'ucarecd.net.evil.com' ) );
	}

	/**
	 * Matches @uploadcare/cname-prefix (base36 of sha256(pubkey), first 10 chars).
	 */
	public function test_project_cdn_host_matches_official_package() {
		$this->assertSame( 'https://1s4oyld5dc.ucarecd.net', CDN_URL::default_base_for_key( 'demopublickey' ) );
		$this->assertSame( 'https://2ta6v1zvst.ucarecd.net', CDN_URL::default_base_for_key( '2ad45a74ff2be083b9cd' ) );
	}
}
