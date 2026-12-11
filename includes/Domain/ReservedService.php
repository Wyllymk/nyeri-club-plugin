<?php
namespace NCA\Domain;

use NCA\Core\Cache;
use NCA\Core\Clock;
use NCA\Core\Roles;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class ReservedService {
	public static function for_date( string $date ): array {
		return Cache::remember(
			'reserved:' . $date . ':' . Cache::version( 'reserved' ),
			300,
			static function () use ( $date ) {
				global $wpdb;
				$t  = Schema::t( 'reserved_slots' );
				$a  = Schema::t( 'reserved_allowed' );
				$w  = (int) gmdate( 'w', strtotime( $date . ' 12:00:00 UTC' ) );
				$rs = $wpdb->get_results( // phpcs:ignore WordPress.DB
					$wpdb->prepare(
						"SELECT * FROM $t WHERE (scope='date' AND date_from=%s) OR (scope='range' AND date_from<=%s AND date_to>=%s) OR (scope='weekday' AND weekday=%d) ORDER BY id DESC",
						$date,
						$date,
						$date,
						$w
					),
					ARRAY_A
				);
				foreach ( $rs as &$r ) {
					$r['allowed'] = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT member_user_id FROM $a WHERE reserved_id=%d", $r['id'] ) ) ); // phpcs:ignore WordPress.DB
				}
				return $rs;
			}
		);
	}

	public static function match( string $date, string $time ): ?array {
		$m = Clock::to_min( $time );
		foreach ( self::for_date( $date ) as $r ) {
			if ( Clock::to_min( $r['start_time'] ) <= $m && Clock::to_min( $r['end_time'] ) > $m ) {
				return $r;
			}
		}
		return null;
	}

	public static function allows( array $reserved, \WP_User $user ): bool {
		if ( Roles::is_staff( $user ) ) {
			return true;
		}
		return 'members' === $reserved['access'] && in_array( $user->ID, $reserved['allowed'], true );
	}
}
