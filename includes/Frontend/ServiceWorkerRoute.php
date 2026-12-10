<?php
namespace NGB\Frontend;

defined( 'ABSPATH' ) || exit;

/** Serves the service worker from the site root so it covers every page. */
final class ServiceWorkerRoute {
	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
	}

	public static function serve(): void {
		if ( 'sw' !== get_query_var( 'ngb_asset' ) ) {
			return;
		}
		$file = get_theme_file_path( 'assets/dist/sw.js' );
		if ( ! is_readable( $file ) ) {
			status_header( 404 );
			exit;
		}
		$js = str_replace( '__NGB_VERSION__', NGB_VERSION . '-' . filemtime( $file ), (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$js = str_replace( '__NGB_THEME_URL__', esc_url_raw( get_theme_file_uri( 'assets/' ) ), $js );
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'Service-Worker-Allowed: /' );
		header( 'Cache-Control: no-cache' );
		echo $js; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}
