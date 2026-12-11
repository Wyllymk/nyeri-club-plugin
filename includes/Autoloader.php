<?php
namespace NCA;

defined( 'ABSPATH' ) || exit;

final class Autoloader {
	public static function register( string $base ): void {
		spl_autoload_register(
			static function ( string $class ) use ( $base ): void {
				if ( 0 !== strpos( $class, 'NCA\\' ) ) {
					return;
				}
				$rel  = str_replace( '\\', '/', substr( $class, 4 ) );
				$file = $base . $rel . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
	}
}
