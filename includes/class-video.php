<?php
/**
 * Video delivery: adaptive bitrate streaming (HLS) with the Uploadcare video player.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Renders WordPress videos (Video block, [video] shortcode) with <uc-video>, which streams
 * {cdn}/{uuid}/adaptive_video/. Falls back to the original MP4 from the CDN when the project
 * has adaptive streaming disabled or the stream isn't available.
 */
class Video {

	const META_HLS      = '_uploadcare_hls';
	const PROBE_HOOK    = 'uploadcare_probe_hls';
	const HANDLE_PLAYER = 'uploadcare-video-player';

	/** Hooks. */
	public function register() {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_action( self::PROBE_HOOK, array( $this, 'run_scheduled_probe' ) );
		add_action( 'uploadcare_attachment_linked', array( $this, 'on_linked' ), 10, 2 );
		add_filter( 'block_type_metadata', array( $this, 'add_core_video_attributes' ) );

		if ( ! self::enabled() ) {
			return;
		}
		add_filter( 'render_block_core/video', array( $this, 'render_video_block' ), 20, 2 );
		add_filter( 'wp_video_shortcode_override', array( $this, 'render_video_shortcode' ), 20, 2 );
	}

	/** @return bool */
	public static function enabled() {
		return Settings::is_connected() && Settings::get( 'delivery_enabled' ) && Settings::get( 'video_adaptive' );
	}

	/** Register the player script. */
	public function register_assets() {
		$base = UPLOADCARE_URL . 'assets/vendor/uc-video/';
		$ver  = UPLOADCARE_VIDEO_PLAYER_VERSION;
		wp_register_script( self::HANDLE_PLAYER, $base . 'uc-video.min.js', array(), $ver, array( 'in_footer' => true ) );
		wp_add_inline_script( self::HANDLE_PLAYER, self::fallback_script(), 'after' );
		wp_register_style( self::HANDLE_PLAYER, $base . 'uc-video.css', array(), $ver );
		wp_add_inline_style( self::HANDLE_PLAYER, 'uc-video.uploadcare-video{display:block;width:100%;max-width:100%;background:#000}uc-video.uploadcare-video:not(:defined){aspect-ratio:var(--uc-video-ratio,16/9)}' );
	}

	/**
	 * If the player can't load a stream, swap in a native <video> with the original file.
	 *
	 * @return string
	 */
	private static function fallback_script() {
		return "(function(){function swap(el){if(el.dataset.ucFallen||!el.dataset.fallback){return;}el.dataset.ucFallen='1';var v=document.createElement('video');v.src=el.dataset.fallback;v.controls=true;v.playsInline=true;v.preload='metadata';v.style.width='100%';v.className='uploadcare-video-fallback';if(el.getAttribute('poster')){v.poster=el.getAttribute('poster');}if(el.hasAttribute('loop')){v.loop=true;}if(el.hasAttribute('muted')){v.muted=true;}el.replaceWith(v);}function watch(el){if(el.dataset.ucWatched){return;}el.dataset.ucWatched='1';if(typeof el.on==='function'){el.on('error',function(){swap(el);});}}function scan(root){(root.querySelectorAll?root:document).querySelectorAll('uc-video[data-fallback]').forEach(watch);}if(!window.customElements){document.querySelectorAll('uc-video[data-fallback]').forEach(swap);return;}customElements.whenDefined('uc-video').then(function(){scan(document);new MutationObserver(function(m){m.forEach(function(r){r.addedNodes.forEach(function(n){if(n.nodeType!==1){return;}if(n.tagName==='UC-VIDEO'){watch(n);}else{scan(n);}});});}).observe(document.documentElement,{childList:true,subtree:true});});})();";
	}

	/**
	 * Register Uploadcare attributes on core/video so the block validates server-side.
	 *
	 * @param array $metadata Metadata.
	 * @return array
	 */
	public function add_core_video_attributes( $metadata ) {
		if ( isset( $metadata['name'] ) && 'core/video' === $metadata['name'] ) {
			$metadata['attributes']['uploadcareAdaptive']     = array(
				'type'    => 'boolean',
				'default' => true,
			);
			$metadata['attributes']['uploadcarePosterOffset'] = array(
				'type'    => 'string',
				'default' => '',
			);
		}
		return $metadata;
	}

	// Stream availability.

