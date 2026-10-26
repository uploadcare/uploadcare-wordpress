<?php
/**
 * PHPStan stub: the progress bar WP_CLI\Utils\make_progress_bar() returns. It comes from
 * wp-cli/php-cli-tools, which ships with WP-CLI but not with php-stubs/wp-cli-stubs.
 *
 * @package Uploadcare
 */

namespace cli\progress;

class Bar {
	/**
	 * @param int         $increment Amount to advance.
	 * @param string|null $msg       Optional message.
	 * @return void
	 */
	public function tick( $increment = 1, $msg = null ) {}

	/** @return void */
	public function finish() {}
}
