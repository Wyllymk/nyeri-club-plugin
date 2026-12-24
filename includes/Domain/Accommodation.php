<?php
namespace NCA\Domain;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Core\Modules;
use NCA\Core\Settings;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Guests who stay overnight, and their stays. */
final class Accommodation {
	public static function guests(): string {
		return Schema::t( 'accom_guests' );
	}

	public static function stays(): string {
		return Schema::t( 'accom_visits' );
	}

	public static function guest( int $id ): ?array {
		global $wpdb;
		$t   = self::guests();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function stay( int $id ): ?array {
		global $wpdb;
		$t   = self::stays();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function guest_payload( array $g ): array {
		return array(
			'id'         => (int) $g['id'],
			'name'       => trim( $g['first_name'] . ' ' . $g['last_name'] ),
			'first_name' => (string) $g['first_name'],
			'last_name'  => (string) $g['last_name'],
			'email'      => (string) $g['email'],
			'phone'      => (string) $g['phone'],
			'id_number'  => (string) $g['id_number'],
			'vehicle'    => (string) $g['vehicle_reg'],
			'status'     => (string) $g['status'],
		);
	}

	public static function stay_payload( array $s ): array {
		$g = self::guest( (int) $s['guest_id'] );
		return array(
			'id'        => (int) $s['id'],
			'guest_id'  => (int) $s['guest_id'],
			'guest'     => $g ? trim( $g['first_name'] . ' ' . $g['last_name'] ) : 'Former guest',
			'phone'     => $g ? (string) $g['phone'] : '',
			'vehicle'   => $g ? (string) $g['vehicle_reg'] : '',
			'check_in'  => (string) $s['check_in_date'],
			'check_out' => (string) $s['check_out_date'],
			'room'      => (string) $s['room_number'],
			'status'    => (string) $s['status'],
			'notes'     => (string) $s['notes'],
			'in'        => $s['sign_in_time'] ? str_replace( ' ', 'T', $s['sign_in_time'] ) : null,
			'out'       => $s['sign_out_time'] ? str_replace( ' ', 'T', $s['sign_out_time'] ) : null,
			'temp_out'  => $s['temp_out_time'] ? str_replace( ' ', 'T', $s['temp_out_time'] ) : null,
			'reentry'   => (int) $s['reentry_count'],
			'inside'    => (bool) $s['sign_in_time'] && ! $s['sign_out_time'] && ! $s['temp_out_time'],
		);
	}

	public static function list_guests( array $a ): array {
		global $wpdb;
		$t = self::guests();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['q'] ) ) {
			$like  = Db::like( $a['q'] );
			$pargs = array();
			$phone = Db::phone_where( 'phone', (string) $a['q'], $pargs );
			$w[]   = "(first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s OR id_number LIKE %s OR vehicle_reg LIKE %s OR email LIKE %s OR $phone)";
			array_push( $x, $like, $like, $like, $like, $like, $like );
			$x = array_merge( $x, $pargs );
		}
		$page          = Db::page( $t, implode( ' AND ', $w ), $x, 'id DESC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( array( __CLASS__, 'guest_payload' ), $page['items'] );
		return $page;
	}

	/** @return array|\\WP_Error */
	public static function save_guest( int $id, array $d, \WP_User $actor ) {
		$before = null;
		if ( $id ) {
			$before = self::guest( $id );
			if ( ! $before ) {
				return new \WP_Error( 'nca_missing', 'Guest not found.', array( 'status' => 404 ) );
			}
		}
		$e     = array();
		$first = trim( (string) ( $d['first_name'] ?? '' ) );
		$last  = trim( (string) ( $d['last_name'] ?? '' ) );
		$first_changed = ! $before || $first !== trim( (string) $before['first_name'] );
		$last_changed  = ! $before || $last !== trim( (string) $before['last_name'] );
		if ( '' === $first && $first_changed ) {
			$e['first_name'] = 'Enter the first name.';
		}
		if ( '' === $last && $last_changed ) {
			$e['last_name'] = 'Enter the last name.';
		}
		$phone_in      = trim( (string) ( $d['phone'] ?? '' ) );
		$old_phone     = $before ? trim( (string) $before['phone'] ) : '';
		$phone_changed = ! $before || $phone_in !== $old_phone;
		$phone         = $phone_changed ? Db::phone( $phone_in ) : $old_phone;
		if ( $phone_changed && ( '' === $phone || ! Db::phone_ok( $phone ) ) ) {
			$e['phone'] = 'Enter a Kenyan mobile number.';
		}
		$email         = strtolower( trim( (string) ( $d['email'] ?? '' ) ) );
		$old_email     = $before ? strtolower( trim( (string) $before['email'] ) ) : '';
		$email_changed = ! $before || $email !== $old_email;
		if ( $email_changed && ! Db::email_ok( $email ) ) {
			$e['email'] = 'Enter a valid email address.';
		}
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		global $wpdb;
		if ( $phone_changed && '' !== $phone ) {
			$dup = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::guests() . ' WHERE phone = %s AND id <> %d', $phone, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( $dup ) {
				return new \WP_Error( 'nca_duplicate_phone', 'Another guest already uses this phone number.', array( 'status' => 409, 'guest' => self::guest_payload( $dup ) ) );
			}
		}
		$row = array(
			'first_name'  => mb_substr( $first, 0, 100 ),
			'last_name'   => mb_substr( $last, 0, 100 ),
			'email'       => mb_substr( $email, 0, 191 ) ?: null,
			'phone'       => $phone,
			'id_number'   => mb_substr( strtoupper( trim( (string) ( $d['id_number'] ?? '' ) ) ), 0, 50 ) ?: null,
			'vehicle_reg' => mb_substr( strtoupper( trim( (string) ( $d['vehicle'] ?? '' ) ) ), 0, 20 ) ?: null,
			'status'      => in_array( $d['status'] ?? '', array( 'active', 'suspended', 'banned' ), true ) ? $d['status'] : 'active',
			'updated_at'  => Db::now(),
		);
		if ( $id ) {
			$wpdb->update( self::guests(), $row, array( 'id' => $id ) );
			Logger::log( 'accommodation.guest_updated', 'accom_guest', $id, 'Changed ' . $row['first_name'] . ' ' . $row['last_name'], $before, $row );
		} else {
			$row['created_by'] = $actor->ID;
			$row['created_at'] = Db::now();
			$wpdb->insert( self::guests(), $row );
			$id = (int) $wpdb->insert_id;
			Logger::log( 'accommodation.guest_created', 'accom_guest', $id, 'Added ' . $row['first_name'] . ' ' . $row['last_name'] );
		}
		return self::guest_payload( self::guest( $id ) );
	}

	public static function delete_guest( int $id, \WP_User $actor ) {
		$row = self::guest( $id );
		if ( ! $row ) {
			return new \WP_Error( 'nca_missing', 'Guest not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::stays() . ' WHERE guest_id = %d', $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( self::guests(), array( 'id' => $id ) );
		Logger::log( 'accommodation.guest_deleted', 'accom_guest', $id, 'Deleted ' . $row['first_name'] . ' ' . $row['last_name'], $row, null );
		return array( 'deleted' => true );
	}

	public static function list_stays( array $a ): array {
		global $wpdb;
		$t = self::stays();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['status'] ) ) {
			$w[] = 'status = %s';
			$x[] = $a['status'];
		}
		if ( ! empty( $a['q'] ) ) {
			$like  = Db::like( $a['q'] );
			$pargs = array();
			$ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::guests() . " WHERE CONCAT(first_name,' ',last_name) LIKE %s OR " . Db::phone_where( 'phone', (string) $a['q'], $pargs ), array_merge( array( $like ), $pargs ) ) ); // phpcs:ignore WordPress.DB
			$w[]   = '(guest_id IN (' . ( $ids ? implode( ',', array_map( 'absint', $ids ) ) : '0' ) . ') OR room_number LIKE %s)';
			$x[]   = $like;
		}
		if ( ! empty( $a['date'] ) && Clock::valid_date( $a['date'] ) ) {
			$w[] = 'check_in_date <= %s AND COALESCE(check_out_date, check_in_date) >= %s';
			array_push( $x, $a['date'], $a['date'] );
		}
		if ( ! empty( $a['from'] ) && Clock::valid_date( $a['from'] ) ) {
			$w[] = 'check_in_date >= %s';
			$x[] = $a['from'];
		}
		if ( ! empty( $a['to'] ) && Clock::valid_date( $a['to'] ) ) {
			$w[] = 'check_in_date <= %s';
			$x[] = $a['to'];
		}
		$page          = Db::page( $t, implode( ' AND ', $w ), $x, 'check_in_date DESC, id DESC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( array( __CLASS__, 'stay_payload' ), $page['items'] );
		return $page;
	}

