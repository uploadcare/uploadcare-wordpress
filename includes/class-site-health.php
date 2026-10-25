<?php
/**
 * Site Health tests and debug info.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Site Health integration.
 */
class Site_Health {

	/** Hooks. */
	public function register() {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
		add_filter( 'debug_information', array( $this, 'debug_info' ) );
	}

	/**
	 * @param array $tests Tests.
	 * @return array
	 */
	public function tests( $tests ) {
		$tests['direct']['uploadcare_connection'] = array(
			'label' => __( 'Uploadcare connection', 'uploadcare' ),
			'test'  => array( $this, 'test_connection' ),
		);
		$tests['direct']['uploadcare_sync']       = array(
			'label' => __( 'Uploadcare sync queue', 'uploadcare' ),
			'test'  => array( $this, 'test_sync' ),
		);
		return $tests;
	}

	/**
	 * @param string $status      good|recommended|critical.
	 * @param string $label       Label.
	 * @param string $description Description (HTML).
	 * @param string $test        Test id.
	 * @return array
	 */
	private function result( $status, $label, $description, $test ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Media', 'uploadcare' ),
				'color' => 'blue',
			),
			'description' => '<p>' . wp_kses_post( $description ) . '</p>',
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=uploadcare' ) ), esc_html__( 'Uploadcare settings', 'uploadcare' ) ),
			'test'        => $test,
		);
	}

	/** @return array */
	public function test_connection() {
		if ( ! Settings::is_connected() ) {
			return $this->result( 'recommended', __( 'Uploadcare is not connected', 'uploadcare' ), __( 'Add your project public and secret keys to enable the uploader, sync and CDN delivery.', 'uploadcare' ), 'uploadcare_connection' );
		}
		$cached = get_transient( 'uploadcare_health_project' );
		if ( false === $cached ) {
			$res    = API_Client::from_settings()->get_project();
			$cached = is_wp_error( $res ) ? array( 'error' => $res->get_error_message() ) : array( 'name' => isset( $res['name'] ) ? $res['name'] : '' );
			set_transient( 'uploadcare_health_project', $cached, 5 * MINUTE_IN_SECONDS );
		}
		if ( isset( $cached['error'] ) ) {
			/* translators: %s: error message */
			return $this->result( 'critical', __( 'Uploadcare API is unreachable or keys are invalid', 'uploadcare' ), sprintf( __( 'Error: %s', 'uploadcare' ), esc_html( $cached['error'] ) ), 'uploadcare_connection' );
		}
		/* translators: %s: project name */
		return $this->result( 'good', __( 'Uploadcare is connected', 'uploadcare' ), sprintf( __( 'Connected to project "%s".', 'uploadcare' ), esc_html( $cached['name'] ) ), 'uploadcare_connection' );
	}

	/** @return array */
	public function test_sync() {
		$q = Sync::queue_counts();
		if ( $q['pending'] > 0 && ! wp_next_scheduled( Sync::CRON_HOOK ) ) {
			return $this->result( 'critical', __( 'Uploadcare sync is stalled', 'uploadcare' ), __( 'Files are waiting to sync, but the background task is not scheduled. Re-save the Uploadcare settings or check that WP-Cron runs.', 'uploadcare' ), 'uploadcare_sync' );
		}
		if ( $q['failed'] > 0 ) {
			/* translators: %d: count */
			return $this->result( 'recommended', __( 'Some files failed to sync to Uploadcare', 'uploadcare' ), sprintf( _n( '%d file failed to sync. You can retry from the Sync tab.', '%d files failed to sync. You can retry from the Sync tab.', $q['failed'], 'uploadcare' ), $q['failed'] ), 'uploadcare_sync' );
		}
		return $this->result( 'good', __( 'Uploadcare sync queue is healthy', 'uploadcare' ), __( 'No failed or stalled sync jobs.', 'uploadcare' ), 'uploadcare_sync' );
	}

	/**
	 * @param array $info Info.
	 * @return array
	 */
	public function debug_info( $info ) {
		$s                  = Settings::get_all();
		$counts             = Attachments::counts();
		$q                  = Sync::queue_counts();
		$info['uploadcare'] = array(
			'label'  => __( 'Uploadcare', 'uploadcare' ),
			'fields' => array(
				'version'      => array(
					'label' => __( 'Plugin version', 'uploadcare' ),
					'value' => UPLOADCARE_VERSION,
				),
				'uploader'     => array(
					'label' => __( 'File Uploader version', 'uploadcare' ),
					'value' => UPLOADCARE_UPLOADER_VERSION,
				),
				'public_key'   => array(
					'label' => __( 'Public key', 'uploadcare' ),
					'value' => $s['public_key'] ? $s['public_key'] : '—',
				),
				'secret_key'   => array(
					'label'   => __( 'Secret key set', 'uploadcare' ),
					'value'   => $s['secret_key'] ? __( 'Yes', 'uploadcare' ) : __( 'No', 'uploadcare' ),
					'private' => true,
				),
				'cdn'          => array(
					'label' => __( 'CDN base', 'uploadcare' ),
					'value' => Settings::cdn_base(),
				),
				'storage_mode' => array(
					'label' => __( 'Storage mode', 'uploadcare' ),
					'value' => $s['storage_mode'],
				),
				'delivery'     => array(
					'label' => __( 'CDN delivery', 'uploadcare' ),
					'value' => $s['delivery_enabled'] ? 'on' : 'off',
				),
				'media'        => array(
					'label' => __( 'Media synced / total', 'uploadcare' ),
					'value' => $counts['synced'] . ' / ' . $counts['total'],
				),
				'queue'        => array(
					'label' => __( 'Queue pending / failed', 'uploadcare' ),
					'value' => $q['pending'] . ' / ' . $q['failed'],
				),
				'webhooks'     => array(
					'label' => __( 'Webhooks', 'uploadcare' ),
					'value' => $s['webhooks_enabled'] ? 'on' : 'off',
				),
			),
		);
		return $info;
	}
}
