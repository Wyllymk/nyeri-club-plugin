<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

final class Branding {
	public static function logo_url( string $size = 'medium' ): string {
		$id  = (int) Settings::get( 'display.logo_id', 0 );
		$url = $id ? wp_get_attachment_image_url( $id, $size ) : '';
		return $url ?: get_theme_file_uri( 'assets/icons/icon-192.png' );
	}

	/** A file path dompdf can read: the uploaded logo, else the bundled club mark. */
	public static function logo_path(): string {
		$id = (int) Settings::get( 'display.logo_id', 0 );
		if ( $id ) {
			$path = get_attached_file( $id );
			if ( $path && is_readable( $path ) ) {
				return $path;
			}
		}
		$fallback = NCA_PATH . 'assets/pdf/logo.jpg';
		return is_readable( $fallback ) ? $fallback : '';
	}

	public static function avatar_url( int $uid ): string {
		$id = (int) get_user_meta( $uid, 'nca_avatar', true );
		return $id ? (string) wp_get_attachment_image_url( $id, 'thumbnail' ) : '';
	}
}
