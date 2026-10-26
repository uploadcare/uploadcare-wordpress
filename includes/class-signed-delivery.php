<?php
/**
 * Signed delivery URLs (token-protected files on the project's secure subdomain).
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Appends ?token=exp=<unix>~acl=<acl>~hmac=<hex> to CDN URLs on the signed-delivery domain.
 *
 * The hmac is HMAC-SHA256( "exp=<unix>~acl=<acl>", hex2bin( signing secret ) ), with the ACL signed
 * exactly as written (not URL-encoded). The ACL is "/<uuid>/*", so every variant of a file works
 * with one token. Expiry is rounded up to the hour so URLs stay cacheable within that hour.
 */
class Signed_Delivery {

	/** Expiry is rounded up to this many seconds. */
	const EXPIRY_STEP = HOUR_IN_SECONDS;

	/** Hooks. */
	public function register() {
		CDN_URL::set_signer( array( __CLASS__, 'sign_url' ) );
	}

	/**
	 * Whether signed delivery is on and fully configured.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) Settings::get( 'delivery_signed' )
			&& '' !== (string) Settings::get( 'delivery_signed_domain' )
			&& '' !== (string) Settings::get( 'delivery_signed_secret' );
	}

	/**
	 * Token for an ACL.
	 *
	 * @param string $acl    Path or path pattern, e.g. "/<uuid>/*".
	 * @param int    $expire Unix time the token stops working.
	 * @param string $secret Signing secret (hex).
	 * @return string e.g. "exp=1700000000~acl=/<uuid>/*~hmac=<hex>"
	 */
	public static function token( $acl, $expire, $secret ) {
		$body = 'exp=' . (int) $expire . '~acl=' . $acl;
		$key  = ctype_xdigit( $secret ) && 0 === strlen( $secret ) % 2 ? (string) hex2bin( $secret ) : '';
		return $body . '~hmac=' . hash_hmac( 'sha256', $body, $key );
	}

	/**
	 * Expiry for a token issued now: now + lifetime, rounded up to EXPIRY_STEP.
	 *
	 * @param int      $ttl Lifetime in seconds.
	 * @param int|null $now Current time (for tests).
	 * @return int
	 */
	public static function expiry( $ttl, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		return (int) ( ceil( ( $now + max( 60, (int) $ttl ) ) / self::EXPIRY_STEP ) * self::EXPIRY_STEP );
	}

	/**
	 * Sign a CDN URL if it's on the signed-delivery domain.
	 *
	 * @param string $url  URL.
	 * @param string $uuid File UUID.
	 * @return string
	 */
	public static function sign_url( $url, $uuid ) {
		if ( ! self::enabled() || '' === (string) $uuid || false !== strpos( $url, 'token=' ) ) {
			return $url;
		}
		$domain = (string) wp_parse_url( (string) Settings::get( 'delivery_signed_domain' ), PHP_URL_HOST );
		if ( '' === $domain || strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== strtolower( $domain ) ) {
			return $url;
		}
		$token = self::token( '/' . $uuid . '/*', self::expiry( (int) Settings::get( 'delivery_signed_ttl' ) ), (string) Settings::get( 'delivery_signed_secret' ) );
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . 'token=' . $token;
	}
}
