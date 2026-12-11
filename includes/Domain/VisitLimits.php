<?php
namespace NCA\Domain;

use NCA\Core\Settings;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Guest visit quotas and the host daily limit.
 * A visit over a limit is saved as unapproved. A guest over a guest limit is also suspended.
 */
final class VisitLimits {
	const OK       = 'approved';
	const UNAPPROVED = 'unapproved';

	private static function count( string $sql, array $args ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB
	}

	public static function month_count( int $guest_id, string $date ): int {
		$t = Schema::t( 'guest_visits' );
		return self::count(
			"SELECT COUNT(*) FROM $t WHERE guest_id = %d AND visit_date BETWEEN %s AND %s AND status IN ('approved','completed')",
			array( $guest_id, gmdate( 'Y-m-01', strtotime( $date ) ), gmdate( 'Y-m-t', strtotime( $date ) ) )
		);
	}

	public static function year_count( int $guest_id, string $date ): int {
		$t = Schema::t( 'guest_visits' );
		return self::count(
			"SELECT COUNT(*) FROM $t WHERE guest_id = %d AND YEAR(visit_date) = %d AND status IN ('approved','completed')",
			array( $guest_id, (int) gmdate( 'Y', strtotime( $date ) ) )
		);
	}

	public static function host_day_count( int $host_id, string $date ): int {
		$t = Schema::t( 'guest_visits' );
		return self::count(
			"SELECT COUNT(*) FROM $t WHERE host_member_id = %d AND visit_date = %s AND status IN ('approved','completed')",
			array( $host_id, $date )
		);
	}

	/** Usage for one guest, for the desk and the guest record. */
	public static function usage( int $guest_id ): array {
		$today = Db::today();
		return array(
			'month_used'  => self::month_count( $guest_id, $today ),
			'month_limit' => (int) Settings::get( 'visitors.max_visits_month', 4 ),
			'year_used'   => self::year_count( $guest_id, $today ),
			'year_limit'  => (int) Settings::get( 'visitors.max_visits_year', 24 ),
		);
	}

	/** Decide the status of a new visit before it is saved. */
	public static function decide( int $guest_id, ?int $host_id, string $date ): array {
		$max_year = (int) Settings::get( 'visitors.max_visits_year', 24 );
		if ( self::year_count( $guest_id, $date ) >= $max_year ) {
			return array(
				'status'  => self::UNAPPROVED,
				'suspend' => true,
				'reason'  => sprintf( 'Guest has reached the yearly limit (%d visits).', $max_year ),
			);
		}
		$max_month = (int) Settings::get( 'visitors.max_visits_month', 4 );
		if ( self::month_count( $guest_id, $date ) >= $max_month ) {
			return array(
				'status'  => self::UNAPPROVED,
				'suspend' => true,
				'reason'  => sprintf( 'Guest has reached the monthly limit (%d visits).', $max_month ),
			);
		}
		if ( $host_id ) {
			$max_host = (int) Settings::get( 'visitors.max_host_guests_day', 4 );
			if ( self::host_day_count( $host_id, $date ) >= $max_host ) {
				return array(
					'status'  => self::UNAPPROVED,
					'suspend' => false,
					'reason'  => sprintf( 'Host has reached the daily limit (%d guests).', $max_host ),
				);
			}
		}
		return array( 'status' => self::OK, 'suspend' => false, 'reason' => '' );
	}
}
