<?php
/**
 * Block editor integration (server side).
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * - Registers the dynamic `uploadcare/image` block.
 * - Applies `uploadcareOps` on core/image blocks at render time.
 */
class Blocks {

	/** Hooks. */
	public function register() {
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_filter( 'render_block_core/image', array( $this, 'render_core_image' ), 20, 2 );
		add_filter( 'block_type_metadata', array( $this, 'add_core_image_attribute' ) );
	}

	/** Register blocks from build/block/block.json. */
	public function register_blocks() {
		$dir = UPLOADCARE_PATH . 'build/block';
		if ( ! file_exists( $dir . '/block.json' ) ) {
			return;
		}
		register_block_type(
			$dir,
			array(
				'render_callback' => array( $this, 'render_image_block' ),
			)
		);
	}

	/**
	 * Server-side attribute registration so the REST block renderer accepts it.
	 *
	 * @param array $metadata Block metadata.
	 * @return array
	 */
	public function add_core_image_attribute( $metadata ) {
		if ( isset( $metadata['name'] ) && 'core/image' === $metadata['name'] ) {
			$metadata['attributes']['uploadcareOps']        = array(
				'type'    => 'string',
				'default' => '',
			);
			$metadata['attributes']['uploadcareTransforms'] = array(
				'type'    => 'object',
				'default' => array(),
			);
		}
		return $metadata;
	}

	/**
	 * Apply per-block Uploadcare operations to a core/image block.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function render_core_image( $content, $block ) {
		$ops = isset( $block['attrs']['uploadcareOps'] ) ? trim( (string) $block['attrs']['uploadcareOps'] ) : '';
		$id  = isset( $block['attrs']['id'] ) ? (int) $block['attrs']['id'] : 0;
		if ( '' === $ops || ! $id ) {
			return $content;
		}
		$delivery = Plugin::instance()->get( 'delivery' );
		if ( ! $delivery || ! $delivery->enabled() || ! $delivery->should_deliver( $id ) ) {
			return $content;
		}
		$ops  = self::sanitize_ops( $ops );
		$slug = isset( $block['attrs']['sizeSlug'] ) ? sanitize_key( $block['attrs']['sizeSlug'] ) : 'large';
		return preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( $m ) use ( $delivery, $id, $ops, $slug ) {
				// The size class lives on the <figure>; copy it to the <img> so the size is known.
				$tag = new \WP_HTML_Tag_Processor( $m[0] );
				if ( $tag->next_tag( array( 'tag_name' => 'img' ) ) && null === $tag->get_attribute( 'width' ) ) {
					$tag->add_class( 'size-' . $slug );
				}
				$img = $tag->get_updated_html();
				return $delivery->with_ops(
					$id,
					$ops,
					static function () use ( $delivery, $img, $id ) {
						return $delivery->filter_content_img_tag( $img, 'uploadcare_block', $id );
					}
				);
			},
			$content,
			1
		);
	}

	/**
	 * @param string $ops Ops.
	 * @return string
	 */
	public static function sanitize_ops( $ops ) {
		return CDN_URL::sanitize_ops( $ops );
	}

	/**
	 * Render callback for uploadcare/image.
	 *
	 * @param array  $attributes Attributes.
	 * @param string $content    Inner content.
	 * @return string
	 */
	public function render_image_block( $attributes, $content = '' ) {
		$a   = wp_parse_args(
			$attributes,
			array(
				'id'      => 0,
				'uuid'    => '',
				'alt'     => '',
				'caption' => '',
				'size'    => 'large',
				'width'   => 0,
				'height'  => 0,
				'crop'    => '',
				'ops'     => '',
				'href'    => '',
				'loading' => 'lazy',
			)
		);
		$img = self::render_image_markup( $a );
		if ( '' === $img ) {
			return '';
		}
		$caption = '' !== trim( (string) $a['caption'] ) ? '<figcaption class="wp-element-caption">' . wp_kses_post( $a['caption'] ) . '</figcaption>' : '';
		return sprintf( '<figure %s>%s%s</figure>', get_block_wrapper_attributes( array( 'class' => 'uploadcare-image' ) ), $img, $caption );
	}

