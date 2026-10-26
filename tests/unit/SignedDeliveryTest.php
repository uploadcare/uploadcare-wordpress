<?php
/**
 * Signed delivery tokens.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Uploadcare\WP\Signed_Delivery;

class SignedDeliveryTest extends Unit_Test_Case {

	const SECRET = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

	public function test_token_matches_the_known_vector() {
		// Computed independently (Python hmac, key = bytes.fromhex(secret)).
		$this->assertSame(
			'exp=1700003600~acl=/01aba06a-465e-483b-b6c5-572fbb395cbc/*~hmac=a1888e7bb0375372a79409da03f84054dda94a987c2fcaca5805e7574f0bf707',
			Signed_Delivery::token( '/01aba06a-465e-483b-b6c5-572fbb395cbc/*', 1700003600, self::SECRET )
		);
	}

	public function test_key_is_the_hex_decoded_secret_and_acl_is_not_url_encoded() {
		$token = Signed_Delivery::token( '/01aba06a-465e-483b-b6c5-572fbb395cbc/*', 1700003600, self::SECRET );
		$this->assertStringNotContainsString( '%2A', $token );
		$this->assertStringNotContainsString( hash_hmac( 'sha256', 'exp=1700003600~acl=/01aba06a-465e-483b-b6c5-572fbb395cbc/*', self::SECRET ), $token );
	}

	public function test_expiry_covers_the_lifetime_and_rounds_up_to_the_hour() {
		$this->assertSame( 1700089200, Signed_Delivery::expiry( 86400, 1700000000 ) ); // 1700086400 → next hour.
		$this->assertSame( 0, Signed_Delivery::expiry( 3600, 1700000000 ) % 3600 );
		$this->assertGreaterThanOrEqual( 1700000000 + 3600, Signed_Delivery::expiry( 3600, 1700000000 ) );
	}
}
