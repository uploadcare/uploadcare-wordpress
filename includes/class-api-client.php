<?php
/**
 * Thin client for the Uploadcare REST API v0.7 and Upload API, built on the WP HTTP API.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * REST + Upload API client. No external dependencies.
 */
final class API_Client {

	const REST_BASE   = 'https://api.uploadcare.com';
	const UPLOAD_BASE = 'https://upload.uploadcare.com';
	const ACCEPT      = 'application/vnd.uploadcare-v0.7+json';

	/** @var string */
	private $public_key;

	/** @var string */
	private $secret_key;

	/** @var string */
	private $auth_scheme;

	/**
	 * @param string $public_key  Public key.
	 * @param string $secret_key  Secret key.
	 * @param string $auth_scheme 'simple' (Uploadcare.Simple) or 'signed' (HMAC-SHA1 request signing).
	 */
	public function __construct( $public_key, $secret_key, $auth_scheme = 'signed' ) {
		$this->public_key  = trim( (string) $public_key );
		$this->secret_key  = trim( (string) $secret_key );
		$this->auth_scheme = 'simple' === $auth_scheme ? 'simple' : 'signed';
	}

	/**
	 * Build from saved settings.
	 *
	 * @return self
	 */
	public static function from_settings() {
		$s = Settings::get_all();
		return new self( $s['public_key'], $s['secret_key'], $s['auth_scheme'] );
	}

	/** @return bool */
	public function is_configured() {
		return '' !== $this->public_key && '' !== $this->secret_key;
	}

	/** @return string */
	public function public_key() {
		return $this->public_key;
	}

	// REST API.

	/**
	 * GET /project/ — validates credentials and returns project info.
	 *
	 * @return array|WP_Error
	 */
	public function get_project() {
		return $this->request( 'GET', '/project/' );
	}

	/**
	 * GET /files/
	 *
	 * @param array $args removed, stored, limit, ordering, from, add_fields, include.
	 * @return array|WP_Error { results: [], next: string|null, previous, total, per_page }
	 */
	public function list_files( array $args = array() ) {
		$defaults = array(
			'removed'  => 'false',
			'stored'   => 'true',
			'limit'    => 100,
			'ordering' => '-datetime_uploaded',
		);
		$args     = wp_parse_args( $args, $defaults );
		foreach ( $args as $k => $v ) {
			if ( is_bool( $v ) ) {
				$args[ $k ] = $v ? 'true' : 'false';
			}
		}
		return $this->request( 'GET', '/files/', $args );
	}

	/**
	 * POST /files/search/ — search by text, metadata, tags, type, date or size.
	 *
	 * @param array  $body    Search conditions (at least one), e.g. {query, is_image, tags, sort}.
	 *                        A text `query` needs at least 4 characters.
	 * @param int    $limit   1–100.
	 * @param int    $offset  offset + limit may not exceed 1000.
	 * @param string $include_data 'appdata' or ''.
	 * @return array|WP_Error {results, total, next, previous, per_page}.
	 */
	public function search_files( array $body, $limit = 20, $offset = 0, $include_data = '' ) {
		$limit  = max( 1, min( self::SEARCH_MAX_LIMIT, (int) $limit ) );
		$offset = max( 0, min( self::SEARCH_MAX_WINDOW - $limit, (int) $offset ) );
		$query  = array(
			'limit'  => $limit,
			'offset' => $offset,
		);
		if ( 'appdata' === $include_data ) {
			$query['include'] = 'appdata';
		}
		return $this->request( 'POST', '/files/search/', $query, $body );
	}

	/** Search page size limit, and how far into the results search can page (offset + limit). */
	const SEARCH_MAX_LIMIT  = 100;
	const SEARCH_MAX_WINDOW = 1000;

	/**
	 * GET /files/{uuid}/tags/
	 *
	 * @param string $uuid UUID.
	 * @return string[]|WP_Error
	 */
	public function get_tags( $uuid ) {
		$res = $this->request( 'GET', '/files/' . $this->uuid( $uuid ) . '/tags/' );
		return is_wp_error( $res ) ? $res : array_values( (array) ( isset( $res['tags'] ) ? $res['tags'] : array() ) );
	}

