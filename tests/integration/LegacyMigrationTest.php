<?php
/**
 * Upgrading from the v3 plugin.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Legacy_Migration;

class LegacyMigrationTest extends Test_Case {

	public function test_v3_attachment_is_migrated() {
		$uuid = wp_generate_uuid4();
		$id   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $id, '_wp_attached_file', 'https://ucarecdn.com/' . $uuid . '/old.jpg' );
		update_post_meta( $id, 'uploadcare_uuid', $uuid );
		update_post_meta( $id, 'uploadcare_url_modifiers', '-/crop/800x800/center/-/preview/' );
		update_post_meta( $id, '_wp_attachment_metadata', array( 'width' => 1600, 'height' => 1000 ) );

		Legacy_Migration::migrate_attachment( $id, $uuid );

		$this->assertSame( $uuid, Attachments::get_uuid( $id ) );
		$this->assertSame( 'crop/800x800/center', Attachments::get_ops( $id ), 'bare v3 preview op is dropped' );
		$this->assertSame( 'uploadcare/' . $uuid . '/old.jpg', get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertStringContainsString( '/-/crop/800x800/center/', wp_get_attachment_url( $id ) );
	}

	public function test_v3_options_are_migrated() {
		\Uploadcare\WP\Settings::update( array( 'public_key' => '', 'secret_key' => '' ) );
		update_option( 'uploadcare_public', 'oldpub' );
		update_option( 'uploadcare_secret', 'oldsecret' );
		update_option( 'uploadcare_source_tabs', array( 'file', 'gdrive', 'url' ) );
		delete_option( Legacy_Migration::DONE_OPTION );

		Legacy_Migration::maybe_migrate_from_v3();

		$this->assertSame( 'oldpub', \Uploadcare\WP\Settings::get( 'public_key' ) );
		$this->assertSame( 'oldsecret', \Uploadcare\WP\Settings::get( 'secret_key' ) );
		$this->assertSame( array( 'local', 'gdrive', 'url' ), \Uploadcare\WP\Settings::get( 'uploader_sources' ) );
	}

	public function test_v3_tabs_for_removed_sources_end_up_valid_and_never_empty() {
		$run = static function ( array $tabs ) {
			\Uploadcare\WP\Settings::update( array( 'public_key' => '', 'secret_key' => '', 'uploader_sources' => \Uploadcare\WP\Settings::defaults()['uploader_sources'] ) );
			update_option( 'uploadcare_public', 'oldpub' );
			update_option( 'uploadcare_source_tabs', $tabs );
			delete_option( Legacy_Migration::DONE_OPTION );
			Legacy_Migration::maybe_migrate_from_v3();
			return \Uploadcare\WP\Settings::get( 'uploader_sources' );
		};
		$this->assertSame( array( 'local', 'dropbox', 'facebook' ), $run( array( 'file', 'instagram', 'dropbox', 'flickr', 'vk', 'evernote', 'huddle', 'facebook' ) ) );

		// Only removed tabs: nothing maps, so the v4 defaults stay.
		$sources = $run( array( 'instagram', 'flickr' ) );
		$this->assertNotEmpty( $sources );
		$this->assertSame( array(), array_diff( $sources, \Uploadcare\WP\Settings::UPLOAD_SOURCES ) );
	}
}
