<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The seven roles of the club app and what each one may do.
 * Capability names are the contract: every route, page and menu item checks one.
 */
final class Roles {
	/** Bump to give existing roles a new capability. */
	const CAPS_VERSION = '4';

	const MEMBER          = 'member';
	const RECEPTION       = 'reception';
	const GATE            = 'gate';
	const GOLF_ADMIN      = 'golf_admin';
	const CLUB_ADMIN      = 'club_admin';
	const CHAIRMAN        = 'chairman';
	const GENERAL_MANAGER = 'general_manager';
	const ADMIN           = 'administrator';

	/** Golf, shared by every role above a member. */
	public static function golf_caps(): array {
		return array(
			'read'                 => true,
			'nca_book'             => true,
			'nca_book_for_others'  => true,
			'nca_view_sheet'       => true,
			'nca_manage_members'   => true,
			'nca_manage_schedule'  => true,
			'nca_manage_blocks'    => true,
			'nca_manage_reserved'  => true,
			'nca_manage_settings'  => true,
			'nca_view_logs'        => true,
		);
	}

	/** Guest desk and visitor records. */
	public static function visitor_caps(): array {
		return array(
			'nca_view_visitors'         => true,
			'nca_desk_signin'           => true,
			'nca_register_visits'       => true,
			'nca_manage_guests'         => true,
			'nca_manage_suppliers'      => true,
			'nca_manage_accommodation'  => true,
			'nca_manage_reciprocal'     => true,
			'nca_view_reports'          => true,
			'nca_export'                => true,
		);
	}

	public static function caps_for( string $role ): array {
		$member    = array( 'read' => true, 'nca_book' => true );
		$reception = array_merge(
			array( 'read' => true, 'nca_view_sheet' => true, 'nca_view_visitors' => true, 'nca_desk_signin' => true, 'nca_register_visits' => true ),
			array( 'nca_manage_guests' => true, 'nca_manage_suppliers' => true, 'nca_manage_accommodation' => true, 'nca_manage_reciprocal' => true, 'nca_export' => true )
		);
		$gate      = array( 'read' => true, 'nca_view_sheet' => true, 'nca_view_visitors' => true, 'nca_desk_signin' => true );
		$senior    = array_merge(
			self::golf_caps(),
			self::visitor_caps(),
			array( 'nca_manage_staff' => true, 'nca_view_audit' => true, 'nca_manage_visitor_settings' => true, 'nca_courtesy_guest' => true )
		);

		switch ( $role ) {
			case self::MEMBER:
				return $member;
			case self::RECEPTION:
				return $reception;
			case self::GATE:
				return $gate;
			case self::GOLF_ADMIN:
				return self::golf_caps();
			case self::CLUB_ADMIN:
				return self::visitor_caps();
			case self::CHAIRMAN:
			case self::GENERAL_MANAGER:
				return $senior;
		}
		return array();
	}

	/** Role name => label. */
	public static function all(): array {
		return array(
			self::MEMBER          => 'Member',
			self::RECEPTION       => 'Reception',
			self::GATE            => 'Gate',
			self::GOLF_ADMIN      => 'Golf admin',
			self::CLUB_ADMIN      => 'Club admin',
			self::CHAIRMAN        => 'Chairman',
			self::GENERAL_MANAGER => 'General manager',
		);
	}

	/**
	 * Club staff roles: the people the club employs.
	 * The chairman is a member, and the administrator owns the site, so neither is staff.
	 */
	public static function staff_roles(): array {
		return array( self::RECEPTION, self::GATE, self::GOLF_ADMIN, self::CLUB_ADMIN, self::GENERAL_MANAGER );
	}

	/** Roles the Staff page can give to a new staff account. The chairman is a member, so he is not here. */
	public static function assignable_staff_roles(): array {
		return array( self::RECEPTION, self::GATE, self::GOLF_ADMIN, self::CLUB_ADMIN, self::GENERAL_MANAGER );
	}

