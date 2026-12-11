<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

final class Security {
	/** Client IP. Only trusts REMOTE_ADDR unless a proxy header is allowed through the filter. */
	public static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? wp_unslash( $_SERVER['REMOTE_ADDR'] ) : '';
		$ip = apply_filters( 'nca_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	public static function user_agent(): string {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
		return mb_substr( sanitize_text_field( $ua ), 0, 250 );
	}

	/** Counts a hit. Returns true while under the limit. */
	public static function hit( string $key, int $max, int $window ): bool {
		$k     = 'nca_t_' . md5( $key );
		$count = (int) get_transient( $k );
		if ( $count >= $max ) {
			return false;
		}
		set_transient( $k, $count + 1, $window );
		return true;
	}

	public static function is_blocked( string $key, int $max ): bool {
		return (int) get_transient( 'nca_t_' . md5( $key ) ) >= $max;
	}

	public static function clear( string $key ): void {
		delete_transient( 'nca_t_' . md5( $key ) );
	}

	public static function hash( string $value ): string {
		return hash_hmac( 'sha256', $value, wp_salt( 'auth' ) );
	}

	public static function token( int $bytes = 32 ): string {
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' );
	}

	public static function code(): string {
		return str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
	}

	/** Only same site relative paths pass. */
	public static function safe_next( $next, string $fallback ): string {
		if ( ! is_string( $next ) || '' === $next || '/' !== $next[0] || ( isset( $next[1] ) && ( '/' === $next[1] || '\\' === $next[1] ) ) ) {
			return $fallback;
		}
		return $next;
	}

	/** Normalises Kenyan numbers to 2547XXXXXXXX or 2541XXXXXXXX. Returns '' when invalid. */
	public static function phone( string $raw ): string {
		$n = preg_replace( '/[^\d+]/', '', $raw );
		$n = ltrim( (string) $n, '+' );
		if ( preg_match( '/^0([17]\d{8})$/', $n, $m ) ) {
			return '254' . $m[1];
		}
		if ( preg_match( '/^([17]\d{8})$/', $n, $m ) ) {
			return '254' . $m[1];
		}
		if ( preg_match( '/^254[17]\d{8}$/', $n ) ) {
			return $n;
		}
		return '';
	}
}