	/** @return array|\\WP_Error */
	public static function save_stay( int $id, array $d, \WP_User $actor ) {
		$gid   = (int) ( $d['guest_id'] ?? 0 );
		$guest = $gid ? self::guest( $gid ) : null;
		if ( ! $guest ) {
			return new \WP_Error( 'nca_invalid', 'Pick the guest.', array( 'status' => 422, 'fields' => array( 'guest_id' => 'Pick the guest.' ) ) );
		}
		$in = (string) ( $d['check_in'] ?? Db::today() );
		if ( ! Clock::valid_date( $in ) ) {
			return new \WP_Error( 'nca_invalid', 'Pick the check in date.', array( 'status' => 422, 'fields' => array( 'check_in' => 'Pick the check in date.' ) ) );
		}
		$out = (string) ( $d['check_out'] ?? '' );
		if ( '' !== $out && ( ! Clock::valid_date( $out ) || $out < $in ) ) {
			return new \WP_Error( 'nca_invalid', 'The check out date must be on or after the check in date.', array( 'status' => 422, 'fields' => array( 'check_out' => 'Pick a later date.' ) ) );
		}
		global $wpdb;
		$room = mb_substr( sanitize_text_field( (string) ( $d['room'] ?? '' ) ), 0, 20 ) ?: null;
		if ( $room ) {
			$t        = self::stays();
			$conflict = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE room_number = %s AND id <> %d AND status NOT IN ('cancelled','completed') AND check_in_date <= %s AND COALESCE(check_out_date, check_in_date) >= %s", $room, $id, $out ?: $in, $in ) ); // phpcs:ignore WordPress.DB
			if ( $conflict ) {
				return new \WP_Error( 'nca_room_taken', 'Room ' . $room . ' is taken for those dates.', array( 'status' => 409, 'fields' => array( 'room' => 'This room is taken for those dates.' ) ) );
			}
		}
		$row = array(
			'guest_id'      => $gid,
			'check_in_date' => $in,
			'check_out_date'=> $out ?: null,
			'room_number'   => $room,
			'status'        => in_array( $d['status'] ?? '', array( 'approved', 'unapproved', 'cancelled', 'completed' ), true ) ? $d['status'] : 'approved',
			'notes'         => mb_substr( sanitize_textarea_field( (string) ( $d['notes'] ?? '' ) ), 0, 2000 ) ?: null,
			'updated_at'    => Db::now(),
		);
		if ( $id ) {
			$before = self::stay( $id );
			if ( ! $before ) {
				return new \WP_Error( 'nca_missing', 'Stay not found.', array( 'status' => 404 ) );
			}
			$wpdb->update( self::stays(), $row, array( 'id' => $id ) );
			Logger::log( 'accommodation.stay_updated', 'accom_stay', $id, 'Changed the stay for ' . $guest['first_name'] . ' ' . $guest['last_name'], $before, $row );
		} else {
			$row['created_at'] = Db::now();
			$wpdb->insert( self::stays(), $row );
			$id = (int) $wpdb->insert_id;
			Logger::log( 'accommodation.stay_created', 'accom_stay', $id, 'Booked ' . $guest['first_name'] . ' ' . $guest['last_name'] . ' from ' . $in );
		}
		return self::stay_payload( self::stay( $id ) );
	}

