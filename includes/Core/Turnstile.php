<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Cloudflare Turnstile on public forms. Active only when it is switched on in Settings and both keys exist.
 * Break glass: define( 'NCA_TURNSTILE_OFF', true ); in wp-config.php turns it off without signing in.
 */
final class Turnstile {
	const VERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	public static function site_key(): string {
		return defined( 'NCA_TURNSTILE_SITE_KEY' ) && NCA_TURNSTILE_SITE_KEY ? (string) NCA_TURNSTILE_SITE_KEY : trim( (string) Settings::get( 'turnstile.site_key', '' ) );
	}

	public static function secret(): string {
		return defined( 'NCA_TURNSTILE_SECRET' ) && NCA_TURNSTILE_SECRET ? (string) NCA_TURNSTILE_SECRET : Secrets::get( 'turnstile_secret' );
	}

	public static function active(): bool {
		if ( defined( 'NCA_TURNSTILE_OFF' ) && NCA_TURNSTILE_OFF ) {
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
			return new \WP_Error( 'nca_captcha', 'Complete the security check, then try again.', array( 'status' => 400 ) );
		}
		$res = wp_remote_post( self::VERIFY, array( 'timeout' => 8, 'body' => array( 'secret' => self::secret(), 'response' => $token, /* remoteip omitted: proxy-safe */ ) ) );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'nca_captcha', 'The security check could not be verified. Try again in a moment.', array( 'status' => 503 ) );
		}
		$j = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( is_array( $j ) && ! empty( $j['success'] ) ) {
			return true;
		}
		$codes = isset( $j['error-codes'] ) && is_array( $j['error-codes'] ) ? implode( ', ', $j['error-codes'] ) : '';
		$msg = 'The security check failed. Reload the check and try again.';
		if ( '' !== $codes ) {
			$msg .= ' (' . $codes . ')';
		}
		return new \WP_Error( 'nca_captcha', $msg, array( 'status' => 400, 'codes' => $codes ) );
	}
}
