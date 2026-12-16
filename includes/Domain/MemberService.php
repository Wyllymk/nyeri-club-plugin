<?php
namespace NCA\Domain;

use NCA\Audit\Logger;
use NCA\Auth\Passwordless;
use NCA\Core\Roles;
use NCA\Core\Security;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Members and staff are WordPress users. Details sit in user meta. */
final class MemberService {
	public static function find_by_identifier( string $id ): ?\WP_User {
		$id = trim( $id );
		if ( '' === $id || strlen( $id ) > 120 ) {
			return null;
		}
		if ( is_email( $id ) ) {
			$u = get_user_by( 'email', $id ) ?: get_user_by( 'login', $id );
			return $u ?: null;
		}
		$ids = get_users( array( 'meta_key' => 'nca_member_no', 'meta_value' => $id, 'fields' => 'ID', 'number' => 1 ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( $ids ) {
			return get_userdata( (int) $ids[0] );
		}
		// Staff and administrator accounts made in WordPress sign in with their username.
		$u = get_user_by( 'login', $id );
		return $u ?: null;
	}

	private static function clean( array $in, bool $require_member_no ) {
		$e   = array();
		$out = array(
			'first_name' => sanitize_text_field( $in['first_name'] ?? '' ),
			'last_name'  => sanitize_text_field( $in['last_name'] ?? '' ),
			'email'      => sanitize_email( $in['email'] ?? '' ),
			'phone'      => '',
			'member_no'  => preg_replace( '/[^A-Za-z0-9\-\/]/', '', (string) ( $in['member_no'] ?? '' ) ),
		);
		if ( '' === $out['first_name'] ) {
			$e['first_name'] = 'Enter a first name.';
		}
		if ( '' === $out['last_name'] ) {
			$e['last_name'] = 'Enter a last name.';
		}
		if ( ! is_email( $out['email'] ) ) {
			$e['email'] = 'Enter a valid email address.';
		}
		$phone = trim( (string) ( $in['phone'] ?? '' ) );
		if ( '' !== $phone ) {
			$norm = Security::phone( $phone );
			if ( '' === $norm ) {
				$e['phone'] = 'Use a Kenyan number like 0712 345 678.';
			}
			$out['phone'] = $norm;
		}
		if ( $require_member_no && ( '' === $out['member_no'] || strlen( $out['member_no'] ) > 20 ) ) {
			$e['member_no'] = 'Enter a member number up to 20 characters.';
		}
		return array( $out, $e );
	}

	/**
	 * Keep old imported values that fail today's checks when the user did not change them.
	 * This lets other details on a legacy record be edited and saved.
	 */
	private static function keep_legacy_values( array &$d, array &$e, array $in, array $before ): void {
		$fields = array( 'first_name', 'last_name', 'email', 'phone', 'member_no' );
		foreach ( $fields as $field ) {
			if ( ! isset( $e[ $field ] ) ) {
				continue;
			}
			$old = trim( (string) ( $before[ $field ] ?? '' ) );
			$new = isset( $in[ $field ] ) ? trim( (string) $in[ $field ] ) : $old;
			if ( 'email' === $field ) {
				$old = strtolower( $old );
				$new = strtolower( $new );
			} elseif ( 'member_no' === $field ) {
				$old = (string) preg_replace( '/[^A-Za-z0-9\-\/]/', '', $old );
				$new = (string) preg_replace( '/[^A-Za-z0-9\-\/]/', '', $new );
			}
			if ( $new === $old ) {
				unset( $e[ $field ] );
				$d[ $field ] = (string) ( $before[ $field ] ?? '' );
			}
		}
	}

	private static function member_no_taken( string $no, int $except = 0 ): bool {
		if ( '' === $no ) {
			return false;
		}
		$ids = get_users( array( 'meta_key' => 'nca_member_no', 'meta_value' => $no, 'fields' => 'ID', 'exclude' => $except ? array( $except ) : array() ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		return (bool) $ids;
	}

	public static function create_member( array $in, \WP_User $actor ) {
		list( $d, $e ) = self::clean( $in, true );
		if ( ! $e && email_exists( $d['email'] ) ) {
			$e['email'] = 'That email is already in use.';
		}
		if ( ! $e && self::member_no_taken( $d['member_no'] ) ) {
			$e['member_no'] = 'That member number is already in use.';
		}
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		$uid = wp_insert_user(
			array(
				'user_login'   => $d['email'],
				'user_email'   => $d['email'],
				'user_pass'    => wp_generate_password( 40, true, true ),
				'first_name'   => $d['first_name'],
				'last_name'    => $d['last_name'],
				'display_name' => trim( $d['first_name'] . ' ' . $d['last_name'] ),
				'role'         => Roles::MEMBER,
			)
		);
		if ( is_wp_error( $uid ) ) {
			return new \WP_Error( 'nca_user', $uid->get_error_message(), array( 'status' => 422 ) );
		}
		update_user_meta( $uid, 'nca_member_no', $d['member_no'] );
		update_user_meta( $uid, 'nca_phone', $d['phone'] );
		update_user_meta( $uid, 'nca_status', 'active' );
		$user = get_userdata( $uid );
		Logger::log( 'member.created', 'user', $uid, 'Created member ' . $d['first_name'] . ' ' . $d['last_name'], null, array( 'member_no' => $d['member_no'], 'email' => $d['email'] ) );
		if ( ! array_key_exists( 'send_invite', $in ) || filter_var( $in['send_invite'], FILTER_VALIDATE_BOOLEAN ) ) {
			Passwordless::send_invite( $user, 'member' );
		}
		return People::user_payload( $user );
	}

	/** Bulk add. Rows are checked one by one, so one bad row never blocks the rest. */
	public static function import( array $rows, bool $invite, \WP_User $actor ): array {
		$out = array();
		foreach ( array_slice( $rows, 0, 60 ) as $i => $row ) {
			$res = self::create_member( array_merge( (array) $row, array( 'send_invite' => $invite ) ), $actor );
			if ( is_wp_error( $res ) ) {
				$d     = (array) $res->get_error_data();
				$f     = (array) ( $d['fields'] ?? array() );
				$out[] = array( 'row' => $i, 'ok' => false, 'error' => $f ? (string) reset( $f ) : $res->get_error_message() );
			} else {
				$out[] = array( 'row' => $i, 'ok' => true, 'id' => $res['id'] );
			}
		}
		$ok = count( array_filter( $out, static fn( $r ) => $r['ok'] ) );
		Logger::log( 'member.imported', 'user', null, "Imported members from CSV: $ok added, " . ( count( $out ) - $ok ) . ' skipped' );
		return $out;
	}

	/** Administrator only. Upcoming bookings lose the member. Past ones keep a "Former member" name. */
	public static function delete_member( int $id, \WP_User $actor ) {
		$u = get_userdata( $id );
		if ( ! $u || ! Roles::is_member( $u ) ) {
			return new \WP_Error( 'nca_missing', 'Member not found.', array( 'status' => 404 ) );
		}
		$before = People::user_payload( $u );
		BookingService::drop_player( 'member', $id );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $id );
		Logger::log( 'member.deleted', 'user', $id, 'Deleted member ' . $before['name'] . ' (#' . $before['member_no'] . ')', $before, null );
		return array( 'ok' => true );
	}

	public static function update_member( int $id, array $in, \WP_User $actor ) {
		$u = get_userdata( $id );
		if ( ! $u || ! Roles::is_member( $u ) ) {
			return new \WP_Error( 'nca_missing', 'Member not found.', array( 'status' => 404 ) );
		}
		$before = People::user_payload( $u );
		$merged = array_merge( $before, array_intersect_key( $in, $before ) );
		list( $d, $e ) = self::clean( $merged, true );
		self::keep_legacy_values( $d, $e, $in, $before );
		if ( ! $e && strtolower( $d['email'] ) !== strtolower( $u->user_email ) && email_exists( $d['email'] ) ) {
			$e['email'] = 'That email is already in use.';
		}
		if ( ! $e && trim( (string) $d['member_no'] ) !== trim( (string) $before['member_no'] ) && self::member_no_taken( $d['member_no'], $id ) ) {
			$e['member_no'] = 'That member number is already in use.';
		}
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		wp_update_user(
			array(
				'ID'           => $id,
				'user_email'   => $d['email'],
				'first_name'   => $d['first_name'],
				'last_name'    => $d['last_name'],
				'display_name' => trim( $d['first_name'] . ' ' . $d['last_name'] ),
			)
		);
		update_user_meta( $id, 'nca_member_no', $d['member_no'] );
		update_user_meta( $id, 'nca_phone', $d['phone'] );
		if ( isset( $in['status'] ) && in_array( $in['status'], array( 'active', 'suspended' ), true ) ) {
			update_user_meta( $id, 'nca_status', $in['status'] );
			if ( 'suspended' === $in['status'] ) {
				\WP_Session_Tokens::get_instance( $id )->destroy_all();
			}
		}
		foreach ( array( 'optout_sms', 'optout_email' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				self::set_optout( $id, $k, (bool) $in[ $k ], $actor );
			}
		}
		if ( array_key_exists( 'chairman', $in ) && ! self::set_chairman( $id, filter_var( $in['chairman'], FILTER_VALIDATE_BOOLEAN ), $actor ) ) {
			return new \WP_Error( 'nca_forbidden', 'Only the administrator or the general manager can change the chairman.', array( 'status' => 403 ) );
		}
		$after = People::member( $id );
		Logger::log( 'member.updated', 'user', $id, 'Updated member ' . $after['name'], $before, $after );
		return $after;
	}

	/**
	 * A chairman stays a member. The administrator or the general manager gives him the senior rights.
	 * Returns false when the person asking may not change the chairman.
	 */
	public static function set_chairman( int $id, bool $on, \WP_User $actor ): bool {
		$u = get_userdata( $id );
		if ( ! $u ) {
			return true;
		}
		$was = Roles::is_chairman( $u );
		if ( $on === $was ) {
			return true;
		}
		if ( ! current_user_can( 'manage_options' ) && ! in_array( Roles::GENERAL_MANAGER, (array) $actor->roles, true ) ) {
			return false;
		}
		$chair = Roles::caps_for( Roles::CHAIRMAN );
		$base  = Roles::caps_for( Roles::MEMBER );
		foreach ( array_keys( $chair ) as $cap ) {
			if ( $on ) {
				$u->add_cap( $cap );
			} elseif ( ! isset( $base[ $cap ] ) ) {
				$u->remove_cap( $cap );
			}
		}
		if ( $on ) {
			update_user_meta( $id, 'nca_chairman', 1 );
		} else {
			delete_user_meta( $id, 'nca_chairman' );
		}
		Logger::log(
			$on ? 'member.chairman' : 'member.chairman_removed',
			'user',
			$id,
			( $on ? 'Made ' : 'No longer chairman: ' ) . $u->display_name,
			array( 'chairman' => $was ),
			array( 'chairman' => $on )
		);
		return true;
	}

	public static function set_optout( int $uid, string $key, bool $value, \WP_User $actor ): void {
		$meta = 'nca_' . $key;
		$old  = (bool) get_user_meta( $uid, $meta, true );
		if ( $old === $value ) {
			return;
		}
		update_user_meta( $uid, $meta, $value ? 1 : 0 );
		Logger::log( 'member.optout', 'user', $uid, ( $value ? 'Opted out of ' : 'Opted in to ' ) . ( 'optout_sms' === $key ? 'SMS' : 'email' ) . ( $actor->ID === $uid ? '' : ' (set by staff)' ), array( $key => $old ), array( $key => $value ) );
	}

	public static function list_members( array $a ): array {
		$page = max( 1, (int) ( $a['page'] ?? 1 ) );
		$per  = min( 50, max( 5, (int) ( $a['per_page'] ?? 20 ) ) );
		$q    = trim( (string) ( $a['q'] ?? '' ) );
		$by   = (string) ( $a['by'] ?? '' );
		$st   = (string) ( $a['status'] ?? '' );
		$role = (string) ( $a['role'] ?? Roles::MEMBER );

		$status_clause = null;
		if ( 'suspended' === $st ) {
			$status_clause = array( 'key' => 'nca_status', 'value' => 'suspended' );
		} elseif ( 'active' === $st ) {
			$status_clause = array(
				'relation' => 'OR',
				array( 'key' => 'nca_status', 'compare' => 'NOT EXISTS' ),
				array( 'key' => 'nca_status', 'value' => 'suspended', 'compare' => '!=' ),
			);
		}
		$base = array( 'role__in' => 'staff' === $role ? Roles::staff_roles() : array( Roles::MEMBER ), 'fields' => 'ID', 'orderby' => 'display_name', 'order' => 'ASC' );
		if ( $status_clause ) {
			$base['meta_query'] = array( $status_clause ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		if ( '' !== $q ) {
			$like    = '*' . $q . '*';
			$columns = array( 'user_login', 'user_email', 'display_name' );
			$meta    = array(
				array( 'key' => 'nca_member_no', 'value' => $q, 'compare' => 'LIKE' ),
				array( 'key' => 'first_name', 'value' => $q, 'compare' => 'LIKE' ),
				array( 'key' => 'last_name', 'value' => $q, 'compare' => 'LIKE' ),
				array( 'key' => 'nca_phone', 'value' => preg_replace( '/\D/', '', $q ) ?: '@@@', 'compare' => 'LIKE' ),
			);
			if ( 'name' === $by ) {
				$columns = array( 'display_name' );
				$meta    = array_slice( $meta, 0, 1 );
				$meta    = array( array( 'key' => 'first_name', 'value' => $q, 'compare' => 'LIKE' ), array( 'key' => 'last_name', 'value' => $q, 'compare' => 'LIKE' ), array( 'key' => 'nca_member_no', 'value' => $q, 'compare' => 'LIKE' ) );
			} elseif ( 'number' === $by ) {
				$columns = array( 'user_login' );
				$meta    = array( array( 'key' => 'nca_member_no', 'value' => $q, 'compare' => 'LIKE' ) );
			} elseif ( 'phone' === $by ) {
				$columns = array();
				$meta    = array( array( 'key' => 'nca_phone', 'value' => preg_replace( '/\D/', '', $q ) ?: '@@@', 'compare' => 'LIKE' ) );
			} elseif ( 'email' === $by ) {
				$columns = array( 'user_email' );
				$meta    = array();
			}
			// An empty column list means "email only" is handled, phone only has no column match.
			$a1 = $columns ? get_users( array_merge( $base, array( 'search' => $like, 'search_columns' => $columns, 'number' => 400 ) ) ) : array();
			$mq = $meta ? array( 'relation' => 'OR', ...$meta ) : array();
			$b2   = $base;
			if ( $mq ) {
				$b2['meta_query'] = $status_clause ? array( 'relation' => 'AND', $status_clause, $mq ) : array( $mq ); // phpcs:ignore WordPress.DB.SlowDBQuery
			}
			$a2   = $mq ? get_users( array_merge( $b2, array( 'number' => 400 ) ) ) : array();
			$ids  = array_values( array_unique( array_merge( $a1, $a2 ) ) );
			$total = count( $ids );
			$ids   = $ids ? array_slice( $ids, ( $page - 1 ) * $per, $per ) : array();
			$users = $ids ? get_users( array( 'include' => $ids, 'orderby' => 'include' ) ) : array();
		} else {
			$query = new \WP_User_Query( array_merge( $base, array( 'fields' => 'all', 'number' => $per, 'paged' => $page, 'count_total' => true ) ) );
			$users = $query->get_results();
			$total = (int) $query->get_total();
		}
		return array(
			'items' => array_map( array( People::class, 'user_payload' ), $users ),
			'total' => $total,
			'pages' => (int) max( 1, ceil( $total / $per ) ),
			'page'  => $page,
		);
	}

	/** Last bookings for the view modal. */
	public static function history( int $uid, int $limit = 15 ): array {
		global $wpdb;
		$b = Schema::t( 'bookings' );
		$p = Schema::t( 'booking_players' );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT DISTINCT b.id,b.booking_date,b.start_time,b.nine,b.status FROM $b b JOIN $p p ON p.booking_id=b.id WHERE p.member_user_id=%d ORDER BY b.booking_date DESC,b.start_time DESC LIMIT %d",
				$uid,
				$limit
			),
			ARRAY_A
		);
		return array_map(
			static fn( $r ) => array( 'id' => (int) $r['id'], 'date' => $r['booking_date'], 'time' => substr( $r['start_time'], 0, 5 ), 'nine' => $r['nine'], 'status' => $r['status'] ),
			$rows
		);
	}

	/* ------------------------------------------------------------------ staff */

	public static function create_staff( array $in, \WP_User $actor ) {
		list( $d, $e ) = self::clean( $in, false );
		$role  = sanitize_key( (string) ( $in['staff_role'] ?? $in['role'] ?? '' ) );
		$roles = Roles::assignable_staff_roles();
		if ( '' === $role ) {
			$role = Roles::GOLF_ADMIN;
		}
		if ( ! in_array( $role, $roles, true ) ) {
			$e['staff_role'] = 'Pick a staff role.';
		}
		if ( Roles::GENERAL_MANAGER === $role && ! current_user_can( 'manage_options' ) ) {
			$e['staff_role'] = 'Only the administrator can make a general manager.';
		}
		$labels = Roles::all();
		$title  = sanitize_text_field( $in['title'] ?? '' ) ?: ( $labels[ $role ] ?? '' );
		if ( '' === $title ) {
			$e['title'] = 'Pick or enter a title.';
		}
		if ( ! $e && email_exists( $d['email'] ) ) {
			$e['email'] = 'That email is already in use.';
		}
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		$uid = wp_insert_user(
			array(
				'user_login'   => $d['email'],
				'user_email'   => $d['email'],
				'user_pass'    => wp_generate_password( 40, true, true ),
				'first_name'   => $d['first_name'],
				'last_name'    => $d['last_name'],
				'display_name' => trim( $d['first_name'] . ' ' . $d['last_name'] ),
				'role'         => $role,
			)
		);
		if ( is_wp_error( $uid ) ) {
			return new \WP_Error( 'nca_user', $uid->get_error_message(), array( 'status' => 422 ) );
		}
		update_user_meta( $uid, 'nca_staff_title', mb_substr( $title, 0, 60 ) );
		update_user_meta( $uid, 'nca_phone', $d['phone'] );
		update_user_meta( $uid, 'nca_status', 'active' );
		if ( '' !== $d['member_no'] ) {
			update_user_meta( $uid, 'nca_member_no', $d['member_no'] );
		}
		$user = get_userdata( $uid );
		Logger::log( 'staff.created', 'user', $uid, 'Created staff ' . $user->display_name . ' (' . $title . ')', null, array( 'email' => $d['email'], 'title' => $title, 'role' => $role ) );
		if ( ! array_key_exists( 'send_invite', $in ) || filter_var( $in['send_invite'], FILTER_VALIDATE_BOOLEAN ) ) {
			Passwordless::send_invite( $user, 'staff' );
		}
		return People::user_payload( $user );
	}

	public static function update_staff( int $id, array $in, \WP_User $actor ) {
		$u = get_userdata( $id );
		if ( ! $u || ! Roles::is_staff_role( $u ) ) {
			return new \WP_Error( 'nca_missing', 'Staff member not found.', array( 'status' => 404 ) );
		}
		// A club manager must not demote or suspend a general manager.
		if ( ( in_array( 'administrator', (array) $u->roles, true ) || in_array( Roles::GENERAL_MANAGER, (array) $u->roles, true ) ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'nca_forbidden', 'Only an administrator can change this account.', array( 'status' => 403 ) );
		}
		$before = People::user_payload( $u );
		$merged = array_merge( $before, array_intersect_key( $in, $before ) );
		list( $d, $e ) = self::clean( $merged, false );
		self::keep_legacy_values( $d, $e, $in, $before );
		if ( ! $e && strtolower( $d['email'] ) !== strtolower( $u->user_email ) && email_exists( $d['email'] ) ) {
			$e['email'] = 'That email is already in use.';
		}
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		wp_update_user( array( 'ID' => $id, 'user_email' => $d['email'], 'first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'display_name' => trim( $d['first_name'] . ' ' . $d['last_name'] ) ) );
		update_user_meta( $id, 'nca_phone', $d['phone'] );
		if ( ! empty( $in['title'] ) ) {
			update_user_meta( $id, 'nca_staff_title', mb_substr( sanitize_text_field( $in['title'] ), 0, 60 ) );
		}
		$new_role = sanitize_key( (string) ( $in['staff_role'] ?? '' ) );
		if ( '' !== $new_role && $new_role !== Roles::primary_role( $u ) ) {
			$allowed = Roles::assignable_staff_roles();
			if ( ! in_array( $new_role, $allowed, true ) ) {
				return new \WP_Error( 'nca_invalid', 'That role cannot be given here.', array( 'status' => 422, 'fields' => array( 'staff_role' => 'Pick a staff role.' ) ) );
			}
			if ( Roles::GENERAL_MANAGER === $new_role && ! current_user_can( 'manage_options' ) ) {
				return new \WP_Error( 'nca_forbidden', 'Only the administrator can make a general manager.', array( 'status' => 403 ) );
			}
			$u->set_role( $new_role );
			update_user_meta( $id, 'nca_staff_title', Roles::all()[ $new_role ] ?? $new_role );
		}
		if ( isset( $in['status'] ) && in_array( $in['status'], array( 'active', 'suspended' ), true ) && $actor->ID !== $id ) {
			update_user_meta( $id, 'nca_status', $in['status'] );
			if ( 'suspended' === $in['status'] ) {
				\WP_Session_Tokens::get_instance( $id )->destroy_all();
			}
		}
		foreach ( array( 'optout_sms', 'optout_email' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				self::set_optout( $id, $k, (bool) $in[ $k ], $actor );
			}
		}
		$after = People::user_payload( get_userdata( $id ) );
		Logger::log( 'staff.updated', 'user', $id, 'Updated staff ' . $after['name'], $before, $after );
		return $after;
	}
}
