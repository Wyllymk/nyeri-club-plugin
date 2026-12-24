<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over the WordPress object cache API. Uses Redis or Memcached when
 * a persistent drop-in exists. Without one, it falls back to WordPress transients,
 * so short caches still last across requests on any host.
 */
final class Cache {
	const GROUP = 'nca';

	private static function external(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	private static function transient_key( string $key ): string {
		$key = 'nca_' . $key;
		return strlen( $key ) > 170 ? 'nca_' . md5( $key ) : $key;
	}

	public static function get( string $key, &$found = null ) {
		if ( self::external() ) {
			return wp_cache_get( $key, self::GROUP, false, $found );
		}
		$value = get_transient( self::transient_key( $key ) );
		$found = false !== $value;
		return $value;
	}

	public static function set( string $key, $value, int $ttl = 300 ): void {
		if ( self::external() ) {
			wp_cache_set( $key, $value, self::GROUP, $ttl );
			return;
		}
		// Without Redis or Memcached, timed values live in wp_options. Skip very large ones
		// so the options table stays small; the caller simply builds the value again.
		if ( $ttl > 0 && strlen( serialize( $value ) ) > 65536 ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			return;
		}
		set_transient( self::transient_key( $key ), $value, max( 0, $ttl ) );
	}

	public static function delete( string $key ): void {
		if ( self::external() ) {
			wp_cache_delete( $key, self::GROUP );
			return;
		}
		delete_transient( self::transient_key( $key ) );
	}

	/** A version token. Include it in cache keys. Bump it on any write to retire old entries. */
	public static function version( string $scope ): string {
		$v = self::get( 'ver:' . $scope );
		if ( false === $v ) {
			$v = '1';
			self::set( 'ver:' . $scope, $v, 0 );
		}
		return (string) $v;
	}

	public static function bump( string $scope ): void {
		self::set( 'ver:' . $scope, (string) microtime( true ), 0 );
	}

	public static function remember( string $key, int $ttl, callable $cb ) {
		$found = false;
		$val   = self::get( $key, $found );
		if ( $found ) {
			return $val;
		}
		$val = $cb();
		self::set( $key, $val, $ttl );
		return $val;
	}
}