	/** A member the administrator made chairman. He stays in the member list. */
	public static function is_chairman( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user ) {
			return false;
		}
		return in_array( self::CHAIRMAN, (array) $user->roles, true ) || (bool) get_user_meta( $user->ID, 'nca_chairman', true );
	}

	/** Every capability the app defines. */
	public static function every_cap(): array {
		$caps = array( 'read' => true );
		foreach ( array( self::MEMBER, self::RECEPTION, self::GATE, self::GOLF_ADMIN, self::CLUB_ADMIN, self::CHAIRMAN ) as $role ) {
			$caps = array_merge( $caps, self::caps_for( $role ) );
		}
		$caps['manage_options'] = true;
		return $caps;
	}

	public static function install(): void {
		// Names from the old systems. They must not exist in the new app.
		foreach ( array( 'club_member' ) as $old ) {
			remove_role( $old );
		}
		foreach ( self::all() as $role => $label ) {
			remove_role( $role );
			add_role( $role, $label, self::caps_for( $role ) );
		}
		$admin = get_role( self::ADMIN );
		if ( $admin ) {
			foreach ( array_keys( self::every_cap() ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}

	/** Map an account coming from the old systems onto a new role. */
	public static function legacy_map(): array {
		return array(
			'club_member'     => self::MEMBER,
			'golf_admin'      => self::GOLF_ADMIN,
			'club_admin'      => self::CLUB_ADMIN,
			'member'          => self::MEMBER,
			'staff'           => self::RECEPTION,
			'employee'        => self::RECEPTION,
			'reception'       => self::RECEPTION,
			'gate'            => self::GATE,
			'chairman'        => self::MEMBER,
			'general_manager' => self::GENERAL_MANAGER,
			'administrator'   => self::ADMIN,
		);
	}

	/** Rewrite any role that still carries an old name. Returns the number changed. */
	public static function migrate_accounts(): int {
		$map     = self::legacy_map();
		$changed = 0;
		foreach ( get_users( array( 'fields' => 'all' ) ) as $user ) {
			$roles = (array) $user->roles;
			$was_chairman = in_array( 'chairman', $roles, true );
			$new   = array();
			foreach ( $roles as $role ) {
				$new[] = $map[ $role ] ?? $role;
			}
			if ( $new === $roles && ! $was_chairman ) {
				continue;
			}
			$primary = array_shift( $new );
			if ( $primary ) {
				$user->set_role( $primary );
				foreach ( $new as $extra ) {
					$user->add_role( $extra );
				}
				if ( $was_chairman ) {
					update_user_meta( $user->ID, 'nca_chairman', 1 );
					$member_caps = self::caps_for( self::MEMBER );
					foreach ( array_keys( self::caps_for( self::CHAIRMAN ) ) as $cap ) {
						if ( ! isset( $member_caps[ $cap ] ) ) {
							$user->add_cap( $cap );
						}
					}
				}
				++$changed;
			}
		}
		// Club admins did the golf work before the split. Give them the golf role too, so bookings keep working.
		foreach ( get_users( array( 'role' => self::CLUB_ADMIN ) ) as $user ) {
			if ( ! in_array( self::GOLF_ADMIN, (array) $user->roles, true ) ) {
				$user->add_role( self::GOLF_ADMIN );
			}
		}
		return $changed;
	}

	public static function init_hooks(): void {
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'cookie_expiration' ), 10, 3 );
		self::sync_caps();
	}

	/** Give roles that already exist any capability added since they were made. */
	public static function sync_caps(): void {
		if ( get_option( 'nca_caps_ver' ) === self::CAPS_VERSION ) {
			return;
		}
		foreach ( self::all() as $role => $label ) {
			$r = get_role( $role );
			if ( ! $r ) {
				add_role( $role, $label, self::caps_for( $role ) );
				continue;
			}
			$wanted = self::caps_for( $role );
			foreach ( array_keys( $r->capabilities ) as $cap ) {
				if ( 'read' !== $cap && ! isset( $wanted[ $cap ] ) ) {
					$r->remove_cap( $cap );
				}
			}
			foreach ( array_keys( $wanted ) as $cap ) {
				$r->add_cap( $cap );
			}
		}
		$admin = get_role( self::ADMIN );
		if ( $admin ) {
			foreach ( array_keys( self::every_cap() ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		update_option( 'nca_caps_ver', self::CAPS_VERSION, true );
		// Once: turn any old chairman-role account into a member with the chairman flag.
		self::migrate_accounts();
	}

	/** Default days each role stays signed in. Members get about 6 months. */
	public static function session_role_defaults(): array {
		return array(
			self::MEMBER          => 180,
			self::CHAIRMAN        => 180,
			self::RECEPTION       => 30,
			self::GATE            => 30,
			self::GOLF_ADMIN      => 30,
			self::CLUB_ADMIN      => 30,
			self::GENERAL_MANAGER => 30,
			self::ADMIN           => 30,
		);
	}

	/** Days a role stays signed in, from Settings, Sign in and security. */
	public static function session_days_for_role( string $role ): int {
		$defaults = self::session_role_defaults();
		$days     = (int) Settings::get( 'security.session_days_' . $role, $defaults[ $role ] ?? 30 );
		return max( 1, min( 3650, $days ) );
	}

	/** Days this person stays signed in, decided by their primary role. */
	public static function session_days( $user ): int {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		return $user ? self::session_days_for_role( self::primary_role( $user ) ) : 30;
	}

	/** Lifetime of the sign in cookie and app token for this person. */
	public static function session_seconds( $user ): int {
		return self::session_days( $user ) * DAY_IN_SECONDS;
	}

	public static function cookie_expiration( $seconds, $user_id, $remember ) {
		// Keep me signed in not ticked: the cookie ends when the browser closes, with a short server limit.
		if ( ! $remember ) {
			return 2 * DAY_IN_SECONDS;
		}
		$user = get_userdata( (int) $user_id );
		return $user ? self::session_seconds( $user ) : $seconds;
	}

	/** Anyone who works behind the desk or in the office. */
	public static function is_staff( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		return $user && $user->has_cap( 'nca_book_for_others' );
	}

	/** A staff account, including reception and gate, who cannot book for others. */
	public static function is_staff_role( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user ) {
			return false;
		}
		return (bool) array_intersect( self::staff_roles(), (array) $user->roles );
	}

	/** Everyone who belongs in the staff frame, staff menu and staff help. */
	public static function uses_staff_app( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user ) {
			return false;
		}
		return self::is_staff( $user ) || self::is_staff_role( $user ) || self::is_chairman( $user );
	}

	/** Desk and gate work. */
	public static function is_desk( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		return $user && $user->has_cap( 'nca_desk_signin' );
	}

	public static function is_member( $user ): bool {
		$user = $user instanceof \WP_User ? $user : get_userdata( (int) $user );
		return $user && in_array( self::MEMBER, (array) $user->roles, true );
	}

	/** The role name that decides the home screen. Senior roles win over the rest. */
	public static function primary_role( \WP_User $user ): string {
		$roles = (array) $user->roles;
		if ( self::is_chairman( $user ) ) {
			return self::CHAIRMAN;
		}
		foreach ( array( self::ADMIN, self::GENERAL_MANAGER, self::CHAIRMAN, self::CLUB_ADMIN, self::GOLF_ADMIN, self::RECEPTION, self::GATE, self::MEMBER ) as $role ) {
			if ( in_array( $role, $roles, true ) ) {
				return $role;
			}
		}
		return $roles ? (string) $roles[0] : self::MEMBER;
	}

	public static function label( \WP_User $user ): string {
		$all = self::all() + array( self::ADMIN => 'Administrator' );
		return $all[ self::primary_role( $user ) ] ?? 'Member';
	}

	public static function home_for( \WP_User $user ): string {
		if ( self::is_staff( $user ) ) {
			return home_url( '/dashboard' );
		}
		if ( self::is_desk( $user ) ) {
			return home_url( '/desk' );
		}
		return home_url( '/home' );
	}
}
