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
		return defined( 'NCA_TURNSTILE_SITE_KEY' ) && NCA_TURNSTILE_SITE_KEY ? trim( (string) NCA_TURNSTILE_SITE_KEY ) : trim( (string) Settings::get( 'turnstile.site_key', '' ) );
	}

	public static function secret(): string {
		return defined( 'NCA_TURNSTILE_SECRET' ) && NCA_TURNSTILE_SECRET ? trim( (string) NCA_TURNSTILE_SECRET ) : trim( Secrets::get( 'turnstile_secret' ) );
	}

	/** True when the value looks like a Turnstile secret key (0x4…A…). Secrets stay private; the site key is public. */
	public static function looks_like_secret( string $v ): bool {
		return (bool) preg_match( '/^0x4[A-Za-z0-9_-]{20,}$/', trim( $v ) );
	}

	/**
	 * Ask Cloudflare if a secret is valid for the current site key, without a visitor token.
	 * siteverify with an empty response returns invalid-input-secret only when the secret itself is wrong
	 * (missing-input-secret when empty, invalid-input-response when the secret is accepted). Returns the first error code, or '' when the secret is accepted by Cloudflare.
	 */
	public static function secret_error( string $secret ): string {
		$secret = trim( $secret );
		if ( '' === $secret ) {
			return 'missing-input-secret';
		}
		if ( $secret === self::site_key() ) {
			return 'invalid-input-secret';
		}
		$res = wp_remote_post( self::VERIFY, array( 'timeout' => 8, 'body' => array( 'secret' => $secret, 'response' => '' ) ) );
		if ( is_wp_error( $res ) ) {
			return 'unreachable';
		}
		$j     = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$codes = isset( $j['error-codes'] ) && is_array( $j['error-codes'] ) ? $j['error-codes'] : array();
		if ( in_array( 'invalid-input-secret', $codes, true ) || in_array( 'missing-input-secret', $codes, true ) ) {
			return 'invalid-input-secret';
		}
		return '';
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
		// invalid-input-secret means Cloudflare does not know the secret saved on this server.
		// It is not a visitor or browser fault, and reloading the widget will not fix it.
		if ( false !== strpos( $codes, 'invalid-input-secret' ) || false !== strpos( $codes, 'missing-input-secret' ) ) {
			return new \WP_Error( 'nca_captcha', 'The security check is not set up right on the server. The secret key saved in Settings, Bot protection, is wrong or old. Paste the secret key for this site key from the Cloudflare dashboard, then save. Reloading will not fix it.', array( 'status' => 503, 'codes' => $codes ) );
		}
		$msg = 'The security check failed. Reload the check and try again.';
		if ( '' !== $codes ) {
			$msg .= ' (' . $codes . ')';
		}
		return new \WP_Error( 'nca_captcha', $msg, array( 'status' => 400, 'codes' => $codes ) );
	}
}
