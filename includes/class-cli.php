<?php
/**
 * WP-CLI commands.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Uploadcare from the command line.
 */
class CLI {

	/**
	 * Show connection, media and queue status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp uploadcare status
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function status( $args, $assoc_args ) {
		$c    = Attachments::counts();
		$q    = Sync::queue_counts();
		$rows = array(
			array(
				'key'   => 'connected',
				'value' => Settings::is_connected() ? 'yes' : 'no',
			),
			array(
				'key'   => 'project',
				'value' => Settings::get( 'project_name' ),
			),
			array(
				'key'   => 'cdn_base',
				'value' => Settings::cdn_base(),
			),
			array(
				'key'   => 'storage_mode',
				'value' => Settings::get( 'storage_mode' ),
			),
			array(
				'key'   => 'attachments',
				'value' => $c['total'],
			),
			array(
				'key'   => 'synced',
				'value' => $c['synced'],
			),
			array(
				'key'   => 'not_synced',
				'value' => $c['not_synced'],
			),
			array(
				'key'   => 'errors',
				'value' => $c['error'],
			),
			array(
				'key'   => 'queue_pending',
				'value' => $q['pending'],
			),
			array(
				'key'   => 'queue_failed',
				'value' => $q['failed'],
			),
		);
		Utils\format_items( Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'key', 'value' ) );
	}

	/**
	 * Verify the API keys.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function test( $args, $assoc_args ) {
		$res = API_Client::from_settings()->get_project();
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Connected to "%s" (%s).', $res['name'], $res['pub_key'] ) );
	}

	/**
	 * Sync media library attachments to Uploadcare.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs. Omit to sync everything not yet synced.
	 *
	 * [--limit=<n>]
	 * : Stop after N attachments.
	 *
	 * [--dry-run]
	 * : Only report what would be synced.
	 *
	 * ## EXAMPLES
	 *
	 *     wp uploadcare sync
	 *     wp uploadcare sync 12 34 56
	 *     wp uploadcare sync --limit=100
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function sync( $args, $assoc_args ) {
		$this->require_connection();
		$ids = array_map( 'absint', $args );
		if ( ! $ids ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ids = array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
						WHERE p.post_type = 'attachment' AND ( m.meta_value IS NULL OR m.meta_value NOT IN ('synced') ) ORDER BY p.ID ASC",
						Attachments::META_STATUS
					)
				)
			);
		}
		$limit = (int) Utils\get_flag_value( $assoc_args, 'limit', 0 );
		if ( $limit ) {
			$ids = array_slice( $ids, 0, $limit );
		}
		if ( Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
			WP_CLI::log( sprintf( '%d attachments would be synced.', count( $ids ) ) );
			return;
		}
		$progress = Utils\make_progress_bar( 'Syncing to Uploadcare', count( $ids ) );
		$ok       = 0;
		$fail     = 0;
		foreach ( $ids as $id ) {
			$res = Sync::push( $id );
			if ( is_wp_error( $res ) ) {
				++$fail;
				Attachments::mark_error( $id, $res->get_error_message() );
				WP_CLI::warning( sprintf( '#%d: %s', $id, $res->get_error_message() ) );
				if ( 'uploadcare_throttled' === $res->get_error_code() ) {
					sleep( max( 1, (int) ( $res->get_error_data()['retry_after'] ?? 5 ) ) );
				}
			} else {
				++$ok;
			}
			$progress->tick();
		}
		$progress->finish();
		Utils\report_batch_operation_results( 'attachment', 'sync', count( $ids ), $ok, $fail );
	}

	/**
	 * Import files from the Uploadcare project into the media library.
	 *
	 * ## OPTIONS
	 *
	 * [<uuid>...]
	 * : File UUIDs. Omit with --all to import every stored file.
	 *
	 * [--all]
	 * : Import every stored file in the project.
	 *
	 * ## EXAMPLES
	 *
	 *     wp uploadcare import 0c57abc2-ee70-47c4-a5e4-e3d947c930fb
	 *     wp uploadcare import --all
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function import( $args, $assoc_args ) {
		$this->require_connection();
		$uuids = $args;
		if ( Utils\get_flag_value( $assoc_args, 'all', false ) ) {
			$api  = API_Client::from_settings();
			$page = $api->list_files( array( 'limit' => 500 ) );
			while ( ! is_wp_error( $page ) ) {
				foreach ( (array) $page['results'] as $f ) {
					$uuids[] = $f['uuid'];
				}
				if ( empty( $page['next'] ) ) {
					break;
				}
				$page = $api->list_files_next( $page['next'] );
			}
			if ( is_wp_error( $page ) ) {
				WP_CLI::error( $page->get_error_message() );
			}
		}
		if ( ! $uuids ) {
			WP_CLI::error( 'Pass one or more UUIDs, or --all.' );
		}
		$progress = Utils\make_progress_bar( 'Importing from Uploadcare', count( $uuids ) );
		$created  = 0;
		$existing = 0;
		$errors   = 0;
		foreach ( array_chunk( $uuids, 20 ) as $chunk ) {
			$res       = Sync::import( $chunk );
			$created  += count( $res['created'] );
			$existing += count( $res['existing'] );
			foreach ( $res['errors'] as $uuid => $msg ) {
				++$errors;
				WP_CLI::warning( "{$uuid}: {$msg}" );
			}
			$progress->tick( count( $chunk ) );
		}
		$progress->finish();
		WP_CLI::success( sprintf( 'Created %d, already present %d, errors %d.', $created, $existing, $errors ) );
	}

	/**
	 * Delete local copies of attachments already stored on Uploadcare.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs. Omit to offload every synced attachment.
	 *
	 * [--yes]
	 * : Skip confirmation.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function offload( $args, $assoc_args ) {
		$ids = $this->synced_ids( $args );
		WP_CLI::confirm( sprintf( 'Delete local files for %d attachments? Originals stay on Uploadcare.', count( $ids ) ), $assoc_args );
		$progress = Utils\make_progress_bar( 'Offloading', count( $ids ) );
		foreach ( $ids as $id ) {
			Attachments::remove_local_copy( $id );
			$progress->tick();
		}
		$progress->finish();
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Download local copies for attachments that only live on Uploadcare.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs. Omit for all.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function restore( $args, $assoc_args ) {
		$ids      = $this->synced_ids( $args );
		$progress = Utils\make_progress_bar( 'Restoring local copies', count( $ids ) );
		$fail     = 0;
		foreach ( $ids as $id ) {
			$res = Attachments::restore_local_copy( $id );
			if ( is_wp_error( $res ) ) {
				++$fail;
				WP_CLI::warning( sprintf( '#%d: %s', $id, $res->get_error_message() ) );
			}
			$progress->tick();
		}
		$progress->finish();
		Utils\report_batch_operation_results( 'attachment', 'restore', count( $ids ), count( $ids ) - $fail, $fail );
	}

	/**
	 * Unlink attachments from Uploadcare (keeps the attachment and local file).
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Attachment IDs.
	 *
	 * [--delete-remote]
	 * : Also delete the file from Uploadcare.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function unlink( $args, $assoc_args ) {
		$delete = (bool) Utils\get_flag_value( $assoc_args, 'delete-remote', false );
		foreach ( array_map( 'absint', $args ) as $id ) {
			$res = Attachments::unlink( $id, $delete );
			if ( is_wp_error( $res ) ) {
				WP_CLI::warning( sprintf( '#%d: %s', $id, $res->get_error_message() ) );
			} else {
				WP_CLI::log( sprintf( '#%d unlinked.', $id ) );
			}
		}
	}

	/**
	 * Print the CDN URL for an attachment.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID.
	 *
	 * [--size=<size>]
	 * : Registered image size.
	 * ---
	 * default: full
	 * ---
	 *
	 * @subcommand url
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function url( $args, $assoc_args ) {
		$delivery = Plugin::instance()->get( 'delivery' );
		WP_CLI::line( $delivery->url_for( absint( $args[0] ), Utils\get_flag_value( $assoc_args, 'size', 'full' ) ) );
	}

	/**
	 * Run the v3 → v4 meta migration now.
	 *
	 * @subcommand migrate-legacy
	 * @param array $args       Positional.
	 * @param array $assoc_args Assoc.
	 */
	public function migrate_legacy( $args, $assoc_args ) {
		delete_option( Legacy_Migration::DONE_OPTION );
		Legacy_Migration::maybe_migrate_from_v3();
		do {
			Legacy_Migration::migrate_batch();
		} while ( 'running' === get_option( Legacy_Migration::DONE_OPTION ) );
		WP_CLI::success( 'Legacy migration complete.' );
	}

	/** Bail if not connected. */
	private function require_connection() {
		if ( ! Settings::is_connected() ) {
			WP_CLI::error( 'Uploadcare is not connected. Set keys in Settings or define UPLOADCARE_PUBLIC_KEY / UPLOADCARE_SECRET_KEY.' );
		}
	}

	/**
	 * @param array $args IDs.
	 * @return int[]
	 */
	private function synced_ids( array $args ) {
		if ( $args ) {
			return array_map( 'absint', $args );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'synced'", Attachments::META_STATUS ) ) );
	}
}
