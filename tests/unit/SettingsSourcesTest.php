<?php
/**
 * Upload source sanitizing.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Brain\Monkey\Functions;
use Uploadcare\WP\Settings;

class SettingsSourcesTest extends Unit_Test_Case {

	protected function set_up() {
		parent::set_up();
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
	}

	public function test_removed_sources_are_dropped() {
		$this->assertSame(
			array( 'local', 'gdrive', 'facebook' ),
			Settings::sanitize_sources( array( 'local', 'instagram', 'gdrive', 'flickr', 'vk', 'evernote', 'huddle', 'nft', 'facebook' ) )
		);
	}

	public function test_supported_sources_are_kept_in_order_without_duplicates() {
		$all = array( 'local', 'url', 'camera', 'dropbox', 'dropboxchooser', 'gdrive', 'gphotos', 'box', 'onedrive', 'facebook' );
		$this->assertSame( $all, Settings::sanitize_sources( array_merge( $all, array( 'URL', 'box' ) ) ) );
	}

	public function test_never_returns_an_empty_list() {
		$this->assertSame( array( 'local' ), Settings::sanitize_sources( array( 'instagram', 'flickr' ) ) );
		$this->assertSame( array( 'local' ), Settings::sanitize_sources( array() ) );
	}
}
