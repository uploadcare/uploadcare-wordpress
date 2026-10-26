<?php
/**
 * Settings storage, defaults, sanitization and REST schema.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Single option `uploadcare_settings` holding all plugin configuration.
 */
class Settings {

	/** Upload sources File Uploader 1.35 supports. */
	const UPLOAD_SOURCES = array( 'local', 'url', 'camera', 'dropbox', 'dropboxchooser', 'gdrive', 'gphotos', 'box', 'onedrive', 'facebook' );


	const OPTION = 'uploadcare_settings';

	/** @var array|null Runtime cache. */
	private static $cache = null;

	/** Hook registration. */
	public function register() {
		add_action( 'init', array( $this, 'register_setting' ) );
	}

	/**
	 * Defaults. Grouped flat for easy REST consumption.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Connection.
			'public_key'                 => '',
			'secret_key'                 => '',
			'auth_scheme'                => 'signed',
			'project_name'               => '',

			// Uploader.
			'uploader_enabled'           => true,
			'uploader_replace_core'      => true,
			'uploader_block_editor'      => true,
			'uploader_sources'           => array( 'local', 'url', 'camera', 'dropbox', 'gdrive', 'gphotos', 'onedrive', 'box' ),
			'uploader_multiple'          => true,
			'uploader_img_only'          => false,
			'uploader_accept'            => '',
			'uploader_max_file_size_mb'  => 0,
			'uploader_image_shrink'      => '',
			'uploader_crop_preset'       => '',
			'uploader_cloud_editor'      => true,
			'uploader_cloud_editor_tabs' => 'crop, tuning, filters',
			'uploader_locale'            => 'auto',
			'uploader_theme'             => 'auto',
			'uploader_primary_color'     => '',
			'uploader_remove_copyright'  => false,
			'uploader_camera_mirror'     => true,
			'uploader_secure_uploads'    => false,
			'uploader_store'             => 'auto',
			'uploader_metadata'          => true,
			'uploader_tags'              => 'wordpress, {site}',
			'storage_mode'               => 'cdn_and_local',
			'storage_local_thumbnails'   => false,
			'cdn_host_detected'          => '',

			// Delivery.
			'delivery_enabled'           => true,
			'cdn_base'                   => '',
			'delivery_format'            => 'auto',
			'delivery_quality'           => 'smart',
			'delivery_progressive'       => true,
			'delivery_strip_meta'        => 'all',
			'delivery_autorotate'        => true,
			'delivery_smart_crop'        => true,
			'delivery_responsive'        => true,
			'delivery_srcset_widths'     => '320,480,640,768,1024,1280,1536,1920,2560',
			'delivery_max_width'         => 2560,
			'delivery_lazy_load'         => 'native',
			'delivery_lqip_blur'         => 60,
			'delivery_gif2video'         => false,
			'delivery_rewrite_content'   => true,
			'delivery_rewrite_full_page' => false,
			'delivery_append_filename'   => true,
			'delivery_custom_ops'        => '',
			'delivery_exclude'           => '',
			'delivery_video_cdn'         => true,
			'delivery_signed'            => false,
			'delivery_signed_domain'     => '',
			'delivery_signed_secret'     => '',
			'delivery_signed_ttl'        => DAY_IN_SECONDS,

			// Video.
			'video_adaptive'             => true,
			'video_show_logo'            => false,
			'video_preload'              => 'metadata',
			'video_poster_offset'        => '0:01',

			// Sync.
			'sync_auto_new_uploads'      => true,
			'sync_delete_remote'         => true,
			'sync_offload_local'         => false,
			'sync_batch_size'            => 10,
			'sync_method'                => 'auto',
			'sync_mime_types'            => array( 'image', 'video', 'audio', 'application' ),

			// Advanced.
			'webhooks_enabled'           => false,
			'webhook_secret'             => '',
			'debug_log'                  => false,
			'uninstall_remove_data'      => false,
			'onboarding_completed'       => false,
		);
	}

	/**
	 * All settings, merged with defaults and constant overrides.
	 *
	 * @return array
	 */
	public static function get_all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			$stored      = is_array( $stored ) ? $stored : array();
			self::$cache = array_merge( self::defaults(), $stored );
			if ( defined( 'UPLOADCARE_PUBLIC_KEY' ) && UPLOADCARE_PUBLIC_KEY ) {
				self::$cache['public_key'] = UPLOADCARE_PUBLIC_KEY;
			}
			if ( defined( 'UPLOADCARE_SECRET_KEY' ) && UPLOADCARE_SECRET_KEY ) {
				self::$cache['secret_key'] = UPLOADCARE_SECRET_KEY;
			}
			/**
			 * Filter resolved settings.
			 *
			 * @param array $settings Settings.
			 */
			self::$cache = apply_filters( 'uploadcare_settings', self::$cache );
		}
		return self::$cache;
	}

	/**
	 * @param string $key     Key.
	 * @param mixed  $fallback Fallback if the key is unknown.
	 * @return mixed
	 */
	public static function get( $key, $fallback = null ) {
		$all = self::get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Persist a subset of settings.
	 *
	 * @param array $values Key → value.
	 * @return array Saved (sanitized) settings.
	 */
	public static function update( array $values ) {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$merged = array_merge( self::defaults(), $stored, $values );
		$clean  = self::sanitize( $merged );
		update_option( self::OPTION, $clean, false );
		self::$cache = null;
		return self::get_all();
	}

	/** Write defaults on first activation. */
	public static function ensure_defaults() {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
	}

	/**
	 * Capability needed to browse and import files from the Uploadcare project.
	 * The project can hold files from other sites and apps, so this defaults to administrators.
	 *
	 * @return string
	 */
	public static function browse_capability() {
		/**
		 * Filter the capability required to browse/import Uploadcare project files.
		 *
		 * @param string $capability Default 'manage_options'.
		 */
		return (string) apply_filters( 'uploadcare_browse_capability', 'manage_options' );
	}

	/** @return bool */
	public static function is_connected() {
		$s = self::get_all();
		return '' !== $s['public_key'] && '' !== $s['secret_key'];
	}

	/**
	 * Keep only sources File Uploader 1.35 offers, in order, without duplicates. Never empty.
	 * Instagram, Flickr, VK, Evernote, Huddle and NFT were removed upstream (Instagram's API
	 * shut down in December 2024), so saved settings and 3.x tab names that use them are dropped.
	 *
	 * @param array $sources Source IDs.
	 * @return string[]
	 */
	public static function sanitize_sources( array $sources ) {
		$clean = array_values( array_unique( array_intersect( array_map( 'sanitize_key', $sources ), self::UPLOAD_SOURCES ) ) );
		return $clean ? $clean : array( 'local' );
	}

	/**
	 * Keys that should never be exposed to the browser in clear text.
	 *
	 * @return string[]
	 */
	public static function secret_keys() {
		return array( 'secret_key', 'webhook_secret', 'delivery_signed_secret' );
	}

	/**
	 * Mask secrets for display.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	public static function mask( array $settings ) {
		foreach ( self::secret_keys() as $k ) {
			if ( ! empty( $settings[ $k ] ) ) {
				$v              = (string) $settings[ $k ];
				$settings[ $k ] = strlen( $v ) > 6 ? str_repeat( '•', max( 8, strlen( $v ) - 4 ) ) . substr( $v, -4 ) : str_repeat( '•', strlen( $v ) );
			}
		}
		$settings['_has_secret_key']      = ! empty( self::get( 'secret_key' ) );
		$settings['_has_webhook_secret']  = ! empty( self::get( 'webhook_secret' ) );
		$settings['_keys_from_constants'] = ( defined( 'UPLOADCARE_PUBLIC_KEY' ) && UPLOADCARE_PUBLIC_KEY ) || ( defined( 'UPLOADCARE_SECRET_KEY' ) && UPLOADCARE_SECRET_KEY );
		return $settings;
	}

	/**
	 * Sanitize a full settings array.
	 *
	 * @param array $in Raw.
	 * @return array
	 */
	public static function sanitize( array $in ) {
		$d   = self::defaults();
		$out = array();

		$bools = array(
			'uploader_enabled',
			'uploader_replace_core',
			'uploader_block_editor',
			'uploader_multiple',
			'uploader_img_only',
			'uploader_cloud_editor',
			'uploader_remove_copyright',
			'uploader_camera_mirror',
			'uploader_secure_uploads',
			'uploader_metadata',
			'delivery_enabled',
			'delivery_progressive',
			'delivery_autorotate',
			'delivery_smart_crop',
			'delivery_responsive',
			'delivery_gif2video',
			'delivery_signed',
			'delivery_rewrite_content',
			'delivery_rewrite_full_page',
			'delivery_append_filename',
			'delivery_video_cdn',
			'sync_auto_new_uploads',
			'sync_delete_remote',
			'sync_offload_local',
			'webhooks_enabled',
			'debug_log',
			'uninstall_remove_data',
			'video_adaptive',
			'onboarding_completed',
			'video_show_logo',
			'storage_local_thumbnails',
		);
		foreach ( $bools as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? rest_sanitize_boolean( $in[ $k ] ) : $d[ $k ];
		}

		$out['public_key']   = isset( $in['public_key'] ) ? preg_replace( '/[^a-z0-9]/i', '', (string) $in['public_key'] ) : '';
		$out['secret_key']   = isset( $in['secret_key'] ) ? preg_replace( '/[^a-z0-9]/i', '', (string) $in['secret_key'] ) : '';
		$out['auth_scheme']  = isset( $in['auth_scheme'] ) && 'simple' === $in['auth_scheme'] ? 'simple' : 'signed';
		$out['project_name'] = isset( $in['project_name'] ) ? sanitize_text_field( (string) $in['project_name'] ) : '';

		$out['uploader_sources'] = self::sanitize_sources( isset( $in['uploader_sources'] ) ? (array) $in['uploader_sources'] : $d['uploader_sources'] );

		$out['uploader_accept']            = isset( $in['uploader_accept'] ) ? sanitize_text_field( (string) $in['uploader_accept'] ) : '';
		$out['uploader_max_file_size_mb']  = isset( $in['uploader_max_file_size_mb'] ) ? max( 0, (int) $in['uploader_max_file_size_mb'] ) : 0;
		$out['uploader_image_shrink']      = isset( $in['uploader_image_shrink'] ) ? preg_replace( '/[^0-9x% ]/', '', (string) $in['uploader_image_shrink'] ) : '';
		$out['uploader_crop_preset']       = isset( $in['uploader_crop_preset'] ) ? preg_replace( '/[^0-9:, ]/', '', (string) $in['uploader_crop_preset'] ) : '';
		$out['uploader_cloud_editor_tabs'] = isset( $in['uploader_cloud_editor_tabs'] ) ? preg_replace( '/[^a-z, ]/', '', strtolower( (string) $in['uploader_cloud_editor_tabs'] ) ) : $d['uploader_cloud_editor_tabs'];
		$out['uploader_locale']            = isset( $in['uploader_locale'] ) ? preg_replace( '/[^a-zA-Z\-]/', '', (string) $in['uploader_locale'] ) : 'auto';
		$out['uploader_theme']             = isset( $in['uploader_theme'] ) && in_array( $in['uploader_theme'], array( 'auto', 'light', 'dark' ), true ) ? $in['uploader_theme'] : 'auto';
		$out['uploader_primary_color']     = isset( $in['uploader_primary_color'] ) ? (string) sanitize_hex_color( (string) $in['uploader_primary_color'] ) : '';
		$out['uploader_store']             = isset( $in['uploader_store'] ) && in_array( (string) $in['uploader_store'], array( 'auto', '1' ), true ) ? (string) $in['uploader_store'] : 'auto';
		$out['storage_mode']               = isset( $in['storage_mode'] ) && in_array( $in['storage_mode'], array( 'cdn_only', 'cdn_and_local' ), true ) ? $in['storage_mode'] : 'cdn_and_local';

		$cdn_base = isset( $in['cdn_base'] ) ? trim( (string) $in['cdn_base'] ) : '';
		if ( '' !== $cdn_base ) {
			if ( ! preg_match( '#^https?://#', $cdn_base ) ) {
				$cdn_base = 'https://' . $cdn_base;
			}
			$cdn_base = untrailingslashit( esc_url_raw( $cdn_base ) );
		}
		$out['cdn_base']          = $cdn_base;
		$out['cdn_host_detected'] = isset( $in['cdn_host_detected'] ) ? untrailingslashit( esc_url_raw( (string) $in['cdn_host_detected'] ) ) : '';

		$out['delivery_format']        = isset( $in['delivery_format'] ) && in_array( $in['delivery_format'], array( 'auto', 'preserve', 'webp', 'jpeg', 'png' ), true ) ? $in['delivery_format'] : 'auto';
		$out['delivery_quality']       = isset( $in['delivery_quality'] ) && in_array( $in['delivery_quality'], array( 'smart', 'smart_retina', 'normal', 'better', 'best', 'lighter', 'lightest' ), true ) ? $in['delivery_quality'] : 'smart';
		$out['delivery_strip_meta']    = isset( $in['delivery_strip_meta'] ) && in_array( $in['delivery_strip_meta'], array( 'all', 'sensitive', 'none' ), true ) ? $in['delivery_strip_meta'] : 'all';
		$out['delivery_lazy_load']     = isset( $in['delivery_lazy_load'] ) && in_array( $in['delivery_lazy_load'], array( 'native', 'lqip', 'off' ), true ) ? $in['delivery_lazy_load'] : 'native';
		$out['delivery_lqip_blur']     = isset( $in['delivery_lqip_blur'] ) ? max( 0, min( 500, (int) $in['delivery_lqip_blur'] ) ) : 60;
		$out['delivery_max_width']     = isset( $in['delivery_max_width'] ) ? max( 320, min( 5000, (int) $in['delivery_max_width'] ) ) : 2560;
		$signed_host                   = isset( $in['delivery_signed_domain'] ) ? (string) wp_parse_url( ( preg_match( '#^https?://#', (string) $in['delivery_signed_domain'] ) ? '' : 'https://' ) . trim( (string) $in['delivery_signed_domain'] ), PHP_URL_HOST ) : '';
		$out['delivery_signed_domain'] = $signed_host && preg_match( '/^[a-z0-9.-]+$/i', $signed_host ) ? 'https://' . strtolower( $signed_host ) : '';
		$out['uploader_tags']          = isset( $in['uploader_tags'] ) ? implode(
			', ',
			array_slice(
				array_filter(
					array_map(
						static function ( $t ) {
							$t = strtolower( trim( (string) $t ) );
							return '{site}' === $t || preg_match( '/^[a-z0-9._-]{1,100}$/', $t ) ? $t : '';
						},
						explode( ',', (string) $in['uploader_tags'] )
					)
				),
				0,
				API_Client::MAX_TAGS
			)
		) : $d['uploader_tags'];
		$out['delivery_signed_secret'] = isset( $in['delivery_signed_secret'] ) ? strtolower( (string) preg_replace( '/[^0-9a-f]/i', '', (string) $in['delivery_signed_secret'] ) ) : '';
		$out['delivery_signed_ttl']    = isset( $in['delivery_signed_ttl'] ) ? max( 5 * MINUTE_IN_SECONDS, min( YEAR_IN_SECONDS, (int) $in['delivery_signed_ttl'] ) ) : DAY_IN_SECONDS;

		$widths = isset( $in['delivery_srcset_widths'] ) ? (string) $in['delivery_srcset_widths'] : $d['delivery_srcset_widths'];
		$widths = array_filter( array_map( 'absint', explode( ',', $widths ) ) );
		$widths = array_values(
			array_unique(
				array_filter(
					$widths,
					static function ( $w ) {
						return $w >= 64 && $w <= 5000;
					}
				)
			)
		);
		sort( $widths );
		$out['delivery_srcset_widths'] = $widths ? implode( ',', $widths ) : $d['delivery_srcset_widths'];

		$out['delivery_custom_ops'] = isset( $in['delivery_custom_ops'] ) ? CDN_URL::sanitize_ops( (string) $in['delivery_custom_ops'] ) : '';
		$out['delivery_exclude']    = isset( $in['delivery_exclude'] ) ? sanitize_textarea_field( (string) $in['delivery_exclude'] ) : '';

		$out['sync_batch_size'] = isset( $in['sync_batch_size'] ) ? max( 1, min( 50, (int) $in['sync_batch_size'] ) ) : 10;
		$out['sync_method']     = isset( $in['sync_method'] ) && in_array( $in['sync_method'], array( 'auto', 'upload', 'from_url' ), true ) ? $in['sync_method'] : 'auto';
		$mimes                  = isset( $in['sync_mime_types'] ) ? (array) $in['sync_mime_types'] : $d['sync_mime_types'];
		$out['sync_mime_types'] = array_values( array_intersect( array_map( 'sanitize_key', $mimes ), array( 'image', 'video', 'audio', 'application', 'text' ) ) );

		$out['video_preload']       = isset( $in['video_preload'] ) && in_array( $in['video_preload'], array( 'none', 'metadata', 'auto' ), true ) ? $in['video_preload'] : 'metadata';
		$out['video_poster_offset'] = isset( $in['video_poster_offset'] ) && preg_match( '/^(\d{1,2}(:\d{1,2}){0,2})?$/', (string) $in['video_poster_offset'] ) ? (string) $in['video_poster_offset'] : '0:01';

		$out['webhook_secret'] = isset( $in['webhook_secret'] ) ? substr( preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $in['webhook_secret'] ), 0, 32 ) : '';

		return $out;
	}

	/**
	 * Register option with REST schema so the React settings UI can read/write it.
	 */
	public function register_setting() {
		register_setting(
			'uploadcare',
			self::OPTION,
			array(
				'type'              => 'object',
				'default'           => self::defaults(),
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'show_in_rest'      => false, // We expose a dedicated, secret-masking REST controller instead.
			)
		);
	}

	/**
	 * Resolved CDN base.
	 *
	 * @return string
	 */
	public static function cdn_base() {
		$s = self::get_all();
		if ( ! empty( $s['cdn_base'] ) ) {
			return $s['cdn_base'];
		}
		if ( ! empty( $s['cdn_host_detected'] ) ) {
			return $s['cdn_host_detected'];
		}
		// Not verified yet. Projects created on or after 4 September 2025 can't use ucarecdn.com, so
		// fall back to the project's own *.ucarecd.net subdomain. Sites migrated from 3.x never get
		// here: the migration pins the host they used. Older projects whose subdomain doesn't serve
		// their files are switched to ucarecdn.com by verification, which runs on connect, on admin
		// page loads until it succeeds, and as soon as the first file is linked.
		return '' !== $s['public_key'] ? CDN_URL::default_base_for_key( $s['public_key'] ) : CDN_URL::DEFAULT_HOST;
	}

	/**
	 * Tags added to every upload from this site. "{site}" becomes the site's host name.
	 *
	 * @return string[]
	 */
	public static function upload_tags() {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$tags = explode( ',', str_replace( '{site}', $host, (string) self::get( 'uploader_tags' ) ) );
		return API_Client::clean_tags( $tags );
	}

	/**
	 * Host for front-end delivery URLs: the signed-delivery domain when signed delivery is on,
	 * otherwise cdn_base(). Uploads, downloads and the uploader keep using cdn_base().
	 *
	 * @return string
	 */
	public static function delivery_base() {
		return Signed_Delivery::enabled() ? (string) self::get( 'delivery_signed_domain' ) : self::cdn_base();
	}

	/**
	 * Verify the CDN host from a real file. Needs only the public key, so it also works for sites
	 * without a secret key, and it runs before any URL for a newly linked file is rendered.
	 *
	 * @param string $uuid File UUID.
	 * @return string Verified host, or '' if neither host serves the file (e.g. network error).
	 */
	public static function verify_cdn_host_from_file( $uuid ) {
		$s = self::get_all();
		if ( ! empty( $s['cdn_base'] ) || ! empty( $s['cdn_host_detected'] ) || '' === $s['public_key'] || '' === (string) $uuid ) {
			return '';
		}
		foreach ( array( CDN_URL::default_base_for_key( $s['public_key'] ), CDN_URL::DEFAULT_HOST ) as $host ) {
			$probe = wp_remote_head(
				$host . '/' . rawurlencode( (string) $uuid ) . '/',
				array(
					'timeout'     => 10,
					'redirection' => 2,
				)
			);
			if ( ! is_wp_error( $probe ) && 200 === (int) wp_remote_retrieve_response_code( $probe ) ) {
				self::update( array( 'cdn_host_detected' => $host ) );
				return $host;
			}
		}
		return '';
	}

	/**
	 * Work out which CDN host serves this project's files.
	 *
	 * Order: a custom CNAME reported by Uploadcare; the project's *.ucarecd.net subdomain, but only
	 * if a real file loads from it; otherwise the host Uploadcare reports (ucarecdn.com for older
	 * projects). Never switches an older project to a host that doesn't serve its files.
	 *
	 * @param API_Client $api Client.
	 * @return string Host with scheme, or '' when it can't be determined (e.g. network error).
	 */
	public static function detect_cdn_host( API_Client $api ) {
		$prefixed = CDN_URL::default_base_for_key( $api->public_key() );
		$list     = $api->list_files( array( 'limit' => 1 ) );
		if ( is_wp_error( $list ) ) {
			return '';
		}
		if ( empty( $list['results'][0]['uuid'] ) ) {
			return $prefixed; // No files yet: projects with no files are new projects.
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
	 * Verify and store the CDN host once for connected sites that don't have one yet
	 * (e.g. keys set in wp-config.php). Upgrades from v3 already carry the host v3 used.
	 */
	public static function ensure_cdn_host() {
		$s = self::get_all();
		if ( '' === $s['public_key'] || ! empty( $s['cdn_base'] ) || ! empty( $s['cdn_host_detected'] ) ) {
			return;
		}
		if ( get_transient( 'uploadcare_cdn_detect_wait' ) ) {
			return; // Last attempt failed recently; don't retry on every request.
		}
		if ( ! self::is_connected() ) {
			// No secret key: verify from a file already in the Media Library, if there is one.
			$uuid = Attachments::any_uuid();
			if ( '' !== $uuid && '' === self::verify_cdn_host_from_file( $uuid ) ) {
				set_transient( 'uploadcare_cdn_detect_wait', 1, HOUR_IN_SECONDS );
			}
			return;
		}
		$host = self::detect_cdn_host( API_Client::from_settings() );
		if ( '' === $host ) {
			set_transient( 'uploadcare_cdn_detect_wait', 1, HOUR_IN_SECONDS );
			return;
		}
		self::update( array( 'cdn_host_detected' => $host ) );
	}
}
