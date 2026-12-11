<?php
namespace NCA\Auth;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Core\Security;
use NCA\Core\Settings;
use NCA\Database\Schema;
use NCA\Domain\MemberService;
use NCA\Domain\People;
use NCA\Notifications\Channels\EmailChannel;
use NCA\Notifications\Channels\SmsChannel;
use NCA\Notifications\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Passwordless sign in. A link goes by email. A six digit code goes by email or SMS.
 * The link opens a confirm screen, so mail scanners that fetch links cannot use up the token.
 * Messages carrying secrets are logged with the secret masked.
 */
final class Passwordless {
	public static function request( string $identifier, string $channel ): void {
		if ( ! Settings::get( 'security.passwordless_enabled', true ) ) {
			return;
		}
		$ip = Security::ip();
		if ( ! Security::hit( 'pl:ip:' . $ip, 10, HOUR_IN_SECONDS ) ) {
			return;
		}
		$user = MemberService::find_by_identifier( $identifier );
		if ( ! $user || ! People::is_active( $user->ID ) ) {
			return;
		}
		if ( ! Security::hit( 'pl:user:' . $user->ID, 4, 10 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		Logger::log( 'auth.link_requested', 'user', $user->ID, 'Asked for a sign in ' . ( 'sms' === $channel ? 'code by SMS' : 'link by email' ), null, null, $user->ID );
		$mins  = (int) Settings::get( 'security.magic_minutes', 15 );
		$issue = self::issue( $user->ID, 'sms' === $channel ? 'sms' : 'email', $mins );

		if ( 'sms' === $channel ) {
			if ( ! Settings::get( 'notifications.sms_enabled', false ) || ! SmsChannel::gateway()->configured() ) {
				return;
			}
			$phone = Security::phone( (string) get_user_meta( $user->ID, 'nca_phone', true ) );
			if ( '' === $phone ) {
				return;
			}
			$text = 'Nyeri Club sign in code: ' . $issue['code'] . '. It expires in ' . $mins . ' minutes. Do not share it.';
			$res  = SmsChannel::send_raw( $phone, $text );
			self::log_row( $user->ID, 'sms', $phone, 'login_code', 'Nyeri Club sign in code: ******', $res );
			return;
		}
		$res = EmailChannel::deliver(
			$user->user_email,
			'magic_link',
			array(
				'name'    => $user->first_name ?: $user->display_name,
				'link'    => home_url( '/login/verify?token=' . rawurlencode( $issue['token'] ) ),
				'code'    => $issue['code'],
				'minutes' => $mins,
			)
		);
		self::log_row( $user->ID, 'email', $user->user_email, 'login_link', 'Sign in link sent', $res );
	}

	public static function send_invite( \WP_User $user, string $kind ): void {
		$issue = self::issue( $user->ID, 'email', 3 * 24 * 60 );
		$res   = EmailChannel::deliver(
			$user->user_email,
			'staff' === $kind ? 'invite_staff' : 'invite_member',
			array(
				'name'  => $user->first_name ?: $user->display_name,
				'link'  => home_url( '/login/verify?token=' . rawurlencode( $issue['token'] ) ),
				'title' => (string) get_user_meta( $user->ID, 'nca_staff_title', true ),
			)
		);
		self::log_row( $user->ID, 'email', $user->user_email, 'invite', 'Invite sent', $res );
	}

	private static function issue( int $user_id, string $channel, int $minutes ): array {
		global $wpdb;
		$token = Security::token( 32 );
		$code  = Security::code();
		$wpdb->insert(
			Schema::t( 'login_tokens' ),
			array(
				'user_id'    => $user_id,
				'token_hash' => Security::hash( $token ),
				'code_hash'  => Security::hash( $user_id . ':' . $code ),
				'channel'    => $channel,
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + $minutes * 60 ),
				'ip'         => Security::ip(),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return array( 'token' => $token, 'code' => $code );
	}

	private static function log_row( int $uid, string $channel, string $to, string $event, string $masked, array $res ): void {
		Queue::add(
			array(
				'user_id'             => $uid,
				'channel'             => $channel,
				'event'               => $event,
				'recipient'           => $to,
				'subject'             => 'email' === $channel ? $masked : null,
				'message'             => $masked,
				'status'              => $res['ok'] ? 'sent' : 'failed',
				'sent_at'             => $res['ok'] ? gmdate( 'Y-m-d H:i:s' ) : null,
				'provider_message_id' => ! empty( $res['id'] ) ? $res['id'] : null,
				'provider_status'     => $res['status'] ?? null,
				'error'               => $res['ok'] ? null : ( $res['error'] ?? 'failed' ),
				'attempts'            => 1,
			)
		);
	}

	/** Confirms a link token and signs the person in. */
	public static function verify_token( string $token ) {
		global $wpdb;
		if ( ! Security::hit( 'pl:verify:' . Security::ip(), 20, 15 * MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'nca_locked', 'Too many attempts. Try again later.', array( 'status' => 429 ) );
		}
		$t   = Schema::t( 'login_tokens' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE token_hash=%s", Security::hash( $token ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row || $row['used_at'] || $row['expires_at'] < gmdate( 'Y-m-d H:i:s' ) ) {
			return new \WP_Error( 'nca_token', 'This link has expired. Ask for a new one.', array( 'status' => 410 ) );
		}
		return self::consume( $row );
	}

	/** Confirms a six digit code. */
	public static function verify_code( string $identifier, string $code ) {
		global $wpdb;
		if ( ! Security::hit( 'pl:verify:' . Security::ip(), 20, 15 * MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'nca_locked', 'Too many attempts. Try again later.', array( 'status' => 429 ) );
		}
		$fail = new \WP_Error( 'nca_token', 'That code is wrong or has expired.', array( 'status' => 401 ) );
		$user = MemberService::find_by_identifier( $identifier );
		if ( ! $user || ! preg_match( '/^\d{6}$/', $code ) ) {
			return $fail;
		}
		$t    = Schema::t( 'login_tokens' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE user_id=%d AND used_at IS NULL AND expires_at>%s AND attempts<5 ORDER BY id DESC LIMIT 3", $user->ID, gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$want = Security::hash( $user->ID . ':' . $code );
		foreach ( $rows as $r ) {
			if ( hash_equals( $r['code_hash'], $want ) ) {
				return self::consume( $r );
			}
		}
		foreach ( $rows as $r ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET attempts=attempts+1 WHERE id=%d", $r['id'] ) ); // phpcs:ignore WordPress.DB
		}
		do_action( 'wp_login_failed', $identifier );
		return $fail;
	}

	private static function consume( array $row ) {
		global $wpdb;
		$t    = Schema::t( 'login_tokens' );
		$used = $wpdb->query( $wpdb->prepare( "UPDATE $t SET used_at=%s WHERE id=%d AND used_at IS NULL", gmdate( 'Y-m-d H:i:s' ), $row['id'] ) ); // phpcs:ignore WordPress.DB
		if ( ! $used ) {
			return new \WP_Error( 'nca_token', 'This link was already used. Ask for a new one.', array( 'status' => 410 ) );
		}
		$user = get_userdata( (int) $row['user_id'] );
		if ( ! $user || ! People::is_active( $user->ID ) ) {
			return new \WP_Error( 'nca_suspended', 'This account is suspended. Contact the club.', array( 'status' => 403 ) );
		}
		$out           = Authenticator::finalize( $user, true );
		$out['method'] = 'passwordless';
		return $out;
	}
}
