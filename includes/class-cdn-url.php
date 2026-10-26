<?php
/**
 * Builds Uploadcare CDN URLs with on-the-fly image transformations.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable-ish fluent builder for `https://<cdn>/<uuid>/-/op/args/.../filename`.
 *
 * Example:
 *   CDN_URL::for( $uuid )->resize( 800 )->quality( 'smart' )->format( 'auto' )->url( 'photo.jpg' );
 */
final class CDN_URL {

	/** Default public CDN host. */
	const DEFAULT_HOST = 'https://ucarecdn.com';

	/** Max dimension the CDN accepts for a single resize axis. */
	const MAX_DIMENSION = 5000;

	/** @var string */
	private $uuid;

	/** @var string */
	private $base;

	/** @var string[] Ordered list of operations, each already in `name/args` form. */
	private $ops = array();

	/**
	 * @param string $uuid File UUID.
	 * @param string $base CDN base (scheme + host), no trailing slash.
	 */
	public function __construct( $uuid, $base = '' ) {
		$this->uuid = $uuid;
		$this->base = untrailingslashit( $base ? $base : self::DEFAULT_HOST );
	}

	/**
	 * Factory.
	 *
	 * @param string $uuid File UUID.
	 * @param string $base Optional CDN base.
	 * @return self
	 */
	public static function for( $uuid, $base = '' ) {
		return new self( $uuid, $base );
	}

	/**
	 * Build from an existing CDN URL, preserving operations already present.
	 *
	 * @param string $url Existing CDN URL.
	 * @return self|null Null if the URL is not a recognisable Uploadcare CDN URL.
	 */
	public static function parse( $url ) {
		$parts = self::split( $url );
		if ( ! $parts ) {
			return null;
		}
		$instance      = new self( $parts['uuid'], $parts['base'] );
		$instance->ops = $parts['ops'];
		return $instance;
	}

	/**
	 * Split a CDN URL into base, uuid, ops and filename.
	 *
	 * @param string $url URL.
	 * @return array{base:string,uuid:string,ops:string[],filename:string}|null
	 */
	public static function split( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		if ( ! preg_match( '#^(https?://[^/]+)/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/(.*)$#i', $url, $m ) ) {
			return null;
		}
		$rest     = $m[3];
		$filename = '';
		// A trailing segment that contains a dot (and isn't followed by "/") is the filename.
		if ( '' !== $rest && '/' !== substr( $rest, -1 ) ) {
			$slash = strrpos( $rest, '/' );
			$last  = false === $slash ? $rest : substr( $rest, $slash + 1 );
			if ( false !== strpos( $last, '.' ) ) {
				$filename = $last;
				$rest     = false === $slash ? '' : substr( $rest, 0, $slash + 1 );
			}
		}
		$ops  = array();
		$rest = trim( $rest, '/' );
		if ( 0 === strpos( $rest, '-/' ) ) {
			$rest = substr( $rest, 2 );
		} elseif ( '-' === $rest ) {
			$rest = '';
		}
		if ( '' !== $rest ) {
			foreach ( explode( '/-/', $rest ) as $segment ) {
				$segment = trim( $segment, '/' );
				if ( '' !== $segment ) {
					$ops[] = $segment;
				}
			}
		}
		return array(
			'base'     => $m[1],
			'uuid'     => strtolower( $m[2] ),
			'ops'      => $ops,
			'filename' => $filename,
		);
	}

	/**
	 * Is the URL an Uploadcare CDN URL (public host or the configured custom CNAME)?
	 *
	 * @param string $url  URL.
	 * @param string $base Configured CDN base; public host is always accepted.
	 * @return bool
	 */
	public static function is_cdn_url( $url, $base = '' ) {
		$parts = self::split( $url );
		if ( ! $parts ) {
			return false;
		}
		$host = wp_parse_url( $parts['base'], PHP_URL_HOST );
		if ( 'ucarecdn.com' === $host || preg_match( '/\.ucarecd\.net$/', (string) $host ) ) {
			return true;
		}
		return $base && untrailingslashit( $base ) === $parts['base'];
	}

