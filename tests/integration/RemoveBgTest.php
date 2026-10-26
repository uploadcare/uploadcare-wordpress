<?php
/**
 * Remove background: start the add-on, poll, register the result as a new attachment.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use WP_REST_Request;

class RemoveBgTest extends Test_Case {

	private function call( $method, $id, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/uploadcare/v1/attachments/' . $id . '/remove-bg' );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		return rest_do_request( $request );
	}

	public function test_result_becomes_a_new_attachment() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->make_linked_image( array( 'original_filename' => 'chair.jpg' ) );
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Chair' ) );
		update_post_meta( $id, '_wp_attachment_image_alt', 'A chair' );
		$result_uuid = wp_generate_uuid4();

		$this->route( '#^POST https://api\.uploadcare\.com/addons/remove_bg/execute/#', self::json( array( 'request_id' => 'req-1' ) ) );
		$start = $this->call( 'POST', $id );
		$this->assertSame( array( 'request_id' => 'req-1' ), $start->get_data() );
		$this->assertSame( array( 'target' => Attachments::get_uuid( $id ) ), json_decode( $this->calls( '#addons/remove_bg/execute/$#' )[0]['args']['body'], true ) );

		// Still running.
		$this->route( '#^GET https://api\.uploadcare\.com/addons/remove_bg/execute/status/\?request_id=req-1#', self::json( array( 'status' => 'in_progress' ) ) );
		$this->assertSame( array( 'status' => 'in_progress' ), $this->call( 'GET', $id, array( 'request_id' => 'req-1' ) )->get_data() );

		// Done.
		$this->http_routes = array();
		$this->route( '#^GET https://api\.uploadcare\.com/addons/remove_bg/execute/status/#', self::json( array( 'status' => 'done', 'result' => array( 'file_id' => $result_uuid ) ) ) );
		$this->route(
			'#^GET https://api\.uploadcare\.com/files/' . $result_uuid . '/#',
			self::json(
				array(
					'uuid'              => $result_uuid,
					'original_filename' => 'chair.png',
					'mime_type'         => 'image/png',
					'is_image'          => true,
					'size'              => 5000,
					'content_info'      => array( 'mime' => array( 'mime' => 'image/png' ), 'image' => array( 'width' => 800, 'height' => 600, 'format' => 'PNG' ) ),
				)
			)
		);
		$done = $this->call( 'GET', $id, array( 'request_id' => 'req-1' ) )->get_data();
		$this->assertSame( 'done', $done['status'] );
		$new = (int) $done['attachment']['id'];
		$this->assertNotSame( $id, $new, 'the original is untouched; the result is a new attachment' );
		$this->assertSame( $result_uuid, Attachments::get_uuid( $new ) );
		$this->assertSame( 'Chair (background removed)', get_the_title( $new ) );
		$this->assertSame( 'A chair', get_post_meta( $new, '_wp_attachment_image_alt', true ) );
	}

	public function test_permissions_and_plan_errors() {
		$id = $this->make_linked_image();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'POST', $id )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->route( '#addons/remove_bg/execute/#', self::json( array( 'detail' => 'Add-on is not available on your plan.' ), 403 ) );
		$res = $this->call( 'POST', $id );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'uploadcare_addon_unavailable', $res->get_data()['code'] );

		$this->assertSame( 400, $this->call( 'GET', $id, array( 'request_id' => '../x' ) )->get_status(), 'request IDs are validated' );
	}
}
