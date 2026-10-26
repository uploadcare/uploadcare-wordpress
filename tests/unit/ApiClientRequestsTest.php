<?php
/**
 * API client requests: tags, search and add-ons.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Tests\Unit;

use Brain\Monkey\Functions;
use Uploadcare\WP\API_Client;

class ApiClientRequestsTest extends Unit_Test_Case {

	/** @var array Captured requests. */
	private $requests = array();

	/** @var array Next response body. */
	private $response = array();

	protected function set_up() {
		parent::set_up();
		$this->requests = array();
		$this->response = array( 'tags' => array() );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( $data, $flags = 0 ) {
				return json_encode( $data, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args ) {
				$this->requests[] = array( $url, $args );
				return array( 'body' => json_encode( $this->response ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $r ) {
				return $r['body'];
			}
		);
		Functions\when( 'wp_remote_retrieve_response_message' )->justReturn( 'OK' );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	private function client() {
		return new API_Client( 'pub', 'secret' );
	}

	private function last() {
		list( $url, $args ) = end( $this->requests );
		return array(
			'method' => $args['method'],
			'path'   => (string) parse_url( $url, PHP_URL_PATH ), // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			'query'  => (string) parse_url( $url, PHP_URL_QUERY ), // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			'body'   => isset( $args['body'] ) ? json_decode( $args['body'], true ) : null,
		);
	}

	public function test_get_tags() {
		$this->response = array( 'tags' => array( 'cat', 'animal' ) );
		$uuid           = '01aba06a-465e-483b-b6c5-572fbb395cbc';
		$this->assertSame( array( 'cat', 'animal' ), $this->client()->get_tags( "https://ucarecdn.com/$uuid/" ) );
		$this->assertSame( array( 'GET', "/files/$uuid/tags/", '', null ), array_values( $this->last() ) );
	}

	public function test_replace_tags_puts_the_whole_set() {
		$this->client()->replace_tags( '01aba06a-465e-483b-b6c5-572fbb395cbc', array( 'Cat', ' cat ', 'bad tag', 'ok.v-1_x' ) );
		$req = $this->last();
		$this->assertSame( 'PUT', $req['method'] );
		$this->assertSame( array( 'tags' => array( 'cat', 'ok.v-1_x' ) ), $req['body'] );
	}

	public function test_update_tags_patches_add_and_delete() {
		$this->client()->update_tags( '01aba06a-465e-483b-b6c5-572fbb395cbc', array( 'dog' ), array( 'cat' ) );
		$req = $this->last();
		$this->assertSame( 'PATCH', $req['method'] );
		$this->assertSame( '/files/01aba06a-465e-483b-b6c5-572fbb395cbc/tags/', $req['path'] );
		$this->assertSame( array( 'add' => array( 'dog' ), 'delete' => array( 'cat' ) ), $req['body'] );
	}

	public function test_search_sends_paging_as_query_params_and_conditions_as_body() {
		$this->response = array( 'results' => array(), 'total' => 0 );
		$this->client()->search_files( array( 'query' => 'invoice', 'sort' => array( '-datetime_uploaded' ) ), 50, 50, 'appdata' );
		$req = $this->last();
		$this->assertSame( 'POST', $req['method'] );
		$this->assertSame( '/files/search/', $req['path'] );
		parse_str( $req['query'], $q );
		$this->assertSame( array( 'limit' => '50', 'offset' => '50', 'include' => 'appdata' ), $q );
		$this->assertSame( array( 'query' => 'invoice', 'sort' => array( '-datetime_uploaded' ) ), $req['body'] );
	}

	public function test_search_keeps_offset_plus_limit_within_1000() {
		$this->response = array( 'results' => array() );
		$this->client()->search_files( array( 'query' => 'invoice' ), 500, 900 );
		parse_str( $this->last()['query'], $q );
		$this->assertSame( '100', $q['limit'] );
		$this->assertLessThanOrEqual( 1000, (int) $q['limit'] + (int) $q['offset'] );
	}

	public function test_clean_tags_follows_the_api_rules() {
		$tags = array_merge( array( ' WordPress ', 'wordpress', 'example.com', 'has space', str_repeat( 'a', 101 ), '' ), array_map( 'strval', range( 1, 60 ) ) );
		$out  = API_Client::clean_tags( $tags );
		$this->assertSame( array( 'wordpress', 'example.com', '1' ), array_slice( $out, 0, 3 ) );
		$this->assertCount( 50, $out );
	}

	public function test_execute_addon_posts_the_target_and_params() {
		$this->response = array( 'request_id' => 'abc-123' );
		$res            = $this->client()->execute_addon( 'remove_bg', '01aba06a-465e-483b-b6c5-572fbb395cbc', array( 'crop' => true ) );
		$this->assertSame( array( 'request_id' => 'abc-123' ), $res );
		$req = $this->last();
		$this->assertSame( array( 'POST', '/addons/remove_bg/execute/' ), array( $req['method'], $req['path'] ) );
		$this->assertSame( array( 'target' => '01aba06a-465e-483b-b6c5-572fbb395cbc', 'params' => array( 'crop' => true ) ), $req['body'] );

		$this->client()->execute_addon( 'remove_bg', '01aba06a-465e-483b-b6c5-572fbb395cbc' );
		$this->assertArrayNotHasKey( 'params', $this->last()['body'], 'params are optional' );
	}

	public function test_addon_status_passes_the_request_id_as_a_query_param() {
		$this->response = array( 'status' => 'done', 'result' => array( 'file_id' => 'b6d7b8f7-a982-4719-bc0b-3c00f2b56b06' ) );
		$res            = $this->client()->addon_status( 'remove_bg', 'abc-123' );
		$this->assertSame( 'done', $res['status'] );
		$req = $this->last();
		$this->assertSame( array( 'GET', '/addons/remove_bg/execute/status/', 'request_id=abc-123' ), array( $req['method'], $req['path'], $req['query'] ) );
	}

	public function test_unknown_addons_are_refused() {
		Functions\when( '__' )->returnArg();
		$this->assertInstanceOf( \WP_Error::class, $this->client()->execute_addon( '../files', 'x' ) );
		$this->assertCount( 0, $this->requests );
	}
}
