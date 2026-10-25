<?php
/**
 * Every REST route enforces the right capability.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use WP_REST_Request;

class RestPermissionsTest extends Test_Case {

	/** @var int */
	private $attachment;

	public function set_up() {
		parent::set_up();
		$this->attachment = $this->make_linked_image();
		$this->route( '#api\.uploadcare\.com/files/#', self::json( array( 'results' => array(), 'next' => null, 'total' => 0 ) ) );
		$this->route( '#api\.uploadcare\.com/project/#', self::json( array( 'name' => 'p', 'pub_key' => 'testpublickey' ) ) );
	}

	private function status( $method, $route, $role ) {
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
		$request = new WP_REST_Request( $method, '/uploadcare/v1' . $route );
		if ( 'POST' === $method ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( '{"files":[],"uuids":[]}' );
		}
		return rest_do_request( $request )->get_status();
	}

	/**
	 * @dataProvider provide_admin_only
	 */
	public function test_admin_only_routes( $method, $route ) {
		$this->assertContains( $this->status( $method, $route, '' ), array( 401, 403 ), 'anonymous' );
		$this->assertSame( 403, $this->status( $method, $route, 'author' ), 'author' );
		$this->assertSame( 403, $this->status( $method, $route, 'editor' ), 'editor' );
		$this->assertNotContains( $this->status( $method, $route, 'administrator' ), array( 401, 403 ), 'administrator' );
	}

	public function provide_admin_only() {
		return array(
			array( 'GET', '/settings' ),
			array( 'POST', '/settings' ),
			array( 'POST', '/connection/test' ),
			array( 'GET', '/dashboard' ),
			array( 'GET', '/sync/status' ),
			array( 'POST', '/sync/start' ),
			array( 'POST', '/sync/stop' ),
			array( 'GET', '/log' ),
			array( 'GET', '/files' ),
			array( 'POST', '/files/import' ),
		);
	}

	public function test_uploader_route_needs_upload_files() {
		$this->assertSame( 403, $this->status( 'POST', '/attachments', 'contributor' ) );
		$this->assertSame( 403, $this->status( 'POST', '/attachments', 'subscriber' ) );
		$this->assertSame( 200, $this->status( 'POST', '/attachments', 'author' ) );
	}

	public function test_attachment_actions_need_edit_post() {
		$route = '/attachments/' . $this->attachment . '/toggle-delivery';
		$this->assertSame( 403, $this->status( 'POST', $route, 'author' ), 'author cannot edit an attachment they do not own' );
		$this->assertSame( 200, $this->status( 'POST', $route, 'editor' ) );
	}

	public function test_browse_capability_filter() {
		add_filter(
			'uploadcare_browse_capability',
			static function () {
				return 'upload_files';
			}
		);
		$this->assertSame( 200, $this->status( 'GET', '/files', 'author' ) );
	}

	public function test_settings_response_masks_secrets() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$data = rest_do_request( new WP_REST_Request( 'GET', '/uploadcare/v1/settings' ) )->get_data();
		$this->assertStringNotContainsString( 'testsecretkey', wp_json_encode( $data ) );
		$this->assertTrue( $data['settings']['_has_secret_key'] );
	}

	public function test_masked_secret_round_trip_keeps_real_secret() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$masked  = rest_do_request( new WP_REST_Request( 'GET', '/uploadcare/v1/settings' ) )->get_data()['settings'];
		$request = new WP_REST_Request( 'POST', '/uploadcare/v1/settings' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'settings' => $masked ) ) );
		rest_do_request( $request );
		$this->assertSame( 'testsecretkey', \Uploadcare\WP\Settings::get( 'secret_key' ) );
	}

	public function test_saving_settings_never_touches_webhook_state() {
		\Uploadcare\WP\Settings::update( array( 'webhooks_enabled' => true, 'webhook_secret' => 'realwebhooksecret' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// What the settings screen holds right after turning webhooks on: enabled, but no secret.
		$stale                     = rest_do_request( new WP_REST_Request( 'GET', '/uploadcare/v1/settings' ) )->get_data()['settings'];
		$stale['webhook_secret']   = '';
		$stale['delivery_quality'] = 'best';
		$request                   = new WP_REST_Request( 'POST', '/uploadcare/v1/settings' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'settings' => $stale ) ) );
		rest_do_request( $request );
		$this->assertSame( 'realwebhooksecret', \Uploadcare\WP\Settings::get( 'webhook_secret' ) );
		$this->assertTrue( (bool) \Uploadcare\WP\Settings::get( 'webhooks_enabled' ) );
		$this->assertSame( 'best', \Uploadcare\WP\Settings::get( 'delivery_quality' ) );

		// Turning webhooks off from a stale screen is ignored too; only the webhook route changes it.
		$stale['webhooks_enabled'] = false;
		$request->set_body( wp_json_encode( array( 'settings' => $stale ) ) );
		rest_do_request( $request );
		$this->assertTrue( (bool) \Uploadcare\WP\Settings::get( 'webhooks_enabled' ) );
	}
}
