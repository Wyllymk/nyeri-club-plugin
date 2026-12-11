<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/** Thin wrapper over the WordPress object cache API. Uses Redis or Memcached when a persistent drop-in exists. */
final class Cache {
	const GROUP = 'nca';

	public static function get( string $key, &$found = null ) {
		return wp_cache_get( $key, self::GROUP, false, $found );
	}

	public static function set( string $key, $value, int $ttl = 300 ): void {
		wp_cache_set( $key, $value, self::GROUP, $ttl );
	}

	public static function delete( string $key ): void {
		wp_cache_delete( $key, self::GROUP );
	}

	/** A version token. Include it in cache keys. Bump it on any write to retire old entries. */
	public static function version( string $scope ): string {
		$v = wp_cache_get( 'ver:' . $scope, self::GROUP );
		if ( false === $v ) {
			$v = '1';
			wp_cache_set( 'ver:' . $scope, $v, self::GROUP, 0 );
		}
		return (string) $v;
	}

	public static function bump( string $scope ): void {
		wp_cache_set( 'ver:' . $scope, (string) microtime( true ), self::GROUP, 0 );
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
