<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/** Encrypted values kept out of the settings the browser sees (API keys). */
final class Secrets {
	const OPT = 'nca_secrets';

	private static function key(): string {
		return sodium_crypto_generichash( 'nca|' . wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function set( string $name, string $value ): void {
		$all = (array) get_option( self::OPT, array() );
		if ( '' === $value ) {
			unset( $all[ $name ] );
		} else {
			$n            = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$all[ $name ] = base64_encode( $n . sodium_crypto_secretbox( $value, $n, self::key() ) );
		}
		update_option( self::OPT, $all, false );
	}

	public static function get( string $name ): string {
		$all = (array) get_option( self::OPT, array() );
		$raw = isset( $all[ $name ] ) ? base64_decode( $all[ $name ], true ) : false;
		if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$n = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$p = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $n, self::key() );
		return false === $p ? '' : $p;
	}

	public static function has( string $name ): bool {
		return '' !== self::get( $name );
	}
}
