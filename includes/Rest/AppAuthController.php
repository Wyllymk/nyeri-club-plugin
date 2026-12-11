<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Auth\AppTokens;
use NCA\Auth\Authenticator;
use NCA\Core\Roles;
use NCA\Core\Security;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

/** Sign in for the phone app: one revocable token per device. */
final class AppAuthController extends BaseController {
	public function register(): void {
		$this->route(
			'/auth/app-token',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'issue' ),
				'permission_callback' => array( __CLASS__, 'pub' ),
			)
		);
		$this->route(
			'/auth/app-token/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'refresh' ),
				'permission_callback' => array( __CLASS__, 'is_user' ),
			)
		);
		$this->route(
			'/auth/signout',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'signout' ),
				'permission_callback' => array( __CLASS__, 'is_user' ),
			)
		);
		$this->route(
			'/auth/devices',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'devices' ),
				'permission_callback' => array( __CLASS__, 'is_user' ),
			)
		);
		$this->route(
			'/auth/devices/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'revoke' ),
				'permission_callback' => array( __CLASS__, 'is_user' ),
				'args'                => array( 'id' => array( 'type' => 'integer', 'required' => true ) ),
			)
		);
		$this->route(
			'/me/capabilities',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'capabilities' ),
				'permission_callback' => array( __CLASS__, 'is_user' ),
			)
		);
	}

	public function issue( \WP_REST_Request $r ) {
		if ( ! Security::hit( 'app-token:ip:' . Security::ip(), 20, 600 ) ) {
			return $this->fail( 'nca_limit', 'Too many sign in attempts. Try again in ten minutes.', 429 );
		}
		$b    = $this->body( $r );
		$user = Authenticator::check( (string) ( $b['identifier'] ?? '' ), (string) ( $b['password'] ?? '' ) );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$token = AppTokens::issue( $user->ID, (string) ( $b['device'] ?? '' ) );
		Logger::log( 'auth.app_token', 'user', $user->ID, 'Issued a device token' );
		return $this->out(
			array(
				'ok'         => true,
				'token'      => $token['token'],
				'token_type' => 'Bearer',
				'expires_at' => $token['expires_at'],
				'user'       => People::user_payload( $user ),
				'role'       => Roles::primary_role( $user ),
				'home'       => Roles::home_for( $user ),
			)
		);
	}

	/** Keeps the same person signed in and gives the phone a fresh token. */
	public function refresh( \WP_REST_Request $r ) {
		if ( ! Security::hit( 'app-refresh:' . get_current_user_id(), 60, HOUR_IN_SECONDS ) ) {
			return $this->fail( 'nca_limit', 'Too many refreshes. Try again later.', 429 );
		}
		$old = AppTokens::bearer();
		if ( '' !== $old ) {
			AppTokens::revoke_raw( $old );
		}
		$token = AppTokens::issue( get_current_user_id(), (string) ( $this->body( $r )['device'] ?? '' ) );
		return $this->out(
			array(
				'ok'         => true,
				'token'      => $token['token'],
				'token_type' => 'Bearer',
				'expires_at' => $token['expires_at'],
			)
		);
	}

	public function signout() {
		$old = AppTokens::bearer();
		if ( '' !== $old ) {
			AppTokens::revoke_raw( $old );
			Logger::log( 'auth.signout', 'user', get_current_user_id(), 'Signed out a device' );
		}
		if ( wp_validate_auth_cookie( '', 'logged_in' ) ) {
			wp_logout();
		}
		return $this->out( array( 'ok' => true, 'redirect' => home_url( '/login' ) ) );
	}

	public function devices() {
		return $this->out( array( 'items' => AppTokens::list_for_user( get_current_user_id() ) ) );
	}

	public function revoke( \WP_REST_Request $r ) {
		$done = AppTokens::revoke( (int) $r->get_param( 'id' ), get_current_user_id() );
		if ( ! $done ) {
			return $this->fail( 'nca_missing', 'That device is not on your account.', 404 );
		}
		Logger::log( 'auth.device_revoked', 'user', get_current_user_id(), 'Revoked a device token' );
		return $this->out( array( 'ok' => true ) );
	}

	/** What this account may do. The app draws its menu from this, not from a guess. */
	public function capabilities() {
		$user = $this->user();
		$caps = array();
		foreach ( array_keys( Roles::every_cap() ) as $cap ) {
			if ( $user->has_cap( $cap ) ) {
				$caps[] = $cap;
			}
		}
		return $this->out(
			array(
				'user_id' => $user->ID,
				'role'    => Roles::primary_role( $user ),
				'label'   => Roles::label( $user ),
				'roles'   => array_values( (array) $user->roles ),
				'caps'    => $caps,
				'home'    => Roles::home_for( $user ),
			)
		);
	}
}
