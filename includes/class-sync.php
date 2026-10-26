<?php
/**
 * Background sync of the WordPress media library to Uploadcare.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Queue table + cron worker. Each item is one attachment.
 */
class Sync {

	const CRON_HOOK     = 'uploadcare_sync_cron';
	const CRON_INTERVAL = 'uploadcare_minute';
	const DB_VERSION    = '1';
	const LOCK          = 'uploadcare_sync_lock';
	const MAX_ATTEMPTS  = 3;

	/** Hooks. */
	public function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON_HOOK, array( $this, 'cron_run' ) );
		add_action( 'uploadcare_sync_single', array( $this, 'run_single' ) );
	}

	/**
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules[ self::CRON_INTERVAL ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Uploadcare sync)', 'uploadcare' ),
		);
		return $schedules;
	}

	/** @return string */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'uploadcare_queue';
	}

	/** Create/upgrade the queue table. */
	public static function ensure_table() {
		if ( self::DB_VERSION === get_option( 'uploadcare_db_version' ) ) {
			return;
		}
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uploadcare_queue (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				attachment_id bigint(20) unsigned NOT NULL,
				action varchar(20) NOT NULL DEFAULT 'push',
				status varchar(20) NOT NULL DEFAULT 'pending',
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				reason varchar(20) NOT NULL DEFAULT '',
				error text NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY attachment_action (attachment_id,action),
				KEY status (status)
			) {$charset};"
		);
		update_option( 'uploadcare_db_version', self::DB_VERSION, false );
	}

	/** Schedule the worker. */
	public static function schedule_cron() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_INTERVAL, self::CRON_HOOK );
		}
	}

	/** Unschedule the worker. */
	public static function unschedule_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_unschedule_hook( 'uploadcare_sync_single' );
	}

	// Queue API.

	/**
	 * Add attachments to the queue.
	 *
	 * @param int[]  $ids    Attachment IDs.
	 * @param string $reason auto|bulk|manual|cli.
	 * @param string $action push|offload|restore.
	 * @return int Number queued.
	 */
	public static function queue( array $ids, $reason = 'bulk', $action = 'push' ) {
		global $wpdb;
		self::ensure_table();
		$now = current_time( 'mysql', true );
		$n   = 0;
		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			if ( ! $id ) {
				continue;
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
			$ok = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}uploadcare_queue (attachment_id, action, status, attempts, reason, created_at, updated_at) VALUES (%d, %s, 'pending', 0, %s, %s, %s)
					ON DUPLICATE KEY UPDATE status = IF(status = 'done', 'pending', IF(status = 'failed', 'pending', status)), attempts = IF(status = 'pending', attempts, 0), reason = VALUES(reason), updated_at = VALUES(updated_at)",
					$id,
					sanitize_key( $action ),
					sanitize_key( $reason ),
					$now,
					$now
				)
			);
			// phpcs:enable
			if ( $ok ) {
				++$n;
				if ( 'push' === $action && Attachments::exists( $id ) ) {
					update_post_meta( $id, Attachments::META_STATUS, 'pending' );
				}
			}
		}
		self::schedule_cron();
		if ( 'auto' === $reason && $n ) {
			// Process new uploads quickly without waiting for the next minute tick.
			wp_schedule_single_event( time() + 5, 'uploadcare_sync_single', array( 'batch' ) );
		}
		return $n;
	}

	/**
	 * Drop queued jobs for an attachment (it is being deleted).
	 *
	 * @param int $attachment_id ID.
	 */
	public static function forget( $attachment_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own queue table.
		$wpdb->delete( $wpdb->prefix . 'uploadcare_queue', array( 'attachment_id' => (int) $attachment_id ), array( '%d' ) );
	}

	/**
	 * Queue every attachment that isn't synced yet.
	 *
	 * @return int
	 */
	public static function queue_all_unsynced() {
		global $wpdb;
		$types = (array) Settings::get( 'sync_mime_types' );
		$where = array();
		foreach ( $types as $t ) {
			$where[] = $wpdb->prepare( 'p.post_mime_type LIKE %s', $wpdb->esc_like( $t ) . '/%' );
		}
		$mime_sql = $where ? '(' . implode( ' OR ', $where ) . ')' : '1=1';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $mime_sql is built from prepare() fragments.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'attachment' AND {$mime_sql} AND ( m.meta_value IS NULL OR m.meta_value IN ('error','unlinked','') )
				ORDER BY p.ID DESC",
				Attachments::META_STATUS
			)
		);
		// phpcs:enable
		return self::queue( array_map( 'intval', $ids ), 'bulk' );
	}

	/**
	 * Queue status counts.
	 *
	 * @return array{pending:int,running:int,done:int,failed:int}
	 */
	public static function queue_counts() {
		global $wpdb;
		self::ensure_table();
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}uploadcare_queue GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = array(
			'pending' => 0,
			'running' => 0,
			'done'    => 0,
			'failed'  => 0,
		);
		foreach ( (array) $rows as $r ) {
			if ( isset( $counts[ $r['status'] ] ) ) {
				$counts[ $r['status'] ] = (int) $r['n'];
			}
		}
		return $counts;
	}

	/**
	 * Recent failures for the UI.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function recent_failures( $limit = 20 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, error, updated_at FROM {$wpdb->prefix}uploadcare_queue WHERE status = 'failed' ORDER BY updated_at DESC LIMIT %d", $limit ), ARRAY_A );
		foreach ( (array) $rows as &$r ) {
			$r['title'] = get_the_title( (int) $r['attachment_id'] );
		}
		return (array) $rows;
	}

	/** Remove pending items (stop). */
	public static function clear_pending() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}uploadcare_queue WHERE status IN ('pending','running')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = '' WHERE meta_key = %s AND meta_value = 'pending'", Attachments::META_STATUS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Retry failed items. */
	public static function retry_failed() {
		global $wpdb;
		return (int) $wpdb->query( "UPDATE {$wpdb->prefix}uploadcare_queue SET status = 'pending', attempts = 0, error = NULL WHERE status = 'failed'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Purge completed rows. */
	public static function purge_done() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}uploadcare_queue WHERE status = 'done'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// Worker.

	/** Cron entry point. */
	public function cron_run() {
		self::process_batch( (int) Settings::get( 'sync_batch_size' ), 45 );
	}

	/** Single-event entry point (fast path for fresh uploads). */
	public function run_single() {
		self::process_batch( (int) Settings::get( 'sync_batch_size' ), 25 );
	}

	/**
	 * Process up to $limit queue items within a time budget.
	 *
	 * @param int $limit       Max items.
	 * @param int $time_budget Seconds.
	 * @return array{processed:int,succeeded:int,failed:int,remaining:int}
	 */
	public static function process_batch( $limit = 10, $time_budget = 20 ) {
		global $wpdb;
		$result = array(
			'processed' => 0,
			'succeeded' => 0,
			'failed'    => 0,
			'remaining' => 0,
		);
		if ( ! Settings::is_connected() ) {
			return $result;
		}
		// Simple lock so overlapping cron/REST runs don't double-process.
		if ( get_transient( self::LOCK ) ) {
			$result['remaining'] = self::queue_counts()['pending'];
			$result['locked']    = true;
			return $result;
		}
		set_transient( self::LOCK, 1, $time_budget + 30 );
		$start = microtime( true );
		$table = self::table();

		// Requeue items stuck in "running" for over 10 minutes.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}uploadcare_queue SET status = 'pending' WHERE status = 'running' AND updated_at < %s", gmdate( 'Y-m-d H:i:s', time() - 600 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}uploadcare_queue WHERE status = 'pending' ORDER BY id ASC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A );
			foreach ( (array) $items as $item ) {
				if ( microtime( true ) - $start > $time_budget ) {
					break;
				}
				$now = current_time( 'mysql', true );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own queue table; a work queue must not be cached.
				$wpdb->update(
					$table,
					array(
						'status'     => 'running',
						'updated_at' => $now,
					),
					array( 'id' => $item['id'] )
				); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

				$outcome = self::process_item( (int) $item['attachment_id'], $item['action'] );
				++$result['processed'];

				if ( is_wp_error( $outcome ) ) {
					$attempts = (int) $item['attempts'] + 1;
					$throttle = 'uploadcare_throttled' === $outcome->get_error_code();
					$status   = ( $attempts >= self::MAX_ATTEMPTS && ! $throttle ) ? 'failed' : 'pending';
					$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$table,
						array(
							'status'     => $status,
							'attempts'   => $throttle ? (int) $item['attempts'] : $attempts,
							'error'      => $outcome->get_error_message(),
							'updated_at' => current_time( 'mysql', true ),
						),
						array( 'id' => $item['id'] )
					);
					if ( 'failed' === $status ) {
						++$result['failed'];
						if ( 'push' === $item['action'] ) {
							Attachments::mark_error( (int) $item['attachment_id'], $outcome->get_error_message() );
						}
						Log::error(
							'Sync failed',
							array(
								'attachment' => (int) $item['attachment_id'],
								'error'      => $outcome->get_error_message(),
							)
						);
					}
					if ( $throttle ) {
						break; // Back off until the next tick.
					}
				} else {
					++$result['succeeded'];
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own queue table; a work queue must not be cached.
					$wpdb->update(
						$table,
						array(
							'status'     => 'done',
							'error'      => null,
							'updated_at' => current_time( 'mysql', true ),
						),
						array( 'id' => $item['id'] )
					); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		} finally {
			delete_transient( self::LOCK );
		}
		$result['remaining'] = self::queue_counts()['pending'];
		return $result;
	}

	/**
	 * Execute one queue action.
	 *
	 * @param int    $attachment_id ID.
	 * @param string $action        push|offload|restore.
	 * @return true|WP_Error
	 */
	public static function process_item( $attachment_id, $action = 'push' ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return true; // Deleted meanwhile — nothing to do.
		}
		switch ( $action ) {
			case 'offload':
				return Attachments::remove_local_copy( $attachment_id ) ? true : new WP_Error( 'uploadcare_offload', __( 'Could not remove local copy.', 'uploadcare' ) );
			case 'restore':
				return Attachments::restore_local_copy( $attachment_id );
			default:
				return self::push( $attachment_id );
		}
	}

	/**
	 * Upload an existing attachment to Uploadcare and link it.
	 *
	 * @param int $attachment_id ID.
	 * @return true|WP_Error
	 */
	public static function push( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( Attachments::is_uploadcare( $attachment_id ) ) {
			if ( Settings::get( 'sync_offload_local' ) ) {
				Attachments::remove_local_copy( $attachment_id );
			}
			return true;
		}
		/**
		 * Short-circuit syncing an attachment. Return false to skip.
		 *
		 * @param bool $can           Can sync.
		 * @param int  $attachment_id Attachment ID.
		 */
		if ( ! apply_filters( 'uploadcare_can_sync_attachment', ! Attachments::is_temporary( $attachment_id ), $attachment_id ) ) {
			return true;
		}

		$api  = API_Client::from_settings();
		$file = self::source_file( $attachment_id );
		$url  = wp_get_attachment_url( $attachment_id );
		// Our own delivery filter may already point at the CDN for linked files; we only get here for unlinked ones.
		$name = $file ? wp_basename( $file ) : wp_basename( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) );
		$meta = array(
			'wp_attachment_id' => (string) $attachment_id,
			'wp_site'          => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
		);
		$args = array(
			'filename' => $name,
			'store'    => '1',
			'metadata' => $meta,
		);

		$method = Settings::get( 'sync_method' );
		if ( 'auto' === $method ) {
			// Direct upload handles any size (multipart above 25 MB); fetch-by-URL is only needed without a local file.
			$method = $file ? 'upload' : 'from_url';
		}

		if ( 'upload' === $method ) {
			if ( $file && filesize( $file ) > API_Client::MULTIPART_THRESHOLD && function_exists( 'set_time_limit' ) ) {
				set_time_limit( 600 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- large multipart uploads.
			}
			if ( ! $file ) {
				return new WP_Error( 'uploadcare_no_local_file', __( 'The local file is missing, so it cannot be uploaded.', 'uploadcare' ) );
			}
			$res = $api->upload_file( $file, $args );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$uuid = isset( $res['file'] ) ? $res['file'] : '';
		} else {
			if ( ! $url || ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'uploadcare_not_public', __( 'This file is not reachable at a public URL. Switch the sync method to "Direct upload".', 'uploadcare' ) );
			}
			$uuid = self::upload_from_url_blocking( $api, $url, $args );
			if ( is_wp_error( $uuid ) ) {
				return $uuid;
			}
		}
		if ( ! $uuid ) {
			return new WP_Error( 'uploadcare_no_uuid', __( 'Uploadcare did not return a file ID.', 'uploadcare' ) );
		}

		$info = $api->get_file( $uuid );
		if ( is_wp_error( $info ) ) {
			// The file exists; link with what we know so we don't re-upload.
			$info = array(
				'uuid'              => $uuid,
				'original_filename' => $name,
				'mime_type'         => get_post_mime_type( $attachment_id ),
			);
		}
		if ( ! Attachments::link( $attachment_id, $info, 'sync' ) ) {
			// The attachment was deleted while the file uploaded: remove the copy nobody uses.
			if ( ! Attachments::exists( $attachment_id ) && 0 === Attachments::uuid_reference_count( $uuid, $attachment_id ) ) {
				$api->delete_file( $uuid );
			}
			return true;
		}
		update_post_meta( $attachment_id, Attachments::META_LOCAL, $file ? '1' : '0' );
		Log::info(
			'Synced attachment',
			array(
				'attachment' => $attachment_id,
				'uuid'       => $uuid,
			)
		);

		if ( Settings::get( 'sync_offload_local' ) ) {
			Attachments::remove_local_copy( $attachment_id );
		}
		return true;
	}

	/**
	 * Best local file to upload: the original (pre "-scaled") image if present.
	 *
	 * @param int $attachment_id ID.
	 * @return string Empty if none.
	 */
	public static function source_file( $attachment_id ) {
		$file = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $attachment_id, true ) : '';
		if ( ! $file || ! file_exists( $file ) ) {
			$file = get_attached_file( $attachment_id, true );
		}
		return ( $file && file_exists( $file ) && is_readable( $file ) ) ? $file : '';
	}

	/**
	 * Filter: from_url upload, polling until done (max ~25s).
	 *
	 * @param API_Client $api  Client.
	 * @param string     $url  Source URL.
	 * @param array      $args Args.
	 * @return string|WP_Error UUID.
	 */
	private static function upload_from_url_blocking( API_Client $api, $url, array $args ) {
		$res = $api->upload_from_url( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( isset( $res['type'] ) && 'file_info' === $res['type'] ) {
			return isset( $res['uuid'] ) ? $res['uuid'] : '';
		}
		if ( empty( $res['token'] ) ) {
			return new WP_Error( 'uploadcare_from_url', __( 'Unexpected response from the Upload API.', 'uploadcare' ) );
		}
		$deadline = time() + 25;
		while ( time() < $deadline ) {
			sleep( 1 );
			$status = $api->upload_from_url_status( $res['token'] );
			if ( is_wp_error( $status ) ) {
				return $status;
			}
			if ( 'success' === $status['status'] ) {
				return isset( $status['uuid'] ) ? $status['uuid'] : ( isset( $status['file_id'] ) ? $status['file_id'] : '' );
			}
			if ( 'error' === $status['status'] ) {
				return new WP_Error( 'uploadcare_from_url', isset( $status['error'] ) ? $status['error'] : __( 'Upload from URL failed.', 'uploadcare' ) );
			}
		}
		return new WP_Error( 'uploadcare_from_url_timeout', __( 'Upload from URL timed out; it will be retried.', 'uploadcare' ) );
	}

	// Import (Uploadcare → WordPress).

	/**
	 * Import Uploadcare files as attachments.
	 *
	 * @param string[] $uuids UUIDs.
	 * @return array{created:int[],existing:int[],errors:array}
	 */
	public static function import( array $uuids ) {
		$api = API_Client::from_settings();
		$out = array(
			'created'  => array(),
			'existing' => array(),
			'errors'   => array(),
		);
		foreach ( $uuids as $uuid ) {
			$uuid = strtolower( preg_replace( '/[^0-9a-f-]/i', '', (string) $uuid ) );
			if ( 36 !== strlen( $uuid ) ) {
				continue;
			}
			$existing = Attachments::get_id_by_uuid( $uuid );
			if ( $existing ) {
				$out['existing'][] = $existing;
				continue;
			}
			$info = $api->get_file( $uuid );
			if ( is_wp_error( $info ) ) {
				$out['errors'][ $uuid ] = $info->get_error_message();
				continue;
			}
			$GLOBALS['uploadcare_creating_attachment'] = true;
			$id                                        = Attachments::create_from_file_info( $info, array( 'source' => 'import' ) );
			$GLOBALS['uploadcare_creating_attachment'] = false;
			if ( is_wp_error( $id ) ) {
				$out['errors'][ $uuid ] = $id->get_error_message();
			} else {
				$out['created'][] = $id;
			}
		}
		return $out;
	}
}
