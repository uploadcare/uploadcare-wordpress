<?php
/**
 * Attachment ↔ Uploadcare file mapping.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Post meta keys and helpers for attachments backed by Uploadcare files.
 */
class Attachments {

	const META_UUID      = '_uploadcare_uuid';
	const META_CDN_URL   = '_uploadcare_cdn_url';
	const META_OPS       = '_uploadcare_ops';
	const META_FILE_INFO = '_uploadcare_file_info';
	const META_SYNCED_AT = '_uploadcare_synced_at';
	const META_SOURCE    = '_uploadcare_source';
	const META_STATUS    = '_uploadcare_status'; // synced | pending | error | unlinked.
	const META_ERROR     = '_uploadcare_error';
	const META_LOCAL     = '_uploadcare_has_local'; // '1' if a local copy exists.
	const META_DISABLED  = '_uploadcare_delivery_disabled';

	/** Hooks. */
	public function register() {
		add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'prepare_for_js' ), 10, 2 );
		add_action( 'add_attachment', array( $this, 'on_add_attachment' ) );
	}

	// Lookups.

	/**
	 * @param int $attachment_id ID.
	 * @return string UUID or ''.
	 */
	public static function get_uuid( $attachment_id ) {
		return (string) get_post_meta( (int) $attachment_id, self::META_UUID, true );
	}

	/**
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public static function is_uploadcare( $attachment_id ) {
		return '' !== self::get_uuid( $attachment_id ) && 'unlinked' !== get_post_meta( (int) $attachment_id, self::META_STATUS, true );
	}

	/**
	 * Per-attachment base operations (e.g. from the cloud image editor).
	 *
	 * @param int $attachment_id ID.
	 * @return string e.g. "crop/300x300/10,10/-/enhance/50" (no leading -/).
	 */
	public static function get_ops( $attachment_id ) {
		return (string) get_post_meta( (int) $attachment_id, self::META_OPS, true );
	}

	/**
	 * @param int $attachment_id ID.
	 * @return array
	 */
	public static function get_file_info( $attachment_id ) {
		$info = get_post_meta( (int) $attachment_id, self::META_FILE_INFO, true );
		return is_array( $info ) ? $info : array();
	}

	/**
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public static function is_delivery_disabled( $attachment_id ) {
		return (bool) get_post_meta( (int) $attachment_id, self::META_DISABLED, true );
	}

	/**
	 * Find the attachment for a UUID.
	 *
	 * @param string $uuid UUID.
	 * @return int 0 if none.
	 */
	public static function get_id_by_uuid( $uuid ) {
		$uuid = strtolower( trim( (string) $uuid ) );
		if ( ! preg_match( '/^[0-9a-f-]{36}$/', $uuid ) ) {
			return 0;
		}
		$cache_key = 'uc_id_' . $uuid;
		$cached    = wp_cache_get( $cache_key, 'uploadcare' );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::META_UUID, $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_set( $cache_key, $id, 'uploadcare', HOUR_IN_SECONDS );
		return $id;
	}

	/**
	 * Count attachments by Uploadcare status.
	 *
	 * @return array{total:int,synced:int,pending:int,error:int,not_synced:int}
	 */
	public static function counts() {
		global $wpdb;
		// Only real attachments: not leftover rows of deleted posts, and not WordPress's temporary
		// plugin/theme upload attachments (context "upgrader"), which are deleted after installing.
		$real = "p.post_type = 'attachment' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} c WHERE c.post_id = p.ID AND c.meta_key = '_wp_attachment_context' AND c.meta_value = 'upgrader' )";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $real is a fixed SQL fragment.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$real}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value AS status, COUNT(*) AS n FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND {$real} GROUP BY m.meta_value", self::META_STATUS ), ARRAY_A );
		// phpcs:enable
		$counts = array(
			'total'   => $total,
			'synced'  => 0,
			'pending' => 0,
			'error'   => 0,
		);
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['n'];
			}
		}
		$counts['not_synced'] = max( 0, $total - $counts['synced'] - $counts['pending'] - $counts['error'] );
		return $counts;
	}

	// Linking.

	/**
	 * Normalise an Uploadcare REST/Upload API file info payload into the compact array we store.
	 *
	 * @param array $info File info from REST (/files/{uuid}/) or from the uploader's fileInfo.
	 * @return array
	 */
	public static function normalize_file_info( array $info ) {
		$image = array();
		if ( isset( $info['content_info']['image'] ) && is_array( $info['content_info']['image'] ) ) {
			$image = $info['content_info']['image'];
		} elseif ( isset( $info['imageInfo'] ) && is_array( $info['imageInfo'] ) ) {
			$image = $info['imageInfo'];
		} elseif ( isset( $info['image_info'] ) && is_array( $info['image_info'] ) ) {
			$image = $info['image_info'];
		}
		$video = array();
		if ( isset( $info['content_info']['video'] ) && is_array( $info['content_info']['video'] ) ) {
			$video = $info['content_info']['video'];
		} elseif ( isset( $info['videoInfo'] ) && is_array( $info['videoInfo'] ) ) {
			$video = $info['videoInfo'];
		}
		$mime = '';
		if ( ! empty( $info['mime_type'] ) ) {
			$mime = $info['mime_type'];
		} elseif ( ! empty( $info['mimeType'] ) ) {
			$mime = $info['mimeType'];
		} elseif ( isset( $info['content_info']['mime']['mime'] ) ) {
			$mime = $info['content_info']['mime']['mime'];
		}
		$name = '';
		foreach ( array( 'original_filename', 'originalFilename', 'name', 'filename' ) as $k ) {
			if ( ! empty( $info[ $k ] ) ) {
				$name = (string) $info[ $k ];
				break;
			}
		}
		return array(
			'uuid'              => isset( $info['uuid'] ) ? strtolower( (string) $info['uuid'] ) : '',
			'original_filename' => sanitize_file_name( $name ),
			'size'              => isset( $info['size'] ) ? (int) $info['size'] : 0,
			'mime_type'         => sanitize_mime_type( (string) $mime ),
			'is_image'          => ! empty( $info['is_image'] ) || ! empty( $info['isImage'] ) || ! empty( $image ),
			'width'             => isset( $image['width'] ) ? (int) $image['width'] : 0,
			'height'            => isset( $image['height'] ) ? (int) $image['height'] : 0,
			'format'            => isset( $image['format'] ) ? sanitize_text_field( (string) $image['format'] ) : '',
			'orientation'       => isset( $image['orientation'] ) ? (int) $image['orientation'] : 0,
			'video'             => $video ? array(
				'width'    => self::video_dimension( $video, 'width' ),
				'height'   => self::video_dimension( $video, 'height' ),
				'duration' => isset( $video['duration'] ) ? (int) $video['duration'] : 0,
				'format'   => isset( $video['format'] ) ? sanitize_text_field( (string) $video['format'] ) : '',
			) : array(),
			'datetime_uploaded' => isset( $info['datetime_uploaded'] ) ? sanitize_text_field( (string) $info['datetime_uploaded'] ) : '',
			'metadata'          => isset( $info['metadata'] ) && is_array( $info['metadata'] ) ? array_map( 'sanitize_text_field', $info['metadata'] ) : array(),
		);
	}

	/**
	 * Video width/height across API shapes: v0.7 lists streams in content_info.video.video[]; older/upload shapes are flat.
	 *
	 * @param array  $video Video info.
	 * @param string $key   width|height.
	 * @return int
	 */
	private static function video_dimension( array $video, $key ) {
		if ( isset( $video['video'][0][ $key ] ) ) {
			return (int) $video['video'][0][ $key ];
		}
		if ( isset( $video['video'][ $key ] ) ) {
			return (int) $video['video'][ $key ];
		}
		return isset( $video[ $key ] ) ? (int) $video[ $key ] : 0;
	}

	/**
	 * Link an existing attachment to an Uploadcare file.
	 *
	 * @param int    $attachment_id ID.
	 * @param array  $file_info     Normalised (or raw) file info; must contain uuid.
	 * @param string $source        uploader|sync|import|legacy|webhook.
	 * @param string $ops           Base operations.
	 * @return bool
	 */
	public static function link( $attachment_id, array $file_info, $source = 'sync', $ops = '' ) {
		$info = isset( $file_info['original_filename'], $file_info['is_image'] ) && ! isset( $file_info['content_info'] ) ? $file_info : self::normalize_file_info( $file_info );
		if ( empty( $info['uuid'] ) ) {
			return false;
		}
		$attachment_id = (int) $attachment_id;
		if ( ! self::exists( $attachment_id ) ) {
			return false; // Deleted meanwhile (e.g. while a sync was uploading): write nothing.
		}
		$cdn = CDN_URL::for( $info['uuid'], Settings::cdn_base() )->url();

		update_post_meta( $attachment_id, self::META_UUID, $info['uuid'] );
		update_post_meta( $attachment_id, self::META_CDN_URL, $cdn );
		update_post_meta( $attachment_id, self::META_FILE_INFO, $info );
		update_post_meta( $attachment_id, self::META_SYNCED_AT, time() );
		update_post_meta( $attachment_id, self::META_SOURCE, sanitize_key( $source ) );
		update_post_meta( $attachment_id, self::META_STATUS, 'synced' );
		delete_post_meta( $attachment_id, self::META_ERROR );
		if ( '' !== $ops ) {
			update_post_meta( $attachment_id, self::META_OPS, $ops );
		}
		wp_cache_delete( 'uc_id_' . $info['uuid'], 'uploadcare' );

		// Make sure WP knows the image dimensions even without a local file.
		$meta = wp_get_attachment_metadata( $attachment_id );
		$meta = is_array( $meta ) ? $meta : array();
		if ( $info['is_image'] && $info['width'] && $info['height'] ) {
			if ( empty( $meta['width'] ) || empty( $meta['height'] ) ) {
				$meta['width']  = $info['width'];
				$meta['height'] = $info['height'];
			}
		}
		if ( empty( $meta['file'] ) ) {
			$meta['file'] = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		}
		$meta['uploadcare'] = array(
			'uuid'    => $info['uuid'],
			'cdn_url' => $cdn,
		);
		wp_update_attachment_metadata( $attachment_id, $meta );

		/**
		 * Fires after an attachment is linked to an Uploadcare file.
		 *
		 * @param int    $attachment_id Attachment ID.
		 * @param array  $info          Normalised file info.
		 * @param string $source        Source.
		 */
		// First file on an unverified site: check which CDN host serves it before any URL is built.
		Settings::verify_cdn_host_from_file( (string) $info['uuid'] );
		do_action( 'uploadcare_attachment_linked', $attachment_id, $info, $source );
		return true;
	}

	/**
	 * How many other attachments point at the same Uploadcare file.
	 *
	 * @param string $uuid       UUID.
	 * @param int    $exclude_id Attachment to ignore.
	 * @return int
	 */
	public static function uuid_reference_count( $uuid, $exclude_id = 0 ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id != %d", self::META_UUID, $uuid, (int) $exclude_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Remove the Uploadcare link (keeps the attachment and any local file).
	 *
	 * @param int  $attachment_id ID.
	 * @param bool $delete_remote Also delete from Uploadcare.
	 * @return true|WP_Error
	 */
	public static function unlink( $attachment_id, $delete_remote = false ) {
		$attachment_id = (int) $attachment_id;
		$uuid          = self::get_uuid( $attachment_id );
		if ( '' === $uuid ) {
			return true;
		}
		// Only delete the remote file when no other attachment still uses it.
		if ( $delete_remote && 0 === self::uuid_reference_count( $uuid, $attachment_id ) ) {
			$result = API_Client::from_settings()->delete_file( $uuid );
			if ( is_wp_error( $result ) && 'uploadcare_not_found' !== $result->get_error_code() ) {
				return $result;
			}
		}
		foreach ( array( self::META_UUID, self::META_CDN_URL, self::META_OPS, self::META_FILE_INFO, self::META_SYNCED_AT, self::META_SOURCE, self::META_ERROR, self::META_DISABLED ) as $key ) {
			delete_post_meta( $attachment_id, $key );
		}
		if ( ! self::exists( $attachment_id ) ) {
			wp_cache_delete( 'uc_id_' . $uuid, 'uploadcare' );
			return true;
		}
		update_post_meta( $attachment_id, self::META_STATUS, 'unlinked' );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) && isset( $meta['uploadcare'] ) ) {
			unset( $meta['uploadcare'] );
			wp_update_attachment_metadata( $attachment_id, $meta );
		}
		wp_cache_delete( 'uc_id_' . $uuid, 'uploadcare' );
		do_action( 'uploadcare_attachment_unlinked', $attachment_id, $uuid );
		return true;
	}

	/**
	 * Mark a sync error.
	 *
	 * @param int    $attachment_id ID.
	 * @param string $message       Message.
	 */
	public static function mark_error( $attachment_id, $message ) {
		if ( ! self::exists( (int) $attachment_id ) ) {
			return;
		}
		update_post_meta( (int) $attachment_id, self::META_STATUS, 'error' );
		update_post_meta( (int) $attachment_id, self::META_ERROR, sanitize_text_field( $message ) );
	}

	/** Extensions that are never written to the server, whatever the upload_mimes filter says. */
	const BLOCKED_EXTENSIONS = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps', 'pgif', 'shtml', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx', 'jsp', 'jspx', 'exe', 'dll', 'so', 'bat', 'cmd', 'com', 'vbs', 'htaccess', 'htpasswd', 'ini' );

	/**
	 * Check a file name against WordPress's allowed upload types (for the current user) and a hard block list.
	 *
	 * @param string $filename File name as reported by Uploadcare or the client.
	 * @return array{filename:string,ext:string,type:string}|WP_Error Safe file name, extension and MIME type.
	 */
	public static function validate_file_type( $filename ) {
		$raw  = strtolower( wp_basename( (string) $filename ) );
		$name = sanitize_file_name( (string) $filename );
		$ext  = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$base = strtolower( $name );
		// Check the name as submitted too: sanitize_file_name() rewrites shell.php.jpg to shell.php_.jpg.
		foreach ( self::BLOCKED_EXTENSIONS as $blocked ) {
			if ( false !== strpos( $raw, '.' . $blocked . '.' ) || substr( $raw, -strlen( '.' . $blocked ) ) === '.' . $blocked ) {
				return new WP_Error( 'uploadcare_file_type', __( 'This file type is not allowed for security reasons.', 'uploadcare' ), array( 'status' => 400 ) );
			}
		}
		if ( '' === $ext ) {
			return new WP_Error( 'uploadcare_file_type', __( 'Files without an extension are not allowed.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		foreach ( self::BLOCKED_EXTENSIONS as $blocked ) {
			// Also catch double extensions such as shell.php.jpg that some server configs execute.
			if ( $ext === $blocked || false !== strpos( $base, '.' . $blocked . '.' ) || '.' . $blocked === $base ) {
				return new WP_Error( 'uploadcare_file_type', __( 'This file type is not allowed for security reasons.', 'uploadcare' ), array( 'status' => 400 ) );
			}
		}
		$check = wp_check_filetype( $name, get_allowed_mime_types() );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			/* translators: %s: file extension */
			return new WP_Error( 'uploadcare_file_type', sprintf( __( 'Files of type .%s are not allowed on this site.', 'uploadcare' ), $ext ), array( 'status' => 400 ) );
		}
		return array(
			'filename' => $name,
			'ext'      => (string) $check['ext'],
			'type'     => (string) $check['type'],
		);
	}

	/**
	 * Create a brand-new attachment from an Uploadcare file.
	 *
	 * @param array $file_info Raw or normalised Uploadcare file info (must contain uuid).
	 * @param array $args      {
	 *   @type int    $post_parent   Parent post.
	 *   @type string $title         Title.
	 *   @type string $alt           Alt text.
	 *   @type string $caption       Caption.
	 *   @type string $description   Description.
	 *   @type string $ops           Base CDN ops (e.g. from cloud editor).
	 *   @type string $source        Source label.
	 *   @type bool   $download      Whether to keep a local copy (defaults to storage_mode setting).
	 * }
	 * @return int|WP_Error Attachment ID.
	 */
	public static function create_from_file_info( array $file_info, array $args = array() ) {
		$info = isset( $file_info['original_filename'], $file_info['is_image'] ) && ! isset( $file_info['content_info'] ) ? $file_info : self::normalize_file_info( $file_info );
		if ( empty( $info['uuid'] ) ) {
			return new WP_Error( 'uploadcare_invalid_file', __( 'File info is missing a UUID.', 'uploadcare' ) );
		}

		$existing = self::get_id_by_uuid( $info['uuid'] );
		if ( $existing && 'attachment' === get_post_type( $existing ) ) {
			return $existing;
		}

		$args = wp_parse_args(
			$args,
			array(
				'post_parent' => 0,
				'title'       => '',
				'alt'         => '',
				'caption'     => '',
				'description' => '',
				'ops'         => '',
				'source'      => 'uploader',
				'download'    => 'cdn_and_local' === Settings::get( 'storage_mode' ),
			)
		);

		$filename = $info['original_filename'] ? $info['original_filename'] : $info['uuid'];
		if ( ! pathinfo( $filename, PATHINFO_EXTENSION ) && $info['format'] ) {
			$filename .= '.' . strtolower( $info['format'] );
		}
		$valid = self::validate_file_type( $filename );
		if ( is_wp_error( $valid ) ) {
			Log::warning(
				'Rejected file type',
				array(
					'uuid'     => $info['uuid'],
					'filename' => $filename,
				)
			);
			return $valid;
		}
		$filename = $valid['filename'];
		// Trust WordPress's type for the extension, not the type reported for the content.
		$mime  = $valid['type'];
		$title = $args['title'] ? $args['title'] : preg_replace( '/\.[^.]+$/', '', $filename );
		$cdn   = CDN_URL::for( $info['uuid'], Settings::cdn_base() );
		if ( $args['ops'] ) {
			$cdn->raw( $args['ops'] );
		}

		$local_file = '';
		$has_local  = false;
		if ( $args['download'] ) {
			$downloaded = self::download_to_uploads( $cdn->url(), $filename, $info );
			if ( ! is_wp_error( $downloaded ) ) {
				$local_file = $downloaded;
				$has_local  = true;
			} else {
				Log::warning(
					'Local copy download failed',
					array(
						'uuid'  => $info['uuid'],
						'error' => $downloaded->get_error_message(),
					)
				);
			}
		}

		$postarr = array(
			'post_title'     => sanitize_text_field( $title ),
			'post_content'   => wp_kses_post( $args['description'] ),
			'post_excerpt'   => wp_kses_post( $args['caption'] ),
			'post_mime_type' => $mime,
			'post_status'    => 'inherit',
			'post_parent'    => (int) $args['post_parent'],
			'guid'           => $cdn->url( $filename ),
		);

		$GLOBALS['uploadcare_creating_attachment'] = true;
		$attachment_id                             = wp_insert_attachment( $postarr, $local_file ? $local_file : false, (int) $args['post_parent'], true );
		$GLOBALS['uploadcare_creating_attachment'] = false;
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		if ( ! $local_file ) {
			// Virtual attached file so core helpers (wp_attachment_is_image etc.) behave.
			update_post_meta( $attachment_id, '_wp_attached_file', 'uploadcare/' . $info['uuid'] . '/' . $filename );
		}
		update_post_meta( $attachment_id, self::META_LOCAL, $has_local ? '1' : '0' );

		if ( $args['alt'] ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $args['alt'] ) );
		}

		// Build attachment metadata.
		if ( $local_file && ! Settings::get( 'storage_local_thumbnails', false ) ) {
			add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 99 );
			add_filter( 'big_image_size_threshold', '__return_false', 99 );
		}
		$meta = array();
		if ( $local_file ) {
			self::load_admin_media_functions();
			$meta = wp_generate_attachment_metadata( $attachment_id, $local_file );
			$meta = is_array( $meta ) ? $meta : array();
		}
		if ( $local_file && ! Settings::get( 'storage_local_thumbnails', false ) ) {
			remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 99 );
			remove_filter( 'big_image_size_threshold', '__return_false', 99 );
		}
		if ( $info['is_image'] ) {
			$meta['width']  = ! empty( $meta['width'] ) ? $meta['width'] : $info['width'];
			$meta['height'] = ! empty( $meta['height'] ) ? $meta['height'] : $info['height'];
		}
		if ( empty( $meta['file'] ) ) {
			$meta['file'] = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		}
		if ( empty( $meta['sizes'] ) ) {
			$meta['sizes'] = array();
		}
		if ( ! empty( $info['video'] ) ) {
			$meta['width']  = $info['video']['width'];
			$meta['height'] = $info['video']['height'];
			$meta['length'] = $info['video']['duration'] ? (int) round( $info['video']['duration'] / 1000 ) : 0;
		}
		$meta['filesize'] = $info['size'];
		wp_update_attachment_metadata( $attachment_id, $meta );

		self::link( $attachment_id, $info, $args['source'], $args['ops'] );

		/**
		 * Fires after an attachment is created from an Uploadcare file.
		 *
		 * @param int   $attachment_id Attachment ID.
		 * @param array $info          Normalised file info.
		 * @param array $args          Args.
		 */
		do_action( 'uploadcare_attachment_created', $attachment_id, $info, $args );

		return $attachment_id;
	}

	/**
	 * Download a CDN file into the uploads directory.
	 *
	 * @param string $url      CDN URL (with ops if any).
	 * @param string $filename Desired filename.
	 * @param array  $info     Normalised info (for size cap).
	 * @return string|WP_Error Absolute path.
	 */
	public static function download_to_uploads( $url, $filename, array $info = array() ) {
		$max_bytes = (int) apply_filters( 'uploadcare_local_copy_max_bytes', 200 * MB_IN_BYTES );
		if ( ! empty( $info['size'] ) && $info['size'] > $max_bytes ) {
			return new WP_Error( 'uploadcare_too_large', __( 'File too large for a local copy.', 'uploadcare' ) );
		}
		self::load_admin_media_functions();
		$tmp = download_url( $url, 120 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		$valid = self::validate_file_type( $filename );
		if ( is_wp_error( $valid ) ) {
			wp_delete_file( $tmp );
			return $valid;
		}
		// Same content check WordPress applies to normal uploads (e.g. a "photo.jpg" that isn't an image).
		$real = wp_check_filetype_and_ext( $tmp, $valid['filename'] );
		if ( empty( $real['ext'] ) || empty( $real['type'] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'uploadcare_file_type', __( 'The file content does not match its type.', 'uploadcare' ) );
		}
		$safe_name  = ! empty( $real['proper_filename'] ) ? (string) $real['proper_filename'] : $valid['filename'];
		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'uploadcare_upload_dir', $upload_dir['error'] );
		}
		$filename = wp_unique_filename( $upload_dir['path'], $safe_name );
		$dest     = trailingslashit( $upload_dir['path'] ) . $filename;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $dest ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			if ( ! copy( $tmp, $dest ) ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'uploadcare_move_failed', __( 'Could not move the downloaded file into the uploads folder.', 'uploadcare' ) );
			}
			wp_delete_file( $tmp );
		}
		$stat = stat( dirname( $dest ) );
		if ( $stat ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			chmod( $dest, $stat['mode'] & 0000666 );
		}
		return $dest;
	}

	/**
	 * Restore a local copy for a CDN-only attachment.
	 *
	 * @param int $attachment_id ID.
	 * @return true|WP_Error
	 */
	public static function restore_local_copy( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$uuid          = self::get_uuid( $attachment_id );
		if ( '' === $uuid ) {
			return new WP_Error( 'uploadcare_not_linked', __( 'Attachment is not linked to Uploadcare.', 'uploadcare' ) );
		}
		$file = get_attached_file( $attachment_id );
		if ( $file && file_exists( $file ) ) {
			update_post_meta( $attachment_id, self::META_LOCAL, '1' );
			return true;
		}
		$info     = self::get_file_info( $attachment_id );
		$filename = ! empty( $info['original_filename'] ) ? $info['original_filename'] : wp_basename( (string) $file );
		$cdn      = CDN_URL::for( $uuid, Settings::cdn_base() );
		$ops      = self::get_ops( $attachment_id );
		if ( $ops ) {
			$cdn->raw( $ops );
		}
		$dest = self::download_to_uploads( $cdn->url(), $filename, $info );
		if ( is_wp_error( $dest ) ) {
			return $dest;
		}
		update_attached_file( $attachment_id, $dest );
		update_post_meta( $attachment_id, self::META_LOCAL, '1' );
		self::load_admin_media_functions();
		$meta = wp_generate_attachment_metadata( $attachment_id, $dest );
		if ( is_array( $meta ) ) {
			$meta['uploadcare'] = array(
				'uuid'    => $uuid,
				'cdn_url' => CDN_URL::for( $uuid, Settings::cdn_base() )->url(),
			);
			wp_update_attachment_metadata( $attachment_id, $meta );
		}
		return true;
	}

	/**
	 * Delete the local file(s) of an attachment that is safely stored on Uploadcare (offload).
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public static function remove_local_copy( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( ! self::is_uploadcare( $attachment_id ) ) {
			return false;
		}
		$file = get_attached_file( $attachment_id, true );
		if ( ! $file || ! file_exists( $file ) ) {
			update_post_meta( $attachment_id, self::META_LOCAL, '0' );
			return true;
		}
		$meta = wp_get_attachment_metadata( $attachment_id );
		$dir  = dirname( $file );
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					wp_delete_file( $dir . '/' . $size['file'] );
				}
			}
			$meta['sizes'] = array();
		}
		// WordPress keeps the pre-"-scaled" original of large images; remove it too.
		$original = wp_get_original_image_path( $attachment_id, true );
		if ( $original && $original !== $file ) {
			wp_delete_file( $original );
		}
		if ( is_array( $meta ) ) {
			$meta = array_diff_key( $meta, array( 'original_image' => true ) );
		}
		wp_delete_file( $file );
		$info     = self::get_file_info( $attachment_id );
		$filename = ! empty( $info['original_filename'] ) ? $info['original_filename'] : wp_basename( $file );
		update_post_meta( $attachment_id, '_wp_attached_file', 'uploadcare/' . self::get_uuid( $attachment_id ) . '/' . $filename );
		if ( is_array( $meta ) ) {
			$meta['file'] = 'uploadcare/' . self::get_uuid( $attachment_id ) . '/' . $filename;
			wp_update_attachment_metadata( $attachment_id, $meta );
		}
		update_post_meta( $attachment_id, self::META_LOCAL, '0' );
		return true;
	}

	// Hooks.

	/**
	 * When an attachment is deleted in WP, optionally delete the Uploadcare file.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function on_delete_attachment( $post_id ) {
		Sync::forget( (int) $post_id );
		$uuid = self::get_uuid( $post_id );
		if ( '' === $uuid ) {
			return;
		}
		wp_cache_delete( 'uc_id_' . $uuid, 'uploadcare' );
		/**
		 * Whether to delete the remote file when the attachment is deleted.
		 *
		 * @param bool   $delete  Default from settings.
		 * @param int    $post_id Attachment ID.
		 * @param string $uuid    UUID.
		 */
		if ( ! apply_filters( 'uploadcare_delete_remote_on_delete', (bool) Settings::get( 'sync_delete_remote' ), $post_id, $uuid ) ) {
			return;
		}
		// Another attachment may share the UUID (imports); only delete if this is the last reference.
		if ( self::uuid_reference_count( $uuid, $post_id ) > 0 ) {
			return;
		}
		$result = API_Client::from_settings()->delete_file( $uuid );
		if ( is_wp_error( $result ) ) {
			Log::warning(
				'Remote delete failed',
				array(
					'uuid'  => $uuid,
					'error' => $result->get_error_message(),
				)
			);
		} else {
			Log::info( 'Remote file deleted', array( 'uuid' => $uuid ) );
		}
	}

	/**
	 * Queue auto-sync for files uploaded through non-Uploadcare paths.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function on_add_attachment( $post_id ) {
		if ( self::get_uuid( $post_id ) || ! Settings::get( 'sync_auto_new_uploads' ) || ! Settings::is_connected() ) {
			return;
		}
		if ( self::is_temporary( $post_id ) ) {
			return; // A plugin or theme zip being installed, not media.
		}
		if ( ! empty( $GLOBALS['uploadcare_creating_attachment'] ) ) {
			return;
		}
		Sync::queue( array( (int) $post_id ), 'auto' );
	}

	/**
	 * Whether the attachment still exists. Reads the database directly: a long-running request
	 * (such as a sync uploading a large file) may hold a cached copy of a post deleted meanwhile.
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public static function exists( $attachment_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must bypass the object cache.
		return $attachment_id > 0 && 'attachment' === $wpdb->get_var( $wpdb->prepare( "SELECT post_type FROM {$wpdb->posts} WHERE ID = %d", (int) $attachment_id ) );
	}

	/**
	 * WordPress's temporary attachment for a plugin or theme zip uploaded to be installed.
	 * It is deleted once the install finishes, so it must never be synced.
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public static function is_temporary( $attachment_id ) {
		return 'upgrader' === get_post_meta( (int) $attachment_id, '_wp_attachment_context', true );
	}

	/**
	 * IDs of real, synced attachments.
	 *
	 * @return int[]
	 */
	public static function synced_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bulk lookup for queueing; must be fresh.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment' WHERE m.meta_key = %s AND m.meta_value = 'synced'", self::META_STATUS ) );
		return array_map( 'intval', $ids );
	}

	/** Option recording that leftover rows of deleted attachments were cleaned up. */
	const ORPHANS_CLEANED_OPTION = 'uploadcare_orphans_cleaned';

	/**
	 * Delete Uploadcare metadata left behind by attachments that no longer exist.
	 * Earlier builds could write it after an attachment was deleted (see link()).
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_orphaned_meta() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off cleanup of rows with no post.
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE m FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.ID IS NULL AND m.meta_key LIKE %s", $wpdb->esc_like( '_uploadcare_' ) . '%' ) );
		update_option( self::ORPHANS_CLEANED_OPTION, '1', false );
		return $deleted;
	}

	/**
	 * UUID of any linked attachment, or ''.
	 *
	 * @return string
	 */
	public static function any_uuid() {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::META_UUID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'no_found_rows'  => true,
			)
		);
		return $ids ? self::get_uuid( (int) $ids[0] ) : '';
	}

	/**
	 * Whether the Uploadcare image editor can edit this attachment (a raster image on the CDN).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_editable( $attachment_id ) {
		$delivery = Plugin::instance()->get( 'delivery' );
		return '' !== self::get_uuid( $attachment_id ) && $delivery && $delivery->is_transformable_image( $attachment_id );
	}

	/**
	 * Load the admin helpers that metadata generation needs. REST requests, cron and webhooks
	 * don't load them: wp_generate_attachment_metadata() lives in image.php, video and audio
	 * metadata in media.php, and download_url() in file.php.
	 */
	public static function load_admin_media_functions() {
		foreach ( array( 'image', 'media', 'file' ) as $file ) {
			require_once ABSPATH . 'wp-admin/includes/' . $file . '.php';
		}
	}

	/**
	 * Expose Uploadcare data to the media modal / JS.
	 *
	 * @param array    $response   Response.
	 * @param \WP_Post $attachment Attachment.
	 * @return array
	 */
	public function prepare_for_js( $response, $attachment ) {
		$uuid                   = self::get_uuid( $attachment->ID );
		$response['uploadcare'] = array(
			'uuid'      => $uuid,
			'status'    => (string) get_post_meta( $attachment->ID, self::META_STATUS, true ),
			'cdnUrl'    => $uuid ? CDN_URL::for( $uuid, Settings::cdn_base() )->url() : '',
			'ops'       => self::get_ops( $attachment->ID ),
			'hasLocal'  => '0' !== (string) get_post_meta( $attachment->ID, self::META_LOCAL, true ),
			'error'     => (string) get_post_meta( $attachment->ID, self::META_ERROR, true ),
			'disabled'  => self::is_delivery_disabled( $attachment->ID ),
			'editable'  => self::is_editable( $attachment->ID ),
			'dashboard' => $uuid ? sprintf( 'https://app.uploadcare.com/projects/%s/files/%s/', rawurlencode( Settings::get( 'public_key' ) ), $uuid ) : '',
		);
		return $response;
	}
}
