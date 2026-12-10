<?php
namespace NGB\Core;

defined( 'ABSPATH' ) || exit;

/** All club times use Africa/Nairobi. Database dates and times store local club time. */
final class Clock {
	public static function tz(): \DateTimeZone {
		static $tz = null;
		if ( null === $tz ) {
			$tz = new \DateTimeZone( 'Africa/Nairobi' );
		}
		return $tz;
	}

	public static function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', self::tz() );
	}

	public static function today(): string {
		return self::now()->format( 'Y-m-d' );
	}

	public static function at( string $date, string $time ): \DateTimeImmutable {
		return new \DateTimeImmutable( $date . ' ' . substr( $time, 0, 5 ) . ':00', self::tz() );
	}

	public static function utc( \DateTimeImmutable $d ): string {
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function utc_now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function valid_date( $d ): bool {
		if ( ! is_string( $d ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) {
			return false;
		}
		$p = explode( '-', $d );
		return checkdate( (int) $p[1], (int) $p[2], (int) $p[0] );
	}

	public static function valid_time( $t ): bool {
		return is_string( $t ) && (bool) preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $t );
	}

	public static function to_min( string $t ): int {
		return ( (int) substr( $t, 0, 2 ) ) * 60 + (int) substr( $t, 3, 2 );
	}

	/** Times shown to people always read like 7:00 AM. */
	public static function label( string $t ): string {
		$m = self::to_min( $t );
		$h = intdiv( $m, 60 );
		return ( ( $h + 11 ) % 12 + 1 ) . ':' . sprintf( '%02d', $m % 60 ) . ' ' . ( $h < 12 ? 'AM' : 'PM' );
	}

	public static function day_label( string $date ): string {
		return self::at( $date, '00:00' )->format( 'D j M' );
	}

	public static function from_min( int $m ): string {
		return sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
	}
}