	/**
	 * Cached HLS status for an attachment.
	 *
	 * @param int $attachment_id ID.
	 * @return string ready|unavailable|unknown
	 */
	public static function hls_status( $attachment_id ) {
		$data = get_post_meta( (int) $attachment_id, self::META_HLS, true );
		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			return 'unknown';
		}
		// Re-check negatives periodically: the project may enable adaptive streaming later.
		if ( 'unavailable' === $data['status'] && ( time() - (int) $data['checked'] ) > 6 * HOUR_IN_SECONDS ) {
			return 'unknown';
		}
		return (string) $data['status'];
	}

	/**
	 * HLS manifest URL.
	 *
	 * @param int $attachment_id ID.
	 * @return string
	 */
	public static function hls_url( $attachment_id ) {
		$uuid = Attachments::get_uuid( $attachment_id );
		return $uuid ? Settings::cdn_base() . '/' . $uuid . '/adaptive_video/' : '';
	}

	/**
	 * Check whether the CDN serves an HLS stream for the attachment, and cache the answer.
	 *
	 * @param int $attachment_id ID.
	 * @return string ready|unavailable|unknown
	 */
	public function probe( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$url           = self::hls_url( $attachment_id );
		if ( '' === $url ) {
			return 'unknown';
		}
		$res    = wp_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'limit_response_size' => 4096,
			)
		);
		$code   = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$body   = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
		$status = 'unknown';
		if ( 200 === $code && 0 === strpos( ltrim( $body ), '#EXTM3U' ) ) {
			$status = 'ready';
		} elseif ( $code >= 400 && $code < 500 ) {
			$status = 'unavailable';
		}
		if ( 'unknown' !== $status ) {
			update_post_meta(
				$attachment_id,
				self::META_HLS,
				array(
					'status'  => $status,
					'checked' => time(),
				)
			);
		}
		Log::info(
			'HLS probe',
			array(
				'attachment' => $attachment_id,
				'status'     => $status,
				'http'       => $code,
			)
		);
		return $status;
	}

	/**
	 * Cron callback for scheduled probes.
	 *
	 * @param int $attachment_id ID.
	 */
	public function run_scheduled_probe( $attachment_id ) {
		$this->probe( (int) $attachment_id );
	}

	/**
	 * Schedule a probe without blocking the request.
	 *
	 * @param int $attachment_id ID.
	 * @param int $delay         Seconds.
	 */
	public static function schedule_probe( $attachment_id, $delay = 5 ) {
		$args = array( (int) $attachment_id );
		if ( ! wp_next_scheduled( self::PROBE_HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::PROBE_HOOK, $args );
		}
	}

	/**
	 * New/updated video links: forget the cached status and probe soon.
	 *
	 * @param int   $attachment_id ID.
	 * @param array $info          File info.
	 */
	public function on_linked( $attachment_id, $info ) {
		if ( isset( $info['mime_type'] ) && 0 === strpos( (string) $info['mime_type'], 'video/' ) ) {
			delete_post_meta( (int) $attachment_id, self::META_HLS );
			self::schedule_probe( $attachment_id, 20 );
		}
	}

	// Rendering.

	/**
	 * Is this a video attachment we can stream?
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public static function is_streamable( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( ! $attachment_id || ! Attachments::is_uploadcare( $attachment_id ) || Attachments::is_delivery_disabled( $attachment_id ) ) {
			return false;
		}
		return 0 === strpos( (string) get_post_mime_type( $attachment_id ), 'video/' );
	}

	/**
	 * Player markup for an attachment, or '' to leave WordPress's output alone.
	 *
	 * @param int   $attachment_id ID.
	 * @param array $opts          autoplay, loop, muted, controls, playsinline, preload, poster, poster_offset.
	 * @return string
	 */
	public static function player_markup( $attachment_id, array $opts = array() ) {
		if ( ! self::is_streamable( $attachment_id ) ) {
			return '';
		}
		if ( Signed_Delivery::enabled() ) {
			// The player builds HLS URLs from the UUID and can't carry a token to the stream's
			// segments, so serve the signed MP4 (wp_get_attachment_url) through the native player.
			return '';
		}
		$status = self::hls_status( $attachment_id );
		if ( 'unknown' === $status ) {
			self::schedule_probe( $attachment_id );
		}
		if ( 'ready' !== $status ) {
			return ''; // WordPress renders the CDN MP4 (wp_get_attachment_url is already rewritten).
		}

		$opts  = wp_parse_args(
			$opts,
			array(
				'autoplay'      => false,
				'loop'          => false,
				'muted'         => false,
				'controls'      => true,
				'playsinline'   => true,
				'preload'       => (string) Settings::get( 'video_preload' ),
				'poster'        => '',
				'poster_offset' => (string) Settings::get( 'video_poster_offset' ),
				'class'         => '',
			)
		);
		$info  = Attachments::get_file_info( $attachment_id );
		$w     = ! empty( $info['video']['width'] ) ? (int) $info['video']['width'] : 0;
		$h     = ! empty( $info['video']['height'] ) ? (int) $info['video']['height'] : 0;
		$ratio = ( $w && $h ) ? $w . '/' . $h : '16/9';

		$attrs = array(
			'class'         => trim( 'uploadcare-video ' . $opts['class'] ),
			'uuid'          => Attachments::get_uuid( $attachment_id ),
			'cdn-cname'     => Settings::cdn_base(),
			'show-logo'     => Settings::get( 'video_show_logo' ) ? 'true' : 'false',
			'fill'          => 'true', // Fill the host box (which carries the video's aspect ratio) instead of Video.js's fixed 426x240.
			'preload'       => in_array( $opts['preload'], array( 'none', 'metadata', 'auto' ), true ) ? $opts['preload'] : 'metadata',
			'data-fallback' => wp_get_attachment_url( $attachment_id ),
			'style'         => '--uc-video-ratio:' . $ratio . ';aspect-ratio:' . $ratio,
		);
		if ( $opts['poster'] ) {
			$attrs['poster'] = esc_url_raw( $opts['poster'] );
		} elseif ( '' !== $opts['poster_offset'] && preg_match( '/^\d{1,2}(:\d{1,2}){0,2}$/', $opts['poster_offset'] ) ) {
			$attrs['poster-offset'] = $opts['poster_offset'];
		}
		$html = '<uc-video';
		foreach ( $attrs as $k => $v ) {
			$html .= sprintf( ' %s="%s"', $k, esc_attr( (string) $v ) );
		}
		foreach ( array( 'controls', 'playsinline', 'loop', 'muted' ) as $flag ) {
			if ( ! empty( $opts[ $flag ] ) ) {
				$html .= ' ' . $flag;
			}
		}
		if ( ! empty( $opts['autoplay'] ) ) {
			// Browsers only allow autoplay when muted.
			$html .= ' autoplay="muted" muted';
		}
		$html .= '></uc-video>';

		// No-JS fallback.
		$html .= sprintf(
			'<noscript><video src="%s" controls playsinline preload="metadata" style="width:100%%"></video></noscript>',
			esc_url( wp_get_attachment_url( $attachment_id ) )
		);

		wp_enqueue_script( self::HANDLE_PLAYER );
		wp_enqueue_style( self::HANDLE_PLAYER );
		return $html;
	}

	/**
	 * Replace the <video> inside a core/video block with the player.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function render_video_block( $content, $block ) {
		$a  = isset( $block['attrs'] ) ? $block['attrs'] : array();
		$id = isset( $a['id'] ) ? (int) $a['id'] : 0;
		if ( ! $id || ( isset( $a['uploadcareAdaptive'] ) && false === $a['uploadcareAdaptive'] ) ) {
			return $content;
		}
		$p = new \WP_HTML_Tag_Processor( $content );
		if ( ! $p->next_tag( array( 'tag_name' => 'video' ) ) ) {
			return $content;
		}
		$player = self::player_markup(
			$id,
			array(
				'autoplay'      => null !== $p->get_attribute( 'autoplay' ),
				'loop'          => null !== $p->get_attribute( 'loop' ),
				'muted'         => null !== $p->get_attribute( 'muted' ),
				'controls'      => null !== $p->get_attribute( 'controls' ),
				'playsinline'   => true,
				'preload'       => (string) ( $p->get_attribute( 'preload' ) ? $p->get_attribute( 'preload' ) : Settings::get( 'video_preload' ) ),
				'poster'        => (string) $p->get_attribute( 'poster' ),
				'poster_offset' => isset( $a['uploadcarePosterOffset'] ) && '' !== $a['uploadcarePosterOffset'] ? (string) $a['uploadcarePosterOffset'] : (string) Settings::get( 'video_poster_offset' ),
			)
		);
		if ( '' === $player ) {
			return $content;
		}
		return (string) preg_replace( '#<video\b[^>]*>.*?</video>#is', $player, $content, 1 );
	}

	/**
	 * Short-circuit [video] for Uploadcare-backed attachments.
	 *
	 * @param string $html Override (empty to continue).
	 * @param array  $attr Shortcode attributes.
	 * @return string
	 */
	public function render_video_shortcode( $html, $attr ) {
		if ( '' !== $html ) {
			return $html;
		}
		$src = '';
		foreach ( array( 'src', 'mp4', 'm4v', 'webm', 'ogv', 'mov' ) as $k ) {
			if ( ! empty( $attr[ $k ] ) ) {
				$src = (string) $attr[ $k ];
				break;
			}
		}
		$delivery = Plugin::instance()->get( 'delivery' );
		$id       = $src && $delivery ? $delivery->attachment_id_from_url( $src ) : 0;
		if ( ! $id ) {
			return $html;
		}
		$player = self::player_markup(
			$id,
			array(
				'autoplay' => ! empty( $attr['autoplay'] ) && 'off' !== $attr['autoplay'],
				'loop'     => ! empty( $attr['loop'] ) && 'off' !== $attr['loop'],
				'muted'    => ! empty( $attr['muted'] ) && 'off' !== $attr['muted'],
				'preload'  => ! empty( $attr['preload'] ) ? (string) $attr['preload'] : (string) Settings::get( 'video_preload' ),
				'poster'   => ! empty( $attr['poster'] ) ? (string) $attr['poster'] : '',
			)
		);
		if ( '' === $player ) {
			return $html;
		}
		$width = ! empty( $attr['width'] ) ? (int) $attr['width'] : 0;
		return sprintf( '<div class="wp-video uploadcare-video-wrap"%s>%s</div>', $width ? ' style="max-width:' . $width . 'px"' : '', $player );
	}
}
