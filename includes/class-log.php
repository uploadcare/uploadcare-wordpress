<?php
/**
 * Debug logging.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to the WP debug log (and an in-DB ring buffer for the admin UI) when enabled.
 */
class Log {

	const OPTION = 'uploadcare_log';
	const MAX    = 200;

	/**
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @param string $level   info|warning|error.
	 */
	public static function write( $message, array $context = array(), $level = 'info' ) {
		if ( 'error' !== $level && ! Settings::get( 'debug_log' ) ) {
			return;
		}
		$line = sprintf( '[Uploadcare][%s] %s %s', strtoupper( $level ), $message, $context ? wp_json_encode( $context ) : '' );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( $line );
		}
		$log   = get_option( self::OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
		if ( count( $log ) > self::MAX ) {
			$log = array_slice( $log, -self::MAX );
		}
		update_option( self::OPTION, $log, false );
	}

	/**
	 * @param string $m Message.
	 * @param array  $c Context.
	 */
	public static function info( $m, array $c = array() ) {
		self::write( $m, $c, 'info' );
	}

	/**
	 * @param string $m Message.
	 * @param array  $c Context.
	 */
	public static function warning( $m, array $c = array() ) {
		self::write( $m, $c, 'warning' );
	}

	/**
	 * @param string $m Message.
	 * @param array  $c Context.
	 */
	public static function error( $m, array $c = array() ) {
		self::write( $m, $c, 'error' );
	}

	/** @return array */
	public static function entries() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? array_reverse( $log ) : array();
	}

	/** Clear. */
	public static function clear() {
		delete_option( self::OPTION );
	}
}