	/**
	 * PUT /files/{uuid}/tags/ — replace every tag (an empty list clears them).
	 *
	 * @param string   $uuid UUID.
	 * @param string[] $tags Tags.
	 * @return array|WP_Error {tags, added, deleted}
	 */
	public function replace_tags( $uuid, array $tags ) {
		return $this->request( 'PUT', '/files/' . $this->uuid( $uuid ) . '/tags/', array(), array( 'tags' => self::clean_tags( $tags ) ) );
	}

	/**
	 * PATCH /files/{uuid}/tags/ — delete, then add.
	 *
	 * @param string   $uuid   UUID.
	 * @param string[] $add    Tags to add.
	 * @param string[] $delete Tags to remove.
	 * @return array|WP_Error {tags, added, deleted}
	 */
	public function update_tags( $uuid, array $add = array(), array $delete = array() ) {
		return $this->request(
			'PATCH',
			'/files/' . $this->uuid( $uuid ) . '/tags/',
			array(),
			array(
				'add'    => self::clean_tags( $add ),
				'delete' => self::clean_tags( $delete ),
			)
		);
	}

	/** Tag limits from the API. */
	const MAX_TAGS       = 50;
	const MAX_TAG_LENGTH = 100;

	/**
	 * Normalise tags the way the API stores them: lowercase, trimmed, only A-Z a-z 0-9 - _ .,
	 * at most 100 characters, no duplicates, at most 50.
	 *
	 * @param array $tags Tags.
	 * @return string[]
	 */
	public static function clean_tags( array $tags ) {
		$out = array();
		foreach ( $tags as $tag ) {
			$tag = strtolower( trim( (string) $tag ) );
			if ( '' === $tag || ! preg_match( '/^[a-z0-9._-]+$/', $tag ) || strlen( $tag ) > self::MAX_TAG_LENGTH ) {
				continue;
			}
			$out[ $tag ] = $tag;
		}
		return array_slice( array_values( $out ), 0, self::MAX_TAGS );
	}

	/** Add-ons the plugin may run. */
	const ADDONS = array( 'remove_bg' );

	/**
	 * POST /addons/{name}/execute/ — start an add-on job on a file.
	 *
	 * @param string $name   Add-on, e.g. remove_bg.
	 * @param string $uuid   Target file.
	 * @param array  $params Add-on parameters (optional).
	 * @return array|WP_Error {request_id}
	 */
	public function execute_addon( $name, $uuid, array $params = array() ) {
		if ( ! in_array( $name, self::ADDONS, true ) ) {
			return new WP_Error( 'uploadcare_unknown_addon', __( 'Unknown add-on.', 'uploadcare' ) );
		}
		$body = array( 'target' => $this->uuid( $uuid ) );
		if ( $params ) {
			$body['params'] = $params;
		}
		return $this->request( 'POST', '/addons/' . $name . '/execute/', array(), $body );
	}

	/**
	 * GET /addons/{name}/execute/status/?request_id=
	 *
	 * @param string $name       Add-on.
	 * @param string $request_id Job ID from execute_addon().
	 * @return array|WP_Error {status: in_progress|done|error|unknown, result: {file_id}}
	 */
	public function addon_status( $name, $request_id ) {
		if ( ! in_array( $name, self::ADDONS, true ) ) {
			return new WP_Error( 'uploadcare_unknown_addon', __( 'Unknown add-on.', 'uploadcare' ) );
		}
		return $this->request( 'GET', '/addons/' . $name . '/execute/status/', array( 'request_id' => (string) $request_id ) );
	}

	/**
	 * Follow a `next` URL from list_files().
	 *
	 * @param string $next_url Absolute URL.
	 * @return array|WP_Error
	 */
	public function list_files_next( $next_url ) {
		return $this->request( 'GET', $next_url );
	}

