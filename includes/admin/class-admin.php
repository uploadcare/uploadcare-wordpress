<?php
/**
 * Admin menu, settings app, notices.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Admin;

use Uploadcare\WP\Settings;
use Uploadcare\WP\Uploader;

defined( 'ABSPATH' ) || exit;

/**
 * Top-level "Uploadcare" menu with a React settings app.
 */
class Admin {

	/** @var string */
	private $hook = '';

	/** Hooks. */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_init', array( $this, 'activation_redirect' ) );
		// Retry CDN host verification until it succeeds (throttled to hourly after a failure).
		add_action( 'admin_init', array( Settings::class, 'ensure_cdn_host' ) );
		add_filter( 'plugin_action_links_' . UPLOADCARE_BASENAME, array( $this, 'action_links' ) );
	}

	/** Register menu pages. */
	public function menu() {
		$svg        = (string) file_get_contents( UPLOADCARE_PATH . 'assets/images/logo-mark.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$icon       = 'data:image/svg+xml;base64,' . base64_encode( str_replace( '#FFBD18', '#a7aaad', $svg ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->hook = (string) add_menu_page(
			__( 'Uploadcare', 'uploadcare' ),
			__( 'Uploadcare', 'uploadcare' ),
			'manage_options',
			'uploadcare',
			array( $this, 'render' ),
			$icon,
			81
		);
		add_submenu_page( 'uploadcare', __( 'Uploadcare Settings', 'uploadcare' ), __( 'Settings', 'uploadcare' ), 'manage_options', 'uploadcare', array( $this, 'render' ) );
		if ( Settings::is_connected() ) {
			add_submenu_page( 'uploadcare', __( 'Browse files', 'uploadcare' ), __( 'Browse files', 'uploadcare' ), Settings::browse_capability(), 'upload.php?page=uploadcare-browse' );
		}
	}

	/** Settings page container. */
	public function render() {
		echo '<div class="wrap uploadcare-wrap"><div id="uploadcare-settings-root"><p>' . esc_html__( 'Loading…', 'uploadcare' ) . '</p></div></div>';
	}

	/**
	 * @param string $hook Hook suffix.
	 */
	public function enqueue( $hook ) {
		if ( $hook !== $this->hook ) {
			return;
		}
		$asset = Uploader::asset( 'admin' );
		wp_enqueue_script( 'uploadcare-admin', UPLOADCARE_URL . 'build/admin.js', array_merge( $asset['dependencies'], array( 'uploadcare-uploader' ) ), $asset['version'], array( 'in_footer' => true ) );
		wp_enqueue_style( 'uploadcare-admin', UPLOADCARE_URL . 'build/admin.css', array( 'wp-components', 'uploadcare-uploader' ), $asset['version'] );
		wp_set_script_translations( 'uploadcare-admin', 'uploadcare', UPLOADCARE_PATH . 'languages' );
	}

	/** Connection / build notices. */
	public function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! file_exists( UPLOADCARE_PATH . 'build/admin.js' ) ) {
			wp_admin_notice(
				esc_html__( 'Uploadcare: the plugin assets are missing. Run "npm install && npm run build" in the plugin folder, or install a release build.', 'uploadcare' ),
				array( 'type' => 'error' )
			);
			return;
		}
		if ( ! Settings::is_connected() && $screen && in_array( $screen->id, array( 'dashboard', 'plugins', 'upload' ), true ) ) {
			wp_admin_notice(
				sprintf(
					/* translators: %s: settings URL */
					__( 'Uploadcare is almost ready. <a href="%s">Connect your project</a> to enable the uploader and CDN delivery.', 'uploadcare' ),
					esc_url( admin_url( 'admin.php?page=uploadcare' ) )
				),
				array(
					'type'        => 'info',
					'dismissible' => true,
				)
			);
		}
	}

	/** Redirect to settings once after activation. */
	public function activation_redirect() {
		if ( ! get_transient( 'uploadcare_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'uploadcare_activation_redirect' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=uploadcare' ) );
		exit;
	}

	/**
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=uploadcare' ) ), esc_html__( 'Settings', 'uploadcare' ) ) );
		return $links;
	}
}
