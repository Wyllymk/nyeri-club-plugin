<?php
namespace NCA\Domain;

use NCA\Core\Clock;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Numbers for the visitor reports and the CSV export. */
final class VisitorReports {
	private static function range( string $from, string $to ): array {
		$to   = Clock::valid_date( $to ) ? $to : Db::today();
		$from = Clock::valid_date( $from ) ? $from : gmdate( 'Y-m-01', strtotime( $to ) );
		if ( $from > $to ) {
			$tmp  = $from;
			$from = $to;
			$to   = $tmp;
		}
		return array( $from, $to );
	}

	public static function summary( string $from, string $to ): array {
		global $wpdb;
		list( $from, $to ) = self::range( $from, $to );

		$gv = Schema::t( 'guest_visits' );
		$sv = Schema::t( 'supplier_visits' );
		$rv = Schema::t( 'recip_visits' );
		$av = Schema::t( 'accom_visits' );

		$count = static function ( string $table, string $col, string $extra = '' ) use ( $wpdb, $from, $to ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE $col BETWEEN %s AND %s $extra", $from, $to ) ); // phpcs:ignore WordPress.DB
		};

		$guests     = $count( $gv, 'visit_date', "AND status IN ('approved','completed')" );
		$unapproved = $count( $gv, 'visit_date', "AND status = 'unapproved'" );
		$suppliers  = $count( $sv, 'visit_date', "AND status <> 'cancelled'" );
		$reciprocal = $count( $rv, 'visit_date', "AND status <> 'cancelled'" );
		$stays      = $count( $av, 'check_in_date', "AND status <> 'cancelled'" );
		$unique     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT guest_id) FROM $gv WHERE visit_date BETWEEN %s AND %s AND status IN ('approved','completed')", $from, $to ) ); // phpcs:ignore WordPress.DB

