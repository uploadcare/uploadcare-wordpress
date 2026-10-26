<?php
/**
 * CDN host fallback before verification.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Brain\Monkey\Functions;
use Uploadcare\WP\CDN_URL;
use Uploadcare\WP\Settings;

class SettingsCdnBaseTest extends Unit_Test_Case {

	/**
	 * @param array $stored Stored settings.
	 * @return string
	 */
	private function cdn_base_with( array $stored ) {
		Functions\when( 'get_option' )->justReturn( $stored );
		$cache = new \ReflectionProperty( Settings::class, 'cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, null );
		return Settings::cdn_base();
	}

	public function test_fresh_install_uses_the_project_subdomain_before_verification() {
		$base = $this->cdn_base_with( array( 'public_key' => 'demopublickey' ) );
		$this->assertSame( CDN_URL::default_base_for_key( 'demopublickey' ), $base );
		$this->assertMatchesRegularExpression( '#^https://[a-z0-9]{10}\.ucarecd\.net$#', $base );
	}

	public function test_migrated_site_keeps_ucarecdn_until_verified() {
		// Legacy_Migration pins the host a 3.x site used.
		$this->assertSame( 'https://ucarecdn.com', $this->cdn_base_with( array( 'public_key' => 'demopublickey', 'cdn_host_detected' => 'https://ucarecdn.com' ) ) );
	}

	public function test_custom_domain_wins_and_no_key_falls_back_to_ucarecdn() {
		$this->assertSame( 'https://media.example.com', $this->cdn_base_with( array( 'public_key' => 'demopublickey', 'cdn_base' => 'https://media.example.com' ) ) );
		$this->assertSame( CDN_URL::DEFAULT_HOST, $this->cdn_base_with( array() ) );
	}
}
