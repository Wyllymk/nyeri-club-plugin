<?php
namespace NCA\Domain;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Core\Settings;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Clubs we exchange visits with, their members, and the visits those members make. */
final class Reciprocation {
	public static function clubs(): string {
		return Schema::t( 'recip_clubs' );
	}

	public static function members(): string {
		return Schema::t( 'recip_members' );
	}

	public static function visits(): string {
		return Schema::t( 'recip_visits' );
	}

	public static function club( int $id ): ?array {
		global $wpdb;
		$t   = self::clubs();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function member( int $id ): ?array {
		global $wpdb;
		$t   = self::members();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function club_payload( array $c ): array {
		global $wpdb;
		$m = self::members();
		return array(
			'id'         => (int) $c['id'],
			'name'       => (string) $c['club_name'],
			'email'      => (string) $c['club_email'],
			'phone'      => (string) $c['club_phone'],
			'website'    => (string) $c['club_website'],
			'address'    => (string) $c['club_address'],
			'country'    => (string) $c['country'],
			'active'     => (bool) $c['is_reciprocating'],
			'status'     => (string) $c['status'],
			'notes'      => (string) $c['notes'],
			'members'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $m WHERE club_id = %d", (int) $c['id'] ) ), // phpcs:ignore WordPress.DB
		);
	}

	public static function member_payload( array $m ): array {
		$c = self::club( (int) $m['club_id'] );
		return array(
			'id'            => (int) $m['id'],
			'club_id'       => (int) $m['club_id'],
			'club'          => $c ? (string) $c['club_name'] : '',
			'name'          => trim( $m['first_name'] . ' ' . $m['last_name'] ),
			'first_name'    => (string) $m['first_name'],
			'last_name'     => (string) $m['last_name'],
			'email'         => (string) $m['email'],
			'phone'         => (string) $m['phone'],
			'id_number'     => (string) $m['id_number'],
			'member_number' => (string) $m['member_number'],
			'status'        => (string) $m['status'],
		);
	}

	public static function visit_payload( array $v ): array {
		$m = self::member( (int) $v['member_id'] );
		$c = $m ? self::club( (int) $m['club_id'] ) : null;
		return array(
			'id'          => (int) $v['id'],
			'member_id'   => (int) $v['member_id'],
			'name'        => $m ? trim( $m['first_name'] . ' ' . $m['last_name'] ) : 'Former member',
			'club'        => $c ? (string) $c['club_name'] : '',
			'phone'       => $m ? (string) $m['phone'] : '',
			'id_number'   => $m ? (string) $m['id_number'] : '',
			'date'        => (string) $v['visit_date'],
			'reason'      => self::normalize_reason( (string) $v['visit_reason'] ),
			'status'      => (string) $v['status'],
			'in'          => $v['sign_in_time'] ? str_replace( ' ', 'T', $v['sign_in_time'] ) : null,
			'out'         => $v['sign_out_time'] ? str_replace( ' ', 'T', $v['sign_out_time'] ) : null,
			'notes'       => (string) $v['notes'],
		);
	}

	/** The only two visit reasons are casual and tournament. Map old VMS labels too. */
	public static function normalize_reason( string $reason ): string {
		$r = strtolower( trim( str_replace( array( '_', '-' ), ' ', $reason ) ) );
		if ( in_array( $r, array( 'casual', 'casual visit' ), true ) ) {
			return 'casual';
		}
		if ( in_array( $r, array( 'tournament', 'golf tournament', 'golf' ), true ) ) {
			return 'tournament';
		}
		return '';
	}

	public static function reason_label( string $reason ): string {
		$r = self::normalize_reason( $reason );
		return 'casual' === $r ? 'Casual visit' : ( 'tournament' === $r ? 'Tournament' : 'Not stated' );
	}

	/** Signed-in casual visits this month and this year. Tournament visits do not count. */
	public static function casual_usage( int $member_id, ?string $date = null ): array {
		global $wpdb;
		$date        = $date ?: Db::today();
		$month_start = gmdate( 'Y-m-01', strtotime( $date ) );
		$month_end   = gmdate( 'Y-m-t', strtotime( $date ) );
		$year        = (int) substr( $date, 0, 4 );
		$year_start  = $year . '-01-01';
		$year_end    = $year . '-12-31';
		$t           = self::visits();
		$row         = $wpdb->get_row( $wpdb->prepare(
			"SELECT SUM(CASE WHEN visit_date BETWEEN %s AND %s THEN 1 ELSE 0 END) AS month_count, COUNT(*) AS year_count FROM $t WHERE member_id = %d AND visit_date BETWEEN %s AND %s AND visit_reason IN ('casual','casual_visit','casual visit') AND sign_in_time IS NOT NULL AND status <> 'cancelled'", // phpcs:ignore WordPress.DB
			$month_start,
			$month_end,
			$member_id,
			$year_start,
			$year_end
		), ARRAY_A );
		$month_limit = max( 1, (int) Settings::get( 'visitors.max_recip_casual_visits_month', 4 ) );
		$year_limit  = max( 1, (int) Settings::get( 'visitors.max_recip_casual_visits_year', 24 ) );
		$month_count = (int) ( $row['month_count'] ?? 0 );
		$year_count  = (int) ( $row['year_count'] ?? 0 );
		return array(
			'month_count'     => $month_count,
			'month_limit'     => $month_limit,
			'month_remaining' => max( 0, $month_limit - $month_count ),
			'year_count'      => $year_count,
			'year_limit'      => $year_limit,
			'year_remaining'  => max( 0, $year_limit - $year_count ),
		);
	}

	public static function list_clubs( array $a ): array {
		global $wpdb;
		$t = self::clubs();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['q'] ) ) {
			$like  = Db::like( $a['q'] );
			$pargs = array();
			$phone = Db::phone_where( 'club_phone', (string) $a['q'], $pargs );
			$w[]   = "(club_name LIKE %s OR country LIKE %s OR club_email LIKE %s OR club_address LIKE %s OR $phone)";
			array_push( $x, $like, $like, $like, $like );
			$x = array_merge( $x, $pargs );
		}
		if ( '' !== (string) ( $a['status'] ?? '' ) ) {
			$w[] = 'status = %s';
			$x[] = $a['status'];
		}
		$page          = Db::page( $t, implode( ' AND ', $w ), $x, 'club_name ASC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( array( __CLASS__, 'club_payload' ), $page['items'] );
		return $page;
	}

	/** @return array|\\WP_Error */
	public static function save_club( int $id, array $d, \WP_User $actor ) {
		$name = trim( (string) ( $d['name'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'nca_invalid', 'Enter the club name.', array( 'status' => 422, 'fields' => array( 'name' => 'Enter the club name.' ) ) );
		}
		$email = strtolower( trim( (string) ( $d['email'] ?? '' ) ) );
		if ( ! Db::email_ok( $email ) ) {
			return new \WP_Error( 'nca_invalid', 'Enter a valid email address.', array( 'status' => 422, 'fields' => array( 'email' => 'Enter a valid email address.' ) ) );
		}
		global $wpdb;
		$dup = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::clubs() . ' WHERE club_name = %s AND id <> %d', $name, $id ) ); // phpcs:ignore WordPress.DB
		if ( $dup ) {
			return new \WP_Error( 'nca_invalid', 'Another club already has this name.', array( 'status' => 422, 'fields' => array( 'name' => 'Another club already has this name.' ) ) );
		}
		$row = array(
			'club_name'        => mb_substr( $name, 0, 191 ),
			'club_email'       => mb_substr( $email, 0, 191 ) ?: null,
			'club_phone'       => Db::phone( (string) ( $d['phone'] ?? '' ) ) ?: null,
			'club_website'     => mb_substr( esc_url_raw( (string) ( $d['website'] ?? '' ) ), 0, 255 ) ?: null,
			'club_address'     => mb_substr( sanitize_textarea_field( (string) ( $d['address'] ?? '' ) ), 0, 1000 ) ?: null,
			'country'          => mb_substr( sanitize_text_field( (string) ( $d['country'] ?? '' ) ), 0, 100 ) ?: null,
			'is_reciprocating' => empty( $d['active'] ) ? 0 : 1,
			'status'           => in_array( $d['status'] ?? '', array( 'active', 'suspended', 'banned' ), true ) ? $d['status'] : 'active',
			'notes'            => mb_substr( sanitize_textarea_field( (string) ( $d['notes'] ?? '' ) ), 0, 2000 ) ?: null,
			'updated_at'       => Db::now(),
		);
		if ( $id ) {
			$before = self::club( $id );
			if ( ! $before ) {
				return new \WP_Error( 'nca_missing', 'Club not found.', array( 'status' => 404 ) );
			}
			$wpdb->update( self::clubs(), $row, array( 'id' => $id ) );
			Logger::log( 'club.updated', 'club', $id, 'Changed club ' . $row['club_name'], $before, $row );
		} else {
			$row['created_at'] = Db::now();
			$wpdb->insert( self::clubs(), $row );
			$id = (int) $wpdb->insert_id;
			Logger::log( 'club.created', 'club', $id, 'Added club ' . $row['club_name'], null, $row );
		}
		return self::club_payload( self::club( $id ) );
	}

