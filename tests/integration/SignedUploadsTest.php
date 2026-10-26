<?php
/**
 * Signed uploads with a Bearer JWT.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\API_Client;
use Uploadcare\WP\Settings;
use WP_REST_Request;

class SignedUploadsTest extends Test_Case {

	/** @var string */
	private $file;

	public function set_up() {
		parent::set_up();
		$this->file = wp_tempnam( 'uc-upload.jpg' );
		file_put_contents( $this->file, str_repeat( 'x', 2048 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	public function tear_down() {
		@unlink( $this->file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
		parent::tear_down();
	}

	/**
	 * @param array $call Recorded call.
	 */
	private function assert_bearer_only( array $call ) {
		$headers = $call['args']['headers'];
		$this->assertMatchesRegularExpression( '#^Bearer [\w-]+\.[\w-]+\.[\w-]+$#', $headers['Authorization'], $call['url'] );
		$body = is_array( $call['args']['body'] ) ? implode( ' ', array_keys( $call['args']['body'] ) ) : (string) $call['args']['body'];
		$this->assertDoesNotMatchRegularExpression( '#\bname="(signature|expire)"|\b(signature|expire)\b#', $body, 'with a signature too, the API ignores the token' );
	}

	public function test_server_side_uploads_send_only_the_bearer_token() {
		$api = API_Client::from_settings();
		$this->route( '#^POST https://upload\.uploadcare\.com/base/#', self::json( array( 'file' => wp_generate_uuid4() ) ) );
		$this->route( '#^POST https://upload\.uploadcare\.com/from_url/#', self::json( array( 'type' => 'token', 'token' => 't' ) ) );

		$this->assertIsArray( $api->upload_file( $this->file ) );
		$this->assertIsArray( $api->upload_from_url( 'https://example.com/a.jpg' ) );
		$this->assert_bearer_only( $this->calls( '#upload\.uploadcare\.com/base/#' )[0] );
		$this->assert_bearer_only( $this->calls( '#upload\.uploadcare\.com/from_url/#' )[0] );
	}

	public function test_multipart_upload_signs_uploadcare_calls_but_not_storage_parts() {
		file_put_contents( $this->file, str_repeat( 'x', API_Client::MULTIPART_THRESHOLD + 10 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$uuid = wp_generate_uuid4();
		$this->route( '#^POST https://upload\.uploadcare\.com/multipart/start/#', self::json( array( 'uuid' => $uuid, 'parts' => array_fill( 0, 6, 'https://example.com/part' ) ) ) );
		$this->route( '#^PUT https://example\.com/#', self::json( '' ) );
		$this->route( '#^POST https://upload\.uploadcare\.com/multipart/complete/#', self::json( array( 'uuid' => $uuid ) ) );

		$this->assertSame( array( 'file' => $uuid ), API_Client::from_settings()->upload_file( $this->file ) );
		$this->assert_bearer_only( $this->calls( '#multipart/start/#' )[0] );
		foreach ( $this->calls( '#^PUT https://example\.com/#' ) as $part ) {
			$this->assertArrayNotHasKey( 'Authorization', $part['args']['headers'], 'presigned storage URLs never get the token' );
		}
	}

	public function test_token_errors_are_explained() {
		$this->route(
			'#upload\.uploadcare\.com/base/#',
			self::json(
				array(
					'error' => array(
						'status_code' => 401,
						'content'     => 'Access token expired.',
						'error_code'  => 'AccessTokenExpiredError',
					),
				),
				401
			)
		);
		$res = API_Client::from_settings()->upload_file( $this->file );
		$this->assertWPError( $res );
		$this->assertSame( 'uploadcare_access_token_expired_error', $res->get_error_code() );
		$this->assertStringContainsString( 'expired', $res->get_error_message() );
		$this->assertSame( 401, $res->get_error_data()['status'] );
	}

	public function test_token_route_needs_upload_rights_and_is_never_cached() {
		Settings::update( array( 'uploader_secure_uploads' => true ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/uploadcare/v1/token' ) )->get_status() );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$request = new WP_REST_Request( 'GET', '/uploadcare/v1/token' );
		// Lifetime and scope come from server code only.
		$request->set_param( 'ttl', 999999 );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'no-store', $response->get_headers()['Cache-Control'] );
		$claims = json_decode( base64_decode( strtr( explode( '.', $response->get_data()['token'] )[1], '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$this->assertSame( API_Client::TOKEN_TTL, $claims['exp'] - $claims['iat'] );
		$this->assertSame( (string) $author, $claims['sub'] );

		Settings::update( array( 'uploader_secure_uploads' => false ) );
		$this->assertSame( 400, rest_do_request( new WP_REST_Request( 'GET', '/uploadcare/v1/token' ) )->get_status() );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/uploadcare/v1/signature' ) )->get_status(), 'the legacy signature route is gone' );
	}
}
