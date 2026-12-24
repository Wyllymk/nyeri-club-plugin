<?php
namespace NCA\Frontend;

use NCA\Core\Roles;
use NCA\Core\Security;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

final class LoginGuard {
	public static function init(): void {
		add_filter( 'authenticate', array( __CLASS__, 'block_suspended' ), 40, 2 );
		add_filter( 'xmlrpc_enabled', '__return_false' );
		add_filter( 'rest_endpoints', array( __CLASS__, 'hide_user_routes' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'keep_out_of_admin' ) );
		add_action( 'init', array( __CLASS__, 'lock_down' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_headers' ), 10, 3 );
		add_filter( 'wp_headers', array( __CLASS__, 'remove_generator' ) );
		remove_action( 'wp_head', 'wp_generator' );
	}

	public static function lock_down(): void {
		// The app signs in at /login. Do not expose the classic WordPress login form.
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && isset( $_SERVER['SCRIPT_NAME'] ) && 'wp-login.php' === basename( (string) $_SERVER['SCRIPT_NAME'] ) ) {
			$to   = home_url( '/login' );
			$back = isset( $_GET['redirect_to'] ) ? (string) wp_unslash( $_GET['redirect_to'] ) : '';
			if ( '' !== $back ) {
				$path = wp_parse_url( $back, PHP_URL_PATH );
				$qs   = wp_parse_url( $back, PHP_URL_QUERY );
				if ( is_string( $path ) && '' !== $path && '/' === $path[0] && ( ! isset( $path[1] ) || '/' !== $path[1] ) ) {
					$to = add_query_arg( 'next', rawurlencode( $path . ( $qs ? '?' . $qs : '' ) ), $to );
				}
			}
			wp_safe_redirect( $to, 302 );
			exit;
		}
		if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
			define( 'DISALLOW_FILE_EDIT', true );
		}
		// Throttle the classic login form too, since administrators still use it.
		add_action(
			'wp_login_failed',
			static function () {
				Security::hit( 'wp-login:ip:' . Security::ip(), 10, 900 );
			}
		);
		add_filter(
			'authenticate',
			static function ( $user ) {
				if ( Security::is_blocked( 'wp-login:ip:' . Security::ip(), 10 ) ) {
					return new \WP_Error( 'nca_locked', 'Too many attempts. Try again in 15 minutes.' );
				}
				return $user;
			},
			5
		);
	}

	public static function block_suspended( $user ) {
		if ( $user instanceof \WP_User && ! People::is_active( $user->ID ) ) {
			return new \WP_Error( 'nca_suspended', 'This account is suspended.' );
		}
		return $user;
	}

	/** Signed out visitors cannot list users through the REST API. */
	public static function hide_user_routes( array $endpoints ): array {
		if ( ! is_user_logged_in() || ! current_user_can( 'list_users' ) ) {
			unset( $endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );
		}
		return $endpoints;
	}

	public static function login_redirect( $redirect, $requested, $user ) {
		return $user instanceof \WP_User && ! $user->has_cap( 'manage_options' ) ? Roles::home_for( $user ) : $redirect;
	}

	public static function keep_out_of_admin(): void {
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) || current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( is_user_logged_in() ) {
			wp_safe_redirect( Roles::home_for( wp_get_current_user() ) );
			exit;
		}
	}

	public static function rest_headers( $response, $server, $request ) {
		if ( 0 === strpos( $request->get_route(), '/nyeri-club/v1' ) ) {
			$response->header( 'Cache-Control', 'no-store, max-age=0' );
			$response->header( 'X-Content-Type-Options', 'nosniff' );
		}
		return $response;
	}

	public static function remove_generator( array $h ): array {
		unset( $h['X-Powered-By'] );
		return $h;
	}
}
