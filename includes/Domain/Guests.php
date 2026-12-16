<?php
namespace NCA\Domain;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Core\Settings;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Guests of the club and the visits they make. */
final class Guests {
	const ACTIVE    = 'active';
	const SUSPENDED = 'suspended';
	const BANNED    = 'banned';

	public static function table(): string {
		return Schema::t( 'guests' );
	}

	public static function find( int $id ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function find_by_phone( string $phone ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE phone = %s", Db::phone( $phone ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function find_by_id_number( string $id ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id_number = %s", strtoupper( trim( $id ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	/** Quick lookup for the desk: phone, name or identity number. */
	public static function search( string $q, int $limit = 8 ): array {
		global $wpdb;
		$t = self::table();
		if ( '' === trim( $q ) ) {
			return array();
		}
		$like = Db::like( $q );
		$args = array();
		$sql  = array(
			"CONCAT(first_name,' ',last_name) LIKE %s",
			'email LIKE %s',
			'id_number LIKE %s',
			'aliases LIKE %s',
		);
		$args[] = $like;
		$args[] = $like;
		$args[] = $like;
		$args[] = $like;
		$sql[]  = Db::phone_where( 'phone', $q, $args );
		$args[] = max( 1, min( 20, $limit ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . $t . ' WHERE ' . implode( ' OR ', $sql ) . ' ORDER BY updated_at DESC LIMIT %d', $args ), // phpcs:ignore WordPress.DB
			ARRAY_A
		);
		return array_map( array( __CLASS__, 'payload' ), $rows ?: array() );
	}

	public static function list( array $a ): array {
		global $wpdb;
		$t = self::table();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['q'] ) ) {
			$like  = Db::like( $a['q'] );
			$pargs = array();
			$phone = Db::phone_where( 'phone', (string) $a['q'], $pargs );
			$by    = (string) ( $a['by'] ?? '' );
			if ( 'name' === $by ) {
				$w[] = "(first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s)";
				array_push( $x, $like, $like, $like );
			} elseif ( 'phone' === $by ) {
				$w[] = $phone;
				$x   = array_merge( $x, $pargs );
			} elseif ( 'email' === $by ) {
				$w[] = 'email LIKE %s';
				$x[] = $like;
			} elseif ( 'id' === $by ) {
				$w[] = 'id_number LIKE %s';
				$x[] = $like;
			} else {
				$w[] = "(first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s OR email LIKE %s OR id_number LIKE %s OR aliases LIKE %s OR notes LIKE %s OR $phone)";
				array_push( $x, $like, $like, $like, $like, $like, $like, $like );
				$x = array_merge( $x, $pargs );
			}
		}
		if ( ! empty( $a['status'] ) ) {
			$w[] = 'status = %s';
			$x[] = $a['status'];
		}
		$page = Db::page( $t, implode( ' AND ', $w ), $x, 'id DESC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( array( __CLASS__, 'payload' ), $page['items'] );
		return $page;
	}

	public static function payload( array $g ): array {
		$usage = VisitLimits::usage( (int) $g['id'] );
		$last  = self::last_visit( (int) $g['id'] );
		return array(
			'id'         => (int) $g['id'],
			'name'       => trim( $g['first_name'] . ' ' . $g['last_name'] ),
			'first_name' => $g['first_name'],
			'last_name'  => $g['last_name'],
			'email'      => (string) $g['email'],
			'phone'      => (string) $g['phone'],
			'id_number'  => (string) $g['id_number'],
			'status'     => $g['status'],
			'notes'      => (string) $g['notes'],
			'aliases'    => (string) $g['aliases'],
			'created'    => substr( (string) $g['created_at'], 0, 10 ),
			'usage'      => $usage,
			'last_visit' => $last,
			'visits'     => self::visit_count( (int) $g['id'] ),
		);
	}

	/** Guests a member added or has hosted before. */
	public static function mine( int $user_id ): array {
		global $wpdb;
		$t = self::table();
		$v = Schema::t( 'guest_visits' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT g.* FROM $t g LEFT JOIN $v v ON v.guest_id = g.id AND v.host_member_id = %d WHERE g.created_by = %d OR v.host_member_id = %d ORDER BY g.updated_at DESC LIMIT 100", // phpcs:ignore WordPress.DB
				$user_id,
				$user_id,
				$user_id
			),
			ARRAY_A
		);
		return array_map( array( __CLASS__, 'payload' ), $rows ?: array() );
	}

	/** True when the guest belongs to this member. */
	public static function is_owned( int $guest_id, int $user_id ): bool {
		global $wpdb;
		$t = self::table();
		$v = Schema::t( 'guest_visits' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT g.id FROM $t g WHERE g.id = %d AND (g.created_by = %d OR EXISTS (SELECT 1 FROM $v v WHERE v.guest_id = g.id AND v.host_member_id = %d)) LIMIT 1", $guest_id, $user_id, $user_id ) ); // phpcs:ignore WordPress.DB
	}

	public static function visit_count( int $id ): int {
		global $wpdb;
		$t = Schema::t( 'guest_visits' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE guest_id = %d AND status IN ('approved','completed')", $id ) ); // phpcs:ignore WordPress.DB
	}

	public static function last_visit( int $id ): ?string {
		global $wpdb;
		$t = Schema::t( 'guest_visits' );
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(visit_date) FROM $t WHERE guest_id = %d AND status IN ('approved','completed')", $id ) ); // phpcs:ignore WordPress.DB
		return $v ? (string) $v : null;
	}

	/** Visit history for the guest record. */
	public static function history( int $id, int $limit = 12 ): array {
		global $wpdb;
		$t = Schema::t( 'guest_visits' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE guest_id = %d ORDER BY visit_date DESC, id DESC LIMIT %d", $id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( array( Visits::class, 'payload' ), $rows ?: array() );
	}

	/** Check the fields of a new or changed guest. */
	public static function validate( array $d, int $exclude = 0, ?array $current = null ): array {
		$e     = array();
		$first = trim( (string) ( $d['first_name'] ?? '' ) );
		$last  = trim( (string) ( $d['last_name'] ?? '' ) );
		$phone = Db::phone( (string) ( $d['phone'] ?? '' ) );
		$email = strtolower( trim( (string) ( $d['email'] ?? '' ) ) );
		$idno  = strtoupper( trim( (string) ( $d['id_number'] ?? '' ) ) );
		$first_changed = ! $current || $first !== trim( (string) ( $current['first_name'] ?? '' ) );
		$last_changed  = ! $current || $last !== trim( (string) ( $current['last_name'] ?? '' ) );
		$old_phone     = $current ? Db::phone( (string) ( $current['phone'] ?? '' ) ) : '';
		$phone_changed = ! $current || $phone !== $old_phone;
		$old_email     = $current ? strtolower( trim( (string) ( $current['email'] ?? '' ) ) ) : '';
		$email_changed = ! $current || $email !== $old_email;
		$old_idno      = $current ? strtoupper( trim( (string) ( $current['id_number'] ?? '' ) ) ) : '';
		$id_changed    = ! $current || $idno !== $old_idno;
		if ( '' === $first && $first_changed ) {
			$e['first_name'] = 'Enter the first name.';
		}
		if ( '' === $last && $last_changed ) {
			$e['last_name'] = 'Enter the last name.';
		}
		if ( $phone_changed ) {
			if ( '' === $phone ) {
				$e['phone'] = 'Enter the phone number.';
			} elseif ( ! Db::phone_ok( $phone ) ) {
				$e['phone'] = 'Enter a Kenyan mobile number, for example 0712 345 678.';
			}
		}
		if ( $email_changed && ! Db::email_ok( $email ) ) {
			$e['email'] = 'Enter a valid email address.';
		}
		if ( $id_changed && ! Db::id_ok( $idno ) ) {
			$e['id_number'] = 'Use letters and numbers only.';
		}
		if ( ! $e ) {
			if ( $phone_changed ) {
				$dup = self::find_by_phone( $phone );
				if ( $dup && (int) $dup['id'] !== $exclude ) {
					$e['phone'] = 'Another guest already uses this phone number.';
				}
			}
			if ( $id_changed && '' !== $idno ) {
				$dup = self::find_by_id_number( $idno );
				if ( $dup && (int) $dup['id'] !== $exclude ) {
					$e['id_number'] = 'Another guest already uses this identity number.';
				}
			}
		}
		return $e;
	}

	/** @return array|\\WP_Error */
	public static function create( array $d, \WP_User $actor ) {
		// A phone number identifies a guest. When it is already on record, hand the
		// caller that record so the desk can register the visit against it instead.
		$phone = Db::phone( (string) ( $d['phone'] ?? '' ) );
		if ( '' !== $phone && Db::phone_ok( $phone ) ) {
			$dup = self::find_by_phone( $phone );
			if ( $dup ) {
				return new \WP_Error(
					'nca_duplicate_phone',
					'A guest with this phone number is already on record.',
					array( 'status' => 409, 'guest' => self::payload( $dup ) )
				);
			}
		}
		$e = self::validate( $d );
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		global $wpdb;
		$row = array(
			'first_name' => mb_substr( trim( $d['first_name'] ), 0, 100 ),
			'last_name'  => mb_substr( trim( $d['last_name'] ), 0, 100 ),
			'email'      => mb_substr( strtolower( trim( (string) ( $d['email'] ?? '' ) ) ), 0, 191 ) ?: null,
			'phone'      => Db::phone( $d['phone'] ),
			'id_number'  => strtoupper( trim( (string) ( $d['id_number'] ?? '' ) ) ) ?: null,
			'status'     => in_array( $d['status'] ?? '', array( self::ACTIVE, self::SUSPENDED, self::BANNED ), true ) ? $d['status'] : self::ACTIVE,
			'notes'      => mb_substr( sanitize_textarea_field( (string) ( $d['notes'] ?? '' ) ), 0, 2000 ) ?: null,
			'created_by' => $actor->ID,
			'created_at' => Db::now(),
			'updated_at' => Db::now(),
		);
		$wpdb->insert( self::table(), $row );
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new \WP_Error( 'nca_db', 'The guest could not be saved.', array( 'status' => 500 ) );
		}
		Logger::log( 'guest.created', 'guest', $id, 'Added guest ' . $row['first_name'] . ' ' . $row['last_name'], null, $row );
		return self::payload( self::find( $id ) );
	}

	/** @return array|\\WP_Error */
	public static function update( int $id, array $d, \WP_User $actor ) {
		$current = self::find( $id );
		if ( ! $current ) {
			return new \WP_Error( 'nca_missing', 'Guest not found.', array( 'status' => 404 ) );
		}
		$merged = array_merge( $current, array_filter( $d, static fn( $v ) => null !== $v ) );
		$e      = self::validate( $merged, $id, $current );
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		global $wpdb;
		$row = array(
			'first_name' => mb_substr( trim( (string) $merged['first_name'] ), 0, 100 ),
			'last_name'  => mb_substr( trim( (string) $merged['last_name'] ), 0, 100 ),
			'email'      => mb_substr( strtolower( trim( (string) $merged['email'] ) ), 0, 191 ) ?: null,
			'phone'      => Db::phone( (string) $merged['phone'] ),
			'id_number'  => strtoupper( trim( (string) $merged['id_number'] ) ) ?: null,
			'notes'      => mb_substr( sanitize_textarea_field( (string) $merged['notes'] ), 0, 2000 ) ?: null,
			'updated_at' => Db::now(),
		);
		if ( isset( $d['status'] ) && in_array( $d['status'], array( self::ACTIVE, self::SUSPENDED, self::BANNED ), true ) ) {
			$row['status'] = $d['status'];
		}
		$wpdb->update( self::table(), $row, array( 'id' => $id ) );
		Logger::log( 'guest.updated', 'guest', $id, 'Changed guest ' . $row['first_name'] . ' ' . $row['last_name'], $current, $row );
		return self::payload( self::find( $id ) );
	}

	/** @return array|\\WP_Error */
	public static function set_status( int $id, string $status, \WP_User $actor ) {
		if ( ! in_array( $status, array( self::ACTIVE, self::SUSPENDED, self::BANNED ), true ) ) {
			return new \WP_Error( 'nca_invalid', 'Pick active, suspended or banned.', array( 'status' => 422, 'fields' => array( 'status' => 'Pick a valid status.' ) ) );
		}
		$current = self::find( $id );
		if ( ! $current ) {
			return new \WP_Error( 'nca_missing', 'Guest not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => $status, 'updated_at' => Db::now() ), array( 'id' => $id ) );
		if ( self::ACTIVE !== $status ) {
			$vt = Schema::t( 'guest_visits' );
			$wpdb->query( $wpdb->prepare( "UPDATE $vt SET status = 'cancelled', updated_at = %s WHERE guest_id = %d AND status IN ('approved','unapproved') AND sign_in_time IS NULL", Db::now(), $id ) ); // phpcs:ignore WordPress.DB
		}
		Logger::log( 'guest.status', 'guest', $id, 'Set guest ' . $current['first_name'] . ' ' . $current['last_name'] . ' to ' . $status, array( 'status' => $current['status'] ), array( 'status' => $status ) );
		return self::payload( self::find( $id ) );
	}

	public static function delete( int $id, \WP_User $actor ) {
		$current = self::find( $id );
		if ( ! $current ) {
			return new \WP_Error( 'nca_missing', 'Guest not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$vt = Schema::t( 'guest_visits' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $vt WHERE guest_id = %d", $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( self::table(), array( 'id' => $id ) );
		Logger::log( 'guest.deleted', 'guest', $id, 'Deleted guest ' . $current['first_name'] . ' ' . $current['last_name'], $current, null );
		return array( 'deleted' => true );
	}
}
