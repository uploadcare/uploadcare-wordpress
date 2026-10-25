<?php
/**
 * Webhook HMAC verification.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Uploadcare\WP\Webhooks;

class WebhookSignatureTest extends Unit_Test_Case {

	public function test_valid_signature() {
		$body = '{"hook":{"event":"file.deleted"}}';
		$this->assertTrue( Webhooks::verify( $body, 'v1=' . hash_hmac( 'sha256', $body, 's3cret' ), 's3cret' ) );
	}

	public function test_rejects_wrong_secret_tampered_body_and_missing_values() {
		$body = '{"a":1}';
		$sig  = 'v1=' . hash_hmac( 'sha256', $body, 's3cret' );
		$this->assertFalse( Webhooks::verify( $body, $sig, 'other' ) );
		$this->assertFalse( Webhooks::verify( '{"a":2}', $sig, 's3cret' ) );
		$this->assertFalse( Webhooks::verify( $body, '', 's3cret' ) );
		$this->assertFalse( Webhooks::verify( $body, $sig, '' ) );
		$this->assertFalse( Webhooks::verify( $body, hash_hmac( 'sha256', $body, 's3cret' ), 's3cret' ), 'prefix is required' );
	}
}
