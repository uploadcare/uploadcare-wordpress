<?php
/**
 * [uploadcare] shortcode for classic editor / page builders.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Usage:
 *   [uploadcare id="123" size="large" ops="enhance/50" alt="..."]
 *   [uploadcare uuid="..." width="800" height="600" crop="smart"]
 */
class Shortcodes {

	/** Hooks. */
	public function register() {
		add_shortcode( 'uploadcare', array( $this, 'render' ) );
	}

	/**
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function render( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'      => 0,
				'uuid'    => '',
				'size'    => 'large',
				'width'   => 0,
				'height'  => 0,
				'crop'    => '',
				'ops'     => '',
				'alt'     => '',
				'class'   => '',
				'loading' => 'lazy',
				'link'    => '',
			),
			$atts,
			'uploadcare'
		);
		$id   = absint( $atts['id'] );
		$uuid = strtolower( preg_replace( '/[^0-9a-f-]/i', '', (string) $atts['uuid'] ) );
		if ( ! $id && $uuid ) {
			$id = Attachments::get_id_by_uuid( $uuid );
		}
		return Blocks::render_image_markup(
			array(
				'id'      => $id,
				'uuid'    => $id ? '' : $uuid,
				'size'    => sanitize_key( $atts['size'] ),
				'width'   => absint( $atts['width'] ),
				'height'  => absint( $atts['height'] ),
				'crop'    => sanitize_key( $atts['crop'] ),
				'ops'     => (string) $atts['ops'],
				'alt'     => (string) $atts['alt'],
				'class'   => sanitize_html_class( $atts['class'] ),
				'loading' => in_array( $atts['loading'], array( 'lazy', 'eager' ), true ) ? $atts['loading'] : 'lazy',
				'href'    => esc_url_raw( (string) $atts['link'] ),
			)
		);
	}
}
