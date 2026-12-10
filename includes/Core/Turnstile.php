<?php
namespace NGB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Cloudflare Turnstile on public forms. Active only when it is switched on in Settings and both keys exist.
 * Break glass: define( 'NGB_TURNSTILE_OFF', true ); in wp-config.php turns it off without signing in.
 */
final class Turnstile {
	const VERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	public static function site_key(): string {
		return defined( 'NGB_TURNSTILE_SITE_KEY' ) && NGB_TURNSTILE_SITE_KEY ? (string) NGB_TURNSTILE_SITE_KEY : trim( (string) Settings::get( 'turnstile.site_key', '' ) );
	}

	public static function secret(): string {
		return defined( 'NGB_TURNSTILE_SECRET' ) && NGB_TURNSTILE_SECRET ? (string) NGB_TURNSTILE_SECRET : Secrets::get( 'turnstile_secret' );
	}

	public static function active(): bool {
		if ( defined( 'NGB_TURNSTILE_OFF' ) && NGB_TURNSTILE_OFF ) {
			return false;
		}
		return (bool) Settings::get( 'turnstile.enabled', false ) && '' !== self::site_key() && '' !== self::secret();
	}

	/** @return true|\WP_Error */
	public static function check( string $token ) {
		if ( ! self::active() ) {
			return true;
		}
		if ( '' === $token || strlen( $token ) > 2048 ) {
			return new \WP_Error( 'ngb_captcha', 'Complete the security check, then try again.', array( 'status' => 400 ) );
		}
		$res = wp_remote_post( self::VERIFY, array( 'timeout' => 8, 'body' => array( 'secret' => self::secret(), 'response' => $token, 'remoteip' => Security::ip() ) ) );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'ngb_captcha', 'The security check could not be verified. Try again in a moment.', array( 'status' => 503 ) );
		}
		$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $j ) && ! empty( $j['success'] ) ? true : new \WP_Error( 'ngb_captcha', 'The security check failed. Reload the check and try again.', array( 'status' => 400 ) );
	}
}
