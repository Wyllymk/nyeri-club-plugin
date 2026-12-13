<?php
namespace NCA\Domain;

use NCA\Core\Clock;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * One record of everything that touched a person: what they did, what was done
 * for them, and the visits or bookings that belong to them.
 */
final class Activity {
	const KINDS = array( 'member', 'staff', 'guest', 'reciprocal' );

	/** The person this feed is about, or null. */
	public static function subject( string $type, int $id ): ?array {
		global $wpdb;
		if ( 'member' === $type || 'staff' === $type ) {
			$u = get_userdata( $id );
			if ( ! $u ) {
				return null;
			}
			$p = People::user_payload( $u );
			return array(
				'id'      => $id,
				'kind'    => $type,
				'name'    => $p['name'],
				'number'  => $p['member_no'],
				'phone'   => $p['phone'],
				'email'   => $p['email'],
				'status'  => $p['status'],
				'note'    => $p['chairman'] ? 'Chairman of the club' : ( $p['title'] ?: 'Member' ),
				'created' => $p['created'],
			);
		}
		if ( 'guest' === $type ) {
			$t    = Schema::t( 'guests' );
			$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id=%d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( ! $row ) {
				return null;
			}
			$p = Guests::payload( $row );
			return array(
				'id'      => $id,
				'kind'    => 'guest',
				'name'    => $p['name'],
				'number'  => $p['id_number'],
				'phone'   => $p['phone'],
				'email'   => $p['email'],
				'status'  => $p['status'],
				'note'    => 'Guest, ' . $p['visits'] . ' visit' . ( 1 === (int) $p['visits'] ? '' : 's' ),
				'created' => $p['created'],
			);
		}
		if ( 'reciprocal' === $type ) {
			$t   = Schema::t( 'reciprocal_members' );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id=%d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( ! $row ) {
				return null;
			}
			return array(
				'id'      => $id,
				'kind'    => 'reciprocal',
				'name'    => trim( $row['first_name'] . ' ' . $row['last_name'] ),
				'number'  => (string) $row['member_number'],
				'phone'   => (string) $row['phone'],
				'email'   => (string) $row['email'],
				'status'  => (string) $row['status'],
				'note'    => 'Reciprocal visitor' . ( $row['home_club'] ? ' from ' . $row['home_club'] : '' ),
				'created' => substr( (string) $row['created_at'], 0, 10 ),
			);
		}
		return null;
	}

