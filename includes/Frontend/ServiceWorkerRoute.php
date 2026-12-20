<?php
namespace NCA\Frontend;

defined( 'ABSPATH' ) || exit;

/** Serves the service worker from the site root so it covers every page. */
final class ServiceWorkerRoute {
	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
	}

	public static function serve(): void {
		if ( 'sw' !== get_query_var( 'nca_asset' ) ) {
			return;
		}
		$file = get_theme_file_path( 'assets/dist/sw.js' );
		if ( ! is_readable( $file ) ) {
			status_header( 404 );
			exit;
		}
		$js = str_replace( '__NCA_VERSION__', NCA_VERSION . '-' . filemtime( $file ), (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$js = str_replace( '__NCA_THEME_URL__', esc_url_raw( get_theme_file_uri( 'assets/' ) ), $js );
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'Service-Worker-Allowed: /' );
		header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
		echo $js; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}
