<?php
namespace NCA\Audit;

use NCA\Core\Cache;
use NCA\Core\Roles;
use NCA\Core\Security;
use NCA\Core\Settings;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Append only record of what happens in the system. */
final class Logger {
	/** True once this request wrote an entry, so the generic request log stays quiet. */
	public static bool $wrote = false;

	public static function init(): void {
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'wp_logout', array( __CLASS__, 'on_logout' ), 10, 1 );
		add_action( 'wp_login_failed', array( __CLASS__, 'on_failed' ), 10, 1 );
	}

	public static function on_login( $login, $user ): void {
		self::log( 'auth.login', 'user', (int) $user->ID, 'Signed in', null, null, (int) $user->ID );
	}

	public static function on_logout( $user_id = 0 ): void {
		self::log( 'auth.logout', 'user', (int) $user_id, 'Signed out', null, null, (int) $user_id );
	}

	public static function on_failed( $login ): void {
		self::log( 'auth.failed', 'user', null, 'Failed sign in for ' . mb_substr( sanitize_text_field( (string) $login ), 0, 80 ), null, null, 0 );
	}

	public static function log( string $action, ?string $type = null, ?int $id = null, string $summary = '', $before = null, $after = null, ?int $user_id = null ): void {
		global $wpdb;
		self::$wrote = true;
		$uid  = null === $user_id ? get_current_user_id() : $user_id;
		$role = '';
		if ( $uid ) {
			$u    = get_userdata( $uid );
			$role = $u ? Roles::label( $u ) : '';
		}
		$enc = static function ( $v ) {
			if ( null === $v ) {
				return null;
			}
			$j = wp_json_encode( $v );
			return false === $j ? null : mb_substr( $j, 0, 60000 );
		};
		$wpdb->insert(
			Schema::t( 'audit_log' ),
			array(
				'user_id'     => $uid ?: null,
				'role'        => $role,
				'ip'          => Security::ip(),
				'user_agent'  => Security::user_agent(),
				'action'      => mb_substr( $action, 0, 60 ),
				'object_type' => $type,
				'object_id'   => $id,
				'summary'     => mb_substr( $summary, 0, 250 ),
				'before_json' => $enc( $before ),
				'after_json'  => $enc( $after ),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		// Any real change can alter the dashboard and reports. Sign in events do not.
		if ( 0 !== strpos( $action, 'auth.' ) ) {
			Cache::bump( 'dashboard' );
		}
		Cache::bump( 'logs' );
	}

	public static function purge(): void {
		global $wpdb;
		$days = (int) Settings::get( 'retention.audit_days', 0 );
		if ( $days > 0 ) {
			$t = Schema::t( 'audit_log' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		}
		$sd = (int) Settings::get( 'retention.sms_days', 0 );
		if ( $sd > 0 ) {
			$n = Schema::t( 'notifications' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $n WHERE created_at < %s AND status <> 'queued'", gmdate( 'Y-m-d H:i:s', time() - $sd * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		}
	}
}
