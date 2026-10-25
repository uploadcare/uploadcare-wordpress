<?php
/**
 * REST API: /wp-json/uploadcare/v1/*
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * All admin/editor interactions go through here. Every route checks capabilities;
 * cookie auth nonces are enforced by core (X-WP-Nonce).
 */
class REST_Controller {

	const NS = 'uploadcare/v1';

	/** Hooks. */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/** @return bool */
	public function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/** @return bool */
	public function can_upload() {
		return current_user_can( 'upload_files' );
	}

	/** @return bool */
	public function can_browse() {
		return current_user_can( Settings::browse_capability() );
	}

	/**
	 * @param WP_REST_Request $r Request.
	 * @return bool
	 */
	public function can_edit_attachment( WP_REST_Request $r ) {
		$id = (int) $r['id'];
		return $id && 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id );
	}

	/** Register routes. */
	public function routes() {
		$id_arg = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/connection/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test_connection' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'public_key' => array( 'type' => 'string' ),
					'secret_key' => array( 'type' => 'string' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/dashboard',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'dashboard' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NS,
			'/attachments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_attachments' ),
				'permission_callback' => array( $this, 'can_upload' ),
				'args'                => array(
					'files'   => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'object' ),
					),
					'post_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);

		foreach ( array( 'sync', 'unlink', 'restore', 'offload', 'toggle-delivery', 'ops' ) as $action ) {
			register_rest_route(
				self::NS,
				'/attachments/(?P<id>\d+)/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'attachment_action' ),
					'permission_callback' => array( $this, 'can_edit_attachment' ),
					'args'                => $id_arg,
				)
			);
		}

		register_rest_route(
			self::NS,
			'/attachments/(?P<id>\d+)/video-status',
			array(
				'methods'             => WP_REST_Server::READABLE . ', ' . WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'video_status' ),
				'permission_callback' => array( $this, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);

		register_rest_route(
			self::NS,
			'/attachments/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_attachment' ),
				'permission_callback' => array( $this, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);

		register_rest_route(
			self::NS,
			'/sync/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'sync_status' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		foreach ( array( 'start', 'run', 'stop', 'retry', 'offload-all', 'restore-all' ) as $action ) {
			register_rest_route(
				self::NS,
				'/sync/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'sync_action' ),
					'permission_callback' => array( $this, 'can_manage' ),
				)
			);
		}

		register_rest_route(
			self::NS,
			'/files',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_files' ),
				'permission_callback' => array( $this, 'can_browse' ),
				'args'                => array(
					'next'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'limit' => array(
						'type'    => 'integer',
						'default' => 60,
						'minimum' => 1,
						'maximum' => 200,
					),
					'type'  => array(
						'type'    => 'string',
						'default' => 'all',
						'enum'    => array( 'all', 'image', 'video', 'document' ),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/files/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_files' ),
				'permission_callback' => array( $this, 'can_browse' ),
				'args'                => array(
					'uuids' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'string' ),
						'maxItems' => 100,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/signature',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'signature' ),
				'permission_callback' => array( $this, 'can_upload' ),
			)
		);

		register_rest_route(
			self::NS,
			'/url',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'preview_url' ),
				'permission_callback' => array( $this, 'can_upload' ),
				'args'                => array(
					'id'    => array(
						'type'     => 'integer',
						'required' => true,
					),
					'ops'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'width' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/log',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_log' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear_log' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/webhooks/setup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'setup_webhooks' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'enable' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
	}

	// Settings.

	/** @return array */
	public function get_settings() {
		return array(
			'settings' => Settings::mask( Settings::get_all() ),
			'defaults' => Settings::defaults(),
			'meta'     => $this->settings_meta(),
		);
	}

	/** @return array */
	private function settings_meta() {
		$sizes = array();
		foreach ( wp_get_registered_image_subsizes() as $name => $s ) {
			$sizes[] = array(
				'name'   => $name,
				'width'  => (int) $s['width'],
				'height' => (int) $s['height'],
				'crop'   => (bool) $s['crop'],
			);
		}
		return array(
			'version'         => UPLOADCARE_VERSION,
			'uploaderVersion' => UPLOADCARE_UPLOADER_VERSION,
			'cdnBase'         => Settings::cdn_base(),
			'imageSizes'      => $sizes,
			'webhookUrl'      => rest_url( self::NS . '/webhook' ),
			'locales'         => $this->available_locales(),
			'connected'       => Settings::is_connected(),
			'mediaTotal'      => (int) Attachments::counts()['total'],
			'onboarding'      => ! Settings::get( 'onboarding_completed' ) && ! Settings::is_connected(),
		);
	}

	/** @return string[] */
	private function available_locales() {
		$files = glob( UPLOADCARE_PATH . 'assets/vendor/uploader/locales/*.js' );
		$out   = array();
		foreach ( (array) $files as $f ) {
			$out[] = basename( $f, '.js' );
		}
		return $out;
	}

	/**
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function update_settings( WP_REST_Request $r ) {
		$values = (array) $r->get_json_params();
		$values = isset( $values['settings'] ) && is_array( $values['settings'] ) ? $values['settings'] : $values;
		$known  = array_keys( Settings::defaults() );
		$values = array_intersect_key( $values, array_flip( $known ) );

		// Masked secrets coming back from the UI mean "unchanged".
		foreach ( Settings::secret_keys() as $k ) {
			if ( isset( $values[ $k ] ) && false !== strpos( (string) $values[ $k ], '•' ) ) {
				unset( $values[ $k ] );
			}
		}
		$before = Settings::get_all();
		$saved  = Settings::update( $values );

		if ( $before['public_key'] !== $saved['public_key'] || $before['secret_key'] !== $saved['secret_key'] ) {
			$this->refresh_project_info();
			$saved = Settings::get_all();
		}
		do_action( 'uploadcare_settings_saved', $saved, $before );
		return array(
			'settings' => Settings::mask( $saved ),
			'meta'     => $this->settings_meta(),
		);
	}

	/** Re-fetch project name / autostore after key changes. */
	private function refresh_project_info() {
		$api = API_Client::from_settings();
		if ( ! $api->is_configured() ) {
			return;
		}
		$project = $api->get_project();
		if ( ! is_wp_error( $project ) ) {
			Settings::update(
				array(
					'project_name'      => isset( $project['name'] ) ? $project['name'] : '',
					'cdn_host_detected' => $this->detect_cdn_host( $api ),
				)
			);
		}
	}

	/**
	 * Detect the project's delivery host.
	 *
	 * Projects can serve from a custom CNAME, their own *.ucarecd.net subdomain, or the legacy ucarecdn.com.
	 * Not every project serves from its subdomain, so probe it with a real file before choosing it.
	 *
	 * @param API_Client $api Client.
	 * @return string
	 */
	private function detect_cdn_host( API_Client $api ) {
		$prefixed = CDN_URL::default_base_for_key( $api->public_key() );
		$list     = $api->list_files( array( 'limit' => 1 ) );
		if ( is_wp_error( $list ) || empty( $list['results'][0]['uuid'] ) ) {
			return $prefixed; // No files to probe; new projects serve from the subdomain.
		}
		$file     = $list['results'][0];
		$reported = ! empty( $file['original_file_url'] ) ? (string) wp_parse_url( $file['original_file_url'], PHP_URL_HOST ) : '';
		if ( $reported && ! CDN_URL::is_uploadcare_host( $reported ) ) {
			return 'https://' . $reported; // Custom CNAME.
		}
		$probe = wp_remote_head(
			$prefixed . '/' . $file['uuid'] . '/',
			array(
				'timeout'     => 10,
				'redirection' => 2,
			)
		);
		if ( ! is_wp_error( $probe ) && 200 === (int) wp_remote_retrieve_response_code( $probe ) ) {
			return $prefixed;
		}
		return $reported ? 'https://' . $reported : CDN_URL::DEFAULT_HOST;
	}

	/**
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function test_connection( WP_REST_Request $r ) {
		$pub    = (string) $r['public_key'];
		$secret = (string) $r['secret_key'];
		if ( '' === $pub ) {
			$pub = Settings::get( 'public_key' );
		}
		if ( '' === $secret || false !== strpos( $secret, '•' ) ) {
			$secret = Settings::get( 'secret_key' );
		}
		$api     = new API_Client( $pub, $secret, Settings::get( 'auth_scheme' ) );
		$project = $api->get_project();
		if ( is_wp_error( $project ) ) {
			return new WP_Error( $project->get_error_code(), $project->get_error_message(), array( 'status' => 400 ) );
		}
		if ( isset( $project['pub_key'] ) && $project['pub_key'] !== $pub ) {
			return new WP_Error( 'uploadcare_key_mismatch', __( 'The secret key belongs to a different project.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		return array(
			'ok'            => true,
			'project'       => isset( $project['name'] ) ? $project['name'] : '',
			'autostore'     => ! empty( $project['autostore_enabled'] ),
			'cdnHost'       => $this->detect_cdn_host( $api ),
			'projectCdn'    => CDN_URL::default_base_for_key( $pub ),
			'collaborators' => isset( $project['collaborators'] ) ? count( (array) $project['collaborators'] ) : 0,
		);
	}

	/** @return array */
	public function dashboard() {
		$counts = Attachments::counts();
		return array(
			'project'   => Settings::get( 'project_name' ),
			'connected' => Settings::is_connected(),
			'media'     => $counts,
			'queue'     => Sync::queue_counts(),
			'cdnBase'   => Settings::cdn_base(),
			'delivery'  => (bool) Settings::get( 'delivery_enabled' ),
		);
	}

	// Attachments.

	/**
	 * Create attachments from File Uploader output entries.
	 * Each file: { uuid, cdnUrl?, cdnUrlModifiers?, name?, alt? }. File info is always re-fetched server-side.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function create_attachments( WP_REST_Request $r ) {
		$files   = (array) $r['files'];
		$post_id = (int) $r['post_id'];
		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			$post_id = 0;
		}
		if ( count( $files ) > 100 ) {
			return new WP_Error( 'uploadcare_too_many', __( 'Too many files in one request.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		$api     = API_Client::from_settings();
		$created = array();
		$errors  = array();
		foreach ( $files as $file ) {
			$uuid = isset( $file['uuid'] ) ? strtolower( preg_replace( '/[^0-9a-f-]/i', '', (string) $file['uuid'] ) ) : '';
			if ( 36 !== strlen( $uuid ) ) {
				$errors[] = array(
					'uuid'    => $uuid,
					'message' => __( 'Invalid file ID.', 'uploadcare' ),
				);
				continue;
			}
			$ops = '';
			if ( ! empty( $file['cdnUrlModifiers'] ) ) {
				$ops = $this->sanitize_ops( (string) $file['cdnUrlModifiers'] );
			} elseif ( ! empty( $file['cdnUrl'] ) ) {
				$parts = CDN_URL::split( (string) $file['cdnUrl'] );
				$ops   = $parts ? implode( '/-/', $parts['ops'] ) : '';
			}

			$existing = Attachments::get_id_by_uuid( $uuid );
			if ( $existing ) {
				if ( '' !== $ops ) {
					update_post_meta( $existing, Attachments::META_OPS, $ops );
				}
				$created[] = wp_prepare_attachment_for_js( $existing );
				continue;
			}

			// Store (the uploader may use autostore=auto) and fetch authoritative info.
			if ( Settings::is_connected() ) {
				$api->store_file( $uuid );
				$info = $api->get_file( $uuid );
			} else {
				$info = new WP_Error( 'uploadcare_not_configured', '' );
			}
			if ( is_wp_error( $info ) ) {
				// Public-key-only installs can still create attachments from client-provided info.
				if ( empty( $file['fileInfo'] ) || ! is_array( $file['fileInfo'] ) ) {
					$errors[] = array(
						'uuid'    => $uuid,
						'message' => $info->get_error_message(),
					);
					continue;
				}
				$info         = $file['fileInfo'];
				$info['uuid'] = $uuid;
			}
			$id = Attachments::create_from_file_info(
				$info,
				array(
					'post_parent' => $post_id,
					'ops'         => $ops,
					'alt'         => isset( $file['alt'] ) ? (string) $file['alt'] : '',
					'source'      => 'uploader',
				)
			);
			if ( is_wp_error( $id ) ) {
				$errors[] = array(
					'uuid'    => $uuid,
					'message' => $id->get_error_message(),
				);
				continue;
			}
			$created[] = wp_prepare_attachment_for_js( $id );
		}
		return array(
			'attachments' => array_values( array_filter( $created ) ),
			'errors'      => $errors,
		);
	}

	/**
	 * Allow only well-formed op chains.
	 *
	 * @param string $ops Ops.
	 * @return string
	 */
	private function sanitize_ops( $ops ) {
		return CDN_URL::sanitize_ops( $ops );
	}

	/**
	 * @param WP_REST_Request $r Request.
	 * @return array
	 */
	public function get_attachment( WP_REST_Request $r ) {
		$id = (int) $r['id'];
		return array(
			'attachment' => wp_prepare_attachment_for_js( $id ),
			'fileInfo'   => Attachments::get_file_info( $id ),
		);
	}

	/**
	 * Per-attachment actions.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function attachment_action( WP_REST_Request $r ) {
		$id     = (int) $r['id'];
		$action = basename( $r->get_route() );
		switch ( $action ) {
			case 'sync':
				$res = Sync::push( $id );
				break;
			case 'unlink':
				$res = Attachments::unlink( $id, rest_sanitize_boolean( $r->get_param( 'delete_remote' ) ) );
				break;
			case 'restore':
				$res = Attachments::restore_local_copy( $id );
				break;
			case 'offload':
				$res = Attachments::remove_local_copy( $id ) ? true : new WP_Error( 'uploadcare_offload', __( 'This file is not on Uploadcare yet.', 'uploadcare' ) );
				break;
			case 'toggle-delivery':
				$disabled = ! Attachments::is_delivery_disabled( $id );
				if ( $disabled ) {
					update_post_meta( $id, Attachments::META_DISABLED, '1' );
				} else {
					delete_post_meta( $id, Attachments::META_DISABLED );
				}
				$res = true;
				break;
			case 'ops':
				$ops = $this->sanitize_ops( (string) $r->get_param( 'ops' ) );
				if ( '' === $ops ) {
					delete_post_meta( $id, Attachments::META_OPS );
				} else {
					update_post_meta( $id, Attachments::META_OPS, $ops );
				}
				$res = true;
				break;
			default:
				$res = new WP_Error( 'uploadcare_unknown_action', __( 'Unknown action.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			if ( ! is_array( $data ) || empty( $data['status'] ) ) {
				$res->add_data( array( 'status' => 400 ) );
			}
			return $res;
		}
		return array(
			'ok'         => true,
			'attachment' => wp_prepare_attachment_for_js( $id ),
		);
	}

	/**
	 * Adaptive streaming status for a video. POST re-checks the CDN now.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return array
	 */
	public function video_status( WP_REST_Request $r ) {
		$id     = (int) $r['id'];
		$status = 'POST' === $r->get_method() || 'unknown' === Video::hls_status( $id )
			? Plugin::instance()->get( 'video' )->probe( $id )
			: Video::hls_status( $id );
		return array(
			'streamable' => Video::is_streamable( $id ),
			'status'     => $status,
			'hlsUrl'     => Video::hls_url( $id ),
			'enabled'    => Video::enabled(),
		);
	}

	// Sync.

	/** @return array */
	public function sync_status() {
		return array(
			'media'        => Attachments::counts(),
			'queue'        => Sync::queue_counts(),
			'failures'     => Sync::recent_failures(),
			'cron'         => (bool) wp_next_scheduled( Sync::CRON_HOOK ),
			'cronDisabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}

	/**
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function sync_action( WP_REST_Request $r ) {
		$action = basename( $r->get_route() );
		$out    = array();
		switch ( $action ) {
			case 'start':
				Sync::purge_done();
				$out['queued'] = Sync::queue_all_unsynced();
				break;
			case 'run':
				// Browser-driven processing so sync progresses even when WP-Cron is unreliable.
				$out = Sync::process_batch( (int) Settings::get( 'sync_batch_size' ), 20 );
				break;
			case 'stop':
				Sync::clear_pending();
				break;
			case 'retry':
				$out['requeued'] = Sync::retry_failed();
				break;
			case 'offload-all':
			case 'restore-all':
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ids           = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'synced'", Attachments::META_STATUS ) );
				$out['queued'] = Sync::queue( array_map( 'intval', $ids ), 'bulk', 'offload-all' === $action ? 'offload' : 'restore' );
				break;
		}
		$out['status'] = $this->sync_status();
		return $out;
	}

	// Files (browse + import).

	/**
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function list_files( WP_REST_Request $r ) {
		$api  = API_Client::from_settings();
		$next = (string) $r['next'];
		if ( $next && 0 !== strpos( $next, API_Client::REST_BASE . '/files/' ) ) {
			return new WP_Error( 'uploadcare_bad_cursor', __( 'Invalid pagination cursor.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		$res = $next ? $api->list_files_next( $next ) : $api->list_files( array( 'limit' => (int) $r['limit'] ) );
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 502 ) );
			return $res;
		}
		$type  = (string) $r['type'];
		$items = array();
		foreach ( (array) $res['results'] as $f ) {
			$info = Attachments::normalize_file_info( $f );
			$kind = $info['is_image'] ? 'image' : ( 0 === strpos( $info['mime_type'], 'video/' ) ? 'video' : 'document' );
			if ( 'all' !== $type && $type !== $kind ) {
				continue;
			}
			$cdn     = CDN_URL::for( $info['uuid'], Settings::cdn_base() );
			$items[] = array(
				'uuid'       => $info['uuid'],
				'name'       => $info['original_filename'],
				'size'       => $info['size'],
				'mime'       => $info['mime_type'],
				'kind'       => $kind,
				'width'      => $info['width'],
				'height'     => $info['height'],
				'uploaded'   => $info['datetime_uploaded'],
				'thumb'      => $info['is_image'] ? $cdn->preview( 300, 300 )->format( 'auto' )->quality( 'lighter' )->url() : '',
				'url'        => CDN_URL::for( $info['uuid'], Settings::cdn_base() )->url( $info['original_filename'] ),
				'attachment' => Attachments::get_id_by_uuid( $info['uuid'] ),
			);
		}
		return array(
			'items' => $items,
			'next'  => isset( $res['next'] ) ? (string) $res['next'] : '',
			'total' => isset( $res['total'] ) ? (int) $res['total'] : 0,
		);
	}

	/**
	 * @param WP_REST_Request $r Request.
	 * @return array
	 */
	public function import_files( WP_REST_Request $r ) {
		$res = Sync::import( (array) $r['uuids'] );
		$out = array();
		foreach ( array_merge( $res['created'], $res['existing'] ) as $id ) {
			$out[] = wp_prepare_attachment_for_js( $id );
		}
		return array(
			'created'     => count( $res['created'] ),
			'existing'    => count( $res['existing'] ),
			'errors'      => $res['errors'],
			'attachments' => array_values( array_filter( $out ) ),
		);
	}

	/** @return array|WP_Error */
	public function signature() {
		if ( ! Settings::get( 'uploader_secure_uploads' ) ) {
			return new WP_Error( 'uploadcare_secure_disabled', __( 'Signed uploads are disabled.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		$sig = API_Client::from_settings()->secure_signature( 1800 );
		if ( ! $sig ) {
			return new WP_Error( 'uploadcare_no_secret', __( 'A secret key is required for signed uploads.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		return array(
			'secureSignature' => $sig['signature'],
			'secureExpire'    => (string) $sig['expire'],
		);
	}

	/**
	 * CDN URL preview for the editor (applies global ops + extra ops).
	 *
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function preview_url( WP_REST_Request $r ) {
		$id = (int) $r['id'];
		if ( ! current_user_can( 'edit_post', $id ) || ! Attachments::get_uuid( $id ) ) {
			return new WP_Error( 'uploadcare_not_found', __( 'Not found.', 'uploadcare' ), array( 'status' => 404 ) );
		}
		$delivery = Plugin::instance()->get( 'delivery' );
		$cdn      = $delivery->base_url( $id );
		$cdn->raw( $this->sanitize_ops( (string) $r['ops'] ) );
		$width = (int) $r['width'];
		if ( $width ) {
			$cdn->resize( $width );
		}
		$delivery->apply_global_ops( $cdn, $id, (bool) $width );
		return array( 'url' => $cdn->url( $delivery->filename_for( $id ) ) );
	}

	/** @return array */
	public function get_log() {
		return array( 'entries' => Log::entries() );
	}

	/** @return array */
	public function clear_log() {
		Log::clear();
		return array( 'ok' => true );
	}

	/**
	 * Register (or remove) webhooks on the Uploadcare project pointing at this site.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return array|WP_Error
	 */
	public function setup_webhooks( WP_REST_Request $r ) {
		return Plugin::instance()->get( 'webhooks' )->setup( rest_sanitize_boolean( $r['enable'] ) );
	}
}
