<?php
/**
 * When the first-run setup appears.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Settings;
use WP_REST_Request;

class OnboardingTest extends Test_Case {

	private function meta() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return rest_do_request( new WP_REST_Request( 'GET', '/uploadcare/v1/settings' ) )->get_data()['meta'];
	}

	public function test_shown_for_new_unconnected_installs() {
		Settings::update( array( 'public_key' => '', 'secret_key' => '', 'onboarding_completed' => false ) );
		$this->assertTrue( $this->meta()['onboarding'] );
	}

	public function test_hidden_once_completed() {
		Settings::update( array( 'public_key' => '', 'secret_key' => '', 'onboarding_completed' => true ) );
		$this->assertFalse( $this->meta()['onboarding'] );
	}

	public function test_hidden_for_already_connected_sites_such_as_v3_upgrades() {
		Settings::update( array( 'onboarding_completed' => false ) );
		$this->assertFalse( $this->meta()['onboarding'] );
	}

	public function test_meta_reports_media_total_for_the_sync_option() {
		self::factory()->attachment->create_many( 3 );
		$this->assertSame( 3, $this->meta()['mediaTotal'] );
	}
}
