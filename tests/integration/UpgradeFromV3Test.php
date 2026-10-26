<?php
/**
 * Upgrading a real v3 site: blocks, CDN host, image sizes, crops and local copies.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Legacy_Migration;
use Uploadcare\WP\Settings;

class UpgradeFromV3Test extends Test_Case {

	/** v3's Uploadcare Image block, exactly as v3 serialised it. */
	private function v3_block( $id, $uuid, $mods, $host = 'https://ucarecdn.com' ) {
		return '<!-- wp:uploadcare/image {"mediaID":' . $id . ',"mediaUid":"' . $uuid . '","cdnUrlModifiers":"' . $mods . '"} -->' .
			'<figure class="wp-block-uploadcare-image"><img id="' . $id . '" src="' . $host . '/' . $uuid . '/' . $mods . '" class="uploadcare-image" alt=""/></figure>' .
			'<!-- /wp:uploadcare/image -->';
	}

	// 1. v3 Uploadcare Image blocks.

	public function test_v3_block_renders_and_applies_the_attachment_crop_once() {
		$id   = $this->make_linked_image();
		$uuid = Attachments::get_uuid( $id );
		update_post_meta( $id, Attachments::META_OPS, 'crop/400x300/center' );
		$out = do_blocks( $this->v3_block( $id, $uuid, '-/crop/400x300/center/-/preview/' ) );
		$this->assertStringContainsString( '<img', $out, 'v3 block must not render empty' );
		$this->assertStringContainsString( $uuid, $out );
		preg_match( '/ src="([^"]+)"/', $out, $m );
		$this->assertSame( 1, substr_count( $m[1], 'crop/400x300/center' ), 'src has the crop exactly once' );
		$this->assertDoesNotMatchRegularExpression( '#crop/400x300/center/-/crop/400x300/center#', $out, 'crop not applied twice' );
	}

	public function test_v3_block_with_its_own_crop_renders_that_crop() {
		$id   = $this->make_linked_image();
		$uuid = Attachments::get_uuid( $id );
		$out  = do_blocks( $this->v3_block( $id, $uuid, '-/crop/200x200/10,10/-/preview/' ) );
		$this->assertStringContainsString( '/' . $uuid . '/-/crop/200x200/10,10/', $out );
	}

	public function test_v3_block_without_a_library_attachment_uses_the_file_id() {
		$uuid = wp_generate_uuid4();
		$out  = do_blocks( $this->v3_block( 999999, $uuid, '' ) );
		$this->assertStringContainsString( 'ucarecdn.com/' . $uuid . '/', $out );
	}

	public function test_block_accepts_v3_attributes() {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( 'uploadcare/image' );
		foreach ( array( 'mediaID', 'mediaUid', 'cdnUrlModifiers' ) as $attr ) {
			$this->assertArrayHasKey( $attr, $type->attributes );
		}
	}

	// 2. CDN host: never break older projects.

	private function migrate_v3_options( $cdn_base ) {
		Settings::update( array( 'public_key' => '', 'secret_key' => '', 'cdn_base' => '', 'cdn_host_detected' => '' ) );
		update_option( 'uploadcare_public', 'oldpub' );
		update_option( 'uploadcare_secret', 'oldsecret' );
		update_option( 'uploadcare_cdn_base', $cdn_base );
		delete_option( Legacy_Migration::DONE_OPTION );
		Legacy_Migration::maybe_migrate_from_v3();
	}

	public function test_v3_upgrade_keeps_ucarecdn_com() {
		$this->migrate_v3_options( 'ucarecdn.com' );
		$this->assertSame( 'https://ucarecdn.com', Settings::cdn_base() );
	}

	public function test_v3_upgrade_keeps_a_custom_cdn_domain() {
		$this->migrate_v3_options( 'cdn.example.com' );
		$this->assertSame( 'https://cdn.example.com', Settings::cdn_base() );
	}

	public function test_v3_upgrade_never_runs_auto_detection() {
		$this->migrate_v3_options( 'ucarecdn.com' );
		Settings::ensure_cdn_host();
		$this->assertCount( 0, $this->calls( '#api\.uploadcare\.com/files/#' ) );
		$this->assertSame( 'https://ucarecdn.com', Settings::cdn_base() );
	}

	private function fake_project_file( $uuid, $subdomain_status ) {
		$this->route( '#^GET https://api\.uploadcare\.com/files/#', self::json( array( 'results' => array( array( 'uuid' => $uuid, 'original_file_url' => "https://ucarecdn.com/$uuid/x.jpg" ) ) ) ) );
		$this->route( '#^HEAD https://[a-z0-9]{10}\.ucarecd\.net/#', self::json( '', $subdomain_status ) );
	}

	public function test_detection_keeps_older_projects_on_ucarecdn_when_subdomain_404s() {
		Settings::update( array( 'cdn_base' => '', 'cdn_host_detected' => '' ) );
		$this->fake_project_file( wp_generate_uuid4(), 404 );
		Settings::ensure_cdn_host();
		$this->assertSame( 'https://ucarecdn.com', Settings::get( 'cdn_host_detected' ) );
	}

	public function test_detection_uses_the_subdomain_only_when_a_file_loads_from_it() {
		Settings::update( array( 'cdn_base' => '', 'cdn_host_detected' => '' ) );
		$this->fake_project_file( wp_generate_uuid4(), 200 );
		Settings::ensure_cdn_host();
		$this->assertMatchesRegularExpression( '#^https://[a-z0-9]{10}\.ucarecd\.net$#', Settings::get( 'cdn_host_detected' ) );
	}

	public function test_unverified_fresh_install_uses_the_project_subdomain_and_retries_later() {
		// Not a 3.x site (those get their host pinned by the migration), and detection fails.
		Settings::update( array( 'cdn_base' => '', 'cdn_host_detected' => '' ) );
		$this->route( '#api\.uploadcare\.com/files/#', self::json( array( 'detail' => 'down' ), 500 ) );
		Settings::ensure_cdn_host();
		$this->assertSame( '', Settings::get( 'cdn_host_detected' ), 'nothing stored on failure' );
		$this->assertSame( \Uploadcare\WP\CDN_URL::default_base_for_key( 'testpublickey' ), Settings::cdn_base() );
		$this->assertNotFalse( get_transient( 'uploadcare_cdn_detect_wait' ) );
	}

	// 3. Image block sizes.

	public function test_image_block_serves_the_chosen_size_not_full() {
		$id   = $this->make_linked_image();
		$uuid = Attachments::get_uuid( $id );
		$html = '<!-- wp:image {"id":' . $id . ',"sizeSlug":"medium"} --><figure class="wp-block-image size-medium"><img src="https://ucarecdn.com/' . $uuid . '/-/preview/300x300/" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		$out  = do_blocks( $html );
		$this->assertStringContainsString( '/-/preview/300x188/', $out );
		$this->assertStringNotContainsString( 'preview/2560x2560', $out );
	}

	public function test_gallery_images_use_their_size() {
		$id   = $this->make_linked_image();
		$html = '<!-- wp:gallery --><figure class="wp-block-gallery has-nested-images"><!-- wp:image {"id":' . $id . ',"sizeSlug":"thumbnail"} --><figure class="wp-block-image size-thumbnail"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image --></figure><!-- /wp:gallery -->';
		$this->assertStringContainsString( '/-/scale_crop/150x150/', do_blocks( $html ) );
	}

	// 4. Crops from v3's editor before the background migration runs.

	public function test_v3_crop_is_served_before_migration() {
		$uuid = wp_generate_uuid4();
		$id   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $id, '_wp_attached_file', "https://ucarecdn.com/$uuid/old.jpg" );
		update_post_meta( $id, '_wp_attachment_metadata', array( 'width' => 1600, 'height' => 1000 ) );
		update_post_meta( $id, 'uploadcare_uuid', $uuid );
		update_post_meta( $id, 'uploadcare_url_modifiers', '-/crop/800x800/center/-/preview/' );
		update_option( Legacy_Migration::DONE_OPTION, 'running' );

		$this->assertStringContainsString( '/' . $uuid . '/-/crop/800x800/center/', wp_get_attachment_url( $id ) );
	}

	// 5. Files moved by v3's "transfer to Uploadcare" still have a local copy.

	public function test_transferred_file_keeps_its_local_copy() {
		$id       = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$relative = get_post_meta( $id, '_wp_attached_file', true );
		$uuid     = wp_generate_uuid4();
		// What v3's transfer left behind: CDN URL as the attached file, original still on disk.
		update_post_meta( $id, '_wp_attached_file', "https://ucarecdn.com/$uuid/canola.jpg" );
		update_post_meta( $id, 'uploadcare_uuid', $uuid );

		Legacy_Migration::migrate_attachment( $id, $uuid );

		$this->assertSame( $relative, get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertSame( '1', get_post_meta( $id, Attachments::META_LOCAL, true ) );
	}

	public function test_widget_upload_without_local_file_stays_cloud_only() {
		$uuid = wp_generate_uuid4();
		$id   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/png', 'guid' => "https://ucarecdn.com/$uuid/" ) );
		update_post_meta( $id, '_wp_attached_file', "https://ucarecdn.com/$uuid/chart.png" );
		update_post_meta( $id, '_wp_attachment_metadata', array( 'width' => 10, 'height' => 10 ) );
		update_post_meta( $id, 'uploadcare_uuid', $uuid );

		Legacy_Migration::migrate_attachment( $id, $uuid );

		$this->assertSame( "uploadcare/$uuid/chart.png", get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertSame( '0', get_post_meta( $id, Attachments::META_LOCAL, true ) );
	}
}