	/**
	 * Project-specific CDN host: base36( sha256( pubkey ) )[0:10] + ".ucarecd.net".
	 * Pure PHP; no bcmath/gmp needed.
	 *
	 * @param string $pubkey Public key.
	 * @return string e.g. "https://1s4oyld5dc.ucarecd.net"
	 */
	public static function default_base_for_key( $pubkey ) {
		$cached = wp_cache_get( 'uc_cdn_prefix_' . $pubkey, 'uploadcare' );
		if ( false !== $cached ) {
			return $cached;
		}
		$hex    = hash( 'sha256', $pubkey );
		$digits = array_map( 'hexdec', str_split( $hex ) ); // base-16 digits, most significant first.
		$out    = '';
		$alpha  = '0123456789abcdefghijklmnopqrstuvwxyz';
		// Repeated long division by 36 on the digit array.
		while ( ! empty( $digits ) ) {
			$quotient  = array();
			$remainder = 0;
			foreach ( $digits as $d ) {
				$acc       = $remainder * 16 + $d;
				$q         = intdiv( $acc, 36 );
				$remainder = $acc % 36;
				if ( $quotient || $q ) {
					$quotient[] = $q;
				}
			}
			$out    = $alpha[ $remainder ] . $out;
			$digits = $quotient;
		}
		$base = 'https://' . substr( $out, 0, 10 ) . '.ucarecd.net';
		wp_cache_set( 'uc_cdn_prefix_' . $pubkey, $base, 'uploadcare' );
		return $base;
	}

	/**
	 * Is this one of Uploadcare's own CDN hosts (legacy ucarecdn.com or a *.ucarecd.net project subdomain)?
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function is_uploadcare_host( $host ) {
		$host = strtolower( (string) $host );
		return 'ucarecdn.com' === $host || (bool) preg_match( '/(^|\.)ucarecd\.net$/', $host );
	}

	/** @return string */
	public function uuid() {
		return $this->uuid;
	}

	/** @return string[] */
	public function ops() {
		return $this->ops;
	}

