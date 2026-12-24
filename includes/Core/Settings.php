<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/** One option row, grouped keys, strict schema on save. Read through the object cache. */
final class Settings {
	const OPTION = 'nca_settings';

	private static ?array $mem = null;

	public static function schema(): array {
		$tpl = array( 'type' => 'text', 'max' => 320 );
		return array(
			'schedule'      => array(
				'open_time'  => array( 'type' => 'time' ),
				'close_time' => array( 'type' => 'time' ),
				'interval'   => array( 'type' => 'int', 'min' => 1, 'max' => 60 ),
			),
			'back9'         => array(
				'enabled'        => array( 'type' => 'bool' ),
				'offset_minutes' => array( 'type' => 'int', 'min' => 30, 'max' => 360 ),
			),
			'rules'         => array(
				'advance_days'          => array( 'type' => 'int', 'min' => 1, 'max' => 90 ),
				'cancel_cutoff_hours'   => array( 'type' => 'int', 'min' => 0, 'max' => 72 ),
				'max_active_bookings'   => array( 'type' => 'int', 'min' => 1, 'max' => 20 ),
				'same_day_cutoff_min'   => array( 'type' => 'int', 'min' => 0, 'max' => 240 ),
				'allow_join'            => array( 'type' => 'bool' ),
				'one_per_day'           => array( 'type' => 'bool' ),
				'walkin_grace_min'      => array( 'type' => 'int', 'min' => 0, 'max' => 180 ),
			),
			'notifications' => array(
				'email_enabled'           => array( 'type' => 'bool' ),
				'sms_enabled'             => array( 'type' => 'bool' ),
				'email_reminder_enabled'  => array( 'type' => 'bool' ),
				'email_reminder_hours'    => array( 'type' => 'int', 'min' => 1, 'max' => 168 ),
				'sms_reminder_enabled'    => array( 'type' => 'bool' ),
				'sms_reminder_hours'      => array( 'type' => 'int', 'min' => 1, 'max' => 72 ),
				'back9_reminder_enabled'  => array( 'type' => 'bool' ),
				'back9_reminder_minutes'  => array( 'type' => 'int', 'min' => 10, 'max' => 180 ),
				'quiet_start'             => array( 'type' => 'time' ),
				'quiet_end'               => array( 'type' => 'time' ),
				'email_from_name'         => array( 'type' => 'text', 'max' => 80 ),
				'sms_confirmed'           => $tpl,
				'sms_reminder'            => $tpl,
				'sms_moved'               => $tpl,
				'sms_cancelled'           => $tpl,
				'sms_back9'               => $tpl,
				'email_intro_confirmed'   => array( 'type' => 'text', 'max' => 400 ),
				'email_intro_moved'       => array( 'type' => 'text', 'max' => 400 ),
				'email_intro_cancelled'   => array( 'type' => 'text', 'max' => 400 ),
				'email_intro_reminder'    => array( 'type' => 'text', 'max' => 400 ),
			),
			'sms'           => array(
				'sender_name' => array( 'type' => 'sender' ),
				'low_balance' => array( 'type' => 'int', 'min' => 0, 'max' => 1000000 ),
			),
			'turnstile'     => array(
				'enabled'  => array( 'type' => 'bool' ),
				'site_key' => array( 'type' => 'text', 'max' => 100 ),
			),
			'security'      => array(
				'password_login_enabled' => array( 'type' => 'bool' ),
				'passwordless_enabled'   => array( 'type' => 'bool' ),
				'session_days_member'        => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'session_days_chairman'      => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'session_days_reception'     => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'session_days_gate'          => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'session_days_golf_admin'    => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'session_days_club_admin'    => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'session_days_general_manager' => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'session_days_administrator' => array( 'type' => 'int', 'min' => 1, 'max' => 3650 ),
				'lockout_attempts'       => array( 'type' => 'int', 'min' => 3, 'max' => 20 ),
				'lockout_minutes'        => array( 'type' => 'int', 'min' => 1, 'max' => 240 ),
				'magic_minutes'          => array( 'type' => 'int', 'min' => 5, 'max' => 60 ),
			),
			'visitors'      => array(
				'max_visits_month'    => array( 'type' => 'int', 'min' => 1, 'max' => 60 ),
				'max_visits_year'     => array( 'type' => 'int', 'min' => 1, 'max' => 365 ),
				'max_recip_casual_visits_month' => array( 'type' => 'int', 'min' => 1, 'max' => 60 ),
				'max_recip_casual_visits_year'  => array( 'type' => 'int', 'min' => 1, 'max' => 365 ),
				'max_host_guests_day' => array( 'type' => 'int', 'min' => 1, 'max' => 40 ),
				'require_id'          => array( 'type' => 'bool' ),
				'auto_signout_hour'   => array( 'type' => 'int', 'min' => 0, 'max' => 23 ),
				'stay_auto_checkout_days' => array( 'type' => 'int', 'min' => 1, 'max' => 365 ),
				'warn_last_visit'     => array( 'type' => 'bool' ),
			),
			'retention'     => array(
				'audit_days' => array( 'type' => 'int', 'min' => 0, 'max' => 3650 ),
				'sms_days'   => array( 'type' => 'int', 'min' => 0, 'max' => 3650 ),
			),
			'modules'       => array(
				'golf'          => array( 'type' => 'bool' ),
				'guests'        => array( 'type' => 'bool' ),
				'suppliers'     => array( 'type' => 'bool' ),
				'accommodation' => array( 'type' => 'bool' ),
				'reciprocal'    => array( 'type' => 'bool' ),
				'reports'       => array( 'type' => 'bool' ),
			),
			'display'       => array(
				'club_name'     => array( 'type' => 'text', 'max' => 80 ),
				'support_phone' => array( 'type' => 'text', 'max' => 30 ),
				'club_phone'    => array( 'type' => 'text', 'max' => 30 ),
				'club_email'    => array( 'type' => 'text', 'max' => 120 ),
				'club_address'  => array( 'type' => 'text', 'max' => 200 ),
				'club_website'  => array( 'type' => 'text', 'max' => 120 ),
				'logo_id'       => array( 'type' => 'int', 'min' => 0, 'max' => 2147483647 ),
			),
		);
	}

