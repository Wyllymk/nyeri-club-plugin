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
	const KINDS = array( 'member', 'staff', 'guest', 'reciprocal', 'club', 'supplier', 'accommodation' );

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
			$row = Reciprocation::member( $id );
			if ( ! $row ) {
				return null;
			}
			$p = Reciprocation::member_payload( $row );
			return array(
				'id'      => $id,
				'kind'    => 'reciprocal',
				'name'    => $p['name'],
				'number'  => $p['member_number'],
				'phone'   => $p['phone'],
				'email'   => $p['email'],
				'status'  => $p['status'],
				'note'    => 'Reciprocal visitor' . ( $p['club'] ? ' from ' . $p['club'] : '' ),
				'created' => substr( (string) $row['created_at'], 0, 10 ),
			);
		}
		if ( 'club' === $type ) {
			$c = Reciprocation::club( $id );
			if ( ! $c ) {
				return null;
			}
			$p = Reciprocation::club_payload( $c );
			return array(
				'id'      => $id,
				'kind'    => 'club',
				'name'    => $p['name'],
				'number'  => '',
				'phone'   => $p['phone'],
				'email'   => $p['email'],
				'status'  => $p['status'],
				'note'    => 'Reciprocating club, ' . $p['members'] . ' member' . ( 1 === (int) $p['members'] ? '' : 's' ),
				'created' => '',
			);
		}
		if ( 'supplier' === $type ) {
			$row = Suppliers::find( $id );
			if ( ! $row ) {
				return null;
			}
			$p = Suppliers::payload( $row );
			return array(
				'id'      => $id,
				'kind'    => 'supplier',
				'name'    => $p['name'],
				'number'  => '',
				'phone'   => $p['phone'],
				'email'   => $p['email'],
				'status'  => $p['status'],
				'note'    => $p['company'] . ', ' . $p['visits'] . ' visit' . ( 1 === (int) $p['visits'] ? '' : 's' ),
				'created' => '',
			);
		}
		if ( 'accommodation' === $type ) {
			$row = Accommodation::guest( $id );
			if ( ! $row ) {
				return null;
			}
			$p = Accommodation::guest_payload( $row );
			return array(
				'id'      => $id,
				'kind'    => 'accommodation',
				'name'    => $p['name'],
				'number'  => $p['id_number'],
				'phone'   => $p['phone'],
				'email'   => $p['email'],
				'status'  => $p['status'],
				'note'    => 'Accommodation guest',
				'created' => '',
			);
		}
		return null;
	}

	/**
	 * Audit records that belong to this person: their own trail, plus the visits
	 * or stays booked in their name. Map of object_type => record ids.
	 *
	 * @return array<string,array<int,int>>
	 */
	private static function links( string $type, int $id ): array {
		global $wpdb;
		if ( 'guest' === $type ) {
			$t = Schema::t( 'guest_visits' );
			return array(
				'guest' => array( $id ),
				'visit' => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $t WHERE guest_id=%d", $id ) ) ?: array() ), // phpcs:ignore WordPress.DB
			);
		}
		if ( 'reciprocal' === $type ) {
			$t = Reciprocation::visits();
			return array(
				'club_member' => array( $id ),
				'club_visit'  => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $t WHERE member_id=%d", $id ) ) ?: array() ), // phpcs:ignore WordPress.DB
			);
		}
		if ( 'club' === $type ) {
			$m = Reciprocation::members();
			$v = Reciprocation::visits();
			$members = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $m WHERE club_id=%d", $id ) ) ?: array() ); // phpcs:ignore WordPress.DB
			$visits  = array();
			if ( $members ) {
				$in      = implode( ',', array_map( 'absint', $members ) );
				$visits  = array_map( 'intval', $wpdb->get_col( "SELECT id FROM $v WHERE member_id IN ($in)" ) ?: array() ); // phpcs:ignore WordPress.DB
			}
			return array( 'club' => array( $id ), 'club_member' => $members, 'club_visit' => $visits );
		}
		if ( 'supplier' === $type ) {
			$t = Schema::t( 'supplier_visits' );
			return array(
				'supplier'       => array( $id ),
				'supplier_visit' => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $t WHERE supplier_id=%d", $id ) ) ?: array() ), // phpcs:ignore WordPress.DB
			);
		}
		if ( 'accommodation' === $type ) {
			$t = Accommodation::stays();
			return array(
				'accom_guest' => array( $id ),
				'accom_stay'  => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $t WHERE guest_id=%d", $id ) ) ?: array() ), // phpcs:ignore WordPress.DB
			);
		}
		return array();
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
		// A guest, club, supplier or accommodation guest is not a WordPress user,
		// so their trail is only the entries written against their own records.
		// Matching by user id would pull in unrelated work done by a user who
		// happens to share the same numeric id.
		$t       = Schema::t( 'audit_log' );
		$is_user = in_array( $type, array( 'member', 'staff' ), true );
		if ( $is_user ) {
			$where  = "( user_id=%d OR ( object_type=%s AND object_id=%d ) )";
			$args   = array( $id, $type, $id );
			$args[] = $limit;
		} else {
			$clauses = array();
			$args    = array();
			foreach ( self::links( $type, $id ) as $object_type => $ids ) {
				$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
				if ( ! $ids ) {
					continue;
				}
				$clauses[] = "( object_type=%s AND object_id IN (" . implode( ',', $ids ) . ') )';
				$args[]    = $object_type;
			}
			if ( ! $clauses ) {
				$clauses[] = '( object_type=%s AND object_id=%d )';
				$args[]    = $type;
				$args[]    = $id;
			}
			$where  = '(' . implode( ' OR ', $clauses ) . ')';
			$args[] = $limit;
		}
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
					"SELECT v.visit_date,v.sign_in_time,v.sign_out_time,v.status,v.host_member_id FROM $v v WHERE v.guest_id=%d ORDER BY v.visit_date DESC, v.id DESC LIMIT 120",
					$id
				),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$items[] = array(
					'at'     => $r['visit_date'] . ' ' . ( $r['sign_in_time'] ? substr( (string) $r['sign_in_time'], 11, 8 ) : '12:00:00' ),
					'icon'   => 'door-open',
					'kind'   => 'visit',
					'title'  => 'Visit, ' . self::day( (string) $r['visit_date'] ),
					'detail' => trim( ucfirst( (string) $r['status'] ) . ( $r['host_member_id'] ? ', hosted by ' . self::user_name( (int) $r['host_member_id'] ) : '' ) . ', ' . self::clock_line( $r['sign_in_time'] ?? null, $r['sign_out_time'] ?? null ), ' ,' ),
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

		// 4. Reciprocal visits, either for one member or for a whole club.
		$rv = Reciprocation::visits();
		if ( 'reciprocal' === $type ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare( "SELECT visit_date,visit_reason,status,sign_in_time,sign_out_time FROM $rv WHERE member_id=%d ORDER BY visit_date DESC, id DESC LIMIT 120", $id ),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$items[] = array(
					'at'     => $r['visit_date'] . ' ' . ( $r['sign_in_time'] ? substr( (string) $r['sign_in_time'], 11, 8 ) : '12:00:00' ),
					'icon'   => 'door-open',
					'kind'   => 'visit',
					'title'  => 'Visit, ' . self::day( (string) $r['visit_date'] ),
					'detail' => self::visit_line( $r ),
				);
			}
		} elseif ( 'club' === $type ) {
			$m    = Reciprocation::members();
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare( "SELECT v.visit_date,v.status,v.sign_in_time,v.sign_out_time,m.first_name,m.last_name FROM $rv v JOIN $m m ON m.id=v.member_id WHERE m.club_id=%d ORDER BY v.visit_date DESC, v.id DESC LIMIT 120", $id ),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$items[] = array(
					'at'     => $r['visit_date'] . ' ' . ( $r['sign_in_time'] ? substr( (string) $r['sign_in_time'], 11, 8 ) : '12:00:00' ),
					'icon'   => 'door-open',
					'kind'   => 'visit',
					'title'  => trim( $r['first_name'] . ' ' . $r['last_name'] ) . ' visited',
					'detail' => self::day( (string) $r['visit_date'] ) . ', ' . self::visit_line( $r ),
				);
			}
		}

		// 5. Supplier visits.
		if ( 'supplier' === $type ) {
			$sv   = Schema::t( 'supplier_visits' );
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare( "SELECT visit_date,purpose,status,sign_in_time,sign_out_time FROM $sv WHERE supplier_id=%d ORDER BY visit_date DESC, id DESC LIMIT 120", $id ),
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$items[] = array(
					'at'     => $r['visit_date'] . ' ' . ( $r['sign_in_time'] ? substr( (string) $r['sign_in_time'], 11, 8 ) : '12:00:00' ),
					'icon'   => 'truck',
					'kind'   => 'visit',
					'title'  => 'Visit, ' . self::day( (string) $r['visit_date'] ),
					'detail' => trim( ucfirst( (string) $r['status'] ) . ( $r['purpose'] ? ', ' . $r['purpose'] : '' ) . ', ' . self::clock_line( $r['sign_in_time'], $r['sign_out_time'] ), ' ,' ),
				);
			}
		}

		// 6. Stays, with the room and the check in and check out times.
		if ( 'accommodation' === $type ) {
			$at   = Accommodation::stays();
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
				$wpdb->prepare( "SELECT check_in_date,check_out_date,room_number,status,sign_in_time,sign_out_time,reentry_count FROM $at WHERE guest_id=%d ORDER BY check_in_date DESC, id DESC LIMIT 120", $id ), // phpcs:ignore WordPress.DB
				ARRAY_A
			);
			foreach ( $rows ?: array() as $r ) {
				$span = 'Stay, ' . self::day( (string) $r['check_in_date'] ) . ( $r['check_out_date'] ? ' to ' . self::day( (string) $r['check_out_date'] ) : ' onwards' );
				$items[] = array(
					'at'     => $r['check_in_date'] . ' ' . ( $r['sign_in_time'] ? substr( (string) $r['sign_in_time'], 11, 8 ) : '12:00:00' ),
					'icon'   => 'bed',
					'kind'   => 'visit',
					'title'  => $span,
					'detail' => trim( ucfirst( (string) $r['status'] ) . ( $r['room_number'] ? ', room ' . $r['room_number'] : '' ) . ', ' . self::clock_line( $r['sign_in_time'], $r['sign_out_time'] ) . ( (int) $r['reentry_count'] ? ', ' . (int) $r['reentry_count'] . ( 1 === (int) $r['reentry_count'] ? ' trip out and back' : ' trips out and back' ) : '' ), ' ,' ),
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

	/** One line for a visit: the state, then when it started and ended. */
	private static function visit_line( array $r ): string {
		return trim( ucfirst( (string) $r['status'] ) . ', ' . self::clock_line( $r['sign_in_time'], $r['sign_out_time'] ), ' ,' );
	}

	/** "in 09:12, out 17:40", or "not signed in yet". */
	private static function clock_line( $in, $out ): string {
		$bits = array();
		if ( $in ) {
			$bits[] = 'in ' . substr( (string) $in, 11, 5 );
		}
		if ( $out ) {
			$bits[] = 'out ' . substr( (string) $out, 11, 5 );
		}
		return $bits ? implode( ', ', $bits ) : 'not signed in yet';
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
			'visit.approved'          => 'Visit approved',
			'visit.signin'            => 'Signed in',
			'visit.signout'           => 'Signed out',
			'visit.checked_in'        => 'Signed in',
			'visit.checked_out'       => 'Signed out',
			'visit.cancelled'         => 'Visit cancelled',
			'guest.suspended'         => 'Guest suspended',
			'club.created'            => 'Club added',
			'club.updated'            => 'Club details changed',
			'club.deleted'            => 'Club removed',
			'club_member.created'     => 'Member added',
			'club_member.updated'     => 'Member details changed',
			'club_member.deleted'     => 'Member removed',
			'club_visit.registered'   => 'Visit booked',
			'club_visit.signin'       => 'Signed in',
			'club_visit.signout'      => 'Signed out',
			'supplier.created'        => 'Supplier added',
			'supplier.updated'        => 'Supplier details changed',
			'supplier.deleted'        => 'Supplier removed',
			'supplier.visit'          => 'Visit booked',
			'supplier.signin'         => 'Signed in',
			'supplier.signout'        => 'Signed out',
			'accommodation.guest_created' => 'Guest added',
			'accommodation.guest_updated' => 'Guest details changed',
			'accommodation.guest_deleted' => 'Guest removed',
			'accommodation.stay_created'  => 'Stay booked',
			'accommodation.stay_updated'  => 'Stay changed',
			'accommodation.checkin'   => 'Checked in',
			'accommodation.checkout'  => 'Checked out',
			'accommodation.away'      => 'Went out for a while',
			'accommodation.back'      => 'Came back',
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
		if ( str_contains( $action, 'supplier' ) ) {
			return 'truck';
		}
		if ( str_contains( $action, 'accommodation' ) || str_contains( $action, 'stay' ) ) {
			return 'bed';
		}
		if ( str_contains( $action, 'club' ) ) {
			return 'handshake';
		}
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
