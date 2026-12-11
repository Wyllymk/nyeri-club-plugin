<?php
namespace NCA\Auth;

use NCA\Core\Roles;
use NCA\Core\Security;
use NCA\Core\Settings;
use NCA\Domain\MemberService;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

final class Authenticator {
	const GENERIC = 'Check your details and try again.';

	public static function password_login( string $identifier, string $password, bool $remember ) {
		$user = self::check( $identifier, $password );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		return self::finalize( $user, $remember );
	}

	/** Checks a password and returns the user. Sets no cookie, so the phone app can use it. */
	public static function check( string $identifier, string $password ) {
		if ( ! Settings::get( 'security.password_login_enabled', true ) ) {
			return new \WP_Error( 'nca_off', 'Password sign in is switched off. Use a sign in link.', array( 'status' => 403 ) );
		}
		$max  = (int) Settings::get( 'security.lockout_attempts', 5 );
		$mins = (int) Settings::get( 'security.lockout_minutes', 15 );
		$ipk  = 'login:ip:' . Security::ip();
		if ( Security::is_blocked( $ipk, 40 ) ) {
			return self::locked( $mins );
		}
		$idk = 'login:id:' . strtolower( trim( $identifier ) );
		if ( Security::is_blocked( $idk, $max ) ) {
			return self::locked( $mins );
		}
		$user = MemberService::find_by_identifier( $identifier );
		if ( ! $user || '' === $password || ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			Security::hit( $ipk, 40, 900 );
			Security::hit( $idk, $max, $mins * 60 );
			do_action( 'wp_login_failed', $identifier );
			return new \WP_Error( 'nca_auth', self::GENERIC, array( 'status' => 401 ) );
		}
		if ( ! People::is_active( $user->ID ) ) {
			return new \WP_Error( 'nca_suspended', 'This account is suspended. Contact the club.', array( 'status' => 403 ) );
		}
		Security::clear( $idk );
		return $user;
	}

	private static function locked( int $mins ) {
		\NCA\Audit\Logger::log( 'auth.locked', 'user', null, 'Sign in blocked after too many attempts', null, null, 0 );
		return new \WP_Error( 'nca_locked', 'Too many attempts. Try again in ' . $mins . ' minutes or use a sign in link.', array( 'status' => 429 ) );
	}

	/** Sets the session cookie and returns where to send the person. */
	public static function finalize( \WP_User $user, bool $remember = true ): array {
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, $remember, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user );
		return array(
			'ok'       => true,
			'redirect' => Roles::home_for( $user ),
			'name'     => $user->display_name,
		);
	}
}