	public static function defaults(): array {
		return array(
			'schedule'      => array( 'open_time' => '06:30', 'close_time' => '18:30', 'interval' => 10 ),
			'back9'         => array( 'enabled' => false, 'offset_minutes' => 120 ),
			'rules'         => array( 'advance_days' => 7, 'cancel_cutoff_hours' => 2, 'max_active_bookings' => 3, 'same_day_cutoff_min' => 10, 'allow_join' => true, 'one_per_day' => false, 'walkin_grace_min' => 60 ),
			'notifications' => array(
				'email_enabled'          => true,
				'sms_enabled'            => false,
				'email_reminder_enabled' => true,
				'email_reminder_hours'   => 24,
				'sms_reminder_enabled'   => true,
				'sms_reminder_hours'     => 2,
				'back9_reminder_enabled' => false,
				'back9_reminder_minutes' => 45,
				'quiet_start'            => '21:00',
				'quiet_end'              => '05:00',
				'email_from_name'        => 'Nyeri Club',
				'sms_confirmed'          => '{club}: Tee time booked {date}, {time}. Players: {players}. {back9}Cancel by {cancel_by}.',
				'sms_reminder'           => '{club}: Tee time {when} at {time} with {players}. {back9}',
				'sms_moved'              => '{club}: Your tee time moved to {date}, {time}. {back9}',
				'sms_cancelled'          => '{club}: Your tee time on {date}, {time} is cancelled.',
				'sms_back9'              => '{club}: Back 9 starts at {time}. Players: {players}.',
				'email_intro_confirmed'  => 'Your tee time is confirmed. See you on the course.',
				'email_intro_moved'      => 'Your tee time has moved. The new time is below.',
				'email_intro_cancelled'  => 'Your tee time is cancelled. Book another slot any time.',
				'email_intro_reminder'   => 'A reminder for your tee time.',
			),
			'sms'           => array( 'sender_name' => 'NYERICLUB', 'low_balance' => 100 ),
			'turnstile'     => array( 'enabled' => false, 'site_key' => '' ),
			'security'      => array(
				'password_login_enabled' => true,
				'passwordless_enabled'   => true,
				'session_days_member'        => 180,
				'session_days_chairman'      => 180,
				'session_days_reception'     => 30,
				'session_days_gate'          => 30,
				'session_days_golf_admin'    => 30,
				'session_days_club_admin'    => 30,
				'session_days_general_manager' => 30,
				'session_days_administrator' => 30,
				'lockout_attempts'       => 5,
				'lockout_minutes'        => 15,
				'magic_minutes'          => 15,
			),
			'visitors'      => array( 'max_visits_month' => 4, 'max_visits_year' => 24, 'max_recip_casual_visits_month' => 4, 'max_recip_casual_visits_year' => 24, 'max_host_guests_day' => 4, 'require_id' => false, 'auto_signout_hour' => 0, 'stay_auto_checkout_days' => 7, 'warn_last_visit' => true ),
			'retention'     => array( 'audit_days' => 0, 'sms_days' => 0 ),
			'modules'       => array( 'golf' => true, 'guests' => true, 'suppliers' => true, 'accommodation' => true, 'reciprocal' => true, 'reports' => true ),
			'display'       => array( 'club_name' => 'Nyeri Club', 'support_phone' => '', 'club_phone' => '', 'club_email' => '', 'club_address' => '', 'club_website' => '', 'logo_id' => 0 ),
		);
	}

