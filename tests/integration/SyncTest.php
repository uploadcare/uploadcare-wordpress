<?php
/**
 * Background sync queue and pushing existing files.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Sync;

class SyncTest extends Test_Case {

	private function local_attachment() {
		$file = DIR_TESTDATA . '/images/canola.jpg';
		return self::factory()->attachment->create_upload_object( $file );
	}

	public function test_queue_counts_and_clear() {
		$id = $this->local_attachment();
		$this->assertSame( 1, Sync::queue( array( $id ), 'bulk' ) );
		$this->assertSame( 1, Sync::queue_counts()['pending'] );
		$this->assertSame( 'pending', get_post_meta( $id, Attachments::META_STATUS, true ) );
		Sync::clear_pending();
		$this->assertSame( 0, Sync::queue_counts()['pending'] );
	}

	public function test_push_uploads_and_links() {
		$uuid = wp_generate_uuid4();
		$this->route( '#^POST https://upload\.uploadcare\.com/base/#', self::json( array( 'file' => $uuid ) ) );
		$this->route(
			'#^GET https://api\.uploadcare\.com/files/' . $uuid . '/#',
			self::json(
				array(
					'uuid'              => $uuid,
					'original_filename' => 'canola.jpg',
					'size'              => 1000,
					'mime_type'         => 'image/jpeg',
					'is_image'          => true,
					'content_info'      => array( 'image' => array( 'width' => 640, 'height' => 480, 'format' => 'JPEG' ) ),
				)
			)
		);
		$id = $this->local_attachment();
		$this->assertTrue( Sync::push( $id ) );
		$this->assertSame( $uuid, Attachments::get_uuid( $id ) );
		$this->assertSame( 'synced', get_post_meta( $id, Attachments::META_STATUS, true ) );
		$upload = $this->calls( '#upload\.uploadcare\.com/base/#' )[0];
		$this->assertStringContainsString( 'name="UPLOADCARE_PUB_KEY"', $upload['args']['body'] );
		$this->assertStringContainsString( 'name="metadata[wp_attachment_id]"', $upload['args']['body'] );
	}

	public function test_failures_retry_then_fail_and_surface_the_error() {
		$this->route( '#upload\.uploadcare\.com/base/#', self::json( array( 'error' => 'File size exceeds project limit.' ), 400 ) );
		$id = $this->local_attachment();
		Sync::queue( array( $id ), 'bulk' );
		for ( $i = 0; $i < Sync::MAX_ATTEMPTS; $i++ ) {
			delete_transient( Sync::LOCK );
			Sync::process_batch( 5, 20 );
		}
		$this->assertSame( 1, Sync::queue_counts()['failed'] );
		$this->assertSame( 'error', get_post_meta( $id, Attachments::META_STATUS, true ) );
		$this->assertStringContainsString( 'exceeds project limit', get_post_meta( $id, Attachments::META_ERROR, true ) );
		$this->assertSame( 1, Sync::retry_failed() );
	}
}
