<?php
/**
 * Sync never touches WordPress's temporary upload attachments or deleted attachments,
 * and the dashboard counts only real attachments.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Settings;
use Uploadcare\WP\Sync;

class SyncIntegrityTest extends Test_Case {

	/** Status rows for a post ID, read straight from the database. */
	private function status_rows( $id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $id, '\_uploadcare\_%' ) );
	}

	private function queued( $id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}uploadcare_queue WHERE attachment_id = %d", $id ) );
	}

	/** What WordPress's File_Upload_Upgrader creates for an uploaded plugin or theme zip. */
	private function upgrader_attachment() {
		$file = wp_tempnam( 'uploadcare.zip' );
		file_put_contents( $file, 'PK' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return wp_insert_attachment(
			array(
				'post_title'     => 'uploadcare.zip',
				'post_mime_type' => 'application/zip',
				'guid'           => 'http://example.org/wp-content/uploads/uploadcare.zip',
				'context'        => 'upgrader',
				'post_status'    => 'private',
			),
			$file
		);
	}

	public function test_temporary_plugin_zip_is_never_queued_or_uploaded() {
		Settings::update( array( 'sync_auto_new_uploads' => true ) );
		$id = $this->upgrader_attachment();
		$this->assertTrue( Attachments::is_temporary( $id ) );
		$this->assertSame( 0, $this->queued( $id ), 'auto-sync skips it' );
		$this->assertSame( '', get_post_meta( $id, Attachments::META_STATUS, true ) );

		// Even if something queues it, push() won't upload it.
		$this->assertTrue( Sync::push( $id ) );
		$this->assertCount( 0, $this->calls( '#upload\.uploadcare\.com#' ) );
		$this->assertSame( '', Attachments::get_uuid( $id ) );

		// Normal uploads are still auto-synced.
		$normal = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->assertSame( 1, $this->queued( $normal ) );
	}

	public function test_attachment_deleted_during_upload_leaves_no_rows_and_no_remote_copy() {
		$id   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$uuid = wp_generate_uuid4();
		// While the file uploads, another request deletes the attachment (as the plugin installer does).
		$this->route(
			'#^POST https://upload\.uploadcare\.com/base/#',
			function () use ( $id, $uuid ) {
				wp_delete_attachment( $id, true );
				return self::json( array( 'file' => $uuid ) );
			}
		);
		$this->route( '#^GET https://api\.uploadcare\.com/files/' . $uuid . '/#', self::json( array( 'uuid' => $uuid, 'original_filename' => 'canola.jpg', 'is_image' => true, 'mime_type' => 'image/jpeg', 'size' => 1 ) ) );
		$this->route( '#^DELETE https://api\.uploadcare\.com/files/' . $uuid . '/#', self::json( array( 'uuid' => $uuid ) ) );

		$this->assertTrue( Sync::push( $id ) );
		$this->assertSame( 0, $this->status_rows( $id ), 'nothing is written for a deleted attachment' );
		$this->assertCount( 1, $this->calls( '#^DELETE https://api\.uploadcare\.com/files/' . $uuid . '/#' ), 'the unused uploaded copy is removed' );

		// The other writers are guarded too.
		Attachments::mark_error( $id, 'late error' );
		$this->assertFalse( Attachments::link( $id, array( 'uuid' => $uuid ) ) );
		Sync::queue( array( $id ) );
		$this->assertSame( 0, $this->status_rows( $id ) );
	}

	public function test_counts_include_only_real_attachments() {
		global $wpdb;
		$a = $this->make_linked_image();
		$b = $this->make_linked_image();
		// Leftovers: a deleted attachment's status row, and a temporary upload marked synced.
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => 999999, 'meta_key' => Attachments::META_STATUS, 'meta_value' => 'synced' ) );
		$zip = $this->upgrader_attachment();
		update_post_meta( $zip, Attachments::META_STATUS, 'synced' );

		$counts = Attachments::counts();
		$this->assertSame( 2, $counts['total'] );
		$this->assertSame( 2, $counts['synced'] );
		$this->assertLessThanOrEqual( $counts['total'], $counts['synced'] );
		$this->assertSame( array( $a, $b ), array_values( array_intersect( Attachments::synced_ids(), array( $a, $b, 999999 ) ) ) );
		$this->assertNotContains( 999999, Attachments::synced_ids() );
	}

	public function test_orphaned_rows_are_cleaned_up_once() {
		global $wpdb;
		$keep = $this->make_linked_image();
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => 999998, 'meta_key' => Attachments::META_STATUS, 'meta_value' => 'synced' ) );
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => 999998, 'meta_key' => Attachments::META_UUID, 'meta_value' => wp_generate_uuid4() ) );
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => 999998, 'meta_key' => 'other_plugin_key', 'meta_value' => 'x' ) );
		delete_option( Attachments::ORPHANS_CLEANED_OPTION );

		// Runs on load even when the installed version hasn't changed.
		update_option( 'uploadcare_version', UPLOADCARE_VERSION );
		uploadcare()->maybe_upgrade();
		$this->assertSame( 0, $this->status_rows( 999998 ) );
		$this->assertSame( 'x', $wpdb->get_var( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = 999998 AND meta_key = 'other_plugin_key'" ), 'other plugins\' rows are left alone' );
		$this->assertSame( 'synced', get_post_meta( $keep, Attachments::META_STATUS, true ) );
		$this->assertSame( '1', get_option( Attachments::ORPHANS_CLEANED_OPTION ) );
	}

	public function test_deleting_an_attachment_drops_its_queued_jobs() {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		Sync::queue( array( $id ) );
		$this->assertSame( 1, $this->queued( $id ) );
		wp_delete_attachment( $id, true );
		$this->assertSame( 0, $this->queued( $id ) );
	}
}
