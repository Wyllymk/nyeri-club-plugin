<?php
namespace NCA\Domain;

use NCA\Core\Clock;
use NCA\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Back9Service {
	public static function enabled(): bool {
		return (bool) Settings::get( 'back9.enabled', false );
	}

	/** Front time plus the offset, rounded up to the next slot. Null when the day ends first. */
	public static function target( string $date, string $front_time ): ?string {
		$offset = (int) Settings::get( 'back9.offset_minutes', 120 );
		return SlotGenerator::snap_up( $date, Clock::to_min( $front_time ) + $offset );
	}

	/** Free slots near the target, for the conflict screen. */
	public static function suggestions( string $date, string $target, int $needed, int $limit = 4 ): array {
		$out = array();
		foreach ( SlotGenerator::day( $date ) as $t ) {
			if ( Clock::to_min( $t ) < Clock::to_min( $target ) ) {
				continue;
			}
			if ( SlotGenerator::block_for( $date, $t ) ) {
				continue;
			}
			if ( BookingService::free_spots( $date, $t ) >= $needed ) {
				$out[] = $t;
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
