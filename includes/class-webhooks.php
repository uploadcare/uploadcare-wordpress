<?php
/**
 * Inbound Uploadcare webhooks: keep WordPress in sync when files change in Uploadcare.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Handles file.deleted and file.info_updated. Virus scan results arrive in file.info_updated
 * (appdata.uc_clamav_virus_scan); file.infected is still handled for older subscriptions.
 */
class Webhooks {

	/** Events this site subscribes to. */
	const EVENTS = array( 'file.deleted', 'file.info_updated' );

	/** Events older builds subscribed to: still handled, and removed when webhooks are turned off. */
	const LEGACY_EVENTS = array( 'file.infected' );

	/** Hooks. */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'route' ) );
	}

	/** Public receiver route; authenticity is proven by the HMAC signature. */
	public function route() {
		register_rest_route(
			REST_Controller::NS,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'receive' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** @return string */
	public static function target_url() {
		return rest_url( REST_Controller::NS . '/webhook' );
	}

	/**
	 * Verify X-Uc-Signature: v1=<hex hmac-sha256(body, secret)>.
	 *
	 * @param string $body      Raw body.
	 * @param string $signature Header.
	 * @param string $secret    Secret.
	 * @return bool
	 */
	public static function verify( $body, $signature, $secret ) {
		if ( '' === $secret || '' === $signature ) {
			return false;
		}
		return hash_equals( 'v1=' . hash_hmac( 'sha256', $body, $secret ), trim( $signature ) );
	}

	/**
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function receive( WP_REST_Request $r ) {
		if ( ! Settings::get( 'webhooks_enabled' ) ) {
			return new WP_Error( 'uploadcare_webhooks_disabled', 'Webhooks disabled.', array( 'status' => 404 ) );
		}
		$body = (string) $r->get_body();
		if ( ! self::verify( $body, (string) $r->get_header( 'x_uc_signature' ), (string) Settings::get( 'webhook_secret' ) ) ) {
			Log::warning( 'Rejected webhook with bad signature' );
			return new WP_Error( 'uploadcare_bad_signature', 'Invalid signature.', array( 'status' => 403 ) );
		}
		// Accept each signed payload once; a replayed copy is acknowledged but not processed again.
		$seen_key = 'uc_wh_' . md5( $body );
		if ( get_transient( $seen_key ) ) {
			return new WP_REST_Response(
				array(
					'ok'        => true,
					'duplicate' => true,
				),
				200
			);
		}
		set_transient( $seen_key, 1, DAY_IN_SECONDS );

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || empty( $payload['hook']['event'] ) || empty( $payload['data']['uuid'] ) ) {
			return new WP_Error( 'uploadcare_bad_payload', 'Bad payload.', array( 'status' => 400 ) );
		}
		$event = (string) $payload['hook']['event'];
		$uuid  = strtolower( (string) $payload['data']['uuid'] );
		$id    = Attachments::get_id_by_uuid( $uuid );
		Log::info(
			'Webhook received',
			array(
				'event'      => $event,
				'uuid'       => $uuid,
				'attachment' => $id,
			)
		);

		if ( $id ) {
			switch ( $event ) {
				case 'file.deleted':
					// File is gone from Uploadcare: fall back to local delivery if a local copy exists, else flag.
					$has_local = '0' !== (string) get_post_meta( $id, Attachments::META_LOCAL, true );
					remove_action( 'delete_attachment', array( Plugin::instance()->get( 'attachments' ), 'on_delete_attachment' ) );
					Attachments::unlink( $id, false );
					if ( ! $has_local ) {
						Attachments::mark_error( $id, __( 'The file was deleted in Uploadcare and no local copy exists.', 'uploadcare' ) );
					}
					break;
				case 'file.infected':
					// Deprecated upstream in favour of file.info_updated; kept for existing subscriptions.
					self::mark_infected( $id, isset( $payload['data']['infected_with'] ) ? (string) $payload['data']['infected_with'] : '' );
					break;
				case 'file.info_updated':
					Attachments::link( $id, $payload['data'], (string) get_post_meta( $id, Attachments::META_SOURCE, true ) );
					$this->apply_addon_results( $id, $payload['data'] );
					$scan = self::virus_scan( $payload['data'] );
					if ( $scan['infected'] ) {
						self::mark_infected( $id, $scan['infected_with'] );
					}
					break;
			}
		}
		/**
		 * Fires after a verified webhook is processed.
		 *
		 * @param string $event         Event.
		 * @param array  $payload       Payload.
		 * @param int    $attachment_id Attachment ID (0 if unknown).
		 */
		do_action( 'uploadcare_webhook', $event, $payload, $id );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * ClamAV result from a file's appdata, as sent in file.info_updated.
	 *
	 * @param array $data File data.
	 * @return array{infected:bool,infected_with:string}
	 */
	public static function virus_scan( array $data ) {
		$scan = isset( $data['appdata']['uc_clamav_virus_scan']['data'] ) && is_array( $data['appdata']['uc_clamav_virus_scan']['data'] ) ? $data['appdata']['uc_clamav_virus_scan']['data'] : array();
		return array(
			'infected'      => isset( $scan['infected'] ) && true === $scan['infected'],
			'infected_with' => isset( $scan['infected_with'] ) ? sanitize_text_field( (string) $scan['infected_with'] ) : '',
		);
	}

	/**
	 * Stop serving an infected file and flag it in the Media Library.
	 *
	 * @param int    $id            Attachment ID.
	 * @param string $infected_with Virus name, if known.
	 */
	public static function mark_infected( $id, $infected_with = '' ) {
		update_post_meta( $id, Attachments::META_DISABLED, '1' );
		$message = '' === $infected_with
			? __( 'Uploadcare flagged this file as infected. Delivery has been disabled.', 'uploadcare' )
			/* translators: %s: virus name reported by the scanner */
			: sprintf( __( 'Uploadcare flagged this file as infected (%s). Delivery has been disabled.', 'uploadcare' ), $infected_with );
		Attachments::mark_error( $id, $message );
		Log::warning(
			'Infected file disabled',
			array(
				'attachment'    => $id,
				'infected_with' => $infected_with,
			)
		);
	}

	/**
	 * Use add-on results (e.g. AWS Rekognition labels) to fill empty alt text.
	 *
	 * @param int   $id   Attachment ID.
	 * @param array $data File data.
	 */
	private function apply_addon_results( $id, array $data ) {
		if ( empty( $data['appdata']['aws_rekognition_detect_labels']['data']['Labels'] ) ) {
			return;
		}
		if ( '' !== (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) {
			return;
		}
		$labels = array();
		foreach ( (array) $data['appdata']['aws_rekognition_detect_labels']['data']['Labels'] as $label ) {
			if ( isset( $label['Name'], $label['Confidence'] ) && $label['Confidence'] >= 85 ) {
				$labels[] = $label['Name'];
			}
			if ( count( $labels ) >= 4 ) {
				break;
			}
		}
		if ( $labels && apply_filters( 'uploadcare_autofill_alt_from_labels', true, $id, $labels ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( implode( ', ', $labels ) ) );
		}
	}

	/**
	 * Register or remove project webhooks for this site.
	 *
	 * @param bool $enable Enable.
	 * @return array|WP_Error
	 */
	public function setup( $enable ) {
		$api    = API_Client::from_settings();
		$target = self::target_url();
		if ( ! $enable ) {
			foreach ( array_merge( self::EVENTS, self::LEGACY_EVENTS ) as $event ) {
				$api->delete_webhook( $target, $event );
			}
			Settings::update( array( 'webhooks_enabled' => false ) );
			return array(
				'ok'      => true,
				'enabled' => false,
			);
		}
		if ( 0 !== strpos( $target, 'https://' ) ) {
			return new WP_Error( 'uploadcare_webhook_https', __( 'Webhooks require the site to be served over HTTPS.', 'uploadcare' ), array( 'status' => 400 ) );
		}
		$secret = (string) Settings::get( 'webhook_secret' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 32, false );
		}
		$existing = $api->list_webhooks();
		$have     = array();
		if ( ! is_wp_error( $existing ) ) {
			foreach ( (array) $existing as $hook ) {
				if ( isset( $hook['target_url'], $hook['event'] ) && $hook['target_url'] === $target ) {
					$have[ $hook['event'] ] = (int) $hook['id'];
				}
			}
		}
		$errors = array();
		foreach ( self::EVENTS as $event ) {
			$res = isset( $have[ $event ] )
				? $api->update_webhook(
					$have[ $event ],
					array(
						'signing_secret' => $secret,
						'is_active'      => true,
					)
				)
				: $api->create_webhook( $target, $event, $secret, true );
			if ( is_wp_error( $res ) ) {
				$errors[ $event ] = $res->get_error_message();
			}
		}
		if ( count( $errors ) === count( self::EVENTS ) ) {
			return new WP_Error( 'uploadcare_webhook_failed', implode( '; ', $errors ), array( 'status' => 502 ) );
		}
		Settings::update(
			array(
				'webhooks_enabled' => true,
				'webhook_secret'   => $secret,
			)
		);
		return array(
			'ok'      => true,
			'enabled' => true,
			'errors'  => $errors,
			'target'  => $target,
		);
	}
}
