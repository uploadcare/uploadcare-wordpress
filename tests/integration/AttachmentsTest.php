<?php
/**
 * Attachment linking, unlinking and remote deletion.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;

class AttachmentsTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		$this->route( '#^DELETE https://api\.uploadcare\.com/files/#', self::json( array( 'uuid' => 'x' ) ) );
	}

	public function test_create_is_idempotent_per_uuid() {
		$uuid = wp_generate_uuid4();
		$a    = $this->make_linked_image( array( 'uuid' => $uuid ) );
		$b    = $this->make_linked_image( array( 'uuid' => $uuid ) );
		$this->assertSame( $a, $b );
		$this->assertSame( $a, Attachments::get_id_by_uuid( $uuid ) );
	}

	public function test_unlink_keeps_remote_file_while_shared() {
		$uuid = wp_generate_uuid4();
		$a    = $this->make_linked_image( array( 'uuid' => $uuid ) );
		$b    = self::factory()->attachment->create();
		update_post_meta( $b, Attachments::META_UUID, $uuid );

		Attachments::unlink( $a, true );
		$this->assertCount( 0, $this->calls( '#^DELETE #' ), 'still used by another attachment' );
		$this->assertSame( '', Attachments::get_uuid( $a ) );

		Attachments::unlink( $b, true );
		$this->assertCount( 1, $this->calls( '#^DELETE https://api\.uploadcare\.com/files/' . $uuid . '/storage/#' ) );
	}

	public function test_deleting_attachment_deletes_remote_file() {
		$id   = $this->make_linked_image();
		$uuid = Attachments::get_uuid( $id );
		wp_delete_attachment( $id, true );
		$this->assertCount( 1, $this->calls( '#^DELETE https://api\.uploadcare\.com/files/' . $uuid . '/storage/#' ) );
	}

	public function test_remote_delete_respects_setting() {
		\Uploadcare\WP\Settings::update( array( 'sync_delete_remote' => false ) );
		wp_delete_attachment( $this->make_linked_image(), true );
		$this->assertCount( 0, $this->calls( '#^DELETE #' ) );
	}

	public function test_requests_are_signed() {
		\Uploadcare\WP\API_Client::from_settings()->get_project();
		$call = $this->calls( '#api\.uploadcare\.com/project/#' )[0];
		$this->assertMatchesRegularExpression( '/^Uploadcare testpublickey:[0-9a-f]{40}$/', $call['args']['headers']['Authorization'] );
		$this->assertSame( 'application/vnd.uploadcare-v0.7+json', $call['args']['headers']['Accept'] );
	}

	public function test_prepare_for_js_exposes_uploadcare_fields() {
		$data = wp_prepare_attachment_for_js( $this->make_linked_image() );
		$this->assertSame( 'synced', $data['uploadcare']['status'] );
		$this->assertStringStartsWith( 'https://ucarecdn.com/', $data['uploadcare']['cdnUrl'] );
	}

	public function test_image_editor_saves_site_wide_ops_and_offers_the_button() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->make_linked_image();

		$fields = ( new \Uploadcare\WP\Admin\Media_Library() )->fields( array(), get_post( $id ) );
		$this->assertStringContainsString( 'uploadcare-edit-image', $fields['uploadcare_info']['html'] );
		$this->assertStringContainsString( 'uploadcare-remove-bg', $fields['uploadcare_info']['html'] );
		$this->assertTrue( wp_prepare_attachment_for_js( $id )['uploadcare']['editable'] );

		// The editor's result ends with a bare "preview"; it is stored without it.
		$request = new \WP_REST_Request( 'POST', '/uploadcare/v1/attachments/' . $id . '/ops' );
		$request->set_param( 'ops', '-/crop/800x500/100,50/-/enhance/50/-/preview/' );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'crop/800x500/100,50/-/enhance/50', Attachments::get_ops( $id ) );
		$this->assertStringContainsString( '/-/crop/800x500/100,50/-/enhance/50/', $response->get_data()['attachment']['url'] );

		// Reset.
		$request->set_param( 'ops', '' );
		rest_do_request( $request );
		$this->assertSame( '', Attachments::get_ops( $id ) );
	}

	public function test_image_editor_is_not_offered_for_svg() {
		// SVG uploads are refused by default, so mark an existing file as SVG.
		$id                = $this->make_linked_image();
		$info              = Attachments::get_file_info( $id );
		$info['mime_type'] = 'image/svg+xml';
		update_post_meta( $id, Attachments::META_FILE_INFO, $info );
		$fields = ( new \Uploadcare\WP\Admin\Media_Library() )->fields( array(), get_post( $id ) );
		$html   = isset( $fields['uploadcare_info'] ) ? $fields['uploadcare_info']['html'] : '';
		$this->assertStringNotContainsString( 'uploadcare-edit-image', $html );
		$this->assertFalse( wp_prepare_attachment_for_js( $id )['uploadcare']['editable'] );
	}
}
