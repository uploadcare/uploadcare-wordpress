<?php
/**
 * Builds a realistic v3.1.0 site through v3's own code (run with v3 active):
 *   A: added the way v3's upload widget does it, with a crop from v3's image editor
 *   B: an existing local image moved with v3's "transfer to Uploadcare"
 *   C: a local image v3 never touched
 * plus a post with v3's Uploadcare Image block and a post with core Image blocks, a gallery
 * and a featured image, using the URLs v3 generated.
 *
 * @package Uploadcare
 */

// phpcs:ignoreFile -- dev fixture.
update_option( 'uploadcare_public', 'demopublickey' );
update_option( 'uploadcare_secret', 'demoprivatekey' );
update_option( 'uploadcare_cdn_base', 'ucarecdn.com' );
update_option( 'uploadcare_source_tabs', array( 'file', 'url', 'gdrive' ) );
update_option( 'uploadcare_adaptive_delivery', 0 );

wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

$make_local = function ( $name ) {
	$im = imagecreatetruecolor( 1200, 800 );
	for ( $y = 0; $y < 800; $y++ ) {
		imageline( $im, 0, $y, 1200, $y, imagecolorallocate( $im, (int) ( 200 - $y / 5 ), (int) ( 80 + $y / 8 ), (int) ( 60 + $y / 6 ) ) );
	}
	imagefilledellipse( $im, 600, 400, 300, 300, imagecolorallocate( $im, 255, 255, 255 ) );
	$tmp = wp_tempnam( $name );
	imagejpeg( $im, $tmp, 88 );
	return media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0 );
};
$B = $make_local( 'v3-transfer.jpg' );
$C = $make_local( 'v3-local-only.jpg' );

$admin = new UcAdmin( 'uploadcare', '3.1.0' );
$api   = ( function () {
	return $this->api;
} )->call( $admin );

// A: v3's upload-widget handler path (uploadcare_handle) with an editor crop.
$uuid = null;
foreach ( $api->file()->listFiles( 30 )->getResults() as $f ) {
	if ( $f->isImage() && $f->getSize() < 500000 ) {
		$uuid = $f->getUuid();
		break;
	}
}
$A = $admin->attach( $api->file()->fileInfo( $uuid ), null, array( 'uploadcare_url_modifiers' => '-/crop/400x300/center/-/preview/' ) );

// B: v3's "transfer to Uploadcare".
( function ( $id ) {
	return $this->transferPostUp( $id );
} )->call( $admin, $B );

// Posts, using the URLs v3 generates.
$uuid_a = get_post_meta( $A, 'uploadcare_uuid', true );
$mods_a = get_post_meta( $A, 'uploadcare_url_modifiers', true );
$block  = "<!-- wp:uploadcare/image {\"mediaID\":$A,\"mediaUid\":\"$uuid_a\",\"cdnUrlModifiers\":\"$mods_a\"} -->\n<figure class=\"wp-block-uploadcare-image\"><img id=\"$A\" src=\"https://ucarecdn.com/$uuid_a/$mods_a\" class=\"uploadcare-image\" alt=\"\"/></figure>\n<!-- /wp:uploadcare/image -->";
$p1     = wp_insert_post( array( 'post_title' => 'v3 Uploadcare block', 'post_name' => 'v3-block', 'post_status' => 'publish', 'post_content' => $block ) );

$src  = function ( $id, $size ) {
	return wp_get_attachment_image_src( $id, $size )[0];
};
$core = '';
foreach ( array( array( $A, 'large' ), array( $B, 'medium' ), array( $C, 'large' ) ) as list( $id, $size ) ) {
	$core .= "<!-- wp:image {\"id\":$id,\"sizeSlug\":\"$size\"} -->\n<figure class=\"wp-block-image size-$size\"><img src=\"" . $src( $id, $size ) . "\" alt=\"\" class=\"wp-image-$id\"/></figure>\n<!-- /wp:image -->\n\n";
}
$core .= "<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery has-nested-images columns-default is-cropped\">";
foreach ( array( $A, $B, $C ) as $id ) {
	$core .= "<!-- wp:image {\"id\":$id,\"sizeSlug\":\"large\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"" . $src( $id, 'large' ) . "\" alt=\"\" class=\"wp-image-$id\"/></figure>\n<!-- /wp:image -->";
}
$core .= "</figure>\n<!-- /wp:gallery -->";
$p2 = wp_insert_post( array( 'post_title' => 'v3 core images', 'post_name' => 'v3-core', 'post_status' => 'publish', 'post_content' => $core ) );
set_post_thumbnail( $p2, $B );

update_option( 'uc_test_ids', array( 'A' => $A, 'B' => $B, 'C' => $C ) );
echo "Created v3 media A=$A B=$B C=$C and posts $p1 $p2\n";
