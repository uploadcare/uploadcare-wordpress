<?php
/**
 * Upload API JWT (signed uploads).
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Brain\Monkey\Functions;
use Uploadcare\WP\API_Client;

class UploadTokenTest extends Unit_Test_Case {

	/** Computed independently (Python hmac) for secret "testsecretkey", iat 1700000000, 30 min, user 7. */
	const VECTOR = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpYXQiOjE3MDAwMDAwMDAsImV4cCI6MTcwMDAwMTgwMCwic3ViIjoiNyIsInVjIjp7InJlc3RyaWN0aW9ucyI6eyJzY29wZSI6WyIvYmFzZS8iLCIvbXVsdGlwYXJ0LyoiLCIvZnJvbV91cmwvIiwiL2dyb3VwLyJdfX19.vNrkYgFWJKjh0r4F9BdDC1URPLVYUgk3Vl7XOMPGsGY';

	protected function set_up() {
		parent::set_up();
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $flags = 0 ) {
				return json_encode( $data, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
	}

	private static function b64url_decode( $s ) {
		return base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	public function test_matches_the_known_vector() {
		$client = new API_Client( 'testpublickey', 'testsecretkey' );
		$this->assertSame( self::VECTOR, $client->auth_token( 7, 1800, 1700000000 ) );
	}

	public function test_verifies_with_the_raw_sha256_digest_of_the_secret_key() {
		$token = ( new API_Client( 'testpublickey', 'testsecretkey' ) )->auth_token( 7, 1800, 1700000000 );
		list( $h, $p, $sig ) = explode( '.', $token );

		$expected = hash_hmac( 'sha256', "$h.$p", hash( 'sha256', 'testsecretkey', true ), true );
		$this->assertSame( $expected, self::b64url_decode( $sig ) );
		// Not keyed with the hex digest or the secret itself.
		$this->assertNotSame( hash_hmac( 'sha256', "$h.$p", hash( 'sha256', 'testsecretkey' ), true ), self::b64url_decode( $sig ) );
		$this->assertNotSame( hash_hmac( 'sha256', "$h.$p", 'testsecretkey', true ), self::b64url_decode( $sig ) );

		$this->assertSame( array( 'alg' => 'HS256', 'typ' => 'JWT' ), json_decode( self::b64url_decode( $h ), true ) );
		$claims = json_decode( self::b64url_decode( $p ), true );
		$this->assertSame( 1700000000, $claims['iat'] );
		$this->assertSame( 1800, $claims['exp'] - $claims['iat'] );
		$this->assertSame( '7', $claims['sub'] );
		$this->assertSame( array( 'restrictions' ), array_keys( $claims['uc'] ), 'unknown keys under uc get the token rejected' );
		$this->assertSame( array( '/base/', '/multipart/*', '/from_url/', '/group/' ), $claims['uc']['restrictions']['scope'] );
	}

	public function test_lifetime_is_capped_at_24_hours_and_sub_is_optional() {
		$client = new API_Client( 'testpublickey', 'testsecretkey' );
		$claims = json_decode( self::b64url_decode( explode( '.', $client->auth_token( 0, 7 * 86400, 1700000000 ) )[1] ), true );
		$this->assertSame( 86400, $claims['exp'] - $claims['iat'] );
		$this->assertArrayNotHasKey( 'sub', $claims );
	}

	public function test_no_token_without_a_secret_key() {
		$this->assertNull( ( new API_Client( 'testpublickey', '' ) )->auth_token( 1 ) );
	}
}
