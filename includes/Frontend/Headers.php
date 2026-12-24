<?php
namespace NCA\Frontend;

defined( 'ABSPATH' ) || exit;

/** Security headers on every app page. */
final class Headers {
	public static function init(): void {
		header_remove( 'X-Powered-By' );
		add_action( 'send_headers', array( __CLASS__, 'send' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_no_store' ), 10, 3 );
	}

	/** Club API answers carry member data, so no proxy or browser may keep a copy. Add the same protective headers as app pages. */
	public static function rest_no_store( $response, $server, $request ) {
		if ( 0 === strpos( (string) $request->get_route(), '/nyeri-club/v1/' ) ) {
			$response->header( 'Cache-Control', 'no-store, private' );
			$response->header( 'Pragma', 'no-cache' );
			$response->header( 'X-Content-Type-Options', 'nosniff' );
			$response->header( 'X-Frame-Options', 'DENY' );
			$response->header( 'Referrer-Policy', 'strict-origin-when-cross-origin' );
			$response->header( 'Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()' );
			$response->header( 'Cross-Origin-Opener-Policy', 'same-origin' );
			$response->header( 'Cross-Origin-Resource-Policy', 'same-origin' );
			$response->header( 'X-Permitted-Cross-Domain-Policies', 'none' );
			$response->header( 'Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'" );
			if ( is_ssl() ) {
				$response->header( 'Strict-Transport-Security', 'max-age=31536000; includeSubDomains' );
			}
		}
		return $response;
	}

	public static function send(): void {
		header_remove( 'X-Powered-By' );
		$rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( '' === Router::current() && ! $rest ) {
			return;
		}
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: ' . ( 'login-verify' === Router::current() ? 'no-referrer' : 'strict-origin-when-cross-origin' ) );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()' );
		header( 'Cross-Origin-Opener-Policy: same-origin' );
		header( 'Cross-Origin-Resource-Policy: same-origin' );
		header( 'X-Permitted-Cross-Domain-Policies: none' );
		if ( is_ssl() ) {
			header( 'Strict-Transport-Security: max-age=31536000; includeSubDomains' );
		}
		// The WordPress admin bar (administrator only) needs inline scripts, so it skips the strict policy.
		// Cloudflare Turnstile and Web Analytics are the only third-party scripts we allow.
		if ( ! ( is_user_logged_in() && current_user_can( 'manage_options' ) && is_admin_bar_showing() ) ) {
			header(
				"Content-Security-Policy: default-src 'self'; script-src 'self' https://challenges.cloudflare.com https://static.cloudflareinsights.com; style-src 'self'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self' https://challenges.cloudflare.com https://cloudflareinsights.com; frame-src 'self' https://challenges.cloudflare.com; manifest-src 'self'; worker-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; upgrade-insecure-requests"
			);
		}
	}
}
