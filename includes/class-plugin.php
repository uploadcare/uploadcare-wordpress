<?php
/**
 * Plugin bootstrap: autoloader, service wiring, lifecycle hooks.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Singleton container.
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var array<string,object> */
	private $services = array();

	/** @return Plugin */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/** Register the autoloader. */
	private function __construct() {
		spl_autoload_register( array( $this, 'autoload' ) );
	}

	/**
	 * PSR-4-ish autoloader: Uploadcare\WP\Foo_Bar → includes/class-foo-bar.php,
	 * Uploadcare\WP\Admin\Foo → includes/admin/class-foo.php.
	 *
	 * @param string $class_name Fully-qualified class name.
	 */
	public function autoload( $class_name ) {
		$class = $class_name;
		if ( 0 !== strpos( $class, __NAMESPACE__ . '\\' ) ) {
			return;
		}
		$relative = substr( $class, strlen( __NAMESPACE__ ) + 1 );
		$parts    = explode( '\\', $relative );
		$name     = array_pop( $parts );
		$dir      = UPLOADCARE_PATH . 'includes/';
		foreach ( $parts as $part ) {
			$dir .= strtolower( str_replace( '_', '-', $part ) ) . '/';
		}
		$file = $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * Register services and hooks.
	 */
	private function boot() {
		$this->services['settings']    = new Settings();
		$this->services['attachments'] = new Attachments();
		$this->services['signed']      = new Signed_Delivery();
		$this->services['delivery']    = new Delivery();
		$this->services['video']       = new Video();
		$this->services['uploader']    = new Uploader();
		$this->services['sync']        = new Sync();
		$this->services['rest']        = new REST_Controller();
		$this->services['webhooks']    = new Webhooks();
		$this->services['blocks']      = new Blocks();
		$this->services['shortcodes']  = new Shortcodes();
		$this->services['site_health'] = new Site_Health();
		$this->services['legacy']      = new Legacy_Migration();

		if ( is_admin() ) {
			$this->services['admin']       = new Admin\Admin();
			$this->services['media_admin'] = new Admin\Media_Library();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'uploadcare', __NAMESPACE__ . '\\CLI' );
		}

		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );

		foreach ( $this->services as $service ) {
			if ( method_exists( $service, 'register' ) ) {
				$service->register();
			}
		}

		/**
		 * Fires after all Uploadcare services are registered.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'uploadcare_loaded', $this );
	}

	/**
	 * Fetch a service.
	 *
	 * @param string $id Service id.
	 * @return object|null
	 */
	public function get( $id ) {
		return isset( $this->services[ $id ] ) ? $this->services[ $id ] : null;
	}

	/** Run version-based upgrade routines. */
	public function maybe_upgrade() {
		if ( '1' !== get_option( Attachments::ORPHANS_CLEANED_OPTION ) ) {
			// Runs once, even on sites that already have this version installed.
			Attachments::delete_orphaned_meta();
		}
		$installed = get_option( 'uploadcare_version', '' );
		if ( UPLOADCARE_VERSION === $installed ) {
			return;
		}
		Legacy_Migration::maybe_migrate_from_v3();
		Sync::ensure_table();
		Settings::ensure_cdn_host();
		update_option( 'uploadcare_version', UPLOADCARE_VERSION );
	}

	/** Activation. */
	public static function activate() {
		Settings::ensure_defaults();
		Sync::ensure_table();
		Legacy_Migration::maybe_migrate_from_v3();
		Sync::schedule_cron();
		update_option( 'uploadcare_version', UPLOADCARE_VERSION );
		set_transient( 'uploadcare_activation_redirect', 1, 60 );
		flush_rewrite_rules();
	}

	/** Deactivation — never destructive. */
	public static function deactivate() {
		Sync::unschedule_cron();
		flush_rewrite_rules();
	}
}
