<?php
namespace NCA\Domain;

use NCA\Core\Roles;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Reads members, staff and reciprocal members in one place. */
final class People {
	public static function member( int $id ): ?array {
		$u = get_userdata( $id );
		return $u ? self::user_payload( $u ) : null;
	}

	public static function user_payload( \WP_User $u ): array {
		return array(
			'id'            => $u->ID,
			'first_name'    => (string) $u->first_name,
			'last_name'     => (string) $u->last_name,
			'name'          => trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name,
			'member_no'     => (string) get_user_meta( $u->ID, 'nca_member_no', true ),
			'email'         => $u->user_email,
			'phone'         => (string) get_user_meta( $u->ID, 'nca_phone', true ),
			'status'        => self::status( $u->ID ),
			'optout_sms'    => (bool) get_user_meta( $u->ID, 'nca_optout_sms', true ),
			'optout_email'  => (bool) get_user_meta( $u->ID, 'nca_optout_email', true ),
			'title'         => Roles::is_chairman( $u ) ? 'Chairman' : ( in_array( Roles::MEMBER, (array) $u->roles, true ) ? '' : ( (string) get_user_meta( $u->ID, 'nca_staff_title', true ) ?: Roles::label( $u ) ) ),
			'chairman'      => Roles::is_chairman( $u ),
			'role'          => in_array( 'administrator', (array) $u->roles, true ) ? 'administrator' : ( in_array( Roles::MEMBER, (array) $u->roles, true ) ? 'member' : 'staff' ),
			'staff_role'    => ! in_array( Roles::MEMBER, (array) $u->roles, true ) && ! in_array( 'administrator', (array) $u->roles, true ) ? Roles::primary_role( $u ) : '',
			'created'       => mysql2date( 'Y-m-d', $u->user_registered ),
			'avatar'        => \NCA\Core\Branding::avatar_url( $u->ID ),
			// Accounts made by the club get a random password nobody knows, until the person sets one.
			'has_password'  => (bool) get_user_meta( $u->ID, 'nca_pw_set', true ),
		);
	}

	public static function status( int $uid ): string {
		$s = (string) get_user_meta( $uid, 'nca_status', true );
		return 'suspended' === $s ? 'suspended' : 'active';
	}

	public static function is_active( int $uid ): bool {
		return 'active' === self::status( $uid );
	}

	public static function reciprocal( int $id ): ?array {
		global $wpdb;
		$t   = Schema::t( 'reciprocal_members' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( $row ) {
			return self::reciprocal_payload( $row );
		}
		// Players booked from the club directory also answer to this lookup.
		$m = Reciprocation::member( $id );
		if ( ! $m ) {
			return null;
		}
		$p = Reciprocation::member_payload( $m );
		return array(
			'id'             => (int) $p['id'],
			'name'           => (string) $p['name'],
			'home_club'      => (string) $p['club'],
			'home_member_no' => (string) $p['member_number'],
			'phone'          => (string) $p['phone'],
			'email'          => (string) $p['email'],
			'valid_from'     => null,
			'valid_to'       => null,
			'status'         => (string) $p['status'],
		);
	}

	public static function reciprocal_payload( array $r ): array {
		return array(
			'id'             => (int) $r['id'],
			'name'           => $r['name'],
			'home_club'      => $r['home_club'],
			'home_member_no' => (string) $r['home_member_no'],
			'phone'          => (string) $r['phone'],
			'email'          => (string) $r['email'],
			'valid_from'     => $r['valid_from'],
			'valid_to'       => $r['valid_to'],
			'status'         => $r['status'],
		);
	}

	/** "J. Kamau" style short label for SMS and tight spaces. */
	public static function short( string $name ): string {
		$parts = preg_split( '/\s+/', trim( $name ) );
		if ( count( $parts ) < 2 ) {
			return $name;
		}
		return mb_substr( $parts[0], 0, 1 ) . '. ' . end( $parts );
	}

	/** Display data for a booking player row. */
	public static function player( array $p ): array {
		if ( 'reciprocal' === $p['player_type'] ) {
			$r = self::reciprocal( (int) $p['reciprocal_id'] );
			return array(
				'type'      => 'reciprocal',
				'id'        => (int) $p['reciprocal_id'],
				'name'      => $r ? $r['name'] : 'Reciprocal member',
				'detail'    => $r ? $r['home_club'] : '',
				'member_no' => '',
			);
		}
		$u = get_userdata( (int) $p['member_user_id'] );
		return array(
			'type'      => 'member',
			'id'        => (int) $p['member_user_id'],
			'name'      => $u ? ( trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name ) : 'Former member',
			'detail'    => '',
			'member_no' => $u ? (string) get_user_meta( $u->ID, 'nca_member_no', true ) : '',
		);
	}
}
