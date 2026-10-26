<?php
/**
 * Migration from the v3 plugin (jQuery widget era).
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Maps v3 options/meta to v4.
 *
 * V3 options: uploadcare_public, uploadcare_secret, uploadcare_cdn_base, uploadcare_source_tabs, uploadcare_adaptive_delivery.
 * v3 meta:    uploadcare_uuid, uploadcare_url, uploadcare_url_modifiers; _wp_attached_file often an absolute CDN URL.
 */
class Legacy_Migration {

	const DONE_OPTION = 'uploadcare_v3_migrated';

	/** @var Legacy_Migration|null */
	private static $instance = null;

	/** Hooks. */
	public function register() {
		self::$instance = $this;
		add_action( 'uploadcare_legacy_migrate_batch', array( __CLASS__, 'migrate_batch' ) );
		// Read-time fallback so v3 attachments work even before the batch finishes.
		add_filter( 'get_post_metadata', array( $this, 'fallback_uuid_meta' ), 10, 4 );
	}

	/** Run once on upgrade/activation. */
	public static function maybe_migrate_from_v3() {
		if ( get_option( self::DONE_OPTION ) ) {
			return;
		}
		$pub = get_option( 'uploadcare_public' );
		if ( false === $pub ) {
			update_option( self::DONE_OPTION, 'n/a', false );
			return;
		}
		$current = Settings::get_all();
		$updates = array();
		if ( '' === $current['public_key'] && $pub ) {
			$updates['public_key'] = (string) $pub;
		}
		$secret = get_option( 'uploadcare_secret' );
		if ( '' === $current['secret_key'] && $secret ) {
			$updates['secret_key'] = (string) $secret;
		}
		// Keep serving from exactly the host v3 used, so no image URL changes on upgrade.
		$cdn = trim( (string) get_option( 'uploadcare_cdn_base', '' ) );
		$cdn = '' !== $cdn ? $cdn : 'ucarecdn.com';
		if ( '' === $current['cdn_base'] && '' === $current['cdn_host_detected'] ) {
			if ( 'ucarecdn.com' === $cdn ) {
				$updates['cdn_host_detected'] = CDN_URL::DEFAULT_HOST;
			} else {
				$updates['cdn_base'] = ( preg_match( '#^https?://#', $cdn ) ? '' : 'https://' ) . $cdn;
			}
		}
		$tabs = get_option( 'uploadcare_source_tabs' );
		if ( is_array( $tabs ) && $tabs ) {
			$map     = array(
				'file'     => 'local',
				'gdrive'   => 'gdrive',
				'dropbox'  => 'dropbox',
				'url'      => 'url',
				'camera'   => 'camera',
				'facebook' => 'facebook',
				'onedrive' => 'onedrive',
				'box'      => 'box',
				'gphotos'  => 'gphotos',
			);
			$sources = array();
			foreach ( $tabs as $t ) {
				if ( isset( $map[ $t ] ) ) {
					$sources[] = $map[ $t ];
				}
			}
			if ( $sources ) {
				// Tabs File Uploader no longer offers (instagram, flickr, vk, ...) aren't in $map, so they're dropped.
				$updates['uploader_sources'] = Settings::sanitize_sources( array_merge( array( 'local' ), $sources ) );
			}
		}
		// v3 attachments have no local copy: CDN-only is the honest mode for them, but new uploads keep the safer default.
		if ( $updates ) {
			Settings::update( $updates );
		}
		update_option( self::DONE_OPTION, 'running', false );
		if ( ! wp_next_scheduled( 'uploadcare_legacy_migrate_batch' ) ) {
			wp_schedule_single_event( time() + 10, 'uploadcare_legacy_migrate_batch' );
		}
	}

