<?php
namespace NCA\Export;

use NCA\Core\Clock;
use NCA\Core\Roles;
use NCA\Database\Schema;
use NCA\Domain\Accommodation;
use NCA\Domain\Db;
use NCA\Domain\Guests;
use NCA\Domain\MemberService;
use NCA\Domain\Reciprocation;
use NCA\Domain\Suppliers;
use NCA\Domain\VisitorReports;

defined( 'ABSPATH' ) || exit;

/** Builds the club PDF files: members, staff, guests, tee times, the audit trail and reports. */
final class Exporter {
	const TYPES = array( 'members', 'staff', 'guests', 'suppliers', 'accommodation', 'reciprocal', 'audit', 'tee-times', 'visitors', 'profile' );

	/** True when this user may make a file of this kind. */
	public static function allowed( string $type, \WP_User $user, string $subject_type = '' ): bool {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return false;
		}
		if ( 'profile' === $type ) {
			if ( in_array( $subject_type, array( 'member', 'staff' ), true ) ) {
				return $user->has_cap( 'nca_manage_members' );
			}
			return in_array( $subject_type, array( 'guest', 'reciprocal' ), true ) && $user->has_cap( 'nca_view_visitors' );
		}
		if ( 'members' === $type || 'staff' === $type ) {
			return $user->has_cap( 'nca_manage_members' );
		}
		if ( 'audit' === $type ) {
			return $user->has_cap( 'nca_view_audit' ) || $user->has_cap( 'manage_options' );
		}
		if ( 'visitors' === $type ) {
			return $user->has_cap( 'nca_view_reports' );
		}
		if ( 'tee-times' === $type ) {
			return $user->has_cap( 'nca_view_sheet' );
		}
		return $user->has_cap( 'nca_export' ) || $user->has_cap( 'manage_options' );
	}

	/** @return array{filename:string,data:string} */
	public static function pdf( string $type, array $a ): array {
		$club = (string) \NCA\Core\Settings::get( 'display.club_name', 'Nyeri Club' );
		$from = Clock::valid_date( (string) ( $a['from'] ?? '' ) ) ? (string) $a['from'] : '';
		$to   = Clock::valid_date( (string) ( $a['to'] ?? '' ) ) ? (string) $a['to'] : '';
		$q    = trim( (string) ( $a['q'] ?? '' ) );

		$titles = array(
			'members'       => 'Members',
			'staff'         => 'Staff',
			'guests'        => 'Guest register',
			'suppliers'     => 'Suppliers',
			'accommodation' => 'Accommodation',
			'reciprocal'    => 'Reciprocal visitors',
			'audit'         => 'Audit trail',
			'tee-times'     => 'Tee times',
			'visitors'      => 'Visitor report',
			'profile'       => 'Person profile',
		);
		$subs = array();
		if ( $from && $to ) {
			$subs[] = 'Period: ' . self::day( $from ) . ' to ' . self::day( $to );
		}
		if ( $q ) {
			$subs[] = 'Search: "' . $q . '"';
		}
		$person = 'profile' === $type ? \NCA\Domain\Activity::subject( (string) ( $a['subject_type'] ?? '' ), (int) ( $a['subject_id'] ?? 0 ) ) : null;
		if ( $person ) {
			$role = 'guest' === $person['kind'] ? 'Guest' : ( 'reciprocal' === $person['kind'] ? 'Reciprocal visitor' : ( 'staff' === $person['kind'] ? 'Staff' : 'Member' ) );
			$titles['profile'] = $person['name'] . ' — ' . $role . ' activity report';
		}
		$pdf = new Pdf( $titles[ $type ] ?? 'Report', implode( ' · ', $subs ) );

		switch ( $type ) {
			case 'members':
				self::members( $pdf, $q );
				break;
			case 'staff':
				self::staff( $pdf, $q );
				break;
			case 'guests':
				self::guests( $pdf, $q );
				break;
			case 'suppliers':
				self::suppliers( $pdf, $q );
				break;
			case 'accommodation':
				self::stays( $pdf, $from, $to, $q );
				break;
			case 'reciprocal':
				self::reciprocal( $pdf, $q );
				break;
			case 'audit':
				self::audit( $pdf, $from, $to, $q );
				break;
			case 'tee-times':
				self::teeTimes( $pdf, $from, $to );
				break;
			case 'profile':
				self::profile( $pdf, $a );
				break;
			default:
				self::visitors( $pdf, $from, $to );
		}

		$parts = array( 'nyeri-club' );
		if ( $person ) {
			$parts[] = sanitize_title( $person['name'] ) ?: 'person';
			$parts[] = 'activity';
		} else {
			$parts[] = 'visitors' === $type ? 'visitor-report' : $type;
			if ( '' !== $q ) {
				$q_slug = sanitize_title( $q );
				if ( '' !== $q_slug ) {
					$parts[] = mb_substr( $q_slug, 0, 40 );
				}
			}
			if ( $from && $to ) {
				$parts[] = $from . '-to-' . $to;
			}
		}
		$parts[] = gmdate( 'Ymd-His' );
		$name    = implode( '-', array_filter( $parts ) ) . '.pdf';
		return array( 'filename' => $name, 'data' => $pdf->output() );
	}

	/* ------------------------------------------------------------ kinds */

	private static function members( Pdf $pdf, string $q ): void {
		$rows  = array();
		$page  = 1;
		$total = 0;
		do {
			$r    = MemberService::list_members( array( 'role' => 'members', 'q' => $q, 'page' => $page, 'per_page' => 100 ) );
			$total = $r['total'];
			foreach ( $r['items'] as $m ) {
				$rows[] = array(
					trim( $m['name'] ),
					$m['member_no'],
					$m['phone'],
					$m['chairman'] ? 'Chairman' : ucfirst( $m['status'] ),
					$m['email'],
				);
			}
			++$page;
		} while ( count( $rows ) < $total && $page <= 25 );

		$pdf->summary(
			array(
				'Members listed' => count( $rows ),
				'Chairmen'       => count( array_filter( $rows, static fn( $r ) => 'Chairman' === $r[3] ) ),
			)
		);
		$pdf->table(
			array(
				array( 'Name', 150 ),
				array( 'Member no', 80 ),
				array( 'Phone', 95 ),
				array( 'Status', 70 ),
				array( 'Email', 160 ),
			),
			$rows
		);
	}

	private static function staff( Pdf $pdf, string $q ): void {
		$rows = array();
		$page = 1;
		do {
			$r = MemberService::list_members( array( 'role' => 'staff', 'q' => $q, 'page' => $page, 'per_page' => 100 ) );
			foreach ( $r['items'] as $m ) {
				$rows[] = array( $m['name'], $m['title'] ?: 'Staff', $m['phone'], $m['email'], ucfirst( $m['status'] ) );
			}
			++$page;
		} while ( count( $rows ) < $r['total'] && $page <= 10 );

		$pdf->summary( array( 'Staff listed' => count( $rows ) ) );
		$pdf->table(
			array(
				array( 'Name', 140 ),
				array( 'Role', 110 ),
				array( 'Phone', 95 ),
				array( 'Email', 170 ),
				array( 'Status', 70 ),
			),
			$rows
		);
	}

	private static function guests( Pdf $pdf, string $q ): void {
		$rows = array();
		$page = 1;
		do {
			$r = Guests::list( array( 'q' => $q, 'page' => $page, 'per_page' => 100 ) );
			foreach ( $r['items'] as $g ) {
				$rows[] = array(
					$g['name'],
					$g['phone'],
					$g['id_number'] ?: '—',
					(string) $g['visits'],
					$g['last_visit'] ? self::day( $g['last_visit'] ) : 'Never',
					ucfirst( $g['status'] ),
				);
			}
			++$page;
		} while ( count( $rows ) < $r['total'] && $page <= 25 );

		$pdf->summary(
			array(
				'Guests listed' => count( $rows ),
				'Active'        => count( array_filter( $rows, static fn( $x ) => 'Active' === $x[5] ) ),
			)
		);
		$pdf->table(
			array(
				array( 'Guest', 140 ),
				array( 'Phone', 95 ),
				array( 'Identity no', 90 ),
				array( 'Visits', 45, 'right' ),
				array( 'Last visit', 85 ),
				array( 'Status', 100 ),
			),
			$rows
		);
	}

	private static function suppliers( Pdf $pdf, string $q ): void {
		$rows = array();
		$page = 1;
		do {
			$r = Suppliers::list( array( 'q' => $q, 'page' => $page, 'per_page' => 100 ) );
			foreach ( $r['items'] as $s ) {
				$rows[] = array( $s['company'], $s['name'], $s['phone'], $s['vehicle'] ?: '—', (string) $s['visits'], ucfirst( $s['status'] ) );
			}
			++$page;
		} while ( count( $rows ) < $r['total'] && $page <= 25 );

		$pdf->summary( array( 'Suppliers listed' => count( $rows ) ) );
		$pdf->table(
			array(
				array( 'Company', 145 ),
				array( 'Contact', 120 ),
				array( 'Phone', 95 ),
				array( 'Vehicle', 80 ),
				array( 'Visits', 45, 'right' ),
				array( 'Status', 70 ),
			),
			$rows
		);
	}

	private static function stays( Pdf $pdf, string $from, string $to, string $q ): void {
		$rows = array();
		$page = 1;
		do {
			$r = Accommodation::list_stays( array( 'q' => $q, 'from' => $from, 'to' => $to, 'page' => $page, 'per_page' => 100 ) );
			foreach ( $r['items'] as $s ) {
				$rows[] = array(
					$s['guest'],
					$s['room'] ?: '—',
					self::day( $s['check_in'] ),
					$s['check_out'] ? self::day( $s['check_out'] ) : 'Open',
					ucfirst( $s['status'] ),
				);
			}
			++$page;
		} while ( count( $rows ) < $r['total'] && $page <= 25 );

		$pdf->summary( array( 'Stays listed' => count( $rows ) ) );
		$pdf->table(
			array(
				array( 'Guest', 150 ),
				array( 'Room', 70 ),
				array( 'Check in', 100 ),
				array( 'Check out', 100 ),
				array( 'Status', 95 ),
			),
			$rows
		);
	}

	private static function reciprocal( Pdf $pdf, string $q ): void {
		$rows = array();
		$page = 1;
		$club = (string) \NCA\Core\Settings::get( 'display.club_name', 'Nyeri Club' );
		do {
			$r = Reciprocation::list_members( array( 'q' => $q, 'page' => $page, 'per_page' => 100 ) );
			foreach ( $r['items'] as $m ) {
				$rows[] = array(
					$m['name'],
					$m['club'] ?: '—',
					$m['member_number'] ?: '—',
					$m['phone'],
					$m['email'] ?: '—',
					ucfirst( $m['status'] ),
				);
			}
			++$page;
		} while ( count( $rows ) < $r['total'] && $page <= 25 );

		$pdf->summary( array( 'Visitors listed' => count( $rows ), 'Club' => $club ) );
		$pdf->table(
			array(
				array( 'Visitor', 130 ),
				array( 'Home club', 140 ),
				array( 'Home no', 70 ),
				array( 'Phone', 85 ),
				array( 'Email', 140 ),
				array( 'Status', 65 ),
			),
			$rows
		);
	}

	private static function audit( Pdf $pdf, string $from, string $to, string $q ): void {
		global $wpdb;
		$t = Schema::t( 'audit_log' );
		$w = array( '1=1' );
		$x = array();
		if ( $from ) {
			$w[] = 'created_at >= %s';
			$x[] = $from . ' 00:00:00';
		}
		if ( $to ) {
			$w[] = 'created_at <= %s';
			$x[] = $to . ' 23:59:59';
		}
		if ( $q ) {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$w[]  = '(summary LIKE %s OR action LIKE %s OR ip LIKE %s)';
			array_push( $x, $like, $like, $like );
		}
		$sql  = "SELECT * FROM $t WHERE " . implode( ' AND ', $w ) . ' ORDER BY id DESC LIMIT 2000';
		$rows = $x ? $wpdb->get_results( $wpdb->prepare( $sql, $x ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows ?: array() as $r ) {
			$u     = $r['user_id'] ? get_userdata( (int) $r['user_id'] ) : null;
			$out[] = array(
				substr( (string) $r['created_at'], 0, 16 ),
				$u ? ( trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name ) : 'System',
				(string) $r['action'],
				(string) $r['summary'],
				(string) $r['ip'],
			);
		}
		$pdf->summary(
			array(
				'Entries' => count( $out ),
				'Period'  => ( $from ? self::day( $from ) : 'All' ) . ' to ' . ( $to ? self::day( $to ) : 'now' ),
			)
		);
		$pdf->table(
			array(
				array( 'When', 95 ),
				array( 'Who', 110 ),
				array( 'Action', 100 ),
				array( 'What happened', 240 ),
				array( 'IP', 70 ),
			),
			$out
		);
	}

	private static function teeTimes( Pdf $pdf, string $from, string $to ): void {
		global $wpdb;
		$from = $from ?: Db::today();
		$to   = $to ?: gmdate( 'Y-m-d', strtotime( $from . ' +6 days' ) );
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$b = Schema::t( 'bookings' );
		$p = Schema::t( 'booking_players' );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT b.id, b.booking_date, b.start_time, b.nine, b.status, COUNT(p.id) AS players FROM $b b LEFT JOIN $p p ON p.booking_id = b.id WHERE b.booking_date BETWEEN %s AND %s AND b.status <> 'cancelled' GROUP BY b.id ORDER BY b.booking_date, b.start_time",
				$from,
				$to
			),
			ARRAY_A
		);
		$out     = array();
		$players = 0;
		foreach ( $rows ?: array() as $r ) {
			$players += (int) $r['players'];
			$out[]    = array(
				self::day( $r['booking_date'] ),
				substr( (string) $r['start_time'], 0, 5 ),
				'back' === $r['nine'] ? 'Back 9' : 'Front 9',
				(string) $r['players'],
				ucfirst( (string) $r['status'] ),
			);
		}
		$pdf->summary(
			array(
				'Period'  => self::day( $from ) . ' to ' . self::day( $to ),
				'Flights' => count( $out ),
				'Players' => $players,
			)
		);
		$pdf->table(
			array(
				array( 'Date', 110 ),
				array( 'Time', 60 ),
				array( 'Nine', 80 ),
				array( 'Players', 55, 'right' ),
				array( 'Status', 100 ),
			),
			$out
		);
	}

	private static function visitors( Pdf $pdf, string $from, string $to ): void {
		$d     = VisitorReports::summary( $from, $to );
		$golf  = self::golfStats( $d['from'], $d['to'] );
		$pdf->summary(
			array(
				'Period'             => self::day( $d['from'] ) . ' to ' . self::day( $d['to'] ),
				'Guest visits'       => $d['guests'],
				'Supplier visits'    => $d['suppliers'],
				'Reciprocal visits'  => $d['reciprocal'],
				'Accommodation'      => $d['stays'],
				'Inside now'         => $d['inside'],
				'Flights booked'     => $golf['flights'],
				'Players on the sheet' => $golf['players'],
			)
		);
		$pdf->heading( 'Every day' );
		$rows = array();
		foreach ( $d['daily'] as $day ) {
			$rows[] = array(
				self::day( $day['date'] ),
				(string) $day['guests'],
				(string) $day['suppliers'],
				(string) $day['reciprocal'],
				(string) $day['stays'],
				(string) ( $day['guests'] + $day['suppliers'] + $day['reciprocal'] + $day['stays'] ),
			);
		}
		$pdf->table(
			array(
				array( 'Day', 160 ),
				array( 'Guests', 65, 'right' ),
				array( 'Suppliers', 75, 'right' ),
				array( 'Reciprocal', 80, 'right' ),
				array( 'Staying', 65, 'right' ),
				array( 'Total', 60, 'right' ),
			),
			$rows
		);

		$pdf->heading( 'Most visits' );
		$top = array();
		foreach ( $d['top_guests'] as $g ) {
			$top[] = array( $g['name'], $g['phone'], (string) $g['visits'] );
		}
		$pdf->table(
			array(
				array( 'Guest', 230 ),
				array( 'Phone', 150 ),
				array( 'Visits', 60, 'right' ),
			),
			$top
		);

		$pdf->heading( 'Busiest hosts' );
		$hosts = array();
		foreach ( $d['top_hosts'] as $h ) {
			$hosts[] = array( $h['name'], (string) $h['guests'] );
		}
		$pdf->table(
			array(
				array( 'Member', 300 ),
				array( 'Guests', 60, 'right' ),
			),
			$hosts
		);
	}

	/** One person: who they are, then everything that touched them. */
	private static function profile( Pdf $pdf, array $a ): void {
		$type = (string) ( $a['subject_type'] ?? '' );
		$id   = (int) ( $a['subject_id'] ?? 0 );
		$who  = \NCA\Domain\Activity::subject( $type, $id );
		if ( ! $who ) {
			$pdf->heading( 'This record is gone' );
			return;
		}
		$summary = array(
			'Name'   => $who['name'],
			'Role'   => $who['note'],
			'Number' => $who['number'] ?: 'None',
			'Status' => ucfirst( (string) $who['status'] ),
			'Phone'  => $who['phone'] ?: 'None',
			'Email'  => $who['email'] ?: 'None',
			'Since'  => self::day( (string) $who['created'] ),
		);
		if ( 'reciprocal' === $type ) {
			$u                 = \NCA\Domain\Reciprocation::casual_usage( $id );
			$summary['Casual visits left'] = $u['month_remaining'] . ' of ' . $u['month_limit'] . ' this month · ' . $u['year_remaining'] . ' of ' . $u['year_limit'] . ' this year';
		}
		$pdf->summary( $summary );
		$feed = \NCA\Domain\Activity::feed( $type, $id, 300 );
		$pdf->heading( 'Activity (' . $feed['count'] . ')' );
		$rows = array();
		foreach ( $feed['items'] as $e ) {
			$rows[] = array(
				substr( (string) $e['at'], 0, 16 ),
				(string) $e['title'],
				(string) $e['detail'],
			);
		}
		$pdf->table(
			array(
				array( 'When', 95 ),
				array( 'What', 120 ),
				array( 'Detail', 260 ),
			),
			$rows
		);
	}

	/* ---------------------------------------------------------- helpers */

	/** Golf numbers for the same period as the visitor report. */
	public static function golfStats( string $from, string $to ): array {
		global $wpdb;
		$b = Schema::t( 'bookings' );
		$p = Schema::t( 'booking_players' );
		$flights = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $b WHERE booking_date BETWEEN %s AND %s AND status <> 'cancelled'", $from, $to ) ); // phpcs:ignore WordPress.DB
		$players = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $p p INNER JOIN $b b ON b.id = p.booking_id WHERE b.booking_date BETWEEN %s AND %s AND b.status <> 'cancelled'", $from, $to ) ); // phpcs:ignore WordPress.DB
		$recip   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $p p INNER JOIN $b b ON b.id = p.booking_id WHERE b.booking_date BETWEEN %s AND %s AND b.status <> 'cancelled' AND p.player_type = 'reciprocal'", $from, $to ) ); // phpcs:ignore WordPress.DB
		return array( 'flights' => $flights, 'players' => $players, 'reciprocal' => $recip );
	}

	private static function day( string $date ): string {
		$ts = strtotime( $date . ' 12:00:00' );
		return $ts ? gmdate( 'j M Y', $ts ) : $date;
	}
}
