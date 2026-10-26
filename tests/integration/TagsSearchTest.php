<?php
/**
 * Upload tags and Uploadcare-side search in the browse view.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\API_Client;
use Uploadcare\WP\Settings;
use WP_REST_Request;

class TagsSearchTest extends Test_Case {

	public function test_new_uploads_carry_the_configured_tags() {
		Settings::update( array( 'uploader_tags' => 'WordPress, {site}, Bad Tag!, shop' ) );
		$this->assertSame( 'wordpress, {site}, shop', Settings::get( 'uploader_tags' ) );
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertSame( array( 'wordpress', $host, 'shop' ), Settings::upload_tags() );
		$this->assertSame( array( 'wordpress', $host, 'shop' ), \Uploadcare\WP\Uploader::config()['uploader']['tags'] );

		$file = wp_tempnam( 'tagged.jpg' );
		file_put_contents( $file, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->route( '#^POST https://upload\.uploadcare\.com/base/#', self::json( array( 'file' => wp_generate_uuid4() ) ) );
		API_Client::from_settings()->upload_file( $file );
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		$body = (string) $this->calls( '#upload\.uploadcare\.com/base/#' )[0]['args']['body'];
		$this->assertMatchesRegularExpression( '#name="tags"\r\n\r\nwordpress,' . preg_quote( $host, '#' ) . ',shop\r\n#', $body );
	}

	private function browse( array $params ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/uploadcare/v1/files' );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		return rest_do_request( $request );
	}

	private static function file( $name, $mime = 'image/jpeg' ) {
		return array(
			'uuid'              => wp_generate_uuid4(),
			'original_filename' => $name,
			'mime_type'         => $mime,
			'is_image'          => 0 === strpos( $mime, 'image/' ),
			'size'              => 10,
			'image_info'        => array( 'width' => 10, 'height' => 10 ),
		);
	}

	public function test_browse_search_uses_files_search() {
		$this->route( '#^POST https://api\.uploadcare\.com/files/search/#', self::json( array( 'results' => array( self::file( 'invoice-2026.jpg' ) ), 'total' => 120, 'next' => 'https://api.uploadcare.com/files/search/?offset=60' ) ) );
		$res = $this->browse( array( 'q' => 'invoice', 'type' => 'image', 'limit' => 60 ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'invoice-2026.jpg', $res->get_data()['items'][0]['name'] );
		$this->assertSame( 'offset:60', $res->get_data()['next'] );

		$call = $this->calls( '#files/search/#' )[0];
		parse_str( (string) wp_parse_url( $call['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'limit' => '60', 'offset' => '0' ), $query );
		$this->assertSame(
			array( 'sort' => array( 'score', '-datetime_uploaded' ), 'query' => 'invoice', 'is_image' => true ),
			json_decode( $call['args']['body'], true )
		);
		$this->assertCount( 0, $this->calls( '#^GET https://api\.uploadcare\.com/files/#' ), 'no paging through every file' );

		// The next page continues from the offset.
		$this->browse( array( 'q' => 'invoice', 'type' => 'image', 'limit' => 60, 'next' => 'offset:60' ) );
		parse_str( (string) wp_parse_url( $this->calls( '#files/search/#' )[1]['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( '60', $query['offset'] );
	}

	public function test_search_needs_four_characters_and_stops_at_1000_results() {
		$this->assertSame( 400, $this->browse( array( 'q' => 'abc' ) )->get_status() );

		$this->route( '#files/search/#', self::json( array( 'results' => array(), 'total' => 5000, 'next' => 'x' ) ) );
		$res = $this->browse( array( 'type' => 'video', 'limit' => 60, 'next' => 'offset:960' ) );
		parse_str( (string) wp_parse_url( $this->calls( '#files/search/#' )[0]['url'], PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'limit' => '40', 'offset' => '960' ), $query );
		$this->assertSame( '', $res->get_data()['next'], 'search cannot page past 1000 results' );
		$this->assertSame( array( 'detected_mime_type' => 'video' ), json_decode( $this->calls( '#files/search/#' )[0]['args']['body'], true )['phrase'] );
		$this->assertSame( 400, $this->browse( array( 'type' => 'video', 'next' => 'https://evil.example/' ) )->get_status() );
	}

	public function test_plain_listing_pages_with_an_explicit_sort() {
		$this->route( '#^GET https://api\.uploadcare\.com/files/#', self::json( array( 'results' => array( self::file( 'a.jpg' ) ), 'next' => null ) ) );
		$this->assertSame( 200, $this->browse( array() )->get_status() );
		$this->assertStringContainsString( 'ordering=-datetime_uploaded', $this->calls( '#^GET https://api\.uploadcare\.com/files/#' )[0]['url'] );
	}
}
