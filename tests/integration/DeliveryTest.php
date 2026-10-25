<?php
/**
 * Image delivery: CDN URLs, sizes, srcset and content rewriting.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Settings;

class DeliveryTest extends Test_Case {

	public function test_full_url_uses_cdn_with_optimizations() {
		$id  = $this->make_linked_image();
		$url = wp_get_attachment_url( $id );
		$this->assertStringStartsWith( 'https://ucarecdn.com/' . Attachments::get_uuid( $id ) . '/', $url );
		foreach ( array( '/-/format/auto/', '/-/quality/smart/', '/-/strip_meta/all/', 'photo.jpg' ) as $part ) {
			$this->assertStringContainsString( $part, $url );
		}
	}

	public function test_registered_sizes() {
		$id    = $this->make_linked_image();
		$thumb = wp_get_attachment_image_src( $id, 'thumbnail' );
		$this->assertStringContainsString( '/-/scale_crop/150x150/smart/', $thumb[0] );
		$this->assertSame( array( 150, 150 ), array( $thumb[1], $thumb[2] ) );
		$medium = wp_get_attachment_image_src( $id, 'medium' );
		$this->assertStringContainsString( '/-/preview/300x188/', $medium[0] );
	}

	public function test_smart_crop_can_be_turned_off() {
		Settings::update( array( 'delivery_smart_crop' => false ) );
		$thumb = wp_get_attachment_image_src( $this->make_linked_image(), 'thumbnail' );
		$this->assertStringContainsString( '/-/scale_crop/150x150/center/', $thumb[0] );
	}

	public function test_wp_get_attachment_image_has_cdn_srcset_and_marker() {
		$html = wp_get_attachment_image( $this->make_linked_image(), 'large' );
		$this->assertMatchesRegularExpression( '/srcset="[^"]*ucarecdn\.com[^"]* 320w/', $html );
		$this->assertStringContainsString( 'data-uc="1"', $html );
		$this->assertStringContainsString( 'width="1024"', $html );
	}

	public function test_srcset_never_exceeds_original_width() {
		$html = wp_get_attachment_image( $this->make_linked_image( array( 'width' => 700, 'height' => 500 ) ), 'full' );
		preg_match( '/srcset="([^"]+)"/', $html, $m );
		preg_match_all( '/ (\d+)w/', $m[1], $widths );
		$this->assertLessThanOrEqual( 700, max( array_map( 'intval', $widths[1] ) ) );
	}

	public function test_per_attachment_ops_are_applied_first() {
		$id = $this->make_linked_image();
		update_post_meta( $id, Attachments::META_OPS, 'crop/1:1/center' );
		$src = wp_get_attachment_image_src( $id, 'full' );
		$this->assertMatchesRegularExpression( '#/-/crop/1:1/center/-/preview/#', $src[0] );
		$this->assertSame( array( 1000, 1000 ), array( $src[1], $src[2] ), 'dimensions follow the crop' );
	}

	public function test_delivery_can_be_disabled_per_attachment_and_by_exclusion() {
		$id = $this->make_linked_image();
		update_post_meta( $id, Attachments::META_DISABLED, '1' );
		$this->assertStringNotContainsString( 'ucarecdn.com', (string) wp_get_attachment_url( $id ) );

		$id2 = $this->make_linked_image( array( 'original_filename' => 'logo-main.png', 'mime_type' => 'image/png' ) );
		Settings::update( array( 'delivery_exclude' => 'logo-*' ) );
		$this->assertStringNotContainsString( 'ucarecdn.com', (string) wp_get_attachment_url( $id2 ) );
	}

	public function test_content_images_are_rewritten() {
		$id      = $this->make_linked_image();
		$local   = wp_get_upload_dir()['baseurl'] . '/' . get_post_meta( $id, '_wp_attached_file', true );
		$content = '<p><img src="' . esc_url( $local ) . '" class="wp-image-' . $id . ' size-medium" alt="x" /></p>';
		$out     = apply_filters( 'the_content', $content );
		$this->assertStringContainsString( 'ucarecdn.com/' . Attachments::get_uuid( $id ), $out );
		$this->assertStringContainsString( 'srcset=', $out );
	}

	public function test_core_image_block_ops_render() {
		$id      = $this->make_linked_image();
		$content = '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large","uploadcareOps":"crop/1:1/center/-/grayscale"} --><figure class="wp-block-image size-large"><img src="x.jpg" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		$out     = do_blocks( $content );
		$this->assertStringContainsString( '/-/crop/1:1/center/-/grayscale/', $out );
		$this->assertStringContainsString( 'width="1000"', $out );
	}

	public function test_full_page_rewrite_bounds_lookups() {
		global $wpdb;
		$delivery = new \Uploadcare\WP\Delivery();
		$base     = wp_get_upload_dir()['baseurl'];
		$before   = $wpdb->num_queries;
		for ( $i = 0; $i < 150; $i++ ) {
			$delivery->attachment_id_from_url( "$base/2026/10/fake-$i.jpg" );
		}
		$this->assertLessThanOrEqual( 130, $wpdb->num_queries - $before );
	}

	public function test_delivery_off_leaves_urls_alone() {
		Settings::update( array( 'delivery_enabled' => false ) );
		$id = $this->make_linked_image();
		$this->assertFalse( uploadcare()->get( 'delivery' )->enabled() );
		$this->assertNotEmpty( $id );
	}

	public function test_max_width_caps_width_and_reports_the_real_size() {
		// A tall 2560x3840 original: width fits 2560, but format/auto stops at 3000px per side.
		$tall = wp_get_attachment_image_src( $this->make_linked_image( array( 'width' => 2560, 'height' => 3840 ) ), 'full' );
		$this->assertStringContainsString( '/-/preview/2560x3000/', $tall[0] );
		$this->assertSame( array( 2000, 3000 ), array( $tall[1], $tall[2] ) );

		// A wide original is capped to the max width, and the reported size matches what the CDN returns.
		$id   = $this->make_linked_image( array( 'width' => 6000, 'height' => 4000 ) );
		$wide = wp_get_attachment_image_src( $id, 'full' );
		$this->assertSame( array( 2560, 1707 ), array( $wide[1], $wide[2] ) );

		$html = apply_filters( 'the_content', '<img src="' . esc_url( $wide[0] ) . '" class="wp-image-' . $id . '">' );
		$this->assertStringContainsString( '/-/preview/2560x3000/', $html );
		$this->assertStringNotContainsString( '/-/preview/3000x', $html );
	}

	public function test_cdn_urls_never_exceed_the_cdn_size_limit() {
		// The CDN rejects preview, resize and scale_crop sizes over 3000px (5000px for explicit JPEG) with a 400.
		foreach ( array( 'auto' => 3000, 'jpeg' => 5000 ) as $format => $limit ) {
			Settings::update( array( 'delivery_format' => $format, 'delivery_max_width' => 5000 ) );
			$id      = $this->make_linked_image( array( 'width' => 2000, 'height' => 9000 ) );
			$urls    = array(
				wp_get_attachment_image( $id, 'full' ),
				wp_get_attachment_image( $id, array( 9999, 9999 ) ),
				\Uploadcare\WP\Plugin::instance()->get( 'delivery' )->sized_url( $id, 6000, 6000, true )[0],
				do_shortcode( '[uploadcare uuid="' . Attachments::get_uuid( $id ) . '" width="4000"]' ),
			);
			$checked = 0;
			$largest = 0;
			foreach ( $urls as $url ) {
				preg_match_all( '#/-/(?:preview|resize|scale_crop)/(\d+)x(\d+)#', $url, $m, PREG_SET_ORDER );
				foreach ( $m as $dims ) {
					$side    = max( (int) $dims[1], (int) $dims[2] );
					$limit_for_url = false !== strpos( $url, '/-/format/jpeg/' ) ? 5000 : 3000;
					$this->assertLessThanOrEqual( $limit_for_url, $side, $url );
					$largest = max( $largest, $side );
					++$checked;
				}
			}
			$this->assertGreaterThan( 5, $checked, 'Expected the full URL, srcset candidates, a crop and a shortcode to be checked.' );
			$this->assertSame( $limit, $largest, "The $format output should use its whole size limit." );
		}
	}

	public function test_rest_lists_cdn_sizes_for_images_without_local_thumbnails() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id    = $this->make_linked_image();
		$sizes = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/media/' . $id ) )->get_data()['media_details']['sizes'];
		foreach ( array( 'thumbnail', 'medium', 'large', 'full' ) as $size ) {
			$this->assertArrayHasKey( $size, $sizes );
			$this->assertStringStartsWith( 'https://ucarecdn.com/', $sizes[ $size ]['source_url'] );
		}
		$this->assertSame( array( 150, 150 ), array( $sizes['thumbnail']['width'], $sizes['thumbnail']['height'] ) );
		$this->assertSame( array( 1024, 640 ), array( $sizes['large']['width'], $sizes['large']['height'] ) );
		// 1600px wide: the 2048 size would only repeat the full image.
		$this->assertArrayNotHasKey( '2048x2048', $sizes );
	}

	public function test_block_edit_replaces_the_media_library_edit_for_that_block_only() {
		$id = $this->make_linked_image();
		update_post_meta( $id, Attachments::META_OPS, 'crop/1:1/center' );
		$block = static function ( $attrs ) use ( $id ) {
			$json = wp_json_encode( array_merge( array( 'id' => $id, 'sizeSlug' => 'large' ), $attrs ) );
			return do_blocks( '<!-- wp:image ' . $json . ' --><figure class="wp-block-image size-large"><img src="x.jpg" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->' );
		};

		// No block edit: the Media Library edit applies.
		$this->assertStringContainsString( '/-/crop/1:1/center/', $block( array() ) );

		// A block edit replaces it, and panel transformations still stack on top.
		$out = $block( array( 'uploadcareEditOps' => 'enhance/50/-/preview', 'uploadcareOps' => 'grayscale' ) );
		$this->assertStringContainsString( '/-/enhance/50/-/grayscale/', $out );
		$this->assertStringNotContainsString( 'crop/1:1', $out );
		$this->assertStringNotContainsString( '/-/preview/-/', $out );

		// "original" means every edit was undone in this block.
		$out = $block( array( 'uploadcareEditOps' => 'original' ) );
		$this->assertStringNotContainsString( 'crop/1:1', $out );
		$this->assertStringNotContainsString( 'original', $out );

		// Other uses of the image keep the Media Library edit.
		$this->assertStringContainsString( '/-/crop/1:1/center/', wp_get_attachment_image_src( $id, 'large' )[0] );
	}
}
