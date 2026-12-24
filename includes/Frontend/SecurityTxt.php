<?php
namespace NCA\Frontend;

defined( 'ABSPATH' ) || exit;

/** Serves /.well-known/security.txt without a hand-made file on the server. */
final class SecurityTxt {
	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
	}

	public static function serve(): void {
		$path = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
		if ( '/.well-known/security.txt' !== $path ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: public, max-age=86400' );
		echo "Contact: mailto:info@nyericlub.co.ke\n";
		echo "Expires: 2027-12-31T00:00:00Z\n";
		echo "Preferred-Languages: en\n";
		echo 'Canonical: ' . esc_url_raw( home_url( '/.well-known/security.txt' ) ) . "\n";
		exit;
	}
}