	/**
	 * Close stays that are still open after the allowed number of days.
	 * The limit is Settings, Visitors: Check accommodation guests out after.
	 * A stay counts from its check in time, or from the check in day when the
	 * guest never checked in. Returns the number of stays closed.
	 */
	public static function auto_checkout(): int {
		if ( ! Modules::enabled( 'accommodation' ) ) {
			return 0;
		}
		$days = (int) Settings::get( 'visitors.stay_auto_checkout_days', 7 );
		if ( $days < 1 ) {
			return 0;
		}
		global $wpdb;
		$t      = self::stays();
		$now    = Db::now();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( $now ) - $days * DAY_IN_SECONDS );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, guest_id, check_in_date, check_out_date, room_number, status, sign_in_time, sign_out_time, temp_out_time, reentry_count FROM $t WHERE status = 'approved' AND sign_out_time IS NULL AND COALESCE(sign_in_time, CONCAT(check_in_date, ' 00:00:00')) <= %s ORDER BY id", // phpcs:ignore WordPress.DB
				$cutoff
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			return 0;
		}
		$data = array( 'sign_out_time' => $now, 'temp_out_time' => null, 'status' => 'completed', 'signed_out_by' => null, 'updated_at' => $now );
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			$wpdb->update( $t, $data, array( 'id' => $id ) );
			Logger::log( 'accommodation.auto_checkout', 'accom_stay', $id, 'Checked out automatically after ' . $days . ' days', $row, $data, 0 );
		}
		return count( $rows );
	}

	/**
	 * Check a guest in, out, or out for a short while.
	 * $action: in, out, away (temporary out) or back (return).
	 */
	public static function punch( int $id, string $action, \WP_User $actor, string $id_number = '' ) {
		$s = self::stay( $id );
		if ( ! $s ) {
			return new \WP_Error( 'nca_missing', 'Stay not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$t = self::stays();
		if ( in_array( $action, array( 'in', 'back' ), true ) ) {
			$guest = self::guest( (int) $s['guest_id'] );
			if ( ! $guest ) {
				return new \WP_Error( 'nca_missing', 'Accommodation guest record not found.', array( 'status' => 404 ) );
			}
			if ( 'active' !== $guest['status'] ) {
				return new \WP_Error( 'nca_blocked', 'This guest is ' . $guest['status'] . '.', array( 'status' => 409 ) );
			}
			if ( 'approved' !== $s['status'] ) {
				return new \WP_Error( 'nca_state', 'This stay cannot be checked in.', array( 'status' => 409 ) );
			}
			$given  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $id_number ) );
			$stored = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $guest['id_number'] ) );
			if ( in_array( $stored, array( '', 'NA', 'NONE' ), true ) ) {
				$stored = '';
			}
			if ( '' === $given ) {
				return new \WP_Error( 'nca_id', 'Enter the identity number to check this guest in.', array( 'status' => 422, 'fields' => array( 'id_number' => 'Enter the identity number.' ) ) );
			}
			if ( '' !== $stored && $given !== $stored ) {
				return new \WP_Error( 'nca_id', 'The identity number does not match.', array( 'status' => 403, 'fields' => array( 'id_number' => 'Check the identity number.' ) ) );
			}
			if ( '' === $stored ) {
				$wpdb->update( self::guests(), array( 'id_number' => $given, 'updated_at' => Db::now() ), array( 'id' => (int) $guest['id'] ) );
			}
		}
		switch ( $action ) {
			case 'in':
				if ( $s['sign_in_time'] && ! $s['sign_out_time'] ) {
					return new \WP_Error( 'nca_signed', 'This guest is already checked in.', array( 'status' => 409 ) );
				}
				$today = Db::today();
				if ( (string) $s['check_in_date'] > $today ) {
					return new \WP_Error( 'nca_date', 'This stay starts on ' . $s['check_in_date'] . ', not today.', array( 'status' => 409 ) );
				}
				if ( $s['check_out_date'] && (string) $s['check_out_date'] < $today ) {
					return new \WP_Error( 'nca_date', 'This stay ended on ' . $s['check_out_date'] . '.', array( 'status' => 409 ) );
				}
				$data = array( 'sign_in_time' => Db::now(), 'sign_out_time' => null, 'temp_out_time' => null, 'signed_in_by' => $actor->ID, 'updated_at' => Db::now() );
				$log  = 'accommodation.checkin';
				break;
			case 'away':
				if ( ! $s['sign_in_time'] || $s['sign_out_time'] || $s['temp_out_time'] ) {
					return new \WP_Error( 'nca_state', 'This guest must be inside to go out for a while.', array( 'status' => 409 ) );
				}
				$data = array( 'temp_out_time' => Db::now(), 'updated_at' => Db::now() );
				$log  = 'accommodation.away';
				break;
			case 'back':
				if ( ! $s['temp_out_time'] ) {
					return new \WP_Error( 'nca_state', 'This guest is not out for a while.', array( 'status' => 409 ) );
				}
				$data = array( 'temp_out_time' => null, 'reentry_count' => (int) $s['reentry_count'] + 1, 'updated_at' => Db::now() );
				$log  = 'accommodation.back';
				break;
			case 'out':
				if ( ! $s['sign_in_time'] ) {
					return new \WP_Error( 'nca_state', 'This guest is not checked in.', array( 'status' => 409 ) );
				}
				$data = array( 'sign_out_time' => Db::now(), 'temp_out_time' => null, 'status' => 'completed', 'signed_out_by' => $actor->ID, 'updated_at' => Db::now() );
				$log  = 'accommodation.checkout';
				break;
			default:
				return new \WP_Error( 'nca_invalid', 'Unknown action.', array( 'status' => 422 ) );
		}
		$wpdb->update( $t, $data, array( 'id' => $id ) );
		Logger::log( $log, 'accom_stay', $id, 'Accommodation guest ' . $action );
		return self::stay_payload( self::stay( $id ) );
	}
}
