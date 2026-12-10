<?php
namespace NGB\Domain;

use NGB\Core\Cache;
use NGB\Core\Clock;
use NGB\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Slots are never stored. They come from the rules for the day. */
final class SlotGenerator {
	public static function day( string $date ): array {
		return Cache::remember(
			'slots:' . $date . ':' . Cache::version( 'rules' ),
			600,
			static function () use ( $date ) {
				$r = ScheduleResolver::for_date( $date );
				if ( $r['closed'] ) {
					return array();
				}
				$out  = array();
				$from = Clock::to_min( $r['open'] );
				$to   = Clock::to_min( $r['close'] );
				$step = max( 1, (int) $r['interval'] );
				for ( $m = $from; $m <= $to && count( $out ) < 400; $m += $step ) {
					$out[] = Clock::from_min( $m );
				}
				return $out;
			}
		);
	}

	public static function has( string $date, string $time ): bool {
		return in_array( substr( $time, 0, 5 ), self::day( $date ), true );
	}

	/** First slot at or after the given minute count. Null when the day ends first. */
	public static function snap_up( string $date, int $minutes ): ?string {
		foreach ( self::day( $date ) as $t ) {
			if ( Clock::to_min( $t ) >= $minutes ) {
				return $t;
			}
		}
		return null;
	}

	public static function blocks( string $date ): array {
		return Cache::remember(
			'blocks:' . $date . ':' . Cache::version( 'blocks' ),
			300,
			static function () use ( $date ) {
				global $wpdb;
				$t = Schema::t( 'blocks' );
				return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE block_date = %s", $date ), ARRAY_A ); // phpcs:ignore WordPress.DB
			}
		);
	}

	public static function block_for( string $date, string $time ): ?array {
		$m = Clock::to_min( $time );
		foreach ( self::blocks( $date ) as $b ) {
			if ( Clock::to_min( $b['start_time'] ) <= $m && Clock::to_min( $b['end_time'] ) > $m ) {
				return $b;
			}
		}
		return null;
	}
}
