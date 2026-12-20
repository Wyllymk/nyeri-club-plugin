<?php
namespace NCA\Frontend;

defined( 'ABSPATH' ) || exit;

/** Security headers on every app page. */
final class Headers {
	public static function init(): void {
		add_action( 'send_headers', array( __CLASS__, 'send' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_no_store' ), 10, 3 );
	}

	/** Club API answers carry member data, so no proxy or browser may keep a copy. */
	public static function rest_no_store( $response, $server, $request ) {
		if ( 0 === strpos( (string) $request->get_route(), '/nyeri-club/v1/' ) ) {
			$response->header( 'Cache-Control', 'no-store, private' );
			$response->header( 'Pragma', 'no-cache' );
		}
		return $response;
	}

	public static function send(): void {
		if ( '' === Router::current() ) {
			return;
		}
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: ' . ( 'login-verify' === Router::current() ? 'no-referrer' : 'strict-origin-when-cross-origin' ) );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()' );
		header( 'Cross-Origin-Opener-Policy: same-origin' );
		if ( is_ssl() ) {
			header( 'Strict-Transport-Security: max-age=31536000; includeSubDomains' );
		}
		// The WordPress admin bar (administrator only) needs inline scripts, so it skips the strict policy.
		// Cloudflare Turnstile and Web Analytics are the only third-party scripts we allow.
		if ( ! ( is_user_logged_in() && current_user_can( 'manage_options' ) && is_admin_bar_showing() ) ) {
			header(
				"Content-Security-Policy: default-src 'self'; script-src 'self' https://challenges.cloudflare.com https://static.cloudflareinsights.com; style-src 'self'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self' https://challenges.cloudflare.com https://cloudflareinsights.com; frame-src 'self' https://challenges.cloudflare.com; manifest-src 'self'; worker-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'"
			);
		}
	}
}