	/**
	 * The feed, newest first. Audit entries plus the domain records that matter
	 * for this kind of person.
	 *
	 * @return array{items:array<int,array<string,string>>,counts:array<string,int>}
	 */
	public static function feed( string $type, int $id, int $limit = 200 ): array {
		global $wpdb;
		$limit = max( 1, min( 500, $limit ) );
		$items = array();

		// 1. The audit trail: what they did, and what others did to their record.
		// A guest or reciprocal member is not a WordPress user, so their trail is
		// only the entries written against their own record. Matching by user id
		// would pull in unrelated work done by a user who happens to share the
		// same numeric id.
		$t       = Schema::t( 'audit_log' );
		$is_user = in_array( $type, array( 'member', 'staff' ), true );
		if ( $is_user ) {
			$where = "( user_id=%d OR ( object_type=%s AND object_id=%d ) )";
			$args  = array( $id, $type, $id );
		} else {
			$where = "( object_type=%s AND object_id=%d )";
			$args  = array( $type, $id );
		}
		$args[] = $limit;
		$sql = $wpdb->prepare(
			"SELECT id,user_id,action,object_type,object_id,summary,created_at FROM $t WHERE $where AND action NOT LIKE 'ui.%%' AND action NOT LIKE 'page.%%' AND action NOT LIKE 'booking.%%' ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB
			...$args
		);
		foreach ( $wpdb->get_results( $sql, ARRAY_A ) ?: array() as $r ) { // phpcs:ignore WordPress.DB
			$actor    = (int) $r['user_id'];
			$is_user  = in_array( $type, array( 'member', 'staff' ), true );
			// Guests and reciprocal members never act, so their trail always names
			// who did it. Members and staff keep the short form for their own acts.
			if ( ! $is_user || $actor !== $id ) {
				$who = $actor ? self::user_name( $actor ) . ' did this: ' : 'The system did this: ';
			} else {
				$who = '';
			}
			if ( $is_user ) {
				$detail = $who . (string) $r['summary'];
			} else {
				$detail = (string) $r['summary'] . ( $actor ? ' by ' . self::user_name( $actor ) : ' by the system' );
			}
			$items[] = array(
				'at'     => (string) $r['created_at'],
				'icon'   => self::icon( (string) $r['action'] ),
				'kind'   => self::action_kind( (string) $r['action'] ),
				'title'  => self::action_title( (string) $r['action'] ),
				'detail' => $detail,
			);
		}

		// 2. Bookings and flights this member played or was named in.
		if ( 'member' === $type || 'staff' === $type ) {
			$b = Schema::t( 'bookings' );
			$p = Schema::t( 'booking_players' );
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"SELECT DISTINCT b.booking_date,b.start_time,b.nine,b.status FROM $b b JOIN $p p ON p.booking_id=b.id WHERE p.member_user_id=%d ORDER BY b.booking_date DESC, b.start_time DESC LIMIT 120",
					$id
				),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$items[] = array(
					'at'     => $r['booking_date'] . ' ' . $r['start_time'],
					'icon'   => 'flag',
					'kind'   => 'booking',
					'title'  => 'Tee time, ' . self::day( (string) $r['booking_date'] ) . ' at ' . substr( (string) $r['start_time'], 0, 5 ),
					'detail' => 'booked' === $r['status'] ? 'Booked' : ucfirst( (string) $r['status'] ) . ( 'back' === $r['nine'] ? ', back 9' : '' ),
				);
			}
		}

		// 3. Visits: as a guest, or visits this member hosted.
		$v = Schema::t( 'guest_visits' );
		$g = Schema::t( 'guests' );
		if ( 'guest' === $type ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"SELECT v.visit_date,v.sign_in_time,v.status,v.host_member_id FROM $v v WHERE v.guest_id=%d ORDER BY v.visit_date DESC, v.id DESC LIMIT 120",
					$id
				),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$items[] = array(
					'at'     => $r['visit_date'] . ' ' . ( $r['sign_in_time'] ?: '12:00:00' ),
					'icon'   => 'door-open',
					'kind'   => 'visit',
					'title'  => 'Visit, ' . self::day( (string) $r['visit_date'] ),
					'detail' => ucfirst( (string) $r['status'] ) . ( $r['host_member_id'] ? ', hosted by ' . self::user_name( (int) $r['host_member_id'] ) : '' ),
				);
			}
		} elseif ( 'member' === $type || 'staff' === $type ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"SELECT v.visit_date,v.status,g.first_name,g.last_name FROM $v v JOIN $g g ON g.id=v.guest_id WHERE v.host_member_id=%d ORDER BY v.visit_date DESC, v.id DESC LIMIT 120",
					$id
				),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$items[] = array(
					'at'     => $r['visit_date'] . ' 12:00:00',
					'icon'   => 'users',
					'kind'   => 'guest',
					'title'  => 'Hosted ' . trim( $r['first_name'] . ' ' . $r['last_name'] ),
					'detail' => self::day( (string) $r['visit_date'] ) . ', ' . (string) $r['status'],
				);
			}
		}

		usort(
			$items,
			static function ( $a, $b ) {
				return strcmp( (string) $b['at'], (string) $a['at'] );
			}
		);
		$items = array_slice( $items, 0, $limit );

		return array( 'items' => $items, 'count' => count( $items ) );
	}

	private static function user_name( int $id ): string {
		$u = get_userdata( $id );
		if ( ! $u ) {
			return 'A former user';
		}
		$n = trim( $u->first_name . ' ' . $u->last_name );
		return '' !== $n ? $n : $u->display_name;
	}

	private static function action_kind( string $action ): string {
		if ( str_contains( $action, 'book' ) || str_contains( $action, 'flight' ) ) {
			return 'booking';
		}
		if ( str_contains( $action, 'visit' ) || str_contains( $action, 'guest' ) ) {
			return 'visit';
		}
		if ( str_contains( $action, 'login' ) || str_contains( $action, 'sign' ) ) {
			return 'signin';
		}
		return 'system';
	}

	private static function action_title( string $action ): string {
		$map = array(
			'member.created'          => 'Member added',
			'member.updated'          => 'Member details changed',
			'member.deleted'          => 'Member removed',
			'member.chairman'         => 'Made chairman',
			'member.chairman_removed' => 'No longer chairman',
			'profile.updated'         => 'Profile updated',
			'profile.phone'           => 'Phone number changed',
			'profile.password'        => 'Password changed',
			'profile.avatar'          => 'Picture changed',
			'guest.created'           => 'Guest added',
			'guest.updated'           => 'Guest details changed',
			'visit.registered'        => 'Visit registered',
			'visit.checked_in'        => 'Signed in',
			'visit.checked_out'       => 'Signed out',
			'visit.cancelled'         => 'Visit cancelled',
			'booking.created'         => 'Tee time booked',
			'booking.cancelled'       => 'Tee time cancelled',
			'booking.moved'           => 'Tee time moved',
			'auth.login'              => 'Signed in',
			'auth.logout'             => 'Signed out',
		);
		if ( isset( $map[ $action ] ) ) {
			return $map[ $action ];
		}
		return ucfirst( str_replace( array( '.', '_' ), ' ', $action ) );
	}

	private static function icon( string $action ): string {
		if ( str_contains( $action, 'book' ) || str_contains( $action, 'flight' ) ) {
			return 'flag';
		}
		if ( str_contains( $action, 'guest' ) || str_contains( $action, 'visit' ) ) {
			return 'users';
		}
		if ( str_contains( $action, 'login' ) || str_contains( $action, 'password' ) ) {
			return 'log-in';
		}
		if ( str_contains( $action, 'member' ) || str_contains( $action, 'profile' ) ) {
			return 'user-round';
		}
		return 'scroll-text';
	}

	private static function day( string $date ): string {
		$ts = strtotime( substr( $date, 0, 10 ) . ' 12:00:00' );
		return $ts ? gmdate( 'j M Y', $ts ) : $date;
	}
}