	public static function delete_club( int $id, \WP_User $actor ) {
		$row = self::club( $id );
		if ( ! $row ) {
			return new \WP_Error( 'nca_missing', 'Club not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::members() . ' WHERE club_id = %d', $id ) ); // phpcs:ignore WordPress.DB
		if ( $ids ) {
			$in = implode( ',', array_map( 'absint', $ids ) );
			$wpdb->query( "DELETE FROM " . self::visits() . " WHERE member_id IN ($in)" ); // phpcs:ignore WordPress.DB
			$wpdb->query( "DELETE FROM " . self::members() . " WHERE club_id = $id" ); // phpcs:ignore WordPress.DB
		}
		$wpdb->delete( self::clubs(), array( 'id' => $id ) );
		Logger::log( 'club.deleted', 'club', $id, 'Deleted club ' . $row['club_name'], $row, null );
		return array( 'deleted' => true );
	}

	public static function list_members( array $a ): array {
		global $wpdb;
		$t = self::members();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['club_id'] ) ) {
			$w[] = 'club_id = %d';
			$x[] = (int) $a['club_id'];
		}
		if ( ! empty( $a['q'] ) ) {
			$like  = Db::like( $a['q'] );
			$pargs = array();
			$phone = Db::phone_where( 'phone', (string) $a['q'], $pargs );
			$w[]   = "(first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s OR member_number LIKE %s OR id_number LIKE %s OR email LIKE %s OR $phone)";
			array_push( $x, $like, $like, $like, $like, $like, $like );
			$x = array_merge( $x, $pargs );
		}
		$page          = Db::page( $t, implode( ' AND ', $w ), $x, 'last_name ASC, first_name ASC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( array( __CLASS__, 'member_payload' ), $page['items'] );
		return $page;
	}

	/** @return array|\\WP_Error */
	public static function save_member( int $id, array $d, \WP_User $actor ) {
		$before = null;
		if ( $id ) {
			$before = self::member( $id );
			if ( ! $before ) {
				return new \WP_Error( 'nca_missing', 'Member not found.', array( 'status' => 404 ) );
			}
		}
		$e = array();
		$club_id = (int) ( $d['club_id'] ?? 0 );
		if ( ! self::club( $club_id ) ) {
			$e['club_id'] = 'Pick the club.';
		}
		$first = trim( (string) ( $d['first_name'] ?? '' ) );
		$last  = trim( (string) ( $d['last_name'] ?? '' ) );
		$idno  = strtoupper( trim( (string) ( $d['id_number'] ?? '' ) ) );
		$first_changed = ! $before || $first !== trim( (string) $before['first_name'] );
		$last_changed  = ! $before || $last !== trim( (string) $before['last_name'] );
		$old_idno      = $before ? strtoupper( trim( (string) $before['id_number'] ) ) : '';
		$id_changed    = ! $before || $idno !== $old_idno;
		if ( '' === $first && $first_changed ) {
			$e['first_name'] = 'Enter the first name.';
		}
		if ( '' === $last && $last_changed ) {
			$e['last_name'] = 'Enter the last name.';
		}
		if ( '' === $idno && $id_changed ) {
			$e['id_number'] = 'Enter the identity number.';
		}
		$phone_in      = trim( (string) ( $d['phone'] ?? '' ) );
		$old_phone     = $before ? trim( (string) $before['phone'] ) : '';
		$phone_changed = ! $before || $phone_in !== $old_phone;
		$phone         = $phone_changed ? Db::phone( $phone_in ) : $old_phone;
		if ( $phone_changed && '' !== $phone && ! Db::phone_ok( $phone ) ) {
			$e['phone'] = 'Enter a Kenyan mobile number, or leave it empty.';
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
		$clauses = array();
		$args    = array( $id );
		if ( $id_changed && '' !== $idno ) {
			$clauses[] = 'id_number = %s';
			$args[]    = $idno;
		}
		if ( $phone_changed && '' !== $phone ) {
			$clauses[] = 'phone = %s';
			$args[]    = $phone;
		}
		if ( $clauses ) {
			$sql = 'SELECT * FROM ' . self::members() . ' WHERE id <> %d AND (' . implode( ' OR ', $clauses ) . ') LIMIT 1';
			$dup = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( $dup ) {
				return new \WP_Error( 'nca_duplicate_phone', 'This member is already on record.', array( 'status' => 409, 'member' => self::member_payload( $dup ) ) );
			}
		}
		$row = array(
			'club_id'       => $club_id,
			'first_name'    => mb_substr( $first, 0, 100 ),
			'last_name'     => mb_substr( $last, 0, 100 ),
			'email'         => mb_substr( $email, 0, 191 ) ?: null,
			'phone'         => $phone ?: null,
			'id_number'     => mb_substr( $idno, 0, 50 ),
			'member_number' => mb_substr( sanitize_text_field( (string) ( $d['member_number'] ?? '' ) ), 0, 50 ) ?: null,
			'status'        => in_array( $d['status'] ?? '', array( 'active', 'suspended', 'banned' ), true ) ? $d['status'] : 'active',
			'updated_at'    => Db::now(),
		);
		if ( $id ) {
			$wpdb->update( self::members(), $row, array( 'id' => $id ) );
			Logger::log( 'club_member.updated', 'club_member', $id, 'Changed ' . $row['first_name'] . ' ' . $row['last_name'], $before, $row );
		} else {
			$row['created_at'] = Db::now();
			$wpdb->insert( self::members(), $row );
			$id = (int) $wpdb->insert_id;
			Logger::log( 'club_member.created', 'club_member', $id, 'Added ' . $row['first_name'] . ' ' . $row['last_name'] );
		}
		return self::member_payload( self::member( $id ) );
	}

	public static function delete_member( int $id, \WP_User $actor ) {
		$row = self::member( $id );
		if ( ! $row ) {
			return new \WP_Error( 'nca_missing', 'Member not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::visits() . ' WHERE member_id = %d', $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( self::members(), array( 'id' => $id ) );
		Logger::log( 'club_member.deleted', 'club_member', $id, 'Deleted ' . $row['first_name'] . ' ' . $row['last_name'], $row, null );
		return array( 'deleted' => true );
	}

	/** The visits for one member, newest first. */
	public static function member_visits( int $id, int $limit = 50 ): array {
		global $wpdb;
		$t    = self::visits();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE member_id=%d ORDER BY visit_date DESC, id DESC LIMIT %d", $id, max( 1, min( 200, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( array( __CLASS__, 'visit_payload' ), $rows ?: array() );
	}

	public static function list_visits( array $a ): array {
		global $wpdb;
		$t = self::visits();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['date'] ) && Clock::valid_date( $a['date'] ) ) {
			$w[] = 'visit_date = %s';
			$x[] = $a['date'];
		}
		if ( ! empty( $a['status'] ) ) {
			$w[] = 'status = %s';
			$x[] = $a['status'];
		}
		if ( ! empty( $a['q'] ) ) {
			$like = Db::like( $a['q'] );
			$w[]  = 'member_id IN (SELECT id FROM ' . self::members() . " WHERE first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s OR id_number LIKE %s OR phone LIKE %s)";
			array_push( $x, $like, $like, $like, $like, $like );
		}
		$page          = Db::page( $t, implode( ' AND ', $w ), $x, 'visit_date DESC, id DESC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( array( __CLASS__, 'visit_payload' ), $page['items'] );
		return $page;
	}

	/** @return array|\\WP_Error */
	public static function register_visit( int $member_id, array $d, \WP_User $actor ) {
		$m = self::member( $member_id );
		if ( ! $m ) {
			return new \WP_Error( 'nca_missing', 'Member not found.', array( 'status' => 404 ) );
		}
		if ( 'active' !== $m['status'] ) {
			return new \WP_Error( 'nca_blocked', 'This member is ' . $m['status'] . '.', array( 'status' => 409 ) );
		}
		$date = (string) ( $d['visit_date'] ?? Db::today() );
		if ( ! Clock::valid_date( $date ) ) {
			return new \WP_Error( 'nca_invalid', 'Pick a valid date.', array( 'status' => 422, 'fields' => array( 'visit_date' => 'Pick a valid date.' ) ) );
		}
		global $wpdb;
		$t        = self::visits();
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE member_id = %d AND visit_date = %s AND status <> 'cancelled'", $member_id, $date ) ); // phpcs:ignore WordPress.DB
		if ( $existing ) {
			return new \WP_Error( 'nca_exists', 'This member already has a visit on ' . $date . '.', array( 'status' => 409, 'visit_id' => $existing ) );
		}
		$raw_reason = trim( (string) ( $d['reason'] ?? '' ) );
		$reason     = '' === $raw_reason ? 'casual' : self::normalize_reason( $raw_reason );
		if ( '' === $reason ) {
			return new \WP_Error( 'nca_invalid', 'Choose casual visit or tournament.', array( 'status' => 422, 'fields' => array( 'reason' => 'Choose casual visit or tournament.' ) ) );
		}
		$row = array(
			'member_id'    => $member_id,
			'visit_date'   => $date,
			'visit_reason' => $reason,
			'status'       => 'approved',
			'notes'        => mb_substr( sanitize_textarea_field( (string) ( $d['notes'] ?? '' ) ), 0, 2000 ) ?: null,
			'created_at'   => Db::now(),
			'updated_at'   => Db::now(),
		);
		$wpdb->insert( $t, $row );
		$id = (int) $wpdb->insert_id;
		Logger::log( 'club_visit.registered', 'club_visit', $id, 'Booked ' . $m['first_name'] . ' ' . $m['last_name'] . ' for ' . $date );
		return self::visit_payload( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB
	}

	public static function punch( int $visit_id, bool $in, \WP_User $actor, string $id_number = '' ) {
		global $wpdb;
		$t   = self::visits();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $visit_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return new \WP_Error( 'nca_missing', 'Visit not found.', array( 'status' => 404 ) );
		}
		if ( $in ) {
			$m = self::member( (int) $row['member_id'] );
			if ( ! $m ) {
				return new \WP_Error( 'nca_missing', 'Member not found.', array( 'status' => 404 ) );
			}
			if ( 'active' !== $m['status'] ) {
				return new \WP_Error( 'nca_blocked', 'This member is ' . $m['status'] . '.', array( 'status' => 409 ) );
			}
			if ( $row['sign_in_time'] ) {
				return new \WP_Error( 'nca_signed', 'This member is already inside.', array( 'status' => 409 ) );
			}
			if ( (string) $row['visit_date'] !== Db::today() ) {
				return new \WP_Error( 'nca_date', 'This visit is for ' . $row['visit_date'] . ', not today.', array( 'status' => 409 ) );
			}
			if ( 'approved' !== $row['status'] ) {
				return new \WP_Error( 'nca_state', 'This visit cannot be signed in.', array( 'status' => 409 ) );
			}
			$given  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $id_number ) );
			$stored = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $m['id_number'] ) );
			if ( in_array( $stored, array( '', 'NA', 'NONE' ), true ) ) {
				$stored = '';
			}
			if ( '' === $given ) {
				return new \WP_Error( 'nca_id', 'Enter the identity number to sign this member in.', array( 'status' => 422, 'fields' => array( 'id_number' => 'Enter the identity number.' ) ) );
			}
			if ( '' !== $stored && $given !== $stored ) {
				return new \WP_Error( 'nca_id', 'The identity number does not match.', array( 'status' => 403, 'fields' => array( 'id_number' => 'Check the identity number.' ) ) );
			}
			if ( '' === $stored ) {
				$wpdb->update( self::members(), array( 'id_number' => $given, 'updated_at' => Db::now() ), array( 'id' => (int) $m['id'] ) );
			}
			if ( 'casual' === self::normalize_reason( (string) $row['visit_reason'] ) ) {
				$usage = self::casual_usage( (int) $row['member_id'], (string) $row['visit_date'] );
				if ( $usage['month_count'] >= $usage['month_limit'] || $usage['year_count'] >= $usage['year_limit'] ) {
					return new \WP_Error(
						'nca_limit',
						sprintf( 'Casual visit limit reached: %1$d of %2$d this month and %3$d of %4$d this year. Tournament visits do not count.', $usage['month_count'], $usage['month_limit'], $usage['year_count'], $usage['year_limit'] ),
						array( 'status' => 409, 'casual_usage' => $usage )
					);
				}
			}
		} elseif ( ! $row['sign_in_time'] ) {
			return new \WP_Error( 'nca_state', 'This member is not inside.', array( 'status' => 409 ) );
		}
		$data = $in
			? array( 'sign_in_time' => Db::now(), 'signed_in_by' => $actor->ID, 'updated_at' => Db::now() )
			: array( 'sign_out_time' => Db::now(), 'signed_out_by' => $actor->ID, 'status' => 'completed', 'updated_at' => Db::now() );
		$wpdb->update( $t, $data, array( 'id' => $visit_id ) );
		Logger::log( $in ? 'club_visit.signin' : 'club_visit.signout', 'club_visit', $visit_id, $in ? 'Reciprocal member signed in' : 'Reciprocal member signed out' );
		return self::visit_payload( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $visit_id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB
	}
}
