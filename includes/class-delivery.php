<?php
/**
 * CDN delivery: rewrites attachment URLs, srcset, content images and (optionally) whole pages.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end (and admin) URL rewriting for Uploadcare-backed attachments.
 */
class Delivery {

	/** Attribute added to <img> tags we've already rewritten, so later passes leave them alone. */
	const MARKER = 'data-uc';

	/** @var array<string,int> URL → attachment id cache for the current request. */
	private $url_id_cache = array();

	/** @var bool */
	private $lqip_assets_printed = false;

	/** @var int Database lookups for unknown URLs in this request. */
	private $url_lookups = 0;

	/** Max database lookups for unknown URLs per request (protects against pages stuffed with fake upload URLs). */
	const MAX_URL_LOOKUPS = 60;

	/** @var int Expensive LIKE fallback searches in this request. */
	private $like_lookups = 0;

	/** Max LIKE fallback searches per request. */
	const MAX_LIKE_LOOKUPS = 10;

	/**
	 * Largest width or height the CDN resizes to: preview, resize and scale_crop return 400 above it.
	 * Explicit JPEG output allows up to CDN_MAX_DIMENSION_JPEG; every other output, including
	 * format/auto (AVIF/WebP), stops at 3000.
	 */
	const CDN_MAX_DIMENSION = 3000;

	/** Size limit when the output format is explicitly JPEG. */
	const CDN_MAX_DIMENSION_JPEG = 5000;

	/**
	 * The CDN size limit for the configured output format.
	 *
	 * @return int
	 */
	public static function cdn_max_dimension() {
		return 'jpeg' === Settings::get( 'delivery_format' ) ? self::CDN_MAX_DIMENSION_JPEG : self::CDN_MAX_DIMENSION;
	}

	/** @var array<int,string> Temporary extra ops per attachment (e.g. block-level transformations). */
	private $extra_ops = array();

	/** @var array<int,string> Temporary replacement for an attachment's own ops (a block-level edit). */
	private $base_ops = array();

	/**
	 * Run $callback with extra ops applied to an attachment's URLs.
	 *
	 * @param int         $attachment_id ID.
	 * @param string      $ops           Ops added after the attachment's own ops.
	 * @param callable    $callback      Callback.
	 * @param string|null $base_ops      When set, replaces the attachment's own ops (a block-level edit).
	 * @return mixed
	 */
	public function with_ops( $attachment_id, $ops, $callback, $base_ops = null ) {
		$attachment_id                     = (int) $attachment_id;
		$prev                              = isset( $this->extra_ops[ $attachment_id ] ) ? $this->extra_ops[ $attachment_id ] : null;
		$prev_base                         = isset( $this->base_ops[ $attachment_id ] ) ? $this->base_ops[ $attachment_id ] : null;
		$this->extra_ops[ $attachment_id ] = (string) $ops;
		if ( null !== $base_ops ) {
			$this->base_ops[ $attachment_id ] = (string) $base_ops;
		}
		try {
			return call_user_func( $callback );
		} finally {
			if ( null === $prev ) {
				unset( $this->extra_ops[ $attachment_id ] );
			} else {
				$this->extra_ops[ $attachment_id ] = $prev;
			}
			if ( null === $prev_base ) {
				unset( $this->base_ops[ $attachment_id ] );
			} else {
				$this->base_ops[ $attachment_id ] = $prev_base;
			}
		}
	}

	/**
	 * The attachment's own ops, or the block-level edit that replaces them while rendering.
	 *
	 * @param int $attachment_id ID.
	 * @return string
	 */
	private function attachment_ops( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		return isset( $this->base_ops[ $attachment_id ] ) ? $this->base_ops[ $attachment_id ] : Attachments::get_ops( $attachment_id );
	}