	/**
	 * GET /files/{uuid}/
	 *
	 * @param string $uuid   UUID.
	 * @param bool   $appdata Include add-on appdata.
	 * @return array|WP_Error
	 */
	public function get_file( $uuid, $appdata = false ) {
		$query = array( 'include' => 'appdata' );
		return $this->request( 'GET', '/files/' . $this->uuid( $uuid ) . '/', $appdata ? $query : array() );
	}

	/**
	 * PUT /files/{uuid}/storage/
	 *
	 * @param string $uuid UUID.
	 * @return array|WP_Error
	 */
	public function store_file( $uuid ) {
		return $this->request( 'PUT', '/files/' . $this->uuid( $uuid ) . '/storage/' );
	}

	/**
	 * DELETE /files/{uuid}/storage/
	 *
	 * @param string $uuid UUID.
	 * @return array|WP_Error
	 */
	public function delete_file( $uuid ) {
		return $this->request( 'DELETE', '/files/' . $this->uuid( $uuid ) . '/storage/' );
	}

	/**
	 * PUT /files/storage/ — batch store (max 100).
	 *
	 * @param string[] $uuids UUIDs.
	 * @return array|WP_Error
	 */
	public function store_files( array $uuids ) {
		return $this->request( 'PUT', '/files/storage/', array(), array_values( array_map( array( $this, 'uuid' ), $uuids ) ) );
	}

	/**
	 * DELETE /files/storage/ — batch delete (max 100).
	 *
	 * @param string[] $uuids UUIDs.
	 * @return array|WP_Error
	 */
	public function delete_files( array $uuids ) {
		return $this->request( 'DELETE', '/files/storage/', array(), array_values( array_map( array( $this, 'uuid' ), $uuids ) ) );
	}

	/**
	 * POST /files/local_copy/ — copy a file (optionally with CDN operations baked in) to a new UUID.
	 *
	 * @param string $source   UUID or CDN URL with operations.
	 * @param bool   $store    Store the copy.
	 * @param array  $metadata Metadata.
	 * @return array|WP_Error
	 */
	public function local_copy( $source, $store = true, array $metadata = array() ) {
		$body = array(
			'source' => $source,
			'store'  => $store ? 'true' : 'false',
		);
		if ( $metadata ) {
			$body['metadata'] = $metadata;
		}
		return $this->request( 'POST', '/files/local_copy/', array(), $body );
	}

