<?php
/**
 * Base case: connected settings, a fake Uploadcare API, and attachment helpers.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Integration;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Settings;
use WP_UnitTestCase;

abstract class Test_Case extends WP_UnitTestCase {

	/** @var array<int,array{method:string,url:string,args:array}> Outgoing HTTP calls. */
	protected $http_calls = array();

	/** @var array<int,array{0:string,1:callable|array}> URL regex → response. */
	protected $http_routes = array();

	public function set_up() {
		parent::set_up();
		Settings::update(
			array(
				'public_key'  => 'testpublickey',
				'secret_key'  => 'testsecretkey',
				'cdn_base'    => 'https://ucarecdn.com',
				'storage_mode' => 'cdn_only',
				'sync_auto_new_uploads' => false,
			)
		);
		$this->http_calls  = array();
		$this->http_routes = array();
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
		// Delivery and video only hook in when connected at load time; the keys were set after loading.
		uploadcare()->get( 'delivery' )->register();
		uploadcare()->get( 'video' )->register();
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		parent::tear_down();
	}

	/**
	 * Register a fake response.
	 *
	 * @param string         $pattern  Regex matched against "METHOD URL".
	 * @param array|callable $response Response array, or callable( $args, $url ) returning one.
	 */
	protected function route( $pattern, $response ) {
		$this->http_routes[] = array( $pattern, $response );
	}

	/** @return array */
	protected static function json( $data, $code = 200 ) {
		return array(
			'response' => array( 'code' => $code, 'message' => 'OK' ),
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => is_string( $data ) ? $data : wp_json_encode( $data ),
			'cookies'  => array(),
		);
	}

	/**
	 * pre_http_request handler: never let tests hit the network.
	 *
	 * @param mixed  $pre  Pre value.
	 * @param array  $args Args.
	 * @param string $url  URL.
	 * @return array
	 */
	public function fake_http( $pre, $args, $url ) {
		$method             = isset( $args['method'] ) ? strtoupper( $args['method'] ) : 'GET';
		$this->http_calls[] = compact( 'method', 'url', 'args' );
		foreach ( $this->http_routes as list( $pattern, $response ) ) {
			if ( preg_match( $pattern, $method . ' ' . $url ) ) {
				return is_callable( $response ) ? $response( $args, $url ) : $response;
			}
		}
		return self::json( array( 'detail' => 'Not found (no fake route for ' . $method . ' ' . $url . ')' ), 404 );
	}

	/**
	 * Calls matching a regex.
	 *
	 * @param string $pattern Regex on "METHOD URL".
	 * @return array
	 */
	protected function calls( $pattern ) {
		return array_values(
			array_filter(
				$this->http_calls,
				static function ( $c ) use ( $pattern ) {
					return (bool) preg_match( $pattern, $c['method'] . ' ' . $c['url'] );
				}
			)
		);
	}

	/**
	 * Create an attachment linked to a (fake) Uploadcare image.
	 *
	 * @param array $info Overrides.
	 * @return int
	 */
	protected function make_linked_image( array $info = array() ) {
		$info = array_merge(
			array(
				'uuid'              => wp_generate_uuid4(),
				'original_filename' => 'photo.jpg',
				'size'              => 120000,
				'mime_type'         => 'image/jpeg',
				'is_image'          => true,
				'width'             => 1600,
				'height'            => 1000,
				'format'            => 'JPEG',
				'orientation'       => 0,
				'video'             => array(),
				'datetime_uploaded' => '',
				'metadata'          => array(),
			),
			$info
		);
		$id = Attachments::create_from_file_info( $info, array( 'download' => false ) );
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		return $id;
	}
}
