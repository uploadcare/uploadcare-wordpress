<?php
/**
 * Settings sanitizing.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Settings;

class SettingsTest extends Test_Case {

	public function test_invalid_values_are_coerced() {
		$s = Settings::sanitize(
			array(
				'delivery_format'      => 'gif',
				'delivery_quality'     => 'ultra',
				'uploader_sources'     => array( 'local', 'evil', 'gdrive' ),
				'delivery_srcset_widths' => '50, 300, abc, 9000, 300, 1200',
				'cdn_base'             => 'cdn.example.com/',
				'delivery_custom_ops'  => '../sharp/3',
				'video_poster_offset'  => '1:30; rm -rf',
				'webhook_secret'       => str_repeat( 'a', 40 ) . '<>',
				'public_key'           => ' pub key! ',
			)
		);
		$this->assertSame( 'auto', $s['delivery_format'] );
		$this->assertSame( 'smart', $s['delivery_quality'] );
		$this->assertSame( array( 'local', 'gdrive' ), $s['uploader_sources'] );
		$this->assertSame( '300,1200', $s['delivery_srcset_widths'] );
		$this->assertSame( 'https://cdn.example.com', $s['cdn_base'] );
		$this->assertSame( 'sharp/3', $s['delivery_custom_ops'] );
		$this->assertSame( '0:01', $s['video_poster_offset'] );
		$this->assertSame( 32, strlen( $s['webhook_secret'] ) );
		$this->assertSame( 'pubkey', $s['public_key'] );
	}

	public function test_cdn_base_prefers_custom_then_detected_then_project_subdomain() {
		Settings::update( array( 'cdn_base' => '', 'cdn_host_detected' => '', 'public_key' => 'demopublickey' ) );
		$this->assertSame( \Uploadcare\WP\CDN_URL::default_base_for_key( 'demopublickey' ), Settings::cdn_base(), 'unverified fresh installs use the project subdomain, which new projects need' );
		$this->assertMatchesRegularExpression( '#^https://[a-z0-9]{10}\.ucarecd\.net$#', Settings::cdn_base() );
		Settings::update( array( 'cdn_host_detected' => 'https://1s4oyld5dc.ucarecd.net' ) );
		$this->assertSame( 'https://1s4oyld5dc.ucarecd.net', Settings::cdn_base() );
		Settings::update( array( 'cdn_host_detected' => 'https://ucarecdn.com' ) );
		$this->assertSame( 'https://ucarecdn.com', Settings::cdn_base() );
		Settings::update( array( 'cdn_base' => 'https://cdn.example.com' ) );
		$this->assertSame( 'https://cdn.example.com', Settings::cdn_base() );
	}

	public function test_uploader_keeps_the_delivery_cdn_host() {
		// The uploader replaces a bare https://ucarecdn.com with the project subdomain, which legacy projects 404 on.
		Settings::update( array( 'public_key' => 'demopublickey', 'cdn_base' => '', 'cdn_host_detected' => 'https://ucarecdn.com' ) );
		$this->assertSame( 'https://ucarecdn.com/', \Uploadcare\WP\Uploader::config()['uploader']['cdnCname'] );

		Settings::update( array( 'cdn_host_detected' => 'https://abc123defg.ucarecd.net' ) );
		$this->assertSame( 'https://abc123defg.ucarecd.net', \Uploadcare\WP\Uploader::config()['uploader']['cdnCname'] );

		Settings::update( array( 'cdn_base' => 'https://media.example.com' ) );
		$this->assertSame( 'https://media.example.com', \Uploadcare\WP\Uploader::config()['uploader']['cdnCname'] );
	}

	public function test_uploader_never_renders_removed_sources() {
		// An option saved by an earlier build, bypassing the sanitizer.
		$raw                     = get_option( Settings::OPTION, array() );
		$raw['uploader_sources'] = array( 'local', 'instagram', 'flickr', 'gdrive' );
		update_option( Settings::OPTION, $raw );
		$this->flush_settings_cache();
		$this->assertSame( 'local, gdrive', \Uploadcare\WP\Uploader::config()['uploader']['sourceList'] );
	}

	private function flush_settings_cache() {
		$prop = new \ReflectionProperty( Settings::class, 'cache' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	public function test_first_linked_file_verifies_the_host_before_its_urls_are_built() {
		$sub = \Uploadcare\WP\CDN_URL::default_base_for_key( 'testpublickey' );
		foreach ( array( 'old project' => array( 404, 'https://ucarecdn.com' ), 'new project' => array( 200, $sub ) ) as $case => list( $sub_status, $expected ) ) {
			Settings::update( array( 'cdn_base' => '', 'cdn_host_detected' => '', 'secret_key' => '' ) );
			$this->http_routes = array();
			$this->route( '#^HEAD ' . preg_quote( $sub, '#' ) . '/#', self::json( '', $sub_status ) );
			$this->route( '#^HEAD https://ucarecdn\.com/#', self::json( '', 200 ) );
			$id = $this->make_linked_image();
			$this->assertSame( $expected, Settings::get( 'cdn_host_detected' ), $case );
			$this->assertStringStartsWith( $expected . '/', wp_get_attachment_url( $id ), $case );
		}
	}

	public function test_unverifiable_host_is_not_stored() {
		Settings::update( array( 'cdn_base' => '', 'cdn_host_detected' => '' ) );
		// Both hosts unreachable: nothing stored, so verification retries later.
		$this->route( '#^HEAD #', self::json( '', 503 ) );
		$this->make_linked_image();
		$this->assertSame( '', Settings::get( 'cdn_host_detected' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->route( '#api\.uploadcare\.com/project/#', self::json( array( 'name' => 'p', 'pub_key' => 'testpublickey' ) ) );
		$this->route( '#api\.uploadcare\.com/files/#', self::json( array( 'detail' => 'down' ), 500 ) );
		$res = rest_do_request( new \WP_REST_Request( 'POST', '/uploadcare/v1/connection/test' ) )->get_data();
		$this->assertSame( '', $res['cdnHost'], 'the connection test reports no host instead of guessing one' );
	}
}
