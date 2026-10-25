<?php
/**
 * Security: only WordPress-allowed, non-executable file types become attachments or local files.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;

class FileTypeValidationTest extends Test_Case {

	/**
	 * @dataProvider provide_blocked_names
	 */
	public function test_blocked_names_are_rejected( $name ) {
		$result = Attachments::validate_file_type( $name );
		$this->assertWPError( $result );
		$this->assertSame( 'uploadcare_file_type', $result->get_error_code() );
	}

	public function provide_blocked_names() {
		return array(
			array( 'shell.php' ),
			array( 'SHELL.PHP' ),
			array( 'shell.php.jpg' ),
			array( 'x.phtml' ),
			array( 'x.phar' ),
			array( 'x.php7' ),
			array( '.htaccess' ),
			array( 'run.cgi' ),
			array( 'logo.svg' ),
			array( 'noextension' ),
		);
	}

	public function test_html_is_rejected_without_unfiltered_html() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertWPError( Attachments::validate_file_type( 'page.html' ) );
	}

	/**
	 * @dataProvider provide_allowed_names
	 */
	public function test_allowed_names_pass( $name, $type ) {
		$result = Attachments::validate_file_type( $name );
		$this->assertIsArray( $result );
		$this->assertSame( $type, $result['type'] );
	}

	public function provide_allowed_names() {
		return array(
			array( 'photo.jpg', 'image/jpeg' ),
			array( 'PHOTO.PNG', 'image/png' ),
			array( 'clip.mp4', 'video/mp4' ),
			array( 'doc.pdf', 'application/pdf' ),
		);
	}

	public function test_create_from_file_info_rejects_php_without_creating_anything() {
		$before = wp_count_posts( 'attachment' );
		$result = Attachments::create_from_file_info(
			array(
				'uuid'              => wp_generate_uuid4(),
				'original_filename' => 'uc-poc.php',
				'mime_type'         => 'text/x-php',
				'is_image'          => false,
				'size'              => 10,
				'width'             => 0,
				'height'            => 0,
				'format'            => '',
				'orientation'       => 0,
				'video'             => array(),
				'datetime_uploaded' => '',
				'metadata'          => array(),
			),
			array( 'download' => true )
		);
		$this->assertWPError( $result );
		$this->assertEquals( $before, wp_count_posts( 'attachment' ) );
		$this->assertEmpty( $this->calls( '#ucarecdn#' ), 'nothing is downloaded' );
	}

	public function test_post_mime_type_comes_from_wordpress_not_reported_type() {
		$id = $this->make_linked_image( array( 'original_filename' => 'photo.jpg', 'mime_type' => 'text/html' ) );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
	}

	public function test_download_to_uploads_refuses_executable_names() {
		$this->route( '#^GET https://ucarecdn\.com/#', self::json( '<?php echo 1;' ) );
		$result = Attachments::download_to_uploads( 'https://ucarecdn.com/' . wp_generate_uuid4() . '/', 'direct.php' );
		$this->assertWPError( $result );
		$this->assertSame( array(), glob( wp_upload_dir()['path'] . '/direct*.php' ) );
	}

	public function test_uploader_accept_list_excludes_executables() {
		$accept = \Uploadcare\WP\Uploader::allowed_accept();
		$this->assertStringContainsString( '.jpg', $accept );
		$this->assertStringNotContainsString( '.php', $accept );
	}
}
