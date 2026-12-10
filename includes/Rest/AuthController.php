<?php
namespace NGB\Rest;

use NGB\Auth\Authenticator;
use NGB\Auth\Passwordless;
use NGB\Core\Security;
use NGB\Core\Settings;
use NGB\Core\Turnstile;

defined( 'ABSPATH' ) || exit;

final class AuthController extends BaseController {
	public function register(): void {
		$this->route( '/auth/password', array( 'methods' => 'POST', 'callback' => array( $this, 'password' ), 'permission_callback' => array( __CLASS__, 'pub' ) ) );
		$this->route( '/auth/link', array( 'methods' => 'POST', 'callback' => array( $this, 'link' ), 'permission_callback' => array( __CLASS__, 'pub' ) ) );
		$this->route( '/auth/code', array( 'methods' => 'POST', 'callback' => array( $this, 'code' ), 'permission_callback' => array( __CLASS__, 'pub' ) ) );
		$this->route( '/auth/token', array( 'methods' => 'POST', 'callback' => array( $this, 'token' ), 'permission_callback' => array( __CLASS__, 'pub' ) ) );
		$this->route( '/auth/logout', array( 'methods' => 'POST', 'callback' => array( $this, 'logout' ), 'permission_callback' => array( __CLASS__, 'is_user' ) ) );
	}

	public function password( \WP_REST_Request $r ) {
		$b = $this->body( $r );
		$c = Turnstile::check( (string) ( $b['cf_token'] ?? '' ) );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$res = Authenticator::password_login( (string) ( $b['identifier'] ?? '' ), (string) ( $b['password'] ?? '' ), ! empty( $b['remember'] ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$res['redirect'] = $this->next( $b, $res['redirect'] );
		return $this->out( $res );
	}

	/** Always answers the same way so nobody learns which accounts exist. */
	public function link( \WP_REST_Request $r ) {
		if ( ! Settings::get( 'security.passwordless_enabled', true ) ) {
			return $this->fail( 'ngb_off', 'Sign in links are switched off. Use your password.', 403 );
		}
		$b = $this->body( $r );
		$c = Turnstile::check( (string) ( $b['cf_token'] ?? '' ) );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$channel = isset( $b['channel'] ) && 'sms' === $b['channel'] ? 'sms' : 'email';
		Passwordless::request( (string) ( $b['identifier'] ?? '' ), $channel );
		return $this->out( array( 'ok' => true, 'message' => 'sms' === $channel ? 'If the account has a phone number, a code is on its way.' : 'If the account exists, a sign in link and code are on their way.' ) );
	}

	public function code( \WP_REST_Request $r ) {
		$b = $this->body( $r );
		$c = Turnstile::check( (string) ( $b['cf_token'] ?? '' ) );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$res = Passwordless::verify_code( (string) ( $b['identifier'] ?? '' ), preg_replace( '/\D/', '', (string) ( $b['code'] ?? '' ) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$res['redirect'] = $this->next( $b, $res['redirect'] );
		return $this->out( $res );
	}

	public function token( \WP_REST_Request $r ) {
		$b   = $this->body( $r );
		$tok = (string) ( $b['token'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{20,80}$/', $tok ) ) {
			return $this->fail( 'ngb_token', 'This link is not valid.', 400 );
		}
		return $this->out( Passwordless::verify_token( $tok ) );
	}

	public function logout() {
		wp_logout();
		return $this->out( array( 'ok' => true, 'redirect' => home_url( '/login' ) ) );
	}

	private function next( array $b, string $fallback ): string {
		$n = isset( $b['next'] ) ? (string) $b['next'] : '';
		$p = Security::safe_next( $n, '' );
		return '' === $p ? $fallback : home_url( $p );
	}
}