	public static function all(): array {
		if ( null !== self::$mem ) {
			return self::$mem;
		}
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = self::defaults();
		foreach ( $out as $g => $keys ) {
			if ( isset( $saved[ $g ] ) && is_array( $saved[ $g ] ) ) {
				foreach ( $keys as $k => $v ) {
					if ( array_key_exists( $k, $saved[ $g ] ) ) {
						$out[ $g ][ $k ] = $saved[ $g ][ $k ];
					}
				}
			}
		}
		self::$mem = $out;
		return $out;
	}

	public static function group( string $g ): array {
		$all = self::all();
		return $all[ $g ] ?? array();
	}

	/** Dot path read: Settings::get('back9.enabled') */
	public static function get( string $path, $default = null ) {
		list( $g, $k ) = array_pad( explode( '.', $path, 2 ), 2, '' );
		$all           = self::all();
		return $all[ $g ][ $k ] ?? $default;
	}

	/** Validates and saves one group. Returns the clean group or WP_Error. */
	public static function save_group( string $g, array $input ) {
		$schema = self::schema();
		if ( ! isset( $schema[ $g ] ) ) {
			return new \WP_Error( 'nca_group', 'Unknown settings group.', array( 'status' => 404 ) );
		}
		$current = self::group( $g );
		$clean   = $current;
		$errors  = array();
		foreach ( $schema[ $g ] as $key => $rule ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$val = $input[ $key ];
			switch ( $rule['type'] ) {
				case 'bool':
					$clean[ $key ] = filter_var( $val, FILTER_VALIDATE_BOOLEAN );
					break;
				case 'int':
					if ( ! is_numeric( $val ) || (int) $val < $rule['min'] || (int) $val > $rule['max'] ) {
						$errors[ $key ] = sprintf( 'Enter a number from %d to %d.', $rule['min'], $rule['max'] );
					} else {
						$clean[ $key ] = (int) $val;
					}
					break;
				case 'time':
					if ( ! Clock::valid_time( $val ) ) {
						$errors[ $key ] = 'Enter a time like 6:30 AM.';
					} else {
						$clean[ $key ] = $val;
					}
					break;
				case 'sender':
					$s = strtoupper( preg_replace( '/[^A-Za-z0-9 ]/', '', (string) $val ) );
					if ( strlen( $s ) > 11 ) {
						$errors[ $key ] = 'Use up to 11 letters or numbers, or leave empty.';
					} else {
						$clean[ $key ] = $s;
					}
					break;
				default:
					$clean[ $key ] = mb_substr( sanitize_text_field( (string) $val ), 0, (int) ( $rule['max'] ?? 200 ) );
			}
		}
		if ( 'schedule' === $g && empty( $errors ) && Clock::to_min( $clean['open_time'] ) >= Clock::to_min( $clean['close_time'] ) ) {
			$errors['close_time'] = 'Closing time must be after opening time.';
		}
		if ( $errors ) {
			return new \WP_Error( 'nca_invalid', 'Some settings need fixing.', array( 'status' => 422, 'fields' => $errors ) );
		}
		$all        = self::all();
		$all[ $g ]  = $clean;
		update_option( self::OPTION, $all, true );
		self::$mem = null;
		Cache::bump( 'rules' );
		Cache::bump( 'sheet' );
		Cache::bump( 'dashboard' );
		return array( 'before' => $current, 'after' => $clean );
	}

