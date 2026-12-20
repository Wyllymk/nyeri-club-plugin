<?php
namespace NCA\Auth;

use NCA\Core\Roles;
use NCA\Core\Security;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Bearer tokens for the phone app. Only the hash is stored, so a database copy cannot sign in.
 * One token per device, revocable on its own, and lasting as long as the person's role session.
 */
final class AppTokens {
	public static function issue( int $user_id, string $device = '' ): array {
		global $wpdb;
		$raw    = 'nca_' . Security::token( 32 );
		$hash   = Security::hash( $raw );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$expiry = gmdate( 'Y-m-d H:i:s', time() + Roles::session_seconds( $user_id ) );
		$wpdb->insert(
			Schema::t( 'app_tokens' ),
			array(
				'user_id'    => $user_id,
				'token_hash' => $hash,
				'device'     => mb_substr( sanitize_text_field( $device ), 0, 80 ),
				'ip'         => Security::ip(),
				'expires_at' => $expiry,
				'created_at' => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		return array(
			'token'      => $raw,
			'expires_at' => $expiry,
			'token_type' => 'Bearer',
		);
	}

	/** Returns the user id for a raw token, or WP_Error. */
	public static function verify( string $raw ) {
		global $wpdb;
		$raw = trim( $raw );
		if ( ! preg_match( '/^nca_[A-Za-z0-9_\-]{20,120}$/', $raw ) ) {
			return new \WP_Error( 'nca_token_invalid', 'This device token is not valid.', array( 'status' => 401 ) );
		}
		$t = Schema::t( 'app_tokens' );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, user_id, last_used_at, expires_at, revoked_at FROM {$t} WHERE token_hash = %s LIMIT 1",
				Security::hash( $raw )
			)
		);
		if ( ! $row ) {
			return new \WP_Error( 'nca_token_invalid', 'This device token is not valid.', array( 'status' => 401 ) );
		}
		if ( $row->revoked_at || strtotime( $row->expires_at ) < time() ) {
			return new \WP_Error( 'nca_token_expired', 'This device token has expired. Sign in again.', array( 'status' => 401 ) );
		}
		if ( ! $row->last_used_at || strtotime( $row->last_used_at ) < time() - 300 ) {
			$wpdb->update( $t, array( 'last_used_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
		}
		return (int) $row->user_id;
	}

	public static function revoke( int $id, int $user_id ): bool {
		global $wpdb;
		$done = $wpdb->update(
			Schema::t( 'app_tokens' ),
			array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'id' => $id, 'user_id' => $user_id ),
			array( '%s' ),
			array( '%d', '%d' )
		);
		return (bool) $done;
	}

	public static function revoke_raw( string $raw ): void {
		global $wpdb;
		$wpdb->update(
			Schema::t( 'app_tokens' ),
			array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'token_hash' => Security::hash( $raw ) ),
			array( '%s' ),
			array( '%s' )
		);
	}

	public static function revoke_all( int $user_id ): void {
		global $wpdb;
		$wpdb->update(
			Schema::t( 'app_tokens' ),
			array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'user_id' => $user_id, 'revoked_at' => null ),
			array( '%s' ),
			array( '%d' )
		);
	}

	public static function list_for_user( int $user_id ): array {
		global $wpdb;
		$t   = Schema::t( 'app_tokens' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, device, ip, last_used_at, expires_at, created_at FROM {$t} WHERE user_id = %d AND revoked_at IS NULL ORDER BY id DESC",
				$user_id
			)
		);
		return array_map(
			static fn( $r ) => array(
				'id'           => (int) $r->id,
				'device'       => (string) $r->device,
				'ip'           => (string) $r->ip,
				'last_used_at' => $r->last_used_at,
				'expires_at'   => $r->expires_at,
				'created_at'   => $r->created_at,
			),
			$rows ?: array()
		);
	}

	/** The bearer value on this request, if any. */
	public static function bearer(): string {
		$h = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) : '';
		if ( '' === $h && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$h = (string) wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		}
		if ( preg_match( '/^Bearer\s+(\S+)$/i', $h, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/** Signs a bearer request in. Cookie sessions keep working as before. */
	public static function init(): void {
		add_filter(
			'determine_current_user',
			static function ( $user_id ) {
				if ( $user_id ) {
					return $user_id;
				}
				$raw = self::bearer();
				if ( '' === $raw ) {
					return $user_id;
				}
				$id = self::verify( $raw );
				return is_wp_error( $id ) ? $user_id : $id;
			},
			30
		);
	}
}