	/**
	 * Shared <img> builder for the block and shortcode.
	 *
	 * @param array $a id|uuid, size, width, height, crop, ops, alt, class, loading, href.
	 * @return string
	 */
	public static function render_image_markup( array $a ) {
		$id       = isset( $a['id'] ) ? (int) $a['id'] : 0;
		$uuid     = isset( $a['uuid'] ) ? (string) $a['uuid'] : '';
		$ops      = self::sanitize_ops( isset( $a['ops'] ) ? $a['ops'] : '' );
		$width    = isset( $a['width'] ) ? (int) $a['width'] : 0;
		$height   = isset( $a['height'] ) ? (int) $a['height'] : 0;
		$crop     = isset( $a['crop'] ) ? (string) $a['crop'] : '';
		$alt      = isset( $a['alt'] ) ? (string) $a['alt'] : '';
		$loading  = isset( $a['loading'] ) && 'eager' === $a['loading'] ? 'eager' : 'lazy';
		$class    = isset( $a['class'] ) ? (string) $a['class'] : '';
		$href     = isset( $a['href'] ) ? (string) $a['href'] : '';
		$delivery = Plugin::instance()->get( 'delivery' );

		if ( $id && 'attachment' === get_post_type( $id ) ) {
			if ( '' === $alt ) {
				$alt = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			}
			if ( ! $width && ! $height ) {
				$size = isset( $a['size'] ) && $a['size'] ? $a['size'] : 'large';
				$attr = array(
					'loading' => $loading,
					'class'   => trim( 'uploadcare-img ' . $class ),
					'alt'     => $alt,
				);
				$html = $delivery && $delivery->should_deliver( $id )
					? $delivery->with_ops(
						$id,
						$ops,
						static function () use ( $id, $size, $attr ) {
							return wp_get_attachment_image( $id, $size, false, $attr );
						}
					)
					: wp_get_attachment_image( $id, $size, false, $attr );
				return self::wrap_link( $html, $href );
			}
			if ( $delivery && $delivery->should_deliver( $id ) && $delivery->is_transformable_image( $id ) ) {
				return self::wrap_link(
					$delivery->with_ops(
						$id,
						$ops,
						static function () use ( $delivery, $id, $width, $height, $crop, $alt, $loading, $class ) {
							$hard = '' !== $crop && $width && $height;
							if ( $hard ) {
								add_filter(
									'uploadcare_crop_gravity',
									$g = static function () use ( $crop ) {
										return $crop;
									}
								);
							}
							$sized = $delivery->sized_url( $id, $width, $height, $hard );
							if ( $hard ) {
								remove_filter( 'uploadcare_crop_gravity', $g );
							}
							if ( ! $sized ) {
								return '';
							}
							$srcset = $delivery->srcset_string( $id, $sized[1], $sized[2] );
							return self::img_tag( $sized[0], $sized[1], $sized[2], $alt, $loading, trim( 'uploadcare-img wp-image-' . $id . ' ' . $class ), $srcset ? $srcset : '', $srcset ? sprintf( '(max-width: %1$dpx) 100vw, %1$dpx', $sized[1] ) : '' );
						}
					),
					$href
				);
			}
			return self::wrap_link(
				wp_get_attachment_image(
					$id,
					array( $width, $height ),
					false,
					array(
						'alt'     => $alt,
						'loading' => $loading,
					)
				),
				$href
			);
		}

		// Raw UUID (file not in the media library).
		if ( preg_match( '/^[0-9a-f-]{36}$/i', $uuid ) ) {
			$cdn = CDN_URL::for( strtolower( $uuid ), Settings::cdn_base() );
			$cdn->raw( $ops );
			if ( $width && $height && '' !== $crop ) {
				$cdn->scale_crop( $width, $height, $crop );
			} elseif ( $width || $height ) {
				$cdn->preview( $width ? $width : 5000, $height ? $height : 5000 );
			} else {
				$cdn->preview( (int) Settings::get( 'delivery_max_width' ), (int) Settings::get( 'delivery_max_width' ) );
			}
			$cdn->format( 'auto' )->quality( Settings::get( 'delivery_quality' ) );
			return self::wrap_link( self::img_tag( $cdn->url(), $width, $height, $alt, $loading, trim( 'uploadcare-img ' . $class ), '', '' ), $href );
		}
		return '';
	}

	/**
	 * @param string $src     Src.
	 * @param int    $w       W.
	 * @param int    $h       H.
	 * @param string $alt     Alt.
	 * @param string $loading Loading.
	 * @param string $class   Class.
	 * @param string $srcset  Srcset.
	 * @param string $sizes   Sizes.
	 * @return string
	 */
	private static function img_tag( $src, $w, $h, $alt, $loading, $class, $srcset, $sizes ) {
		$attrs = sprintf( 'src="%s" alt="%s" loading="%s" decoding="async" class="%s" %s="1"', esc_url( $src ), esc_attr( $alt ), esc_attr( $loading ), esc_attr( $class ), Delivery::MARKER );
		if ( $w ) {
			$attrs .= sprintf( ' width="%d"', $w );
		}
		if ( $h ) {
			$attrs .= sprintf( ' height="%d"', $h );
		}
		if ( $srcset ) {
			$attrs .= sprintf( ' srcset="%s" sizes="%s"', esc_attr( $srcset ), esc_attr( $sizes ) );
		}
		return '<img ' . $attrs . ' />';
	}

	/**
	 * @param string $html HTML.
	 * @param string $href Link.
	 * @return string
	 */
	private static function wrap_link( $html, $href ) {
		if ( '' === $html || '' === $href ) {
			return $html;
		}
		return sprintf( '<a href="%s">%s</a>', esc_url( $href ), $html );
	}
}