	/** Migrate legacy attachment meta in batches of 200. */
	public static function migrate_batch() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.post_id, l.meta_value AS uuid FROM {$wpdb->postmeta} l
				LEFT JOIN {$wpdb->postmeta} n ON n.post_id = l.post_id AND n.meta_key = %s
				WHERE l.meta_key = 'uploadcare_uuid' AND n.meta_id IS NULL LIMIT 200",
				Attachments::META_UUID
			),
			ARRAY_A
		);
		// The read-time fallback would make update_post_meta() think the new key already exists and skip the write.
		if ( self::$instance ) {
			remove_filter( 'get_post_metadata', array( self::$instance, 'fallback_uuid_meta' ), 10 );
		}
		foreach ( (array) $rows as $row ) {
			self::migrate_attachment( (int) $row['post_id'], (string) $row['uuid'] );
		}
		if ( self::$instance ) {
			add_filter( 'get_post_metadata', array( self::$instance, 'fallback_uuid_meta' ), 10, 4 );
		}
		if ( count( (array) $rows ) === 200 ) {
			wp_schedule_single_event( time() + 5, 'uploadcare_legacy_migrate_batch' );
		} else {
			update_option( self::DONE_OPTION, 'done', false );
		}
	}

	/**
	 * @param int    $id   Attachment ID.
	 * @param string $uuid UUID.
	 */
	public static function migrate_attachment( $id, $uuid ) {
		if ( ! preg_match( '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $uuid, $m ) ) {
			$url = (string) get_post_meta( $id, 'uploadcare_url', true );
			if ( ! preg_match( '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $url, $m ) ) {
				return;
			}
		}
		$uuid = strtolower( $m[0] );
		$ops  = trim( (string) get_post_meta( $id, 'uploadcare_url_modifiers', true ), '/' );
		$ops  = preg_replace( '#^-/#', '', $ops );
		// v3 always appended a bare "-/preview/"; our delivery adds its own sizing, so drop it.
		$ops = implode(
			'/-/',
			array_filter(
				explode( '/-/', $ops ),
				static function ( $op ) {
					return '' !== $op && 'preview' !== trim( $op, '/' );
				}
			)
		);

		$attached  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$filename  = $attached ? wp_basename( (string) wp_parse_url( $attached, PHP_URL_PATH ) ) : $uuid;
		$meta      = wp_get_attachment_metadata( $id, true );
		$meta      = is_array( $meta ) ? $meta : array();
		$has_local = false;

		if ( preg_match( '#^https?://#', $attached ) ) {
			// v3 stored an absolute URL. Its "transfer to Uploadcare" kept the original file on disk,
			// so point back to it when it still exists; otherwise use our virtual path convention.
			$local = self::original_local_file( $id );
			if ( '' !== $local ) {
				update_post_meta( $id, '_wp_attached_file', $local );
				$has_local = true;
			} else {
				update_post_meta( $id, '_wp_attached_file', 'uploadcare/' . $uuid . '/' . sanitize_file_name( $filename ) );
			}
		} else {
			$file      = get_attached_file( $id, true );
			$has_local = $file && file_exists( $file );
		}

		$info = array(
			'uuid'              => $uuid,
			'original_filename' => sanitize_file_name( $filename ),
			'size'              => isset( $meta['filesize'] ) ? (int) $meta['filesize'] : 0,
			'mime_type'         => (string) get_post_mime_type( $id ),
			'is_image'          => 0 === strpos( (string) get_post_mime_type( $id ), 'image/' ),
			'width'             => isset( $meta['width'] ) ? (int) $meta['width'] : 0,
			'height'            => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			'format'            => '',
			'orientation'       => 0,
			'video'             => array(),
			'datetime_uploaded' => '',
			'metadata'          => array(),
		);
		delete_post_meta( $id, Attachments::META_OPS );
		Attachments::link( $id, $info, 'legacy', $ops );
		update_post_meta( $id, Attachments::META_LOCAL, $has_local ? '1' : '0' );

		// Fill missing dimensions from the API in the background-friendly path.
		if ( $info['is_image'] && ( ! $info['width'] || ! $info['height'] ) && Settings::is_connected() ) {
			$remote = API_Client::from_settings()->get_file( $uuid );
			if ( ! is_wp_error( $remote ) ) {
				Attachments::link( $id, $remote, 'legacy', $ops );
			}
		}
	}

	/**
	 * Relative path of the attachment's original upload, if v3 left it on disk.
	 * The guid keeps the URL the file was first uploaded to.
	 *
	 * @param int $id Attachment ID.
	 * @return string Path relative to the uploads folder, or ''.
	 */
	public static function original_local_file( $id ) {
		$guid    = (string) get_post_field( 'guid', $id );
		$uploads = wp_get_upload_dir();
		$base    = set_url_scheme( $uploads['baseurl'], 'http' );
		$url     = set_url_scheme( $guid, 'http' );
		if ( '' === $guid || 0 !== strpos( $url, trailingslashit( $base ) ) ) {
			return '';
		}
		$relative = ltrim( rawurldecode( substr( $url, strlen( $base ) ) ), '/' );
		if ( '' === $relative || false !== strpos( $relative, '..' ) ) {
			return '';
		}
		return is_file( trailingslashit( $uploads['basedir'] ) . $relative ) ? $relative : '';
	}

	/**
	 * Until migrated, answer reads of _uploadcare_uuid from the legacy key.
	 *
	 * @param mixed  $value    Short-circuit.
	 * @param int    $post_id  Post.
	 * @param string $meta_key Key.
	 * @param bool   $single   Single.
	 * @return mixed
	 */
	public function fallback_uuid_meta( $value, $post_id, $meta_key, $single ) {
		if ( ! in_array( $meta_key, array( Attachments::META_UUID, Attachments::META_OPS ), true ) || null !== $value || 'done' === get_option( self::DONE_OPTION ) || 'n/a' === get_option( self::DONE_OPTION ) ) {
			return $value;
		}
		if ( Attachments::META_OPS === $meta_key ) {
			return $this->fallback_ops_meta( $value, $post_id, $single );
		}
		remove_filter( 'get_post_metadata', array( $this, 'fallback_uuid_meta' ), 10 );
		$current = get_post_meta( $post_id, Attachments::META_UUID, true );
		$legacy  = '' === $current ? (string) get_post_meta( $post_id, 'uploadcare_uuid', true ) : '';
		add_filter( 'get_post_metadata', array( $this, 'fallback_uuid_meta' ), 10, 4 );
		if ( '' !== $legacy && preg_match( '/^[0-9a-f-]{36}$/i', $legacy ) ) {
			$legacy = strtolower( $legacy );
			return $single ? $legacy : array( $legacy );
		}
		return $value;
	}

	/**
	 * Until migrated, answer reads of _uploadcare_ops from v3's uploadcare_url_modifiers, so crops made
	 * in v3's image editor keep showing even if the background migration hasn't run (or WP-Cron is off).
	 *
	 * @param mixed $value   Short-circuit.
	 * @param int   $post_id Post.
	 * @param bool  $single  Single.
	 * @return mixed
	 */
	private function fallback_ops_meta( $value, $post_id, $single ) {
		remove_filter( 'get_post_metadata', array( $this, 'fallback_uuid_meta' ), 10 );
		$migrated = '' !== (string) get_post_meta( $post_id, Attachments::META_SOURCE, true );
		$legacy   = $migrated ? '' : (string) get_post_meta( $post_id, 'uploadcare_url_modifiers', true );
		add_filter( 'get_post_metadata', array( $this, 'fallback_uuid_meta' ), 10, 4 );
		$ops = Blocks::without_bare_preview( $legacy );
		if ( '' === $ops ) {
			return $value;
		}
		return $single ? $ops : array( $ops );
	}
}
