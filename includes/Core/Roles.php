<?php
namespace NGB\Core;

defined( 'ABSPATH' ) || exit;

final class Roles {
	const MEMBER = 'club_member';
	const STAFF  = 'golf_admin';

	public static function member_caps(): array {
		return array( 'read' => true, 'ngb_book' => true );
	}

	public static function staff_caps(): array {
		return array(
			'read'                => true,
			'ngb_book'            => true,
			'ngb_book_for_others' => true,
			'ngb_manage_members'  => true,
			'ngb_manage_settings' => true,
			'ngb_manage_reserved' => true,
			'ngb_view_logs'       => true,
		);
	}

	public static function install(): void {
		remove_role( self::MEMBER );
		remove_role( self::STAFF );
		add_role( self::MEMBER, 'Club member', self::member_caps() );
		add_role( self::STAFF, 'Golf admin', self::staff_caps() );
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array_keys( self::staff_caps() ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}

	public static function init_hooks(): void {
		// Session length depends on role.
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'cookie_expiration' ), 10, 3 );
	}

	public static function cookie_expiration( $seconds, $user_id, $remember ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return $seconds;
		}
		$key   = self::is_staff( $user ) ? 'security.session_hours_staff' : 'security.session_hours_member';
		$hours = (int) Settings::get( $key, 24 );
		return max( 1, $hours ) * HOUR_IN_SECONDS;
	}

	public static function is_staff( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		return $user && $user->has_cap( 'ngb_book_for_others' );
	}

	public static function is_member( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		return $user && in_array( self::MEMBER, (array) $user->roles, true );
	}

	public static function label( \WP_User $user ): string {
		if ( in_array( 'administrator', (array) $user->roles, true ) ) {
			return 'Administrator';
		}
		if ( self::is_staff( $user ) ) {
			$t = (string) get_user_meta( $user->ID, 'ngb_staff_title', true );
			return '' !== $t ? $t : 'Golf admin';
		}
		return 'Member';
	}

	public static function home_for( \WP_User $user ): string {
		return self::is_staff( $user ) ? home_url( '/dashboard' ) : home_url( '/book' );
	}
}
