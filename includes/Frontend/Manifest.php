<?php
namespace NCA\Frontend;

use NCA\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Manifest {
	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 0 );
	}

	public static function serve(): void {
		if ( 'manifest' !== get_query_var( 'nca_asset' ) ) {
			return;
		}
		$icon = static function ( string $f ): string {
			$path = get_theme_file_path( 'assets/icons/' . $f );
			$ver  = $path && file_exists( $path ) ? (string) filemtime( $path ) : '';
			return esc_url_raw( get_theme_file_uri( 'assets/icons/' . $f ) . ( $ver ? '?v=' . $ver : '' ) );
		};
		$data = array(
			'name'             => 'Nyeri Club App',
			'short_name'       => 'Nyeri Club',
			'description'      => 'The ' . Settings::get( 'display.club_name', 'Nyeri Club' ) . ' app: tee times, guest visits, the gate desk and club records.',
			'id'               => '/',
			'start_url'        => '/?source=pwa',
			'scope'            => '/',
			'display'          => 'standalone',
			'orientation'      => 'portrait',
			'background_color' => '#0f6145',
			'theme_color'      => '#0f6145',
			// Maskable icons only. Android draws a plain ("any") icon on a white plate, so a ring
			// shows around the green square on the splash and home screen. A maskable icon is drawn
			// to the edge: the club green fills the screen and the logo sits plainly in the middle.
			'icons'            => array(
				array( 'src' => $icon( 'icon-192-maskable.png' ), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable' ),
				array( 'src' => $icon( 'icon-maskable-512.png' ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable' ),
			),
			'shortcuts'        => array(
				array( 'name' => 'Book a tee time', 'url' => '/book' ),
				array( 'name' => 'Gate desk', 'url' => '/desk' ),
			),
		);
		nocache_headers();
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=300' );
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		exit;
	}
}
