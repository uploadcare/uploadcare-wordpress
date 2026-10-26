<?php
/**
 * Registers the Uploadcare File Uploader and our integration bundles.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Script registration + uploader config.
 */
class Uploader {

	const HANDLE_LIB    = 'uploadcare-file-uploader';
	const HANDLE_LOCALE = 'uploadcare-file-uploader-locale';
	const HANDLE_MEDIA  = 'uploadcare-media';
	const HANDLE_EDITOR = 'uploadcare-editor';

	/** Hooks. */
	public function register() {
		add_action( 'init', array( $this, 'register_assets' ), 5 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_media' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor' ) );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_canvas_styles' ) );
		add_action( 'print_media_templates', array( $this, 'print_templates' ) );
	}

	/** @return bool */
	public static function is_active() {
		return Settings::get( 'uploader_enabled' ) && '' !== Settings::get( 'public_key' );
	}

	/**
	 * Read a wp-scripts asset manifest.
	 *
	 * @param string $name Entry name.
	 * @return array{dependencies:string[],version:string}
	 */
	public static function asset( $name ) {
		$file = UPLOADCARE_PATH . 'build/' . $name . '.asset.php';
		if ( is_readable( $file ) ) {
			$asset = require $file;
			if ( is_array( $asset ) ) {
				return $asset;
			}
		}
		return array(
			'dependencies' => array(),
			'version'      => UPLOADCARE_VERSION,
		);
	}

	/** Register (not enqueue) everything so any screen can depend on it. */
	public function register_assets() {
		$lib_url = UPLOADCARE_URL . 'assets/vendor/uploader/';
		wp_register_script( self::HANDLE_LIB, $lib_url . 'file-uploader.iife.min.js', array(), UPLOADCARE_UPLOADER_VERSION, array( 'in_footer' => true ) );
		wp_register_style( 'uploadcare-file-uploader-regular', $lib_url . 'uc-file-uploader-regular.min.css', array(), UPLOADCARE_UPLOADER_VERSION );
		wp_register_style( 'uploadcare-file-uploader-inline', $lib_url . 'uc-file-uploader-inline.min.css', array(), UPLOADCARE_UPLOADER_VERSION );

		$locale = self::locale();
		$deps   = array( self::HANDLE_LIB );
		if ( 'en' !== $locale && is_readable( UPLOADCARE_PATH . 'assets/vendor/uploader/locales/' . $locale . '.js' ) ) {
			wp_register_script( self::HANDLE_LOCALE, $lib_url . 'locales/' . $locale . '.js', array(), UPLOADCARE_UPLOADER_VERSION, array( 'in_footer' => true ) );
			$deps[] = self::HANDLE_LOCALE;
		}

		// Shared bootstrap used by all integration bundles.
		$core = self::asset( 'uploader' );
		wp_register_script( 'uploadcare-uploader', UPLOADCARE_URL . 'build/uploader.js', array_merge( $core['dependencies'], $deps ), $core['version'], array( 'in_footer' => true ) );
		wp_add_inline_script( 'uploadcare-uploader', 'window.uploadcareConfig = ' . wp_json_encode( self::config() ) . ';', 'before' );
		wp_register_style( 'uploadcare-uploader', UPLOADCARE_URL . 'build/uploader.css', array( 'uploadcare-file-uploader-regular' ), $core['version'] );
		wp_set_script_translations( 'uploadcare-uploader', 'uploadcare', UPLOADCARE_PATH . 'languages' );

		$media = self::asset( 'media' );
		wp_register_script( self::HANDLE_MEDIA, UPLOADCARE_URL . 'build/media.js', array_merge( $media['dependencies'], array( 'uploadcare-uploader', 'media-views', 'wp-api-fetch' ) ), $media['version'], array( 'in_footer' => true ) );
		wp_register_style( self::HANDLE_MEDIA, UPLOADCARE_URL . 'build/media.css', array( 'uploadcare-uploader' ), $media['version'] );
		wp_set_script_translations( self::HANDLE_MEDIA, 'uploadcare', UPLOADCARE_PATH . 'languages' );

		$editor = self::asset( 'editor' );
		wp_register_script( self::HANDLE_EDITOR, UPLOADCARE_URL . 'build/editor.js', array_merge( $editor['dependencies'], array( 'uploadcare-uploader' ) ), $editor['version'], array( 'in_footer' => true ) );
		wp_register_style( self::HANDLE_EDITOR, UPLOADCARE_URL . 'build/editor.css', array( 'uploadcare-uploader' ), $editor['version'] );
		wp_register_style( 'uploadcare-editor-canvas', UPLOADCARE_URL . 'build/editor.css', array(), $editor['version'] );
		wp_set_script_translations( self::HANDLE_EDITOR, 'uploadcare', UPLOADCARE_PATH . 'languages' );
	}

	/**
	 * Map the WP locale to an uploader locale id.
	 *
	 * @return string
	 */
	public static function locale() {
		$setting = (string) Settings::get( 'uploader_locale' );
		if ( 'auto' !== $setting && '' !== $setting ) {
			return $setting;
		}
		$wp  = function_exists( 'get_user_locale' ) && is_admin() ? get_user_locale() : get_locale();
		$map = array(
			'zh_TW' => 'zh-TW',
			'zh_HK' => 'zh-TW',
			'nb_NO' => 'nb',
			'nn_NO' => 'nb',
		);
		if ( isset( $map[ $wp ] ) ) {
			return $map[ $wp ];
		}
		$short = strtolower( substr( $wp, 0, 2 ) );
		return $short ? $short : 'en';
	}

	/**
	 * CDN host for the File Uploader's previews and image editor.
	 * The uploader treats exactly "https://ucarecdn.com" as "not set" and switches to the project's
	 * ucarecd.net subdomain, which older projects don't serve (404). A trailing slash keeps the
	 * host it was given, and the uploader builds its URLs with URL objects, so the slash is harmless.
	 *
	 * @param string $base CDN base the plugin delivers from.
	 * @return string
	 */
	public static function cdn_cname( $base ) {
		return CDN_URL::DEFAULT_HOST === untrailingslashit( $base ) ? CDN_URL::DEFAULT_HOST . '/' : $base;
	}

	/**
	 * Uploader config delivered to the browser. Never contains secrets.
	 *
	 * @return array
	 */
	public static function config() {
		$s      = Settings::get_all();
		$max_mb = (int) $s['uploader_max_file_size_mb'];
		// Re-check on output: options saved by earlier builds (or filtered) may still list removed sources.
		$sources = Settings::sanitize_sources( (array) $s['uploader_sources'] );
		$config  = array(
			'pubkey'                => $s['public_key'],
			'sourceList'            => implode( ', ', $sources ),
			'multiple'              => (bool) $s['uploader_multiple'],
			'imgOnly'               => (bool) $s['uploader_img_only'],
			'accept'                => '' !== (string) $s['uploader_accept'] ? (string) $s['uploader_accept'] : self::allowed_accept(),
			'maxLocalFileSizeBytes' => $max_mb > 0 ? $max_mb * MB_IN_BYTES : 0,
			'imageShrink'           => (string) $s['uploader_image_shrink'],
			'cropPreset'            => (string) $s['uploader_crop_preset'],
			'useCloudImageEditor'   => (bool) $s['uploader_cloud_editor'],
			'cloudImageEditorTabs'  => (string) $s['uploader_cloud_editor_tabs'],
			'removeCopyright'       => (bool) $s['uploader_remove_copyright'],
			'cameraMirror'          => (bool) $s['uploader_camera_mirror'],
			'store'                 => 'auto' === $s['uploader_store'] ? 'auto' : true,
			'localeName'            => self::locale(),
			'cdnCname'              => self::cdn_cname( Settings::cdn_base() ),
			'qualityInsights'       => false,
			'userAgentIntegration'  => 'WordPress/' . get_bloginfo( 'version' ) . ' UploadcareWP/' . UPLOADCARE_VERSION,
			// File Uploader 1.32+ tags every upload, so the project can tell which files came from this site.
			'tags'                  => Settings::upload_tags(),
		);
		/**
		 * Filter the File Uploader config. Keys are camelCase uploader options.
		 *
		 * @param array $config Config.
		 */
		$config = apply_filters( 'uploadcare_uploader_config', $config );

		return array(
			'uploader'      => $config,
			'secureUploads' => (bool) $s['uploader_secure_uploads'],
			'metadata'      => (bool) $s['uploader_metadata'],
			'theme'         => $s['uploader_theme'],
			'primaryColor'  => $s['uploader_primary_color'],
			'restNamespace' => 'uploadcare/v1',
			'replaceCore'   => (bool) $s['uploader_replace_core'],
			'blockEditor'   => (bool) $s['uploader_block_editor'],
			'storageMode'   => $s['storage_mode'],
			'cdnBase'       => Settings::cdn_base(),
			'site'          => wp_parse_url( home_url(), PHP_URL_HOST ),
			'settingsUrl'   => admin_url( 'admin.php?page=uploadcare' ),
			'browseUrl'     => admin_url( 'upload.php?page=uploadcare-browse' ),
			'canManage'     => current_user_can( 'manage_options' ),
			'canBrowse'     => current_user_can( Settings::browse_capability() ),
			'connected'     => Settings::is_connected(),
		);
	}

	/**
	 * WordPress's allowed upload extensions for the current user, as an accept attribute (".jpg,.png,…").
	 * The server re-validates every file; this just stops users picking files that would be rejected.
	 *
	 * @return string
	 */
	public static function allowed_accept() {
		$exts = array();
		foreach ( array_keys( get_allowed_mime_types() ) as $group ) {
			foreach ( explode( '|', $group ) as $ext ) {
				if ( ! in_array( $ext, Attachments::BLOCKED_EXTENSIONS, true ) ) {
					$exts[] = '.' . $ext;
				}
			}
		}
		return implode( ',', array_unique( $exts ) );
	}

	/**
	 * Admin screens: settings page bundle is handled by Admin; here we only ensure uploader styles on media screens.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function enqueue_admin( $hook ) {
		if ( ! self::is_active() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		if ( in_array( $hook, array( 'upload.php', 'media-new.php', 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_media();
		}
	}

	/** Media modal integration (also fires on front-end when a theme calls wp_enqueue_media). */
	public function enqueue_media() {
		if ( ! self::is_active() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE_MEDIA );
		wp_enqueue_style( self::HANDLE_MEDIA );
	}

	/** Block editor integration. */
	public function enqueue_editor() {
		if ( ! self::is_active() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE_EDITOR );
		wp_enqueue_style( self::HANDLE_EDITOR );
	}

	/** Canvas styles: the block editor canvas is an iframe, so styles must load via enqueue_block_assets. */
	public function enqueue_canvas_styles() {
		if ( is_admin() && self::is_active() ) {
			wp_enqueue_style( 'uploadcare-editor-canvas' );
		}
	}

	/** Backbone template for the "Uploadcare" media modal tab. */
	public function print_templates() {
		if ( ! self::is_active() ) {
			return;
		}
		?>
		<script type="text/html" id="tmpl-uploadcare-tab">
			<div class="uploadcare-tab">
				<div class="uploadcare-tab__uploader"></div>
				<p class="uploadcare-tab__status" aria-live="polite"></p>
			</div>
		</script>
		<script type="text/html" id="tmpl-uploadcare-attachment-panel">
			<# if ( data.uploadcare && data.uploadcare.uuid ) { #>
			<div class="uploadcare-attachment-panel">
				<h3><?php esc_html_e( 'Uploadcare', 'uploadcare' ); ?></h3>
				<p><span class="uploadcare-badge uploadcare-badge--{{ data.uploadcare.status }}">{{ data.uploadcare.status }}</span></p>
			</div>
			<# } #>
		</script>
		<?php
	}
}