		$today   = Db::today();
		$inside  = 0;
		foreach ( array( array( $gv, 'visit_date' ), array( $sv, 'visit_date' ), array( $rv, 'visit_date' ) ) as $pair ) {
			$inside += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$pair[0]} WHERE visit_date = %s AND sign_in_time IS NOT NULL AND sign_out_time IS NULL", $today ) ); // phpcs:ignore WordPress.DB
		}
		$inside += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $av WHERE sign_in_time IS NOT NULL AND sign_out_time IS NULL AND check_in_date <= %s AND (check_out_date IS NULL OR check_out_date >= %s)", $today, $today ) ); // phpcs:ignore WordPress.DB

		// One row per day in the range, empty days included.
		$daily = array();
		$cur   = $from;
		while ( $cur <= $to ) {
			$daily[ $cur ] = array( 'date' => $cur, 'guests' => 0, 'suppliers' => 0, 'reciprocal' => 0, 'stays' => 0 );
			$cur = gmdate( 'Y-m-d', strtotime( $cur . ' +1 day' ) );
		}
		$fill = static function ( string $table, string $col, string $key ) use ( $wpdb, $from, $to, &$daily ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT $col AS d, COUNT(*) AS n FROM $table WHERE $col BETWEEN %s AND %s AND status <> 'cancelled' GROUP BY $col", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( $rows ?: array() as $r ) {
				if ( isset( $daily[ $r['d'] ] ) ) {
					$daily[ $r['d'] ][ $key ] = (int) $r['n'];
				}
			}
		};
		$fill( $gv, 'visit_date', 'guests' );
		$fill( $sv, 'visit_date', 'suppliers' );
		$fill( $rv, 'visit_date', 'reciprocal' );
		$fill( $av, 'check_in_date', 'stays' );

		$top_guests = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.id, g.first_name, g.last_name, g.phone, COUNT(*) AS n FROM $gv v INNER JOIN " . Guests::table() . " g ON g.id = v.guest_id WHERE v.visit_date BETWEEN %s AND %s AND v.status IN ('approved','completed') GROUP BY g.id, g.first_name, g.last_name, g.phone ORDER BY n DESC, g.last_name ASC LIMIT 8", // phpcs:ignore WordPress.DB
				$from,
				$to
			),
			ARRAY_A
		);
		$top_hosts = $wpdb->get_results(
			$wpdb->prepare( "SELECT host_member_id, COUNT(*) AS n FROM $gv WHERE visit_date BETWEEN %s AND %s AND host_member_id IS NOT NULL AND status IN ('approved','completed') GROUP BY host_member_id ORDER BY n DESC LIMIT 8", $from, $to ), // phpcs:ignore WordPress.DB
			ARRAY_A
		);

		return array(
			'from'       => $from,
			'to'         => $to,
			'guests'     => $guests,
			'unapproved' => $unapproved,
			'suppliers'  => $suppliers,
			'reciprocal' => $reciprocal,
			'stays'      => $stays,
			'unique'     => $unique,
			'inside'     => $inside,
			'total'      => $guests + $suppliers + $reciprocal + $stays,
			'daily'      => array_values( $daily ),
			'top_guests' => array_map(
				static fn( $r ) => array(
					'id'    => (int) $r['id'],
					'name'  => trim( $r['first_name'] . ' ' . $r['last_name'] ),
					'phone' => (string) $r['phone'],
					'visits'=> (int) $r['n'],
				),
				$top_guests ?: array()
			),
			'top_hosts'  => array_map(
				static function ( $r ) {
					$u = get_userdata( (int) $r['host_member_id'] );
					return array(
						'id'     => (int) $r['host_member_id'],
						'name'   => $u ? ( trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name ) : 'Former member',
						'guests' => (int) $r['n'],
					);
				},
				$top_hosts ?: array()
			),
		);
	}

	/** Rows for the CSV download. */
	public static function export( string $type, string $from, string $to ): array {
		global $wpdb;
		list( $from, $to ) = self::range( $from, $to );
		if ( 'suppliers' === $type ) {
			$t    = Schema::t( 'supplier_visits' );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.visit_date, s.company_name, s.contact_first_name, s.contact_last_name, s.phone, s.vehicle_reg, v.purpose, v.status, v.sign_in_time, v.sign_out_time FROM $t v INNER JOIN " . Schema::t( 'suppliers' ) . " s ON s.id = v.supplier_id WHERE v.visit_date BETWEEN %s AND %s ORDER BY v.visit_date, v.id", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB
			return array(
				'head' => array( 'Date', 'Company', 'First name', 'Last name', 'Phone', 'Vehicle', 'Purpose', 'Status', 'In', 'Out' ),
				'rows' => array_map( static fn( $r ) => array_values( $r ), $rows ?: array() ),
			);
		}
		if ( 'reciprocal' === $type ) {
			$t    = Schema::t( 'recip_visits' );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.visit_date, c.club_name, m.first_name, m.last_name, m.member_number, m.id_number, m.phone, v.visit_reason, v.status, v.sign_in_time, v.sign_out_time FROM $t v INNER JOIN " . Schema::t( 'recip_members' ) . " m ON m.id = v.member_id LEFT JOIN " . Schema::t( 'recip_clubs' ) . " c ON c.id = m.club_id WHERE v.visit_date BETWEEN %s AND %s ORDER BY v.visit_date, v.id", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB
			return array(
				'head' => array( 'Date', 'Club', 'First name', 'Last name', 'Member no', 'ID number', 'Phone', 'Reason', 'Status', 'In', 'Out' ),
				'rows' => array_map( static function ( $r ) {
					$r['visit_reason'] = Reciprocation::reason_label( (string) $r['visit_reason'] );
					return array_values( $r );
				}, $rows ?: array() ),
			);
		}
		if ( 'accommodation' === $type ) {
			$t    = Schema::t( 'accom_visits' );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.check_in_date, v.check_out_date, v.room_number, g.first_name, g.last_name, g.phone, g.id_number, v.status, v.reentry_count, v.sign_in_time, v.sign_out_time FROM $t v INNER JOIN " . Schema::t( 'accom_guests' ) . " g ON g.id = v.guest_id WHERE v.check_in_date BETWEEN %s AND %s ORDER BY v.check_in_date, v.id", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB
			return array(
				'head' => array( 'Check in', 'Check out', 'Room', 'First name', 'Last name', 'Phone', 'ID number', 'Status', 'Re-entries', 'In', 'Out' ),
				'rows' => array_map( static fn( $r ) => array_values( $r ), $rows ?: array() ),
			);
		}
		$t    = Schema::t( 'guest_visits' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.visit_date, g.first_name, g.last_name, g.phone, g.id_number, v.courtesy, v.status, v.sign_in_time, v.sign_out_time, v.notes FROM $t v INNER JOIN " . Guests::table() . " g ON g.id = v.guest_id WHERE v.visit_date BETWEEN %s AND %s ORDER BY v.visit_date, v.id", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array(
			'head' => array( 'Date', 'First name', 'Last name', 'Phone', 'ID number', 'Courtesy of', 'Status', 'In', 'Out', 'Notes' ),
			'rows' => array_map( static fn( $r ) => array_values( $r ), $rows ?: array() ),
		);
	}
}