	/**
	 * Does this URL already contain the given operation?
	 *
	 * @param string $name Operation name.
	 * @return bool
	 */
	public function has( $name ) {
		foreach ( $this->ops as $op ) {
			if ( $op === $name || 0 === strpos( $op, $name . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove all instances of an operation.
	 *
	 * @param string $name Operation name.
	 * @return $this
	 */
	public function without( $name ) {
		$this->ops = array_values(
			array_filter(
				$this->ops,
				static function ( $op ) use ( $name ) {
					return ! ( $op === $name || 0 === strpos( $op, $name . '/' ) );
				}
			)
		);
		return $this;
	}

	/**
	 * Sanitize a user-supplied operation chain: allowed characters only, no empty or ".." path segments.
	 *
	 * @param string $ops e.g. "-/crop/1:1/center/-/enhance/50/".
	 * @return string e.g. "crop/1:1/center/-/enhance/50" (no leading "-/" or trailing "/").
	 */
	public static function sanitize_ops( $ops ) {
		$ops   = preg_replace( '#[^a-zA-Z0-9_/\-\.,:%x]#', '', (string) $ops );
		$clean = array();
		foreach ( explode( '/', $ops ) as $segment ) {
			if ( '' === $segment || '.' === $segment || false !== strpos( $segment, '..' ) ) {
				continue;
			}
			$clean[] = $segment;
		}
		$ops = implode( '/', $clean );
		$ops = preg_replace( '#^-(/|$)#', '', $ops );
		return (string) preg_replace( '#/-$#', '', $ops );
	}

	/**
	 * Append a raw operation (e.g. "resize/300x").
	 *
	 * @param string $op Operation without leading "-/" or trailing "/".
	 * @return $this
	 */
	public function op( $op ) {
		$op = trim( (string) $op, "/ \t\n\r" );
		if ( 0 === strpos( $op, '-/' ) ) {
			$op = substr( $op, 2 );
		}
		// Never allow path traversal or empty segments to reach the URL.
		if ( false !== strpos( $op, '..' ) || false !== strpos( $op, '//' ) ) {
			return $this;
		}
		if ( '' !== $op ) {
			$this->ops[] = $op;
		}
		return $this;
	}

	/**
	 * Append several raw ops from a string like "-/resize/300x/-/quality/smart/".
	 *
	 * @param string $ops Operation string.
	 * @return $this
	 */
	public function raw( $ops ) {
		$ops = trim( (string) $ops );
		if ( '' === $ops ) {
			return $this;
		}
		// Operations are separated by "/-/" only: commas are part of arguments (10,10 offsets, 50p,50p focal points).
		$pieces = preg_split( '#/-/|^-/#', $ops );
		foreach ( (array) $pieces as $piece ) {
			$this->op( $piece );
		}
		return $this;
	}

	/**
	 * Resize. Pass null/0 for an axis to keep aspect ratio.
	 *
	 * @param int|null $width  Width.
	 * @param int|null $height Height.
	 * @return $this
	 */
	public function resize( $width, $height = null ) {
		$w = self::dim( $width );
		$h = self::dim( $height );
		if ( ! $w && ! $h ) {
			return $this;
		}
		return $this->op( 'resize/' . ( $w ? $w : '' ) . 'x' . ( $h ? $h : '' ) );
	}

	/**
	 * Smart resize (content-aware, keeps aspect by cropping intelligently). Needs both dims.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 * @return $this
	 */
	public function smart_resize( $width, $height ) {
		$w = self::dim( $width );
		$h = self::dim( $height );
		if ( ! $w || ! $h ) {
			return $this->resize( $width, $height );
		}
		return $this->op( "smart_resize/{$w}x{$h}" );
	}

	/**
	 * Scale-crop to exact size.
	 *
	 * @param int    $width   Width.
	 * @param int    $height  Height.
	 * @param string $gravity 'center' | 'smart' | 'smart_faces' | 'smart_objects' | 'smart_faces_objects' | 'smart_objects_faces' | 'smart_objects_points' | 'smart_points' | '' | 'x,y'.
	 * @return $this
	 */
	public function scale_crop( $width, $height, $gravity = 'smart' ) {
		$w = self::dim( $width );
		$h = self::dim( $height );
		if ( ! $w || ! $h ) {
			return $this->resize( $width, $height );
		}
		$gravity = (string) $gravity;
		// Named gravities (center, smart, smart_faces, …) or an x,y focal point like "30p,70p".
		if ( '' !== $gravity && ! preg_match( '/^([a-z_]{1,40}|\d{1,4}p?,\d{1,4}p?)$/', $gravity ) ) {
			$gravity = 'center';
		}
		return $this->op( "scale_crop/{$w}x{$h}" . ( '' !== $gravity ? "/{$gravity}" : '' ) );
	}

	/**
	 * Crop to size with optional offset/alignment.
	 *
	 * @param int    $width  Width.
	 * @param int    $height Height.
	 * @param string $align  'center' | 'x,y' | '10p,20p'.
	 * @return $this
	 */
	public function crop( $width, $height, $align = 'center' ) {
		$w = self::dim( $width );
		$h = self::dim( $height );
		if ( ! $w || ! $h ) {
			return $this;
		}
		return $this->op( "crop/{$w}x{$h}/" . sanitize_text_field( (string) $align ) );
	}

	/**
	 * Downscale so the image fits in a box.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 * @return $this
	 */
	public function preview( $width = 2048, $height = 2048 ) {
		return $this->op( 'preview/' . self::dim( $width ) . 'x' . self::dim( $height ) );
	}

	/**
	 * @param string $mode 'on'|'off'|'fill'.
	 * @return $this
	 */
	public function stretch( $mode = 'off' ) {
		return $this->op( 'stretch/' . ( in_array( $mode, array( 'on', 'off', 'fill' ), true ) ? $mode : 'off' ) );
	}

	/**
	 * @param string $q smart|smart_retina|normal|better|best|lighter|lightest.
	 * @return $this
	 */
	public function quality( $q = 'smart' ) {
		$allowed = array( 'smart', 'smart_retina', 'normal', 'better', 'best', 'lighter', 'lightest' );
		return $this->op( 'quality/' . ( in_array( $q, $allowed, true ) ? $q : 'smart' ) );
	}

	/**
	 * @param string $f auto|jpeg|png|webp|avif|preserve.
	 * @return $this
	 */
	public function format( $f = 'auto' ) {
		$allowed = array( 'auto', 'jpeg', 'png', 'webp', 'preserve' );
		return $this->op( 'format/' . ( in_array( $f, $allowed, true ) ? $f : 'auto' ) );
	}

	/**
	 * Operation: progressive.
	 *
	 * @param mixed $on Value.
	 * @return $this
	 */
	public function progressive( $on = true ) {
		return $this->op( 'progressive/' . ( $on ? 'yes' : 'no' ) );
	}

	/**
	 * Operation: autorotate.
	 *
	 * @param mixed $on Value.
	 * @return $this
	 */
	public function autorotate( $on = true ) {
		return $this->op( 'autorotate/' . ( $on ? 'yes' : 'no' ) );
	}

	/**
	 * @param string $what all|none|sensitive.
	 * @return $this
	 */
	public function strip_meta( $what = 'all' ) {
		return $this->op( 'strip_meta/' . ( in_array( $what, array( 'all', 'none', 'sensitive' ), true ) ? $what : 'all' ) );
	}

	/**
	 * Operation: sharp.
	 *
	 * @param mixed $strength Value.
	 * @return $this
	 */
	public function sharp( $strength = 5 ) {
		return $this->op( 'sharp/' . max( 0, min( 20, (int) $strength ) ) );
	}

	/**
	 * Operation: blur.
	 *
	 * @param mixed $strength Value.
	 * @return $this
	 */
	public function blur( $strength = 10 ) {
		return $this->op( 'blur/' . max( 0, min( 5000, (int) $strength ) ) );
	}

	/**
	 * Operation: enhance.
	 *
	 * @param mixed $strength Value.
	 * @return $this
	 */
	public function enhance( $strength = 50 ) {
		return $this->op( 'enhance/' . max( 0, min( 100, (int) $strength ) ) );
	}

	/**
	 * Operation: grayscale.
	 *
	 * @return $this
	 */
	public function grayscale() {
		return $this->op( 'grayscale' );
	}

	/**
	 * Operation: rotate.
	 *
	 * @param mixed $deg Value.
	 * @return $this
	 */
	public function rotate( $deg ) {
		return $this->op( 'rotate/' . ( (int) $deg ) );
	}

	/**
	 * Operation: flip.
	 *
	 * @return $this
	 */
	public function flip() {
		return $this->op( 'flip' );
	}

	/**
	 * Operation: mirror.
	 *
	 * @return $this
	 */
	public function mirror() {
		return $this->op( 'mirror' );
	}

	/**
	 * @param string $hex Fill colour without "#".
	 * @return $this
	 */
	public function setfill( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		return preg_match( '/^[0-9a-f]{3,8}$/i', $hex ) ? $this->op( 'setfill/' . $hex ) : $this;
	}

	/**
	 * Rounded corners. Accepts "20", "20p", "10,20,30,40", "50p".
	 *
	 * @param string $radius Radius spec.
	 * @return $this
	 */
	public function border_radius( $radius ) {
		return $this->op( 'border_radius/' . preg_replace( '/[^0-9p,]/', '', (string) $radius ) );
	}

	/**
	 * Operation: zoom_objects.
	 *
	 * @param mixed $zoom Value.
	 * @return $this
	 */
	public function zoom_objects( $zoom = 50 ) {
		return $this->op( 'zoom_objects/' . max( 1, min( 100, (int) $zoom ) ) );
	}

	/**
	 * @param string $filter Filter name (e.g. "adaris", "briaril").
	 * @param int    $amount 0..200.
	 * @return $this
	 */
	public function filter( $filter, $amount = 100 ) {
		$filter = preg_replace( '/[^a-z]/', '', strtolower( (string) $filter ) );
		return $filter ? $this->op( "filter/{$filter}/" . max( 0, min( 200, (int) $amount ) ) ) : $this;
	}

	/**
	 * Force download / inline. "inline/no" sets Content-Disposition: attachment.
	 *
	 * @param bool $on Inline.
	 * @return $this
	 */
	public function inline( $on = true ) {
		return $this->op( 'inline/' . ( $on ? 'yes' : 'no' ) );
	}

	/**
	 * Overlay another Uploadcare image.
	 *
	 * @param string $uuid              Overlay UUID or "self".
	 * @param string $relative_dims     e.g. "50px50p".
	 * @param string $relative_coords   e.g. "50p,50p".
	 * @param int    $opacity           0..100.
	 * @return $this
	 */
	public function overlay( $uuid, $relative_dims = '', $relative_coords = '', $opacity = null ) {
		$op = 'overlay/' . ( 'self' === $uuid ? 'self' : preg_replace( '/[^0-9a-f-]/i', '', (string) $uuid ) );
		if ( $relative_dims ) {
			$op .= '/' . preg_replace( '/[^0-9px,]/', '', (string) $relative_dims );
		}
		if ( $relative_coords ) {
			$op .= '/' . preg_replace( '/[^0-9p,]/', '', (string) $relative_coords );
		}
		if ( null !== $opacity ) {
			$op .= '/' . max( 0, min( 100, (int) $opacity ) ) . 'p';
		}
		return $this->op( $op );
	}

	/**
	 * Final URL.
	 *
	 * @param string $filename Optional filename to append for nicer URLs / SEO.
	 * @return string
	 */
	public function url( $filename = '' ) {
		$url = $this->base . '/' . $this->uuid . '/';
		if ( $this->ops ) {
			$url .= '-/' . implode( '/-/', $this->ops ) . '/';
		}
		if ( '' !== $filename ) {
			$url .= rawurlencode( sanitize_file_name( $filename ) );
		}
		return self::$signer ? (string) call_user_func( self::$signer, $url, $this->uuid ) : $url;
	}

	/** @var callable|null Signs URLs on the signed-delivery domain: fn( $url, $uuid ) => $url. */
	private static $signer = null;

	/**
	 * Install (or remove, with null) the URL signer.
	 *
	 * @param callable|null $signer Signer.
	 */
	public static function set_signer( $signer ) {
		self::$signer = is_callable( $signer ) ? $signer : null;
	}

	/** @return string */
	public function __toString() {
		return $this->url();
	}

	/**
	 * Clamp a dimension to the CDN limit; returns 0 for empty values.
	 *
	 * @param mixed $v Value.
	 * @return int
	 */
	private static function dim( $v ) {
		$v = (int) $v;
		if ( $v <= 0 ) {
			return 0;
		}
		return min( $v, self::MAX_DIMENSION );
	}
}
