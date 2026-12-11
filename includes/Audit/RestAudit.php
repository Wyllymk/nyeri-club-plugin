<?php
namespace NCA\Audit;

defined( 'ABSPATH' ) || exit;

/** Safety net: every write request is recorded, and so is every look at a person's record, the settings and the logs. */
final class RestAudit {
	const WATCH = '#^/nyeri-club/v1/(members/\d+|reciprocal/\d+|staff/\d+|settings|schedule-rules|reserved|blocks|logs/(audit|sms)|me)$#';

	public static function init(): void {
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'after' ), 20, 3 );
	}

	public static function after( $response, $server, $request ) {
		$route = $request->get_route();
		if ( 0 !== strpos( $route, '/nyeri-club/v1' ) || ! is_user_logged_in() ) {
			return $response;
		}
		$method = $request->get_method();
		$status = $response instanceof \WP_REST_Response ? $response->get_status() : 200;
		if ( 'GET' === $method ) {
			if ( $status < 400 && preg_match( self::WATCH, $route ) && false === get_transient( $k = 'nca_g_' . get_current_user_id() . md5( $route ) ) ) {
				set_transient( $k, 1, 60 );
				Logger::log( 'view', 'rest', null, 'Viewed ' . str_replace( '/nyeri-club/v1/', '', $route ) );
			}
			return $response;
		}
		if ( $status >= 400 ) {
			Logger::log( 'request.failed', 'rest', null, "$method " . str_replace( '/nyeri-club/v1/', '', $route ) . " failed ($status)" );
		} elseif ( ! Logger::$wrote ) {
			Logger::log( 'request.' . strtolower( $method ), 'rest', null, "$method " . str_replace( '/nyeri-club/v1/', '', $route ) );
		}
		Logger::$wrote = false;
		return $response;
	}
}
