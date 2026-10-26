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

	public function test_info_updated_with_infected_scan_disables_delivery() {
		$id      = $this->make_linked_image();
		$uuid    = Attachments::get_uuid( $id );
		$payload = static function ( $infected ) use ( $uuid ) {
			return array(
				'hook' => array( 'event' => 'file.info_updated' ),
				'data' => array(
					'uuid'     => $uuid,
					'is_image' => true,
					'appdata'  => array(
						'uc_clamav_virus_scan' => array(
							'data'    => array( 'infected' => $infected, 'infected_with' => $infected ? 'Win.Test.EICAR_HDB-1' : '' ),
							'version' => '0.104.2',
						),
					),
				),
				'previous_values' => array( 'appdata' => array( 'uc_clamav_virus_scan' => array( 'data' => array( 'infected' => false ) ) ) ),
			);
		};

		// A clean result changes nothing.
		$this->assertSame( 200, $this->send( $payload( false ) )->get_status() );
		$this->assertFalse( Attachments::is_delivery_disabled( $id ) );

		$this->assertSame( 200, $this->send( $payload( true ) )->get_status() );
		$this->assertTrue( Attachments::is_delivery_disabled( $id ) );
		$this->assertSame( 'error', get_post_meta( $id, Attachments::META_STATUS, true ) );
		$this->assertStringContainsString( 'Win.Test.EICAR_HDB-1', (string) get_post_meta( $id, Attachments::META_ERROR, true ) );
	}

	public function test_new_subscriptions_skip_file_infected_and_disabling_removes_it() {
		$this->assertNotContains( 'file.infected', \Uploadcare\WP\Webhooks::EVENTS );
		$this->route( '#GET https://api\.uploadcare\.com/webhooks/#', self::json( array() ) );
		$this->route( '#(POST|DELETE) https://api\.uploadcare\.com/webhooks/#', self::json( array( 'id' => 1 ) ) );
		update_option( 'home', 'https://example.org' );
		$events = function ( $method ) {
			return array_map(
				static function ( $call ) {
					$body = $call['args']['body'];
					return is_array( $body ) ? $body['event'] : wp_parse_args( (string) $body )['event'];
				},
				$this->calls( '#^' . $method . ' https://api\.uploadcare\.com/webhooks/#' )
			);
		};

		$on = ( new \Uploadcare\WP\Webhooks() )->setup( true );
		$this->assertIsArray( $on, is_wp_error( $on ) ? $on->get_error_message() : '' );
		$this->assertSame( array( 'file.deleted', 'file.info_updated' ), $events( 'POST' ) );

		// Turning webhooks off also removes a file.infected subscription made by an earlier build.
		( new \Uploadcare\WP\Webhooks() )->setup( false );
		$this->assertSame( array( 'file.deleted', 'file.info_updated', 'file.infected' ), $events( 'DELETE' ) );
	}
}