	/** Hooks. */
	public function register() {
		if ( ! $this->enabled() ) {
			return;
		}
		add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 99, 2 );
		add_filter( 'wp_get_original_image_url', array( $this, 'filter_original_image_url' ), 99, 2 );
		add_filter( 'image_downsize', array( $this, 'filter_image_downsize' ), 10, 3 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'filter_srcset' ), 99, 5 );
		add_filter( 'wp_image_file_matches_image_meta', array( $this, 'filter_file_matches' ), 10, 4 );
		add_filter( 'wp_content_img_tag', array( $this, 'filter_content_img_tag' ), 20, 3 );
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'filter_image_attributes' ), 20, 3 );
		add_filter( 'wp_resource_hints', array( $this, 'resource_hints' ), 10, 2 );
		add_filter( 'rest_prepare_attachment', array( $this, 'filter_rest_sizes' ), 10, 2 );

		if ( Settings::get( 'delivery_rewrite_full_page' ) ) {
			add_action( 'template_redirect', array( $this, 'start_output_buffer' ), 1 );
		}
		if ( 'lqip' === Settings::get( 'delivery_lazy_load' ) ) {
			add_action( 'wp_footer', array( $this, 'print_lqip_assets' ), 5 );
		}
	}

	/** @return bool */
	public function enabled() {
		return (bool) Settings::get( 'delivery_enabled' ) && Settings::is_connected();
	}

	// URL building.

	/**
	 * Should this attachment be delivered from the CDN?
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public function should_deliver( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( ! $attachment_id || ! Attachments::is_uploadcare( $attachment_id ) || Attachments::is_delivery_disabled( $attachment_id ) ) {
			return false;
		}
		$info = Attachments::get_file_info( $attachment_id );
		$mime = ! empty( $info['mime_type'] ) ? $info['mime_type'] : get_post_mime_type( $attachment_id );
		if ( 0 !== strpos( (string) $mime, 'image/' ) && ! Settings::get( 'delivery_video_cdn' ) ) {
			return false;
		}
		$exclude = trim( (string) Settings::get( 'delivery_exclude' ) );
		if ( '' !== $exclude ) {
			$name = ! empty( $info['original_filename'] ) ? $info['original_filename'] : wp_basename( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
			foreach ( preg_split( '/[\r\n,]+/', $exclude ) as $pattern ) {
				$pattern = trim( $pattern );
				if ( '' === $pattern ) {
					continue;
				}
				if ( fnmatch( $pattern, $name, FNM_CASEFOLD ) || fnmatch( $pattern, (string) $mime, FNM_CASEFOLD ) ) {
					return false;
				}
			}
		}
		/**
		 * Filter whether an attachment is delivered from the Uploadcare CDN.
		 *
		 * @param bool $deliver       Deliver.
		 * @param int  $attachment_id Attachment ID.
		 */
		return (bool) apply_filters( 'uploadcare_should_deliver', true, $attachment_id );
	}

	/**
	 * Original dimensions of an image attachment.
	 *
	 * @param int $attachment_id ID.
	 * @return array{0:int,1:int}
	 */
	public function original_dimensions( $attachment_id ) {
		list( $w, $h ) = $this->source_dimensions( $attachment_id );
		if ( ! $w || ! $h ) {
			return array( $w, $h );
		}
		$ops = $this->attachment_ops( $attachment_id );
		if ( ! empty( $this->extra_ops[ (int) $attachment_id ] ) ) {
			$ops .= '/-/' . $this->extra_ops[ (int) $attachment_id ];
		}
		return '' === trim( $ops, '/-' ) ? array( $w, $h ) : self::apply_ops_to_dimensions( $w, $h, $ops );
	}

	/**
	 * Dimensions of the 'full' URL: the max width setting, within the CDN's size limit.
	 *
	 * @param int $attachment_id ID.
	 * @return array{0:int,1:int}
	 */
	public function full_dimensions( $attachment_id ) {
		list( $w, $h ) = $this->original_dimensions( $attachment_id );
		if ( $w && $h && $this->is_transformable_image( $attachment_id ) ) {
			list( $w, $h ) = wp_constrain_dimensions( $w, $h, $this->max_width(), self::cdn_max_dimension() );
		}
		return array( (int) $w, (int) $h );
	}

	/** @return int Max width setting, within the CDN's size limit. */
	private function max_width() {
		$max = (int) Settings::get( 'delivery_max_width' );
		return $max > 0 ? min( $max, self::cdn_max_dimension() ) : self::cdn_max_dimension();
	}

	/**
	 * Shrink a box proportionally so neither side exceeds the CDN's size limit.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 * @return array{0:int,1:int}
	 */
	private static function within_cdn_limit( $w, $h ) {
		$limit = self::cdn_max_dimension();
		if ( $w <= $limit && $h <= $limit ) {
			return array( $w, $h );
		}
		$ratio = min( $limit / max( 1, $w ), $limit / max( 1, $h ) );
		return array( max( 1, (int) floor( $w * $ratio ) ), max( 1, (int) floor( $h * $ratio ) ) );
	}

	/**
	 * Predict output dimensions of crop/rotate/resize ops (enough for correct width/height + srcset).
	 *
	 * @param int    $w   Width.
	 * @param int    $h   Height.
	 * @param string $ops Ops chain.
	 * @return array{0:int,1:int}
	 */
	public static function apply_ops_to_dimensions( $w, $h, $ops ) {
		$ops = preg_replace( '#^[-/]+|[-/]+$#', '', (string) $ops );
		foreach ( explode( '/-/', $ops ) as $op ) {
			$parts = explode( '/', trim( $op, '/' ) );
			$name  = array_shift( $parts );
			$arg   = isset( $parts[0] ) ? $parts[0] : '';
			if ( 'crop' === $name ) {
				if ( 'face' === $arg || 'image' === $arg ) {
					$arg = isset( $parts[1] ) ? $parts[1] : '';
				}
				if ( preg_match( '/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/', $arg, $m ) && (float) $m[2] > 0 ) {
					$ratio = (float) $m[1] / (float) $m[2];
					if ( $w / $h > $ratio ) {
						$w = (int) round( $h * $ratio );
					} else {
						$h = (int) round( $w / $ratio );
					}
				} elseif ( preg_match( '/^(\d+)(p?)x(\d+)(p?)$/', $arg, $m ) ) {
					$cw = 'p' === $m[2] ? (int) round( $w * $m[1] / 100 ) : (int) $m[1];
					$ch = 'p' === $m[4] ? (int) round( $h * $m[3] / 100 ) : (int) $m[3];
					$w  = min( $w, $cw );
					$h  = min( $h, $ch );
				}
			} elseif ( 'rotate' === $name && in_array( (int) $arg, array( 90, 270 ), true ) ) {
				list( $w, $h ) = array( $h, $w );
			} elseif ( in_array( $name, array( 'resize', 'smart_resize', 'scale_crop', 'preview' ), true ) && preg_match( '/^(\d*)x(\d*)$/', $arg, $m ) ) {
				$tw = (int) $m[1];
				$th = (int) $m[2];
				if ( 'scale_crop' === $name || 'smart_resize' === $name ) {
					$w = $tw ? $tw : $w;
					$h = $th ? $th : $h;
				} else {
					list( $w, $h ) = wp_constrain_dimensions( $w, $h, $tw, $th );
				}
			}
		}
		return array( max( 1, (int) $w ), max( 1, (int) $h ) );
	}

	/**
	 * Dimensions of the stored original file.
	 *
	 * @param int $attachment_id ID.
	 * @return array{0:int,1:int}
	 */
	public function source_dimensions( $attachment_id ) {
		$info = Attachments::get_file_info( $attachment_id );
		$w    = ! empty( $info['width'] ) ? (int) $info['width'] : 0;
		$h    = ! empty( $info['height'] ) ? (int) $info['height'] : 0;
		if ( ! $w || ! $h ) {
			$meta = wp_get_attachment_metadata( $attachment_id, true );
			if ( is_array( $meta ) ) {
				$w = ! empty( $meta['width'] ) ? (int) $meta['width'] : 0;
				$h = ! empty( $meta['height'] ) ? (int) $meta['height'] : 0;
			}
		}
		return array( $w, $h );
	}

	/**
	 * Is the attachment an image we can transform (not SVG)?
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public function is_transformable_image( $attachment_id ) {
		$info = Attachments::get_file_info( $attachment_id );
		$mime = ! empty( $info['mime_type'] ) ? $info['mime_type'] : get_post_mime_type( $attachment_id );
		if ( 0 !== strpos( (string) $mime, 'image/' ) ) {
			return false;
		}
		if ( in_array( $mime, array( 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon' ), true ) ) {
			return false;
		}
		list( $w, $h ) = $this->source_dimensions( $attachment_id );
		return $w > 0 && $h > 0;
	}

	/**
	 * Start a CDN URL for an attachment with its base (per-asset) operations applied.
	 *
	 * @param int $attachment_id ID.
	 * @return CDN_URL|null
	 */
	public function base_url( $attachment_id ) {
		$uuid = Attachments::get_uuid( $attachment_id );
		if ( '' === $uuid ) {
			return null;
		}
		$cdn = CDN_URL::for( $uuid, Settings::delivery_base() );
		$ops = $this->attachment_ops( $attachment_id );
		if ( '' !== $ops ) {
			$cdn->raw( $ops );
		}
		if ( ! empty( $this->extra_ops[ (int) $attachment_id ] ) ) {
			$cdn->raw( $this->extra_ops[ (int) $attachment_id ] );
		}
		return $cdn;
	}

	/**
	 * Append the global optimization operations.
	 *
	 * @param CDN_URL $cdn           URL.
	 * @param int     $attachment_id ID.
	 * @param bool    $has_core_op   Whether a resize/crop/preview op precedes (required for strip_meta).
	 * @return CDN_URL
	 */
	public function apply_global_ops( CDN_URL $cdn, $attachment_id, $has_core_op ) {
		if ( ! $has_core_op ) {
			// Caps the width only; the height is the CDN's limit, so tall images keep their size.
			$cdn->preview( $this->max_width(), self::cdn_max_dimension() );
		}
		$format = Settings::get( 'delivery_format' );
		if ( 'preserve' !== $format ) {
			$cdn->format( $format );
		}
		$cdn->quality( Settings::get( 'delivery_quality' ) );
		if ( Settings::get( 'delivery_progressive' ) ) {
			$cdn->progressive( true );
		}
		$strip = Settings::get( 'delivery_strip_meta' );
		if ( 'none' !== $strip ) {
			$cdn->strip_meta( $strip );
		}
		if ( ! Settings::get( 'delivery_autorotate' ) ) {
			$cdn->autorotate( false );
		}
		$custom = trim( (string) Settings::get( 'delivery_custom_ops' ) );
		if ( '' !== $custom ) {
			$cdn->raw( $custom );
		}
		/**
		 * Filter the CDN URL builder after global operations are applied.
		 *
		 * @param CDN_URL $cdn           Builder.
		 * @param int     $attachment_id Attachment ID.
		 */
		return apply_filters( 'uploadcare_cdn_url_builder', $cdn, $attachment_id );
	}

	/**
	 * Filename to append to CDN URLs (SEO / readability).
	 *
	 * @param int $attachment_id ID.
	 * @return string
	 */
	public function filename_for( $attachment_id ) {
		if ( ! Settings::get( 'delivery_append_filename' ) ) {
			return '';
		}
		$info = Attachments::get_file_info( $attachment_id );
		$name = ! empty( $info['original_filename'] ) ? $info['original_filename'] : wp_basename( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
		return $name ? sanitize_file_name( $name ) : '';
	}

	/**
	 * Full-size CDN URL for an attachment (with optimization ops for images).
	 *
	 * @param int $attachment_id ID.
	 * @return string
	 */
	public function full_url( $attachment_id ) {
		$cdn = $this->base_url( $attachment_id );
		if ( ! $cdn ) {
			return '';
		}
		if ( $this->is_transformable_image( $attachment_id ) ) {
			$this->apply_global_ops( $cdn, $attachment_id, false );
		}
		return $cdn->url( $this->filename_for( $attachment_id ) );
	}

	/**
	 * Untransformed CDN URL (original file).
	 *
	 * @param int $attachment_id ID.
	 * @return string
	 */
	public function original_url( $attachment_id ) {
		$uuid = Attachments::get_uuid( $attachment_id );
		if ( '' === $uuid ) {
			return '';
		}
		return CDN_URL::for( $uuid, Settings::delivery_base() )->url( $this->filename_for( $attachment_id ) );
	}

	/**
	 * CDN URL + dimensions for a specific target box.
	 *
	 * @param int  $attachment_id ID.
	 * @param int  $width         Target width (0 = auto).
	 * @param int  $height        Target height (0 = auto).
	 * @param bool $crop          Hard crop to exact box.
	 * @return array{0:string,1:int,2:int}|null
	 */
	public function sized_url( $attachment_id, $width, $height, $crop = false ) {
		$cdn = $this->base_url( $attachment_id );
		if ( ! $cdn || ! $this->is_transformable_image( $attachment_id ) ) {
			return null;
		}
		list( $ow, $oh ) = $this->original_dimensions( $attachment_id );
		$width           = (int) $width;
		$height          = (int) $height;

		if ( $crop && $width && $height ) {
			// Don't upscale: shrink the crop box proportionally if it's larger than the original.
			if ( $width > $ow || $height > $oh ) {
				$ratio  = min( $ow / $width, $oh / $height );
				$width  = max( 1, (int) floor( $width * $ratio ) );
				$height = max( 1, (int) floor( $height * $ratio ) );
			}
			$gravity = Settings::get( 'delivery_smart_crop' ) ? 'smart' : 'center';
			/**
			 * Filter the scale_crop gravity used for hard-cropped sizes.
			 *
			 * @param string $gravity       'smart'|'center'|...
			 * @param int    $attachment_id Attachment ID.
			 */
			$gravity                = apply_filters( 'uploadcare_crop_gravity', $gravity, $attachment_id );
			list( $width, $height ) = self::within_cdn_limit( $width, $height );
			$cdn->scale_crop( $width, $height, $gravity );
			$w = $width;
			$h = $height;
		} else {
			list( $w, $h ) = wp_constrain_dimensions( $ow, $oh, $width ? $width : 0, $height ? $height : 0 );
			if ( ! $w || ! $h || ( $w >= $ow && $h >= $oh ) ) {
				// Requested box is larger than the original: deliver the original size.
				$w = $ow;
				$h = $oh;
			}
			list( $w, $h ) = self::within_cdn_limit( $w, $h );
			$cdn->preview( $w, $h );
		}
		$this->apply_global_ops( $cdn, $attachment_id, true );
		return array( $cdn->url( $this->filename_for( $attachment_id ) ), $w, $h );
	}

	/**
	 * Resolve a named/array size into a box + crop flag.
	 *
	 * @param string|int[] $size Size.
	 * @return array{0:int,1:int,2:bool}|null Null for 'full'/unknown.
	 */
	public function resolve_size( $size ) {
		if ( is_array( $size ) ) {
			return array( (int) $size[0], isset( $size[1] ) ? (int) $size[1] : 0, false );
		}
		if ( 'full' === $size || 'original' === $size ) {
			return null;
		}
		$sizes = wp_get_registered_image_subsizes();
		if ( isset( $sizes[ $size ] ) ) {
			$s = $sizes[ $size ];
			return array( (int) $s['width'], (int) $s['height'], (bool) $s['crop'] );
		}
		return null;
	}

	/**
	 * Public helper: URL for an attachment at a WP size.
	 *
	 * @param int          $attachment_id ID.
	 * @param string|int[] $size          Size.
	 * @return string
	 */
	public function url_for( $attachment_id, $size = 'full' ) {
		if ( ! $this->should_deliver( $attachment_id ) ) {
			return (string) wp_get_attachment_image_url( $attachment_id, $size );
		}
		$box = $this->resolve_size( $size );
		if ( null === $box ) {
			return $this->full_url( $attachment_id );
		}
		$sized = $this->sized_url( $attachment_id, $box[0], $box[1], $box[2] );
		return $sized ? $sized[0] : $this->full_url( $attachment_id );
	}

	// Core filters.

	/**
	 * Filter: wp_get_attachment_url → CDN.
	 *
	 * @param string $url           URL.
	 * @param int    $attachment_id ID.
	 * @return string
	 */
	public function filter_attachment_url( $url, $attachment_id ) {
		if ( ! $this->should_deliver( $attachment_id ) ) {
			return $url;
		}
		$cdn = $this->full_url( $attachment_id );
		return $cdn ? $cdn : $url;
	}

	/**
	 * @param string $url           URL.
	 * @param int    $attachment_id ID.
	 * @return string
	 */
	public function filter_original_image_url( $url, $attachment_id ) {
		if ( ! $this->should_deliver( $attachment_id ) ) {
			return $url;
		}
		$cdn = $this->original_url( $attachment_id );
		return $cdn ? $cdn : $url;
	}

	/**
	 * Filter: image_downsize → CDN-resized URL for registered sizes.
	 *
	 * @param bool|array   $out  Short-circuit value.
	 * @param int          $id   Attachment ID.
	 * @param string|int[] $size Size.
	 * @return bool|array
	 */
	public function filter_image_downsize( $out, $id, $size ) {
		if ( $out || ! $this->should_deliver( $id ) || ! $this->is_transformable_image( $id ) ) {
			return $out;
		}
		$box             = $this->resolve_size( $size );
		list( $ow, $oh ) = $this->original_dimensions( $id );
		if ( null === $box ) {
			list( $fw, $fh ) = $this->full_dimensions( $id );
			list( $w, $h )   = image_constrain_size_for_editor( $fw, $fh, $size );
			return array( $this->full_url( $id ), $w, $h, false );
		}
		$sized = $this->sized_url( $id, $box[0], $box[1], $box[2] );
		if ( ! $sized ) {
			return $out;
		}
		$is_intermediate = ! ( $sized[1] === $ow && $sized[2] === $oh );
		return array( $sized[0], $sized[1], $sized[2], $is_intermediate );
	}

	/**
	 * Filter: REST attachment → list CDN sizes the file has no local thumbnail for.
	 * The block editor only offers sizes found in media_details.sizes, so without this an image
	 * uploaded straight to Uploadcare could only be inserted at full size.
	 *
	 * @param \WP_REST_Response $response   Response.
	 * @param \WP_Post          $attachment Attachment.
	 * @return \WP_REST_Response
	 */
	public function filter_rest_sizes( $response, $attachment ) {
		$id   = (int) $attachment->ID;
		$data = $response->get_data();
		if ( ! isset( $data['media_details'] ) || ! is_array( $data['media_details'] ) || ! $this->should_deliver( $id ) || ! $this->is_transformable_image( $id ) ) {
			return $response;
		}
		$sizes = isset( $data['media_details']['sizes'] ) && is_array( $data['media_details']['sizes'] ) ? $data['media_details']['sizes'] : array();
		$mime  = (string) get_post_mime_type( $id );
		$file  = $this->filename_for( $id );
		foreach ( array_merge( array_keys( wp_get_registered_image_subsizes() ), array( 'full' ) ) as $size ) {
			if ( isset( $sizes[ $size ] ) ) {
				continue;
			}
			$src = $this->filter_image_downsize( false, $id, $size );
			// Like core, skip sizes that would only repeat the full image.
			if ( ! $src || ( 'full' !== $size && empty( $src[3] ) ) ) {
				continue;
			}
			$sizes[ $size ] = array(
				'file'       => $file,
				'width'      => (int) $src[1],
				'height'     => (int) $src[2],
				'mime_type'  => $mime,
				'source_url' => $src[0],
			);
		}
		$data['media_details']['sizes'] = $sizes;
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Candidate widths for srcset, capped to the original/max width.
	 *
	 * @param int $attachment_id ID.
	 * @param int $display_width Width of the rendered size.
	 * @param int $original_width Original width.
	 * @return int[]
	 */
	public function srcset_widths( $attachment_id, $display_width, $original_width ) {
		$widths = array_map( 'absint', explode( ',', (string) Settings::get( 'delivery_srcset_widths' ) ) );
		$max    = min( (int) $original_width, (int) Settings::get( 'delivery_max_width' ) );
		// Allow up to 2x of the displayed width for HiDPI, but never beyond the original.
		$cap    = $display_width ? min( $max, $display_width * 2 ) : $max;
		$widths = array_filter(
			$widths,
			static function ( $w ) use ( $cap ) {
				return $w > 0 && $w <= $cap;
			}
		);
		if ( $display_width && $display_width <= $cap ) {
			$widths[] = $display_width;
		}
		if ( $cap > 0 ) {
			$widths[] = $cap;
		}
		$widths = array_values( array_unique( array_map( 'intval', $widths ) ) );
		sort( $widths );
		/**
		 * Filter srcset candidate widths.
		 *
		 * @param int[] $widths        Widths.
		 * @param int   $attachment_id Attachment ID.
		 * @param int   $display_width Rendered width.
		 */
		return apply_filters( 'uploadcare_srcset_widths', $widths, $attachment_id, $display_width );
	}

	/**
	 * Filter: wp_calculate_image_srcset → width-descriptor srcset of CDN resizes.
	 *
	 * @param array  $sources       Sources.
	 * @param array  $size_array    [w, h] of the rendered image.
	 * @param string $image_src     Src.
	 * @param array  $image_meta    Meta.
	 * @param int    $attachment_id ID.
	 * @return array|false
	 */
	public function filter_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		if ( ! Settings::get( 'delivery_responsive' ) || ! $this->should_deliver( $attachment_id ) || ! $this->is_transformable_image( $attachment_id ) ) {
			return $sources;
		}
		list( $ow, $oh ) = $this->original_dimensions( $attachment_id );
		$dw              = isset( $size_array[0] ) ? (int) $size_array[0] : 0;
		$dh              = isset( $size_array[1] ) ? (int) $size_array[1] : 0;
		if ( ! $dw || ! $dh || ! $ow || ! $oh ) {
			return $sources;
		}
		// Detect hard crops: rendered aspect differs from the original aspect.
		$is_crop = abs( ( $dw / $dh ) - ( $ow / $oh ) ) > 0.02;
		$out     = array();
		foreach ( $this->srcset_widths( $attachment_id, $dw, $ow ) as $w ) {
			$h = $is_crop ? (int) round( $w * $dh / $dw ) : 0;
			if ( $is_crop && ( $w > $ow || $h > $oh ) ) {
				continue;
			}
			$sized = $this->sized_url( $attachment_id, $w, $h, $is_crop );
			if ( $sized ) {
				$out[ $sized[1] ] = array(
					'url'        => $sized[0],
					'descriptor' => 'w',
					'value'      => $sized[1],
				);
			}
		}
		if ( count( $out ) < 2 ) {
			return false;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Build a srcset attribute value directly (core's wp_calculate_image_srcset() rejects CDN srcs).
	 *
	 * @param int $attachment_id ID.
	 * @param int $width         Rendered width.
	 * @param int $height        Rendered height.
	 * @return string Empty when not applicable.
	 */
	public function srcset_string( $attachment_id, $width, $height ) {
		$sources = $this->filter_srcset( array(), array( (int) $width, (int) $height ), '', array(), $attachment_id );
		if ( ! is_array( $sources ) || count( $sources ) < 2 ) {
			return '';
		}
		$parts = array();
		foreach ( $sources as $source ) {
			$parts[] = str_replace( ' ', '%20', $source['url'] ) . ' ' . $source['value'] . $source['descriptor'];
		}
		return implode( ', ', $parts );
	}

	/**
	 * Core compares the src filename with meta; CDN URLs with ops never match. Say yes for our URLs.
	 *
	 * @param bool   $matches          Match.
	 * @param string $image_location URL.
	 * @param array  $image_meta     Meta.
	 * @param int    $attachment_id  ID.
	 * @return bool
	 */
	public function filter_file_matches( $matches, $image_location, $image_meta, $attachment_id ) {
		if ( $matches ) {
			return $matches;
		}
		return CDN_URL::is_cdn_url( $image_location, Settings::cdn_base() ) && $this->should_deliver( $attachment_id );
	}

	/**
	 * Add LQIP placeholder + hint attributes to wp_get_attachment_image() output.
	 *
	 * @param array    $attr       Attributes.
	 * @param \WP_Post $attachment Attachment.
	 * @param mixed    $size       Size.
	 * @return array
	 */
	public function filter_image_attributes( $attr, $attachment, $size ) {
		if ( ! $this->should_deliver( $attachment->ID ) || ! $this->is_transformable_image( $attachment->ID ) ) {
			return $attr;
		}
		if ( Settings::get( 'delivery_responsive' ) && empty( $attr['srcset'] ) ) {
			$w = isset( $attr['width'] ) ? (int) $attr['width'] : 0;
			$h = isset( $attr['height'] ) ? (int) $attr['height'] : 0;
			if ( ! $w || ! $h ) {
				$src = image_downsize( $attachment->ID, $size );
				$w   = $src ? (int) $src[1] : 0;
				$h   = $src ? (int) $src[2] : 0;
			}
			$srcset = $w && $h ? $this->srcset_string( $attachment->ID, $w, $h ) : '';
			if ( $srcset ) {
				$attr['srcset'] = $srcset;
				if ( empty( $attr['sizes'] ) ) {
					$attr['sizes'] = (string) wp_calculate_image_sizes( array( $w, $h ), null, null, $attachment->ID );
				}
			}
		}
		$attr[ self::MARKER ] = '1';
		if ( is_admin() ) {
			return $attr;
		}
		if ( 'lqip' === Settings::get( 'delivery_lazy_load' ) && ( ! isset( $attr['loading'] ) || 'eager' !== $attr['loading'] ) ) {
			$attr = $this->add_lqip_attrs( $attr, $attachment->ID );
		}
		return $attr;
	}

	/**
	 * @param array $attr          Attributes.
	 * @param int   $attachment_id ID.
	 * @return array
	 */
	private function add_lqip_attrs( array $attr, $attachment_id ) {
		$lqip = $this->lqip_url( $attachment_id );
		if ( ! $lqip ) {
			return $attr;
		}
		$style          = isset( $attr['style'] ) ? rtrim( $attr['style'], '; ' ) . ';' : '';
		$attr['style']  = $style . 'background-image:url(' . esc_url( $lqip ) . ');background-size:cover;background-position:center;';
		$attr['class']  = trim( ( isset( $attr['class'] ) ? $attr['class'] : '' ) . ' uc-lqip' );
		$attr['onload'] = "this.classList.add('uc-loaded')";
		return $attr;
	}

	/**
	 * Tiny blurred placeholder URL.
	 *
	 * @param int $attachment_id ID.
	 * @return string
	 */
	public function lqip_url( $attachment_id ) {
		$cdn = $this->base_url( $attachment_id );
		if ( ! $cdn ) {
			return '';
		}
		$cdn->preview( 32, 32 )->blur( (int) Settings::get( 'delivery_lqip_blur' ) )->quality( 'lightest' )->format( 'auto' );
		return $cdn->url();
	}

	/** Print the small CSS needed for LQIP fade-in. */
	public function print_lqip_assets() {
		if ( $this->lqip_assets_printed ) {
			return;
		}
		$this->lqip_assets_printed = true;
		echo '<style id="uploadcare-lqip">img.uc-lqip{transition:filter .3s ease;filter:blur(0)}img.uc-lqip:not(.uc-loaded){filter:blur(6px)}img.uc-lqip.uc-loaded{background-image:none!important}</style>' . "\n";
	}

	/**
	 * Preconnect to the CDN host.
	 *
	 * @param array  $urls          URLs.
	 * @param string $relation_type Type.
	 * @return array
	 */
	public function resource_hints( $urls, $relation_type ) {
		if ( 'preconnect' === $relation_type ) {
			$urls[] = array(
				'href' => Settings::delivery_base(),
				'crossorigin',
			);
		}
		return $urls;
	}

	// Content images.

	/**
	 * Filter: wp_content_img_tag → rewrite <img> inside post content.
	 *
	 * @param string $filtered_image HTML.
	 * @param string $context        Context.
	 * @param int    $attachment_id  ID (0 if unknown).
	 * @return string
	 */
	public function filter_content_img_tag( $filtered_image, $context, $attachment_id ) {
		if ( ! Settings::get( 'delivery_rewrite_content' ) ) {
			return $filtered_image;
		}
		$p = new \WP_HTML_Tag_Processor( $filtered_image );
		if ( ! $p->next_tag( array( 'tag_name' => 'img' ) ) ) {
			return $filtered_image;
		}
		if ( null !== $p->get_attribute( self::MARKER ) && 'uploadcare_block' !== $context ) {
			return $filtered_image;
		}
		$src = (string) $p->get_attribute( 'src' );
		if ( '' === $src ) {
			return $filtered_image;
		}
		if ( ! $attachment_id ) {
			$attachment_id = $this->attachment_id_from_url( $src );
		}
		if ( ! $attachment_id || ! $this->should_deliver( $attachment_id ) ) {
			return $filtered_image;
		}
		$is_cdn = CDN_URL::is_cdn_url( $src, Settings::cdn_base() );

		if ( ! $this->is_transformable_image( $attachment_id ) ) {
			if ( ! $is_cdn ) {
				$p->set_attribute( 'src', $this->full_url( $attachment_id ) );
			}
			return $p->get_updated_html();
		}

		// GIF → video.
		$info = Attachments::get_file_info( $attachment_id );
		if ( Settings::get( 'delivery_gif2video' ) && isset( $info['mime_type'] ) && 'image/gif' === $info['mime_type'] ) {
			$video = $this->gif_video_markup( $attachment_id, $p );
			if ( $video ) {
				return $video;
			}
		}

		// Work out the intended render size.
		$width  = (int) $p->get_attribute( 'width' );
		$height = (int) $p->get_attribute( 'height' );
		$class  = (string) $p->get_attribute( 'class' );
		$size   = 'full';
		if ( preg_match( '/\bsize-([a-z0-9_-]+)\b/i', $class, $m ) ) {
			$size = $m[1];
		}
		$box = $this->resolve_size( $size );
		if ( null === $box && $width ) {
			list( $fw ) = $this->full_dimensions( $attachment_id );
			// A width at or above the full size (often added by core from metadata) means the full image.
			$box = $fw && $width >= $fw ? null : array( $width, $height, false );
		}

		if ( null === $box ) {
			$new_src       = $this->full_url( $attachment_id );
			list( $w, $h ) = $this->full_dimensions( $attachment_id );
		} else {
			$sized = $this->sized_url( $attachment_id, $box[0], $box[1], $box[2] );
			if ( ! $sized ) {
				return $filtered_image;
			}
			list( $new_src, $w, $h ) = $sized;
		}
		$p->set_attribute( 'src', $new_src );
		if ( ! $width && $w ) {
			$p->set_attribute( 'width', (string) $w );
		}
		if ( ! $height && $h ) {
			$p->set_attribute( 'height', (string) $h );
		}
		if ( Settings::get( 'delivery_responsive' ) ) {
			$srcset = $this->srcset_string( $attachment_id, $w, $h );
			if ( $srcset ) {
				$p->set_attribute( 'srcset', $srcset );
				if ( null === $p->get_attribute( 'sizes' ) ) {
					$sizes = wp_calculate_image_sizes( array( $w, $h ), $new_src, null, $attachment_id );
					if ( $sizes ) {
						$p->set_attribute( 'sizes', $sizes );
					}
				}
			} else {
				$p->remove_attribute( 'srcset' );
			}
		}
		if ( ! $is_cdn && false === strpos( $class, 'wp-image-' ) ) {
			$p->add_class( 'wp-image-' . $attachment_id );
		}
		$p->set_attribute( self::MARKER, '1' );
		if ( 'lqip' === Settings::get( 'delivery_lazy_load' ) && 'eager' !== $p->get_attribute( 'loading' ) ) {
			$lqip = $this->lqip_url( $attachment_id );
			if ( $lqip ) {
				$style = (string) $p->get_attribute( 'style' );
				$style = $style ? rtrim( $style, '; ' ) . ';' : '';
				$p->set_attribute( 'style', $style . 'background-image:url(' . esc_url( $lqip ) . ');background-size:cover;background-position:center;' );
				$p->add_class( 'uc-lqip' );
				$p->set_attribute( 'onload', "this.classList.add('uc-loaded')" );
			}
		}
		return $p->get_updated_html();
	}

	/**
	 * Replace an animated GIF <img> with a looping, muted <video>.
	 *
	 * @param int                    $attachment_id ID.
	 * @param \WP_HTML_Tag_Processor $p             Processor positioned on the img.
	 * @return string
	 */
	private function gif_video_markup( $attachment_id, \WP_HTML_Tag_Processor $p ) {
		$uuid = Attachments::get_uuid( $attachment_id );
		if ( '' === $uuid ) {
			return '';
		}
		$base   = Settings::delivery_base() . '/' . $uuid . '/gif2video/';
		$width  = (int) $p->get_attribute( 'width' );
		$height = (int) $p->get_attribute( 'height' );
		$class  = (string) $p->get_attribute( 'class' );
		$alt    = (string) $p->get_attribute( 'alt' );
		$poster = $this->base_url( $attachment_id )->preview( $width ? $width : 1000, $height ? $height : 1000 )->format( 'auto' )->quality( 'lighter' )->url();
		$attrs  = sprintf( ' class="%s"', esc_attr( trim( $class . ' uc-gif2video' ) ) );
		if ( $width ) {
			$attrs .= ' width="' . $width . '"';
		}
		if ( $height ) {
			$attrs .= ' height="' . $height . '"';
		}
		return sprintf(
			'<video%s autoplay loop muted playsinline poster="%s" aria-label="%s"><source src="%s" type="video/webm"><source src="%s" type="video/mp4"></video>',
			$attrs,
			esc_url( $poster ),
			esc_attr( $alt ),
			esc_url( Signed_Delivery::sign_url( $base . '-/format/webm/-/quality/lighter/', $uuid ) ),
			esc_url( Signed_Delivery::sign_url( $base . '-/format/mp4/-/quality/lighter/', $uuid ) )
		);
	}

	/**
	 * Map a local upload URL (optionally with a -WxH suffix) to an attachment id.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	public function attachment_id_from_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return 0;
		}
		if ( CDN_URL::is_cdn_url( $url, Settings::cdn_base() ) ) {
			$parts = CDN_URL::split( $url );
			return $parts ? Attachments::get_id_by_uuid( $parts['uuid'] ) : 0;
		}
		$key = md5( $url );
		if ( isset( $this->url_id_cache[ $key ] ) ) {
			return $this->url_id_cache[ $key ];
		}
		$cached = wp_cache_get( 'uc_url_' . $key, 'uploadcare' );
		if ( false !== $cached ) {
			$this->url_id_cache[ $key ] = (int) $cached;
			return (int) $cached;
		}
		// Bound database work per request so pages stuffed with fake upload URLs can't be used to load the database.
		if ( $this->url_lookups >= self::MAX_URL_LOOKUPS ) {
			return 0;
		}
		++$this->url_lookups;
		$uploads = wp_get_upload_dir();
		$base    = set_url_scheme( $uploads['baseurl'], 'http' );
		$clean   = set_url_scheme( strtok( $url, '?#' ), 'http' );
		$id      = 0;
		if ( 0 === strpos( $clean, $base ) ) {
			$relative = ltrim( substr( $clean, strlen( $base ) ), '/' );
			$id       = $this->attachment_id_from_relative_path( $relative );
			if ( ! $id ) {
				// Strip -WxH (and -scaled) suffixes.
				$stripped = preg_replace( '/-(\d+x\d+|scaled)(\.[a-z0-9]+)$/i', '$2', $relative );
				if ( $stripped !== $relative ) {
					$id = $this->attachment_id_from_relative_path( $stripped );
				}
			}
		}
		$this->url_id_cache[ $key ] = $id;
		wp_cache_set( 'uc_url_' . $key, $id, 'uploadcare', 12 * HOUR_IN_SECONDS );
		return $id;
	}

	/**
	 * @param string $relative Path relative to uploads basedir.
	 * @return int
	 */
	private function attachment_id_from_relative_path( $relative ) {
		global $wpdb;
		$relative = rawurldecode( $relative );
		$id       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $id && $this->like_lookups < self::MAX_LIKE_LOOKUPS ) {
			++$this->like_lookups;
			// Scaled originals: meta 'original_image' lives inside _wp_attachment_metadata; fall back to basename search within the same dir.
			$dir  = dirname( $relative );
			$like = '%' . $wpdb->esc_like( wp_basename( $relative ) );
			$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND meta_value LIKE %s AND post_id IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s) LIMIT 1", $like, $wpdb->esc_like( '.' === $dir ? '' : $dir . '/' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $id;
	}

	// Whole-page rewrite.

	/** Start buffering the front-end response. */
	public function start_output_buffer() {
		if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_embed() ) {
			return;
		}
		ob_start( array( $this, 'rewrite_html' ) );
	}

	/**
	 * Replace any remaining local upload URLs with CDN URLs.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public function rewrite_html( $html ) {
		if ( ! is_string( $html ) || '' === $html || false === stripos( $html, '<html' ) ) {
			return $html;
		}
		$uploads = wp_get_upload_dir();
		$base    = preg_quote( preg_replace( '#^https?:#', '', $uploads['baseurl'] ), '#' );
		if ( ! preg_match_all( '#(?:https?:)?' . $base . '/[^\s"\'<>()\\\\]+?\.(?:jpe?g|png|gif|webp|avif|bmp|tiff?|heic|svg|mp4|webm|mov|m4v|ogv|mp3|wav|ogg|pdf|zip)(?=[\s"\'<>()?\#]|$)#i', $html, $m ) ) {
			return $html;
		}
		// Bound the work per page; lookups are also capped in attachment_id_from_url().
		$urls = array_slice( array_unique( $m[0] ), 0, 300 );
		$map  = array();
		foreach ( $urls as $url ) {
			$abs = 0 === strpos( $url, '//' ) ? 'https:' . $url : $url;
			$id  = $this->attachment_id_from_url( $abs );
			if ( ! $id || ! $this->should_deliver( $id ) ) {
				continue;
			}
			$new = '';
			if ( $this->is_transformable_image( $id ) && preg_match( '/-(\d+)x(\d+)\.[a-z0-9]+$/i', $url, $dm ) ) {
				$sized = $this->sized_url( $id, (int) $dm[1], (int) $dm[2], $this->looks_cropped( $id, (int) $dm[1], (int) $dm[2] ) );
				$new   = $sized ? $sized[0] : '';
			}
			if ( '' === $new ) {
				$new = $this->full_url( $id );
			}
			if ( $new ) {
				$map[ $url ] = $new;
			}
		}
		if ( ! $map ) {
			return $html;
		}
		// Longest keys first so "-300x200.jpg" is replaced before ".jpg".
		uksort(
			$map,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return strtr( $html, $map );
	}

	/**
	 * Whether a -WxH size matches a cropped registered size.
	 *
	 * @param int $id ID.
	 * @param int $w  W.
	 * @param int $h  H.
	 * @return bool
	 */
	private function looks_cropped( $id, $w, $h ) {
		list( $ow, $oh ) = $this->original_dimensions( $id );
		if ( ! $ow || ! $oh ) {
			return false;
		}
		return abs( ( $w / $h ) - ( $ow / $oh ) ) > 0.02;
	}
}
