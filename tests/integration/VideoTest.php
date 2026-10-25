<?php
/**
 * Adaptive video: stream probing, player markup and fallbacks.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Video;

class VideoTest extends Test_Case {

	private function make_video() {
		return $this->make_linked_image(
			array(
				'original_filename' => 'clip.mp4',
				'mime_type'         => 'video/mp4',
				'is_image'          => false,
				'width'             => 0,
				'height'            => 0,
				'video'             => array( 'width' => 1920, 'height' => 1080, 'duration' => 40000, 'format' => 'mp4' ),
			)
		);
	}

	public function test_probe_marks_ready_when_manifest_served() {
		$this->route( '#adaptive_video/#', self::json( "#EXTM3U\n#EXT-X-VERSION:4\n" ) );
		$id = $this->make_video();
		$this->assertSame( 'ready', uploadcare()->get( 'video' )->probe( $id ) );
		$this->assertSame( 'ready', Video::hls_status( $id ) );
	}

	public function test_probe_marks_unavailable_on_404() {
		$this->route( '#adaptive_video/#', self::json( 'nope', 404 ) );
		$id = $this->make_video();
		$this->assertSame( 'unavailable', uploadcare()->get( 'video' )->probe( $id ) );
		$this->assertSame( '', Video::player_markup( $id ) );
	}

	public function test_player_markup_when_ready() {
		$id = $this->make_video();
		update_post_meta( $id, Video::META_HLS, array( 'status' => 'ready', 'checked' => time() ) );
		$html = Video::player_markup( $id, array( 'autoplay' => true ) );
		$this->assertStringContainsString( '<uc-video', $html );
		$this->assertStringContainsString( 'uuid="' . Attachments::get_uuid( $id ) . '"', $html );
		$this->assertStringContainsString( 'cdn-cname="https://ucarecdn.com"', $html );
		$this->assertStringContainsString( 'show-logo="false"', $html );
		$this->assertStringContainsString( 'aspect-ratio:1920/1080', $html );
		$this->assertStringContainsString( 'autoplay="muted" muted', $html, 'autoplay is always muted' );
		$this->assertStringContainsString( 'data-fallback="https://ucarecdn.com/', $html );
		$this->assertTrue( wp_script_is( Video::HANDLE_PLAYER, 'enqueued' ) );
	}

	public function test_unknown_status_schedules_probe_and_falls_back() {
		$id = $this->make_video();
		$this->assertSame( '', Video::player_markup( $id ) );
		$this->assertNotFalse( wp_next_scheduled( Video::PROBE_HOOK, array( $id ) ) );
	}

	public function test_video_block_rendering_and_opt_out() {
		$id = $this->make_video();
		update_post_meta( $id, Video::META_HLS, array( 'status' => 'ready', 'checked' => time() ) );
		$block = '<!-- wp:video {"id":' . $id . '} --><figure class="wp-block-video"><video controls src="x.mp4"></video><figcaption>Cap</figcaption></figure><!-- /wp:video -->';
		$out   = do_blocks( $block );
		$this->assertStringContainsString( '<uc-video', $out );
		$this->assertStringContainsString( '<figcaption>Cap</figcaption>', $out );
		$this->assertStringNotContainsString( '<video controls src="x.mp4">', $out );

		$off = do_blocks( str_replace( '{"id":' . $id . '}', '{"id":' . $id . ',"uploadcareAdaptive":false}', $block ) );
		$this->assertStringNotContainsString( '<uc-video', $off );
	}

	public function test_images_are_not_streamable() {
		$this->assertFalse( Video::is_streamable( $this->make_linked_image() ) );
	}
}
