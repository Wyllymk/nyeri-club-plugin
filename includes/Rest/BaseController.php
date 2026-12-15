<?php
namespace NCA\Rest;

use NCA\Core\Clock;

defined( 'ABSPATH' ) || exit;

abstract class BaseController {
	const NS = 'nyeri-club/v1';

	abstract public function register(): void;

	protected function route( string $path, array $routes ): void {
		register_rest_route( self::NS, $path, $routes );
	}

	public static function is_user(): bool {
		return is_user_logged_in();
	}

	public static function can_book(): bool {
		return current_user_can( 'nca_book' );
	}

	public static function is_staff(): bool {
		return current_user_can( 'nca_book_for_others' );
	}

	/** The sheet is readable by the desk and gate, who do not book for themselves. */
	public static function can_view_sheet(): bool {
		return current_user_can( 'nca_book' ) || current_user_can( 'nca_view_sheet' );
	}

	public static function can_members(): bool {
		return current_user_can( 'nca_manage_members' );
	}

	public static function can_staff(): bool {
		return current_user_can( 'nca_manage_staff' );
	}

	/* Visitor records. */
	public static function can_view_visitors(): bool {
		return current_user_can( 'nca_view_visitors' ) || current_user_can( 'nca_view_sheet' );
	}

	public static function can_desk(): bool {
		return current_user_can( 'nca_desk_signin' );
	}

	public static function can_register_visits(): bool {
		return current_user_can( 'nca_register_visits' );
	}

	public static function can_guests(): bool {
		return current_user_can( 'nca_manage_guests' );
	}

	public static function can_suppliers(): bool {
		return current_user_can( 'nca_manage_suppliers' );
	}

	public static function can_accommodation(): bool {
		return current_user_can( 'nca_manage_accommodation' );
	}

	public static function can_reciprocal(): bool {
		return current_user_can( 'nca_manage_reciprocal' );
	}

	public static function can_reports(): bool {
		return current_user_can( 'nca_view_reports' );
	}

	public static function can_export(): bool {
		return current_user_can( 'nca_export' );
	}

	/** Throttle a write route. Returns a WP_Error when the caller is over the limit. */
	protected function limit( string $key, int $max = 30, int $window = 60 ) {
		$k = 'nca_' . $key . ':' . get_current_user_id();
		if ( \NCA\Core\Security::is_blocked( $k, $max ) ) {
			return $this->fail( 'nca_slow_down', 'Too many actions. Wait a minute and try again.', 429 );
		}
		\NCA\Core\Security::hit( $k, $max, $window );
		return null;
	}

	public static function can_settings(): bool {
		return current_user_can( 'nca_manage_settings' );
	}

	public static function can_reserved(): bool {
		return current_user_can( 'nca_manage_reserved' );
	}

	public static function can_logs(): bool {
		return current_user_can( 'nca_view_logs' );
	}

	public static function pub(): bool {
		return true; // Sign in routes. They throttle themselves.
	}

	protected function body( \WP_REST_Request $r ): array {
		$p = $r->get_json_params();
		return is_array( $p ) ? $p : array();
	}

	protected function user(): \WP_User {
		return wp_get_current_user();
	}

	/** Passes a WP_Error straight through, wraps data otherwise. */
	protected function out( $result, int $status = 200 ) {
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, $status );
	}

	protected function fail( string $code, string $msg, int $status = 400, array $extra = array() ): \WP_Error {
		return new \WP_Error( $code, $msg, array_merge( array( 'status' => $status ), $extra ) );
	}

	public static function date_ok( $v ): bool {
		return Clock::valid_date( $v );
	}

	protected function page_args(): array {
		return array(
			'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint' ),
			'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100, 'sanitize_callback' => 'absint' ),
			'q'        => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
		);
	}
}
