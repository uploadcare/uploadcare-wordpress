<?php
/**
 * Removes plugin data when the plugin is deleted.
 *
 * Runs from uninstall.php, where the rest of the plugin isn't loaded, so this class has no
 * dependencies on other plugin classes.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Always removes settings (including API keys), logs, the sync queue, cached values and
 * scheduled tasks. Links between attachments and Uploadcare files are kept so a reinstall
 * reconnects existing media, unless the admin opted in to removing them.
 */
class Uninstaller {

	/** Scheduled hooks the plugin registers. */
	const CRON_HOOKS = array( 'uploadcare_sync_cron', 'uploadcare_sync_single', 'uploadcare_probe_hls', 'uploadcare_legacy_migrate_batch' );

	/** Clean up every site on a multisite network, or the single site. */
	public static function run() {
		if ( is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::cleanup_site();
				restore_current_blog();
			}
			return;
		}
		self::cleanup_site();
	}

	/**
	 * Clean up the current site.
	 *
	 * @return array{media_links_removed:bool,reason:string} What happened to the media links.
	 */
	public static function cleanup_site() {
		global $wpdb;

		// Read the opt-in before the settings are deleted.
		$settings     = get_option( 'uploadcare_settings', array() );
		$remove_media = is_array( $settings ) && ! empty( $settings['uninstall_remove_data'] );
		$result       = array(
			'media_links_removed' => false,
			'reason'              => $remove_media ? '' : 'kept by default',
		);

		if ( $remove_media ) {
			// Never strip links from files that exist only on Uploadcare: their attachments would be unrecoverable.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$cloud_only = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '0'", '_uploadcare_has_local' ) );
			if ( $cloud_only > 0 ) {
				$result['reason'] = 'kept: some files exist only on Uploadcare';
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_uploadcare_' ) . '%' ) );
				$result['media_links_removed'] = true;
			}
		}

		// Sync queue table.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}uploadcare_queue" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange

		// All plugin options: settings with API keys, log, versions, and v3 leftovers (which also held keys).
		// Found by prefix, then deleted through the options API so object caches are cleared too.
		foreach ( self::option_names( 'uploadcare_' ) as $name ) {
			delete_option( $name );
		}

		// Transients: health check cache, activation redirect, sync lock, webhook replay markers.
		foreach ( array( 'uploadcare_', 'uc_wh_' ) as $prefix ) {
			foreach ( self::option_names( '_transient_' . $prefix ) as $name ) {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
			}
			// Orphaned timeouts (no matching value).
			foreach ( self::option_names( '_transient_timeout_' . $prefix ) as $name ) {
				delete_option( $name );
			}
		}

		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}

		if ( function_exists( 'wp_cache_flush_group' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'uploadcare' );
		}

		return $result;
	}

	/**
	 * Option names starting with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return string[]
	 */
	private static function option_names( $prefix ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
	}
}
