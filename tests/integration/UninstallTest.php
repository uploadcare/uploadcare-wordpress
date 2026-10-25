<?php
/**
 * Deleting the plugin: what is always removed and what is kept.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Settings;
use Uploadcare\WP\Uninstaller;

class UninstallTest extends Test_Case {

	/** @var string[] SQL issued during the test. */
	private $queries = array();

	public function set_up() {
		parent::set_up();
		require_once UPLOADCARE_PATH . 'includes/class-uninstaller.php';
		$this->queries = array();
		add_filter( 'query', array( $this, 'record_query' ) );
	}

	public function tear_down() {
		remove_filter( 'query', array( $this, 'record_query' ) );
		parent::tear_down();
	}

	public function record_query( $sql ) {
		$this->queries[] = $sql;
		return $sql;
	}

	public function test_removes_settings_and_api_keys() {
		$this->assertSame( 'testsecretkey', Settings::get( 'secret_key' ) );
		Uninstaller::cleanup_site();
		$this->assertFalse( get_option( 'uploadcare_settings', false ) );
	}

	public function test_removes_log_versions_and_migration_flag() {
		update_option( 'uploadcare_log', array( array( 'message' => 'x' ) ), false );
		update_option( 'uploadcare_version', '4.0.0' );
		update_option( 'uploadcare_db_version', '1' );
		update_option( 'uploadcare_v3_migrated', 'done' );
		Uninstaller::cleanup_site();
		foreach ( array( 'uploadcare_log', 'uploadcare_version', 'uploadcare_db_version', 'uploadcare_v3_migrated' ) as $option ) {
			$this->assertFalse( get_option( $option, false ), $option );
		}
	}

	public function test_removes_v3_leftovers_including_old_keys() {
		update_option( 'uploadcare_public', 'oldpub' );
		update_option( 'uploadcare_secret', 'oldsecret' );
		update_option( 'uploadcare_public_1700000000', 'history' );
		Uninstaller::cleanup_site();
		$this->assertFalse( get_option( 'uploadcare_public', false ) );
		$this->assertFalse( get_option( 'uploadcare_secret', false ) );
		$this->assertFalse( get_option( 'uploadcare_public_1700000000', false ) );
	}

	public function test_removes_transients() {
		set_transient( 'uploadcare_health_project', array( 'name' => 'p' ), HOUR_IN_SECONDS );
		set_transient( 'uploadcare_sync_lock', 1, 60 );
		set_transient( 'uploadcare_activation_redirect', 1, 60 );
		set_transient( 'uc_wh_' . md5( 'x' ), 1, DAY_IN_SECONDS );
		Uninstaller::cleanup_site();
		wp_cache_flush();
		$this->assertFalse( get_transient( 'uploadcare_health_project' ) );
		$this->assertFalse( get_transient( 'uploadcare_sync_lock' ) );
		$this->assertFalse( get_transient( 'uploadcare_activation_redirect' ) );
		$this->assertFalse( get_transient( 'uc_wh_' . md5( 'x' ) ) );
	}

	public function test_drops_the_sync_queue_table() {
		global $wpdb;
		Uninstaller::cleanup_site();
		$drops = preg_grep( '/DROP (TEMPORARY )?TABLE IF EXISTS ' . preg_quote( $wpdb->prefix . 'uploadcare_queue', '/' ) . '/i', $this->queries );
		$this->assertCount( 1, $drops );
	}

	public function test_clears_scheduled_tasks() {
		wp_schedule_event( time() + 60, 'hourly', 'uploadcare_sync_cron' );
		wp_schedule_single_event( time() + 60, 'uploadcare_sync_single', array( 'batch' ) );
		wp_schedule_single_event( time() + 60, 'uploadcare_probe_hls', array( 42 ) );
		wp_schedule_single_event( time() + 60, 'uploadcare_legacy_migrate_batch' );
		Uninstaller::cleanup_site();
		foreach ( Uninstaller::CRON_HOOKS as $hook ) {
			$this->assertFalse( wp_get_scheduled_event( $hook ) || wp_get_scheduled_event( $hook, array( 'batch' ) ) || wp_get_scheduled_event( $hook, array( 42 ) ), $hook );
		}
	}

	public function test_keeps_media_links_by_default() {
		$id   = $this->make_linked_image();
		$uuid = Attachments::get_uuid( $id );
		// Has a local copy, so only the default (not the cloud-only safety rule) keeps the links.
		update_post_meta( $id, Attachments::META_LOCAL, '1' );
		$result = Uninstaller::cleanup_site();
		$this->assertFalse( $result['media_links_removed'] );
		$this->assertSame( $uuid, get_post_meta( $id, Attachments::META_UUID, true ) );
		$this->assertSame( 'synced', get_post_meta( $id, Attachments::META_STATUS, true ) );
	}

	public function test_opt_in_removes_media_links() {
		$id = $this->make_linked_image();
		update_post_meta( $id, Attachments::META_LOCAL, '1' );
		Settings::update( array( 'uninstall_remove_data' => true ) );
		$result = Uninstaller::cleanup_site();
		$this->assertTrue( $result['media_links_removed'] );
		$this->assertSame( '', get_post_meta( $id, Attachments::META_UUID, true ) );
		$this->assertSame( '', get_post_meta( $id, Attachments::META_FILE_INFO, true ) );
		$this->assertNotNull( get_post( $id ), 'the attachment itself is kept' );
	}

	public function test_opt_in_keeps_links_while_files_exist_only_on_uploadcare() {
		$id = $this->make_linked_image();
		update_post_meta( $id, Attachments::META_LOCAL, '0' );
		Settings::update( array( 'uninstall_remove_data' => true ) );
		$result = Uninstaller::cleanup_site();
		$this->assertFalse( $result['media_links_removed'] );
		$this->assertStringContainsString( 'only on Uploadcare', $result['reason'] );
		$this->assertNotSame( '', get_post_meta( $id, Attachments::META_UUID, true ) );
		$this->assertFalse( get_option( 'uploadcare_settings', false ), 'settings and keys are still removed' );
	}

	public function test_option_caches_are_cleared() {
		update_option( 'uploadcare_log', array( array( 'message' => 'cached' ) ), false );
		get_option( 'uploadcare_log' ); // Prime the per-option cache used for non-autoloaded options.
		Uninstaller::cleanup_site();
		$this->assertFalse( wp_cache_get( 'uploadcare_log', 'options' ) );
		$this->assertFalse( get_option( 'uploadcare_log', false ) );
	}

	public function test_leaves_other_options_alone() {
		update_option( 'uploadcarefoo', 'keep' );
		update_option( 'blogname', 'My Site' );
		Uninstaller::cleanup_site();
		$this->assertSame( 'keep', get_option( 'uploadcarefoo', false ) );
		$this->assertSame( 'My Site', get_option( 'blogname', false ) );
	}

	public function test_uninstall_file_only_runs_inside_wordpress_uninstall() {
		$code = (string) file_get_contents( UPLOADCARE_PATH . 'uninstall.php' );
		$this->assertMatchesRegularExpression( "/if \\( ! defined\\( 'WP_UNINSTALL_PLUGIN' \\) \\)\\s*\\{\\s*exit;/", $code );
	}
}