	/**
	 * PUT /files/{uuid}/metadata/{key}/
	 *
	 * @param string $uuid  UUID.
	 * @param string $key   Key: [A-Za-z0-9_-]{1,64}.
	 * @param string $value Value, max 512 chars.
	 * @return array|WP_Error
	 */
	public function set_metadata( $uuid, $key, $value ) {
		$key = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key );
		return $this->request( 'PUT', '/files/' . $this->uuid( $uuid ) . '/metadata/' . $key . '/', array(), (string) $value );
	}

	/**
	 * GET /files/{uuid}/metadata/
	 *
	 * @param string $uuid UUID.
	 * @return array|WP_Error
	 */
	public function get_metadata( $uuid ) {
		return $this->request( 'GET', '/files/' . $this->uuid( $uuid ) . '/metadata/' );
	}

	/**
	 * GET /webhooks/
	 *
	 * @return array|WP_Error
	 */
	public function list_webhooks() {
		return $this->request( 'GET', '/webhooks/' );
	}

	/**
	 * POST /webhooks/
	 *
	 * @param string $target_url     Target URL.
	 * @param string $event          Event, e.g. file.uploaded, file.deleted, file.stored or file.info_updated
	 *                               (which also carries virus scan results; file.infected is deprecated).
	 * @param string $signing_secret Optional signing secret (max 32 chars).
	 * @param bool   $is_active      Active flag.
	 * @return array|WP_Error
	 */
	public function create_webhook( $target_url, $event, $signing_secret = '', $is_active = true ) {
		$body = array(
			'target_url' => $target_url,
			'event'      => $event,
			'is_active'  => (bool) $is_active,
			'version'    => '0.7',
		);
		if ( $signing_secret ) {
			$body['signing_secret'] = $signing_secret;
		}
		$body['is_active'] = $is_active ? 'true' : 'false';
		return $this->request( 'POST', '/webhooks/', array(), $body, true );
	}

	/**
	 * DELETE /webhooks/unsubscribe/
	 *
	 * @param string $target_url Target URL.
	 * @param string $event      Event.
	 * @return array|WP_Error
	 */
	public function delete_webhook( $target_url, $event ) {
		return $this->request(
			'DELETE',
			'/webhooks/unsubscribe/',
			array(),
			array(
				'target_url' => $target_url,
				'event'      => $event,
			),
			true
		);
	}

	/**
	 * PUT /webhooks/{id}/
	 *
	 * @param int   $id     Webhook id.
	 * @param array $fields target_url, event, is_active, signing_secret.
	 * @return array|WP_Error
	 */
	public function update_webhook( $id, array $fields ) {
		if ( isset( $fields['is_active'] ) ) {
			$fields['is_active'] = $fields['is_active'] ? 'true' : 'false';
		}
		return $this->request( 'PUT', '/webhooks/' . (int) $id . '/', array(), $fields, true );
	}

	/**
	 * Perform an authenticated REST request.
	 *
	 * @param string            $method HTTP method.
	 * @param string            $path   Path (starting with /) or absolute URL.
	 * @param array             $query  Query params.
	 * @param array|string|null $body   Body: array → JSON (or form-encoded when $form); string → JSON-encoded string.
	 * @param bool              $form   Send body as application/x-www-form-urlencoded.
	 * @return array|WP_Error Decoded JSON (array) or WP_Error. 2xx with empty body → array().
	 */
	public function request( $method, $path, array $query = array(), $body = null, $form = false ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'uploadcare_not_configured', __( 'Uploadcare API keys are not configured.', 'uploadcare' ) );
		}

		$url = 0 === strpos( $path, 'http' ) ? $path : self::REST_BASE . $path;
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query ) ), $url );
		}

		$json         = null;
		$content_type = $form ? 'application/x-www-form-urlencoded' : 'application/json';
		if ( null !== $body ) {
			$json = $form && is_array( $body ) ? http_build_query( $body, '', '&' ) : wp_json_encode( $body );
		}

		$headers = array(
			'Accept'       => self::ACCEPT,
			'Content-Type' => $content_type,
			'User-Agent'   => self::user_agent(),
		);

		$date                     = gmdate( 'D, d M Y H:i:s' ) . ' GMT';
		$headers['Date']          = $date;
		$headers['Authorization'] = $this->auth_header( $method, $url, $json, $date, $content_type );

		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 30,
		);
		if ( null !== $json ) {
			$args['body'] = $json;
		}

		/**
		 * Filter outgoing REST API request args.
		 *
		 * @param array  $args   wp_remote_request args.
		 * @param string $method Method.
		 * @param string $url    URL.
		 */
		$args = apply_filters( 'uploadcare_api_request_args', $args, $method, $url );

		$response = wp_remote_request( $url, $args );
		return $this->handle_response( $response, $url );
	}

	/**
	 * Build the Authorization header.
	 *
	 * @param string      $method Method.
	 * @param string      $url    Full URL.
	 * @param string|null $body   JSON body.
	 * @param string      $date   RFC 1123 date.
	 * @param string      $content_type Content type.
	 * @return string
	 */
	private function auth_header( $method, $url, $body, $date, $content_type = 'application/json' ) {
		if ( 'simple' === $this->auth_scheme ) {
			return 'Uploadcare.Simple ' . $this->public_key . ':' . $this->secret_key;
		}
		$uri = wp_parse_url( $url, PHP_URL_PATH );
		$q   = wp_parse_url( $url, PHP_URL_QUERY );
		if ( $q ) {
			$uri .= '?' . $q;
		}
		$content_md5 = md5( (string) $body );
		$sign_string = implode( "\n", array( $method, $content_md5, $content_type, $date, $uri ) );
		$signature   = hash_hmac( 'sha1', $sign_string, $this->secret_key );
		return 'Uploadcare ' . $this->public_key . ':' . $signature;
	}

	/**
	 * Normalise a WP HTTP response into array|WP_Error.
	 *
	 * @param array|WP_Error $response Response.
	 * @param string         $url      URL (for error context).
	 * @return array|WP_Error
	 */
	private function handle_response( $response, $url ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = '' !== $raw ? json_decode( $raw, true ) : array();

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		$detail = is_array( $data ) && isset( $data['detail'] ) ? (string) $data['detail'] : wp_remote_retrieve_response_message( $response );
		if ( 429 === $code ) {
			$retry = wp_remote_retrieve_header( $response, 'retry-after' );
			return new WP_Error(
				'uploadcare_throttled',
				$detail ? $detail : __( 'Request throttled.', 'uploadcare' ),
				array(
					'status'      => $code,
					'retry_after' => (int) $retry,
					'url'         => $url,
				)
			);
		}
		if ( 401 === $code || 403 === $code ) {
			return new WP_Error(
				'uploadcare_unauthorized',
				$detail ? $detail : __( 'Invalid Uploadcare API keys.', 'uploadcare' ),
				array(
					'status' => $code,
					'url'    => $url,
				)
			);
		}
		if ( 404 === $code ) {
			return new WP_Error(
				'uploadcare_not_found',
				$detail ? $detail : __( 'Not found.', 'uploadcare' ),
				array(
					'status' => $code,
					'url'    => $url,
				)
			);
		}
		return new WP_Error(
			'uploadcare_api_error',
			$detail ? $detail : sprintf( 'HTTP %d', $code ),
			array(
				'status' => $code,
				'url'    => $url,
				'body'   => $data,
			)
		);
	}

	// Upload API.

	/**
	 * POST /from_url/ — ask Uploadcare to fetch a file from a public URL (server-side migration).
	 *
	 * @param string $source_url Public URL.
	 * @param array  $args       filename, store ('auto'|'0'|'1'), metadata (array), check_URL_duplicates, save_URL_duplicates.
	 * @return array|WP_Error Either {type:'file_info', ...} (when a duplicate is found) or {type:'token', token}.
	 */
	public function upload_from_url( $source_url, array $args = array() ) {
		$body = array(
			'pub_key'              => $this->public_key,
			'source_url'           => $source_url,
			'store'                => isset( $args['store'] ) ? (string) $args['store'] : 'auto',
			'check_URL_duplicates' => ! empty( $args['check_URL_duplicates'] ) ? '1' : '0',
			'save_URL_duplicates'  => ! empty( $args['save_URL_duplicates'] ) ? '1' : '0',
		);
		if ( ! empty( $args['filename'] ) ) {
			$body['filename'] = $args['filename'];
		}
		if ( ! empty( $args['metadata'] ) && is_array( $args['metadata'] ) ) {
			foreach ( $args['metadata'] as $k => $v ) {
				$body[ 'metadata[' . preg_replace( '/[^A-Za-z0-9_\-]/', '', $k ) . ']' ] = (string) $v;
			}
		}
		$response = wp_remote_post(
			self::UPLOAD_BASE . '/from_url/',
			array(
				'timeout' => 30,
				'body'    => $body,
				'headers' => $this->upload_headers( array( 'User-Agent' => self::user_agent() ) ),
			)
		);
		return $this->handle_upload_response( $response );
	}

	/**
	 * GET /from_url/status/?token=
	 *
	 * @param string $token Token.
	 * @return array|WP_Error {status: 'progress'|'success'|'error'|'waiting'|'unknown', ...file info on success}
	 */
	public function upload_from_url_status( $token ) {
		$response = wp_remote_get(
			add_query_arg( 'token', rawurlencode( $token ), self::UPLOAD_BASE . '/from_url/status/' ),
			array(
				'timeout' => 20,
				'headers' => array( 'User-Agent' => self::user_agent() ),
			)
		);
		return $this->handle_upload_response( $response );
	}

	/** Files above this size use multipart upload (the direct endpoint caps at 100 MB; multipart needs > 10 MB). */
	const MULTIPART_THRESHOLD = 26214400; // 25 MiB.

	/** Multipart part size (minimum 5 MiB). */
	const MULTIPART_PART_SIZE = 5242880;

	/**
	 * Upload a local file. Small files go through POST /base/, large ones through multipart upload.
	 *
	 * @param string $file_path Absolute path.
	 * @param array  $args      filename, store, metadata.
	 * @return array|WP_Error {file: uuid}
	 */
	public function upload_file( $file_path, array $args = array() ) {
		if ( ! is_readable( $file_path ) ) {
			return new WP_Error( 'uploadcare_unreadable', __( 'File is not readable.', 'uploadcare' ) );
		}
		$size = (int) filesize( $file_path );
		if ( $size > self::MULTIPART_THRESHOLD ) {
			$uuid = $this->upload_multipart( $file_path, $args );
			return is_wp_error( $uuid ) ? $uuid : array( 'file' => $uuid );
		}
		$filename = ! empty( $args['filename'] ) ? $args['filename'] : wp_basename( $file_path );
		$fields   = $this->upload_fields( $args );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$contents                    = (string) file_get_contents( $file_path );
		list( $content_type, $body ) = self::multipart_body( $fields, array( 'file', $filename, self::mime_for( $filename ), $contents ) );

		$response = wp_remote_post(
			self::UPLOAD_BASE . '/base/',
			array(
				'timeout' => 120,
				'headers' => $this->upload_headers(
					array(
						'Content-Type' => $content_type,
						'User-Agent'   => self::user_agent(),
					)
				),
				'body'    => $body,
			)
		);
		return $this->handle_upload_response( $response );
	}

	/**
	 * Multipart upload: /multipart/start/ → PUT each part to its presigned URL → /multipart/complete/.
	 * Reads the file in 5 MiB chunks so memory use stays flat for large videos.
	 *
	 * @param string $file_path Absolute path.
	 * @param array  $args      filename, store, metadata.
	 * @return string|WP_Error UUID.
	 */
	public function upload_multipart( $file_path, array $args = array() ) {
		$size     = (int) filesize( $file_path );
		$filename = ! empty( $args['filename'] ) ? $args['filename'] : wp_basename( $file_path );
		$fields   = $this->upload_fields( $args );
		unset( $fields['UPLOADCARE_STORE'] );
		$fields['UPLOADCARE_STORE'] = isset( $args['store'] ) ? (string) $args['store'] : 'auto';
		$fields['filename']         = $filename;
		$fields['size']             = (string) $size;
		$fields['content_type']     = self::mime_for( $filename );
		$fields['part_size']        = (string) self::MULTIPART_PART_SIZE;

		list( $content_type, $body ) = self::multipart_body( $fields );
		$start                       = $this->handle_upload_response(
			wp_remote_post(
				self::UPLOAD_BASE . '/multipart/start/',
				array(
					'timeout' => 30,
					'headers' => $this->upload_headers(
						array(
							'Content-Type' => $content_type,
							'User-Agent'   => self::user_agent(),
						)
					),
					'body'    => $body,
				)
			)
		);
		if ( is_wp_error( $start ) ) {
			return $start;
		}
		if ( empty( $start['uuid'] ) || empty( $start['parts'] ) || ! is_array( $start['parts'] ) ) {
			return new WP_Error( 'uploadcare_multipart', __( 'Unexpected response when starting a multipart upload.', 'uploadcare' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a local file in chunks.
		$handle = fopen( $file_path, 'rb' );
		if ( ! $handle ) {
			return new WP_Error( 'uploadcare_unreadable', __( 'File is not readable.', 'uploadcare' ) );
		}
		try {
			foreach ( $start['parts'] as $i => $part_url ) {
				if ( ! wp_http_validate_url( $part_url ) ) {
					return new WP_Error( 'uploadcare_multipart', __( 'Invalid multipart upload URL.', 'uploadcare' ) );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$chunk = fread( $handle, self::MULTIPART_PART_SIZE );
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				$attempt = 0;
				do {
					$res  = wp_remote_request(
						$part_url,
						array(
							'method'  => 'PUT',
							'timeout' => 120,
							'headers' => array( 'Content-Type' => 'application/octet-stream' ),
							'body'    => $chunk,
						)
					);
					$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
					++$attempt;
				} while ( ( $code < 200 || $code >= 300 ) && $attempt < 3 );
				if ( $code < 200 || $code >= 300 ) {
					/* translators: %d: part number */
					return new WP_Error( 'uploadcare_multipart', sprintf( __( 'Uploading part %d failed.', 'uploadcare' ), $i + 1 ) );
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		list( $content_type, $body ) = self::multipart_body(
			array(
				'UPLOADCARE_PUB_KEY' => $this->public_key,
				'uuid'               => $start['uuid'],
			)
		);
		$done                        = $this->handle_upload_response(
			wp_remote_post(
				self::UPLOAD_BASE . '/multipart/complete/',
				array(
					'timeout' => 60,
					'headers' => $this->upload_headers(
						array(
							'Content-Type' => $content_type,
							'User-Agent'   => self::user_agent(),
						)
					),
					'body'    => $body,
				)
			)
		);
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return isset( $done['uuid'] ) ? (string) $done['uuid'] : (string) $start['uuid'];
	}

	/**
	 * Common Upload API form fields (key, store, metadata). Auth goes in upload_headers().
	 *
	 * @param array $args store, metadata.
	 * @return array<string,string>
	 */
	private function upload_fields( array $args ) {
		$fields = array(
			'UPLOADCARE_PUB_KEY' => $this->public_key,
			'UPLOADCARE_STORE'   => isset( $args['store'] ) ? (string) $args['store'] : 'auto',
		);
		if ( ! empty( $args['metadata'] ) && is_array( $args['metadata'] ) ) {
			foreach ( $args['metadata'] as $k => $v ) {
				$fields[ 'metadata[' . preg_replace( '/[^A-Za-z0-9_\-]/', '', $k ) . ']' ] = (string) $v;
			}
		}
		$tags = self::clean_tags( isset( $args['tags'] ) ? (array) $args['tags'] : Settings::upload_tags() );
		if ( $tags ) {
			$fields['tags'] = implode( ',', $tags );
		}
		return $fields;
	}

	/**
	 * Build a multipart/form-data body.
	 *
	 * @param array<string,string> $fields Fields.
	 * @param array|null           $file   [ field, filename, mime, contents ].
	 * @return array{0:string,1:string} [ content-type header, body ].
	 */
	private static function multipart_body( array $fields, $file = null ) {
		$boundary = 'uc' . wp_generate_password( 24, false );
		$body     = '';
		foreach ( $fields as $name => $value ) {
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
		}
		if ( $file ) {
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$file[0]}\"; filename=\"" . addslashes( $file[1] ) . "\"\r\nContent-Type: {$file[2]}\r\n\r\n{$file[3]}\r\n";
		}
		$body .= "--{$boundary}--\r\n";
		return array( 'multipart/form-data; boundary=' . $boundary, $body );
	}

	/**
	 * @param string $filename Filename.
	 * @return string MIME type.
	 */
	private static function mime_for( $filename ) {
		$ft = wp_check_filetype( $filename );
		return $ft['type'] ? $ft['type'] : 'application/octet-stream';
	}

	/** Upload API endpoints an upload token may call. Without /multipart/* large files fail; without /from_url/ URL and cloud sources fail. */
	const UPLOAD_SCOPE = array( '/base/', '/multipart/*', '/from_url/', '/group/' );

	/** Default upload token lifetime in seconds. */
	const TOKEN_TTL = 1800;

	/**
	 * Upload API access token: an HS256 JWT keyed with the raw SHA-256 digest of the secret key.
	 * Credentials are only checked when the project has signed uploads on, so sending one is harmless otherwise.
	 *
	 * @param int      $user_id WordPress user ID for the sub claim (0 for none, e.g. cron).
	 * @param int      $ttl     Lifetime in seconds; at most 24 hours.
	 * @param int|null $now     Issue time (for tests).
	 * @return string|null Token, or null without a secret key.
	 */
	public function auth_token( $user_id = 0, $ttl = self::TOKEN_TTL, $now = null ) {
		if ( '' === $this->secret_key ) {
			return null;
		}
		$iat     = null === $now ? time() : (int) $now;
		$payload = array(
			'iat' => $iat,
			'exp' => $iat + min( DAY_IN_SECONDS, max( 60, (int) $ttl ) ),
		);
		if ( $user_id > 0 ) {
			$payload['sub'] = (string) (int) $user_id;
		}
		$payload['uc'] = array( 'restrictions' => array( 'scope' => self::UPLOAD_SCOPE ) );
		$encode        = static function ( $data ) {
			return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url for the JWT.
		};
		$signing_input = $encode(
			(string) wp_json_encode(
				array(
					'alg' => 'HS256',
					'typ' => 'JWT',
				)
			)
		) . '.' . $encode( (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES ) );
		return $signing_input . '.' . $encode( hash_hmac( 'sha256', $signing_input, hash( 'sha256', $this->secret_key, true ), true ) );
	}

	/**
	 * Add the upload token to Upload API headers. Only one credential may be sent: with both a
	 * signature and a token, the API checks the signature and ignores the token.
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	private function upload_headers( array $headers ) {
		$token = $this->auth_token( function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 );
		if ( $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		return $headers;
	}

	/**
	 * Clear messages for Upload API token errors.
	 *
	 * @param string $code Upload API error_code.
	 * @return string '' for other errors.
	 */
	private static function token_error_message( $code ) {
		$messages = array(
			'AccessTokenInvalidError'      => __( 'Uploadcare rejected the upload token. Check the secret key in the plugin settings.', 'uploadcare' ),
			'AccessTokenExpiredError'      => __( 'The upload token expired. Try the upload again.', 'uploadcare' ),
			'ScopeForbiddenError'          => __( 'The upload token does not allow this kind of upload.', 'uploadcare' ),
			'OperationsLimitExceededError' => __( 'The upload token has no uploads left. Try the upload again.', 'uploadcare' ),
		);
		return isset( $messages[ $code ] ) ? $messages[ $code ] : '';
	}

	/**
	 * @param array|WP_Error $response Response.
	 * @return array|WP_Error
	 */
	private function handle_upload_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		if ( $code >= 200 && $code < 300 && is_array( $data ) ) {
			return $data;
		}
		$msg        = is_array( $data ) && isset( $data['error']['content'] ) ? $data['error']['content'] : ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : $raw );
		$error_code = is_array( $data ) && isset( $data['error']['error_code'] ) ? (string) $data['error']['error_code'] : '';
		$friendly   = self::token_error_message( $error_code );
		return new WP_Error(
			'' !== $friendly ? 'uploadcare_' . strtolower( (string) preg_replace( '/(?<!^)[A-Z]/', '_$0', $error_code ) ) : 'uploadcare_upload_error',
			'' !== $friendly ? $friendly : ( $msg ? $msg : sprintf( 'HTTP %d', $code ) ),
			array(
				'status'     => $code,
				'error_code' => $error_code,
			)
		);
	}

	/** @return string */
	public static function user_agent() {
		global $wp_version;
		return sprintf( 'UploadcareWordPress/%s (WordPress/%s; PHP/%s)', UPLOADCARE_VERSION, isset( $wp_version ) ? $wp_version : '?', PHP_VERSION );
	}

	/**
	 * Normalise a UUID (accept CDN URLs too).
	 *
	 * @param string $uuid UUID or CDN URL.
	 * @return string
	 */
	private function uuid( $uuid ) {
		if ( preg_match( '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', (string) $uuid, $m ) ) {
			return strtolower( $m[0] );
		}
		return (string) $uuid;
	}
}
