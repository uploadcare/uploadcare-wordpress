<?php
/**
 * Signed delivery: front-end URLs on the secure domain with a token.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Settings;
use Uploadcare\WP\Signed_Delivery;

class SignedDeliveryTest extends Test_Case {

	const DOMAIN = 'https://abc123defg.s.ucarecd.net';
	const SECRET = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

	private function enable() {
		Settings::update(
			array(
				'delivery_signed'        => true,
				'delivery_signed_domain' => 'abc123defg.s.ucarecd.net/',
				'delivery_signed_secret' => strtoupper( self::SECRET ),
				'delivery_signed_ttl'    => 7200,
			)
		);
	}

	/**
	 * Assert a URL is on the signed domain with a valid token for its file.
	 *
	 * @param string $url  URL.
	 * @param string $uuid UUID.
	 */
	private function assert_signed( $url, $uuid ) {
		$url = html_entity_decode( $url );
		$this->assertStringStartsWith( self::DOMAIN . '/' . $uuid . '/', $url );
		$this->assertMatchesRegularExpression( '#\?token=exp=(\d+)~acl=/' . $uuid . '/\*~hmac=([0-9a-f]{64})$#', $url );
		preg_match( '#exp=(\d+)~acl=([^~]+)~hmac=([0-9a-f]+)#', $url, $m );
		$this->assertSame( hash_hmac( 'sha256', 'exp=' . $m[1] . '~acl=' . $m[2], hex2bin( self::SECRET ) ), $m[3] );
		$this->assertGreaterThan( time() + 7200 - 1, (int) $m[1] );
	}

	public function test_settings_are_normalised_and_the_secret_is_masked() {
		$this->enable();
		$this->assertSame( self::DOMAIN, Settings::get( 'delivery_signed_domain' ) );
		$this->assertSame( self::SECRET, Settings::get( 'delivery_signed_secret' ) );
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( Settings::mask( Settings::get_all() ) ) );
	}

	public function test_images_and_srcset_are_signed_on_the_secure_domain() {
		$this->enable();
		$id   = $this->make_linked_image();
		$uuid = Attachments::get_uuid( $id );
		$this->assert_signed( wp_get_attachment_url( $id ), $uuid );
		$this->assert_signed( wp_get_attachment_image_src( $id, 'medium' )[0], $uuid );

		$html = wp_get_attachment_image( $id, 'large' );
		preg_match_all( '#https://[^\s"]+#', $html, $m );
		$this->assertGreaterThan( 3, count( $m[0] ) );
		foreach ( $m[0] as $url ) {
			$this->assert_signed( $url, $uuid );
		}
	}

	public function test_video_plays_as_a_signed_mp4() {
		$this->enable();
		$id = $this->make_linked_image(
			array(
				'original_filename' => 'clip.mp4',
				'mime_type'         => 'video/mp4',
				'is_image'          => false,
				'video'             => array( 'width' => 1280, 'height' => 720, 'duration' => 10000 ),
			)
		);
		update_post_meta( $id, '_uploadcare_hls', array( 'status' => 'ready', 'checked' => time() ) );
		$this->assertSame( '', \Uploadcare\WP\Video::player_markup( $id ), 'the HLS player is skipped' );
		$this->assert_signed( wp_get_attachment_url( $id ), Attachments::get_uuid( $id ) );
	}

	public function test_off_changes_nothing() {
		$id = $this->make_linked_image();
		Settings::update( array( 'delivery_signed' => false, 'delivery_signed_domain' => self::DOMAIN, 'delivery_signed_secret' => self::SECRET ) );
		$url = wp_get_attachment_url( $id );
		$this->assertStringStartsWith( 'https://ucarecdn.com/', $url );
		$this->assertStringNotContainsString( 'token=', $url );
		$this->assertFalse( Signed_Delivery::enabled() );

		// On but incomplete (no secret) also changes nothing.
		Settings::update( array( 'delivery_signed' => true, 'delivery_signed_secret' => '' ) );
		$this->assertStringNotContainsString( 'token=', wp_get_attachment_url( $id ) );
	}
}
