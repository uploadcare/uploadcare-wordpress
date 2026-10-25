<?php
/**
 * Inbound webhooks: signature, replay protection and event handling.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Settings;
use WP_REST_Request;

class WebhooksTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		Settings::update( array( 'webhooks_enabled' => true, 'webhook_secret' => 'whsecret' ) );
	}

	private function send( array $payload, $secret = 'whsecret' ) {
		$body    = wp_json_encode( $payload );
		$request = new WP_REST_Request( 'POST', '/uploadcare/v1/webhook' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-uc-signature', 'v1=' . hash_hmac( 'sha256', $body, $secret ) );
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	public function test_bad_signature_is_rejected() {
		$this->assertSame( 403, $this->send( array( 'hook' => array( 'event' => 'file.deleted' ), 'data' => array( 'uuid' => wp_generate_uuid4() ) ), 'wrong' )->get_status() );
	}

	public function test_disabled_webhooks_return_404() {
		Settings::update( array( 'webhooks_enabled' => false ) );
		$this->assertSame( 404, $this->send( array( 'hook' => array( 'event' => 'file.deleted' ), 'data' => array( 'uuid' => wp_generate_uuid4() ) ) )->get_status() );
	}

	public function test_infected_file_disables_delivery() {
		$id = $this->make_linked_image();
		$this->assertSame( 200, $this->send( array( 'hook' => array( 'event' => 'file.infected' ), 'data' => array( 'uuid' => Attachments::get_uuid( $id ) ) ) )->get_status() );
		$this->assertTrue( Attachments::is_delivery_disabled( $id ) );
		$this->assertSame( 'error', get_post_meta( $id, Attachments::META_STATUS, true ) );
	}

	public function test_deleted_file_unlinks_without_deleting_remote() {
		$this->route( '#^DELETE #', self::json( array() ) );
		$id = $this->make_linked_image();
		$this->send( array( 'hook' => array( 'event' => 'file.deleted' ), 'data' => array( 'uuid' => Attachments::get_uuid( $id ) ) ) );
		$this->assertSame( '', Attachments::get_uuid( $id ) );
		$this->assertCount( 0, $this->calls( '#^DELETE #' ) );
	}

	public function test_replayed_payload_is_ignored() {
		$id      = $this->make_linked_image();
		$payload = array( 'hook' => array( 'event' => 'file.infected' ), 'data' => array( 'uuid' => Attachments::get_uuid( $id ) ) );
		$this->assertArrayNotHasKey( 'duplicate', $this->send( $payload )->get_data() );
		delete_post_meta( $id, Attachments::META_DISABLED );
		$second = $this->send( $payload );
		$this->assertSame( 200, $second->get_status() );
		$this->assertTrue( $second->get_data()['duplicate'] );
		$this->assertFalse( Attachments::is_delivery_disabled( $id ), 'replay was not processed' );
	}
}
