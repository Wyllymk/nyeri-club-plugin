<?php
namespace NCA\Domain;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Core\Settings;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Guest visits: register, approve, sign in and sign out. */
final class Visits {
	const APPROVED   = 'approved';
	const UNAPPROVED = 'unapproved';
	const CANCELLED  = 'cancelled';
	const COMPLETED  = 'completed';

	public static function table(): string {
		return Schema::t( 'guest_visits' );
	}

	public static function find( int $id ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function payload( array $v, bool $full = true ): array {
		$guest = Guests::find( (int) $v['guest_id'] );
		$host  = $v['host_member_id'] ? get_userdata( (int) $v['host_member_id'] ) : null;
		$out   = array(
			'id'          => (int) $v['id'],
			'guest_id'    => (int) $v['guest_id'],
			'guest'       => $guest ? trim( $guest['first_name'] . ' ' . $guest['last_name'] ) : 'Former guest',
			'phone'       => $guest ? (string) $guest['phone'] : '',
			'guest_state' => $guest ? $guest['status'] : '',
			'host'        => $host ? ( trim( $host->first_name . ' ' . $host->last_name ) ?: $host->display_name ) : '',
			'host_id'     => $v['host_member_id'] ? (int) $v['host_member_id'] : null,
			'courtesy'    => (string) $v['courtesy'],
			'date'        => (string) $v['visit_date'],
			'status'      => (string) $v['status'],
			'in'          => $v['sign_in_time'] ? str_replace( ' ', 'T', $v['sign_in_time'] ) : null,
			'out'         => $v['sign_out_time'] ? str_replace( ' ', 'T', $v['sign_out_time'] ) : null,
			'notes'       => (string) $v['notes'],
		);
		if ( $full ) {
			$out['by_in']  = $v['signed_in_by'] ? self::user_name( (int) $v['signed_in_by'] ) : '';
			$out['by_out'] = $v['signed_out_by'] ? self::user_name( (int) $v['signed_out_by'] ) : '';
		}
		return $out;
	}

	private static function user_name( int $id ): string {
		$u = get_userdata( $id );
		return $u ? ( trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name ) : '';
	}

	public static function list( array $a ): array {
		global $wpdb;
		$t = self::table();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['status'] ) ) {
			$w[] = 'status = %s';
			$x[] = $a['status'];
		}
		if ( ! empty( $a['host'] ) ) {
			$w[] = 'host_member_id = %d';
			$x[] = (int) $a['host'];
		}
		if ( ! empty( $a['date'] ) && Clock::valid_date( $a['date'] ) ) {
			$w[] = 'visit_date = %s';
			$x[] = $a['date'];
		}
		if ( ! empty( $a['from'] ) && Clock::valid_date( $a['from'] ) ) {
			$w[] = 'visit_date >= %s';
			$x[] = $a['from'];
		}
		if ( ! empty( $a['to'] ) && Clock::valid_date( $a['to'] ) ) {
			$w[] = 'visit_date <= %s';
			$x[] = $a['to'];
		}
		if ( ! empty( $a['q'] ) ) {
			$like = Db::like( $a['q'] );
			$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Guests::table() . " WHERE CONCAT(first_name,' ',last_name) LIKE %s OR phone LIKE %s", $like, Db::like( Db::phone( $a['q'] ) ) ) ); // phpcs:ignore WordPress.DB
			$w[]  = '(guest_id IN (' . ( $ids ? implode( ',', array_map( 'absint', $ids ) ) : '0' ) . ') OR courtesy LIKE %s)';
			$x[]  = $like;
		}
		$page          = Db::page( $t, implode( ' AND ', $w ), $x, 'visit_date DESC, id DESC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( static fn( $v ) => self::payload( $v, false ), $page['items'] );
		return $page;
	}

	/** @return array|\\WP_Error */
	public static function register( array $d, \WP_User $actor ) {
		$guest_id = (int) ( $d['guest_id'] ?? 0 );
		$guest    = $guest_id ? Guests::find( $guest_id ) : null;
		if ( ! $guest ) {
			return new \WP_Error( 'nca_invalid', 'Pick the guest first.', array( 'status' => 422, 'fields' => array( 'guest_id' => 'Pick the guest first.' ) ) );
		}
		if ( Guests::ACTIVE !== $guest['status'] ) {
			return new \WP_Error( 'nca_guest_blocked', 'This guest is ' . $guest['status'] . ' and cannot visit.', array( 'status' => 409 ) );
		}
		$date = (string) ( $d['visit_date'] ?? Db::today() );
		if ( ! Clock::valid_date( $date ) ) {
			return new \WP_Error( 'nca_invalid', 'Pick a valid date.', array( 'status' => 422, 'fields' => array( 'visit_date' => 'Pick a valid date.' ) ) );
		}
		if ( $date < gmdate( 'Y-m-d', strtotime( Db::today() . ' -7 days' ) ) ) {
			return new \WP_Error( 'nca_invalid', 'A visit cannot be added that far in the past.', array( 'status' => 422, 'fields' => array( 'visit_date' => 'Pick a date in the last week or later.' ) ) );
		}
		global $wpdb;
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . " WHERE guest_id = %d AND visit_date = %s AND status <> 'cancelled'", $guest_id, $date ) ); // phpcs:ignore WordPress.DB
		if ( $existing ) {
			return new \WP_Error( 'nca_exists', 'This guest already has a visit on ' . $date . '.', array( 'status' => 409, 'visit_id' => $existing ) );
		}
		// A guest always belongs to a member, or comes as the guest of the club (courtesy).
		$host_id  = ! empty( $d['host_id'] ) ? (int) $d['host_id'] : null;
		$host_user = $host_id ? get_userdata( $host_id ) : null;
		if ( $host_user && ( ! \NCA\Core\Roles::is_member( $host_user ) || ! \NCA\Domain\People::is_active( $host_id ) ) ) {
			$host_user = null;
		}
		$courtesy = mb_substr( sanitize_text_field( (string) ( $d['courtesy'] ?? '' ) ), 0, 191 ) ?: null;
		if ( $courtesy && ! $actor->has_cap( 'nca_courtesy_guest' ) ) {
			return new \WP_Error( 'nca_forbidden', 'Only the chairman or the general manager can bring a courtesy guest.', array( 'status' => 403 ) );
		}
		if ( ! $host_user && ! $courtesy ) {
			if ( $host_id ) {
				return new \WP_Error( 'nca_invalid', 'That host is not an active member.', array( 'status' => 422, 'fields' => array( 'host_id' => 'Pick an active member, or a courtesy host.' ) ) );
			}
			return new \WP_Error( 'nca_invalid', 'Pick the member who hosts this guest, or add a courtesy host.', array( 'status' => 422, 'fields' => array( 'host_id' => 'Pick the member who hosts this guest.' ) ) );
		}
		$host_id = $host_user ? $host_user->ID : null;
		$decision = VisitLimits::decide( $guest_id, $host_id, $date );
		$notes    = trim( sanitize_textarea_field( (string) ( $d['notes'] ?? '' ) ) );
		if ( $decision['reason'] ) {
			$notes = trim( $notes . ' ' . $decision['reason'] );
		}
		$row = array(
			'guest_id'       => $guest_id,
			'host_member_id' => $host_id,
			'courtesy'       => $courtesy,
			'visit_date'     => $date,
			'status'         => $decision['status'],
			'notes'          => mb_substr( $notes, 0, 2000 ) ?: null,
			'created_at'     => Db::now(),
			'updated_at'     => Db::now(),
		);
		$wpdb->insert( self::table(), $row );
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new \WP_Error( 'nca_db', 'The visit could not be saved.', array( 'status' => 500 ) );
		}
		Logger::log( 'visit.registered', 'visit', $id, 'Registered ' . $guest['first_name'] . ' ' . $guest['last_name'] . ' for ' . $date, null, $row );
		if ( $decision['suspend'] ) {
			Guests::set_status( $guest_id, Guests::SUSPENDED, $actor );
			Logger::log( 'guest.suspended', 'guest', $guest_id, 'Suspended ' . $guest['first_name'] . ' ' . $guest['last_name'] . ': ' . $decision['reason'] );
		}
		$out            = self::payload( self::find( $id ) );
		$out['warning'] = $decision['reason'];
		return $out;
	}

	/** @return array|\\WP_Error */
	public static function approve( int $id, \WP_User $actor ) {
		$v = self::find( $id );
		if ( ! $v ) {
			return new \WP_Error( 'nca_missing', 'Visit not found.', array( 'status' => 404 ) );
		}
		if ( self::CANCELLED === $v['status'] || self::COMPLETED === $v['status'] ) {
			return new \WP_Error( 'nca_state', 'A cancelled or finished visit cannot be approved.', array( 'status' => 409 ) );
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => self::APPROVED, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		$guest = Guests::find( (int) $v['guest_id'] );
		if ( $guest && Guests::SUSPENDED === $guest['status'] ) {
			Guests::set_status( (int) $guest['id'], Guests::ACTIVE, $actor );
		}
		Logger::log( 'visit.approved', 'visit', $id, 'Approved the visit', array( 'status' => $v['status'] ), array( 'status' => self::APPROVED ) );
		return self::payload( self::find( $id ) );
	}

	/** @return array|\\WP_Error */
	public static function sign_in( int $id, string $id_number, \WP_User $actor ) {
		$v = self::find( $id );
		if ( ! $v ) {
			return new \WP_Error( 'nca_missing', 'Visit not found.', array( 'status' => 404 ) );
		}
		if ( self::UNAPPROVED === $v['status'] ) {
			return new \WP_Error( 'nca_unapproved', 'This visit is not approved. A manager must approve it first.', array( 'status' => 409 ) );
		}
		if ( self::APPROVED !== $v['status'] ) {
			return new \WP_Error( 'nca_state', 'This visit cannot be signed in.', array( 'status' => 409 ) );
		}
		if ( $v['sign_in_time'] ) {
			return new \WP_Error( 'nca_signed', 'This guest is already inside.', array( 'status' => 409 ) );
		}
		if ( (string) $v['visit_date'] !== Db::today() ) {
			return new \WP_Error( 'nca_date', 'This visit is for ' . $v['visit_date'] . ', not today.', array( 'status' => 409 ) );
		}
		$guest = Guests::find( (int) $v['guest_id'] );
		if ( ! $guest ) {
			return new \WP_Error( 'nca_missing', 'Guest not found.', array( 'status' => 404 ) );
		}
		if ( Guests::ACTIVE !== $guest['status'] ) {
			return new \WP_Error( 'nca_guest_blocked', 'This guest is ' . $guest['status'] . '. Do not let them in.', array( 'status' => 409 ) );
		}
		$given  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $id_number ) );
		$stored = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $guest['id_number'] ) );
		if ( in_array( $stored, array( '', 'NA', 'NONE' ), true ) ) {
			$stored = '';
		}
		if ( '' === $given ) {
			return new \WP_Error( 'nca_id', 'Enter the identity number to sign this guest in.', array( 'status' => 422, 'fields' => array( 'id_number' => 'Enter the identity number.' ) ) );
		}
		if ( '' !== $stored && $given !== $stored ) {
			return new \WP_Error( 'nca_id', 'The identity number does not match.', array( 'status' => 403, 'fields' => array( 'id_number' => 'Check the identity number.' ) ) );
		}
		if ( '' === $stored ) {
			$dup = Guests::find_by_id_number( $given );
			if ( $dup && (int) $dup['id'] !== (int) $guest['id'] ) {
				return new \WP_Error( 'nca_id', 'This identity number belongs to another guest.', array( 'status' => 409, 'fields' => array( 'id_number' => 'This identity number belongs to another guest.' ) ) );
			}
			$wpdb->update( Guests::table(), array( 'id_number' => $given, 'updated_at' => Db::now() ), array( 'id' => (int) $guest['id'] ) );
		}
		global $wpdb;
		$wpdb->update(
			self::table(),
			array( 'sign_in_time' => Db::now(), 'signed_in_by' => $actor->ID, 'updated_at' => Db::now() ),
			array( 'id' => $id )
		);
		Logger::log( 'visit.signin', 'visit', $id, $guest['first_name'] . ' ' . $guest['last_name'] . ' signed in' );
		return self::payload( self::find( $id ) );
	}

	/** @return array|\\WP_Error */
	public static function sign_out( int $id, \WP_User $actor ) {
		$v = self::find( $id );
		if ( ! $v ) {
			return new \WP_Error( 'nca_missing', 'Visit not found.', array( 'status' => 404 ) );
		}
		if ( ! $v['sign_in_time'] ) {
			return new \WP_Error( 'nca_state', 'This guest is not inside.', array( 'status' => 409 ) );
		}
		if ( $v['sign_out_time'] ) {
			return new \WP_Error( 'nca_signed', 'This guest already signed out.', array( 'status' => 409 ) );
		}
		global $wpdb;
		$wpdb->update(
			self::table(),
			array( 'sign_out_time' => Db::now(), 'signed_out_by' => $actor->ID, 'status' => self::COMPLETED, 'updated_at' => Db::now() ),
			array( 'id' => $id )
		);
		Logger::log( 'visit.signout', 'visit', $id, 'Guest signed out' );
		return self::payload( self::find( $id ) );
	}

	/** True when the visit belongs to a guest this member hosts or added. */
	public static function owns( int $id, \WP_User $user ): bool {
		$v = self::find( $id );
		return $v && (int) $v['host_member_id'] === $user->ID;
	}

	/** @return array|\\WP_Error */
	public static function cancel( int $id, \WP_User $actor ) {
		$v = self::find( $id );
		if ( ! $v ) {
			return new \WP_Error( 'nca_missing', 'Visit not found.', array( 'status' => 404 ) );
		}
		if ( $v['sign_in_time'] ) {
			return new \WP_Error( 'nca_state', 'Sign the guest out instead. They are inside.', array( 'status' => 409 ) );
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => self::CANCELLED, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		Logger::log( 'visit.cancelled', 'visit', $id, 'Cancelled the visit for ' . $v['visit_date'], array( 'status' => $v['status'] ), array( 'status' => self::CANCELLED ) );
		return self::payload( self::find( $id ) );
	}

	/** @return array|\\WP_Error */
	public static function update( int $id, array $d, \WP_User $actor ) {
		$v = self::find( $id );
		if ( ! $v ) {
			return new \WP_Error( 'nca_missing', 'Visit not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$row = array( 'updated_at' => Db::now() );
		if ( isset( $d['visit_date'] ) ) {
			if ( ! Clock::valid_date( $d['visit_date'] ) ) {
				return new \WP_Error( 'nca_invalid', 'Pick a valid date.', array( 'status' => 422, 'fields' => array( 'visit_date' => 'Pick a valid date.' ) ) );
			}
			if ( $v['sign_in_time'] ) {
				return new \WP_Error( 'nca_state', 'A guest who signed in cannot move to another day.', array( 'status' => 409 ) );
			}
			$row['visit_date'] = $d['visit_date'];
		}
		foreach ( array( 'notes' => 2000, 'courtesy' => 191 ) as $k => $max ) {
			if ( isset( $d[ $k ] ) ) {
				$row[ $k ] = mb_substr( sanitize_text_field( (string) $d[ $k ] ), 0, $max ) ?: null;
			}
		}
		if ( isset( $d['host_id'] ) ) {
			$row['host_member_id'] = $d['host_id'] ? (int) $d['host_id'] : null;
		}
		$wpdb->update( self::table(), $row, array( 'id' => $id ) );
		Logger::log( 'visit.updated', 'visit', $id, 'Changed the visit', $v, $row );
		return self::payload( self::find( $id ) );
	}

	/**
	 * Everyone expected or inside on a day, from all four visitor kinds.
	 * One shape, so the desk draws one list.
	 */
	public static function roster( string $date ): array {
		global $wpdb;
		$out = array();

		$gt = self::table();
		$guests = \NCA\Core\Modules::enabled( 'guests' ) ? $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.*, g.first_name, g.last_name, g.phone, g.id_number, g.status AS guest_state FROM $gt v INNER JOIN " . Guests::table() . " g ON g.id = v.guest_id WHERE v.visit_date = %s AND v.status <> 'cancelled' ORDER BY v.sign_in_time IS NULL, v.id", // phpcs:ignore WordPress.DB
				$date
			),
			ARRAY_A
		) : array();
		$host_ids = array();
		foreach ( $guests ?: array() as $r ) {
			if ( ! empty( $r['host_member_id'] ) ) {
				$host_ids[ (int) $r['host_member_id'] ] = (int) $r['host_member_id'];
			}
		}
		if ( $host_ids ) {
			cache_users( array_values( $host_ids ) );
		}
		foreach ( $guests ?: array() as $r ) {
			$host = $r['host_member_id'] ? get_userdata( (int) $r['host_member_id'] ) : null;
			$out[] = array(
				'kind'    => 'guest',
				'id'      => (int) $r['id'],
				'name'    => trim( $r['first_name'] . ' ' . $r['last_name'] ),
				'detail'  => $host ? 'Guest of ' . ( trim( $host->first_name . ' ' . $host->last_name ) ?: $host->display_name ) : ( $r['courtesy'] ? 'Courtesy of ' . $r['courtesy'] : 'Guest' ),
				'phone'   => (string) $r['phone'],
				'id_number' => (string) $r['id_number'],
				'status'  => $r['status'],
				'blocked' => Guests::ACTIVE !== $r['guest_state'],
				'in'      => $r['sign_in_time'] ? str_replace( ' ', 'T', $r['sign_in_time'] ) : null,
				'out'     => $r['sign_out_time'] ? str_replace( ' ', 'T', $r['sign_out_time'] ) : null,
			);
		}

		$st = Schema::t( 'supplier_visits' );
		$suppliers = \NCA\Core\Modules::enabled( 'suppliers' ) ? $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.*, s.company_name, s.contact_first_name, s.contact_last_name, s.phone, s.vehicle_reg FROM $st v INNER JOIN " . Schema::t( 'suppliers' ) . " s ON s.id = v.supplier_id WHERE v.visit_date = %s AND v.status <> 'cancelled' ORDER BY v.id", // phpcs:ignore WordPress.DB
				$date
			),
			ARRAY_A
		) : array();
		foreach ( $suppliers ?: array() as $r ) {
			$out[] = array(
				'kind'    => 'supplier',
				'id'      => (int) $r['id'],
				'name'    => $r['company_name'] . ' · ' . trim( $r['contact_first_name'] . ' ' . $r['contact_last_name'] ),
				'detail'  => trim( (string) $r['purpose'] ) ?: 'Supplier visit',
				'phone'   => (string) $r['phone'],
				'id_number' => '',
				'status'  => $r['status'],
				'blocked' => false,
				'in'      => $r['sign_in_time'] ? str_replace( ' ', 'T', $r['sign_in_time'] ) : null,
				'out'     => $r['sign_out_time'] ? str_replace( ' ', 'T', $r['sign_out_time'] ) : null,
			);
		}

		$rt = Schema::t( 'recip_visits' );
		$recip = \NCA\Core\Modules::enabled( 'reciprocal' ) ? $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.*, m.first_name, m.last_name, m.phone, m.id_number, m.member_number, c.club_name FROM $rt v INNER JOIN " . Schema::t( 'recip_members' ) . " m ON m.id = v.member_id LEFT JOIN " . Schema::t( 'recip_clubs' ) . " c ON c.id = m.club_id WHERE v.visit_date = %s AND v.status <> 'cancelled' ORDER BY v.id", // phpcs:ignore WordPress.DB
				$date
			),
			ARRAY_A
		) : array();
		foreach ( $recip ?: array() as $r ) {
			$out[] = array(
				'kind'    => 'reciprocal',
				'id'      => (int) $r['id'],
				'name'    => trim( $r['first_name'] . ' ' . $r['last_name'] ),
				'detail'  => ( $r['club_name'] ? $r['club_name'] : 'Reciprocal club' ) . ( $r['member_number'] ? ' · #' . $r['member_number'] : '' ),
				'phone'   => (string) $r['phone'],
				'id_number' => (string) $r['id_number'],
				'status'  => $r['status'],
				'blocked' => false,
				'in'      => $r['sign_in_time'] ? str_replace( ' ', 'T', $r['sign_in_time'] ) : null,
				'out'     => $r['sign_out_time'] ? str_replace( ' ', 'T', $r['sign_out_time'] ) : null,
			);
		}

		// A stay shows on its arrival day. A guest who checked in earlier shows
		// today while they are inside. A stay with no check out date is a one day
		// stay, so it must not follow the guest to every later day.
		$at        = Schema::t( 'accom_visits' );
		$stay_sql  = "SELECT v.*, g.first_name, g.last_name, g.phone, g.id_number FROM $at v INNER JOIN " . Schema::t( 'accom_guests' ) . " g ON g.id = v.guest_id WHERE v.status <> 'cancelled' AND v.check_in_date = %s ORDER BY v.id"; // phpcs:ignore WordPress.DB
		$stay_args = array( $date );
		if ( $date === Db::today() ) {
			$stay_sql  = "SELECT v.*, g.first_name, g.last_name, g.phone, g.id_number FROM $at v INNER JOIN " . Schema::t( 'accom_guests' ) . " g ON g.id = v.guest_id WHERE v.status <> 'cancelled' AND ( v.check_in_date = %s OR ( v.status <> 'completed' AND v.check_in_date <= %s AND COALESCE(v.check_out_date, v.check_in_date) >= %s AND v.sign_in_time IS NOT NULL AND v.sign_out_time IS NULL ) ) ORDER BY v.id"; // phpcs:ignore WordPress.DB
			$stay_args = array( $date, $date, $date );
		}
		$stays = \NCA\Core\Modules::enabled( 'accommodation' ) ? $wpdb->get_results( $wpdb->prepare( $stay_sql, $stay_args ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB
		foreach ( $stays ?: array() as $r ) {
			$out[] = array(
				'kind'    => 'stay',
				'id'      => (int) $r['id'],
				'name'    => trim( $r['first_name'] . ' ' . $r['last_name'] ),
				'detail'  => 'Staying in room ' . ( $r['room_number'] ?: 'unset' ),
				'phone'   => (string) $r['phone'],
				'id_number' => (string) $r['id_number'],
				'status'  => $r['status'],
				'blocked' => false,
				'in'      => $r['sign_in_time'] ? str_replace( ' ', 'T', $r['sign_in_time'] ) : null,
				'out'     => $r['sign_out_time'] ? str_replace( ' ', 'T', $r['sign_out_time'] ) : null,
			);
		}
		return $out;
	}
}