	/** Replace the old default wording that saved sites still carry. Safe to run again. */
	public static function migrate_copy(): void {
		if ( get_option( 'nca_copy_ver' ) === '2.8.6' ) {
			return;
		}
		$map = array(
			'notifications.email_from_name' => array( 'Nyeri Club Golf', 'Nyeri Club' ),
			'notifications.sms_confirmed'   => array( '{club}: Golf booked {date}, {time}. Players: {players}. {back9}Cancel by {cancel_by}.', '{club}: Tee time booked {date}, {time}. Players: {players}. {back9}Cancel by {cancel_by}.' ),
			'notifications.sms_reminder'    => array( '{club}: Golf {when} at {time} with {players}. {back9}', '{club}: Tee time {when} at {time} with {players}. {back9}' ),
			'notifications.sms_moved'       => array( '{club}: Your golf booking moved to {date}, {time}. {back9}', '{club}: Your tee time moved to {date}, {time}. {back9}' ),
			'notifications.sms_cancelled'   => array( '{club}: Your golf booking for {date}, {time} is cancelled.', '{club}: Your tee time on {date}, {time} is cancelled.' ),
		);
		foreach ( $map as $path => $pair ) {
			if ( self::get( $path ) === $pair[0] ) {
				list( $group, $key ) = explode( '.', $path, 2 );
				self::put( $group, $key, $pair[1] );
			}
		}
		update_option( 'nca_copy_ver', '2.8.6', true );
	}

	/** Direct write for values set by their own endpoint, such as the logo. */
	public static function put( string $group, string $key, $value ): void {
		$all                 = self::all();
		$all[ $group ][ $key ] = $value;
		update_option( self::OPTION, $all, true );
		self::$mem = null;
	}

	/** The slice the browser may see. */
	public static function public_view(): array {
		$a = self::all();
		return array(
			'club_name'     => $a['display']['club_name'],
			'logo'          => Branding::logo_url(),
			'turnstile'     => Turnstile::active() ? array( 'key' => Turnstile::site_key() ) : null,
			'support_phone' => $a['display']['support_phone'],
			'club_phone'    => $a['display']['club_phone'],
			'club_email'    => $a['display']['club_email'],
			'club_address'  => $a['display']['club_address'],
			'club_website'  => $a['display']['club_website'],
			'sms_low_balance' => (int) $a['sms']['low_balance'],
			'interval'      => $a['schedule']['interval'],
			'open_time'     => $a['schedule']['open_time'],
			'close_time'    => $a['schedule']['close_time'],
			'back9_enabled' => (bool) $a['back9']['enabled'],
			'back9_offset'  => $a['back9']['offset_minutes'],
			'advance_days'  => $a['rules']['advance_days'],
			'allow_join'    => (bool) $a['rules']['allow_join'],
			'passwordless'  => (bool) $a['security']['passwordless_enabled'],
			'password'      => (bool) $a['security']['password_login_enabled'],
			'sms_enabled'   => (bool) $a['notifications']['sms_enabled'] && \NCA\Notifications\Channels\SmsChannel::gateway()->configured(),
			'sms_login'     => \NCA\Notifications\Channels\SmsChannel::gateway()->configured(),
			'email_enabled' => (bool) $a['notifications']['email_enabled'],
			'visitors'      => array(
				'max_month'  => (int) $a['visitors']['max_visits_month'],
				'max_year'   => (int) $a['visitors']['max_visits_year'],
				'max_host'   => (int) $a['visitors']['max_host_guests_day'],
				'require_id' => (bool) $a['visitors']['require_id'],
			),
		);
	}
}
