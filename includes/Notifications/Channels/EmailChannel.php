<?php
namespace NCA\Notifications\Channels;

use NCA\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class EmailChannel {
	private static string $alt = '';

	/** Renders one of the files in templates/emails inside base.php. */
	public static function render( string $event, array $vars ): array {
		$map = array(
			'confirmed'     => 'booking-confirmed',
			'moved'         => 'booking-moved',
			'cancelled'     => 'booking-cancelled',
			'reminder'      => 'reminder',
			'back9_reminder' => 'back9-reminder',
			'magic_link'    => 'magic-link',
			'invite_member' => 'member-invite',
			'invite_staff'  => 'staff-invite',
		);
		$file = NCA_PATH . 'templates/emails/' . ( $map[ $event ] ?? 'booking-confirmed' ) . '.php';
		$vars = array_merge( array( 'club' => Settings::get( 'display.club_name', 'Nyeri Club' ), 'support_phone' => Settings::get( 'display.support_phone', '' ) ), $vars );
		$e    = include $file; // returns title, intro, card (bool), cta_url, cta_label, note, preheader, subject.
		ob_start();
		include NCA_PATH . 'templates/emails/base.php';
		$html = (string) ob_get_clean();
		$text = trim( $e['title'] . "\n\n" . $e['intro'] );
		if ( ! empty( $e['card'] ) ) {
			$text .= "\n\n" . ( $vars['date_long'] ?? '' ) . ' ' . ( $vars['time'] ?? '' );
			if ( ! empty( $vars['players_text'] ) ) {
				$text .= "\nPlayers: " . $vars['players_text'];
			}
			if ( ! empty( $vars['back9_time'] ) ) {
				$text .= "\nBack 9: " . $vars['back9_time'];
			}
		}
		if ( ! empty( $e['cta_url'] ) ) {
			$text .= "\n\n" . $e['cta_label'] . ': ' . $e['cta_url'];
		}
		if ( ! empty( $e['note'] ) ) {
			$text .= "\n\n" . $e['note'];
		}
		return array( 'subject' => $e['subject'], 'html' => $html, 'text' => $text );
	}

	public static function send( array $row ): array {
		$payload = json_decode( (string) $row['payload'], true );
		if ( ! is_array( $payload ) ) {
			return array( 'ok' => false, 'id' => '', 'error' => 'Missing email data' );
		}
		return self::deliver( $row['recipient'], $payload['event'], $payload['vars'] );
	}

	public static function deliver( string $to, string $event, array $vars ): array {
		$mail     = self::render( $event, $vars );
		$from     = (string) Settings::get( 'notifications.email_from_name', 'Nyeri Club' );
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );
		$headers[] = 'From: ' . $from . ' <' . self::from_address() . '>';
		self::$alt = $mail['text'];
		add_action( 'phpmailer_init', array( __CLASS__, 'alt_body' ) );
		$ok = wp_mail( $to, $mail['subject'], $mail['html'], $headers );
		remove_action( 'phpmailer_init', array( __CLASS__, 'alt_body' ) );
		return $ok ? array( 'ok' => true, 'id' => '', 'error' => '' ) : array( 'ok' => false, 'id' => '', 'error' => 'wp_mail failed' );
	}

	public static function alt_body( $phpmailer ): void {
		$phpmailer->AltBody = self::$alt;
	}

	/**
	 * The From address always uses the root domain, never the app subdomain.
	 * Example: app.nyericlub.co.ke sends from no-reply@nyericlub.co.ke.
	 */
	public static function from_address(): string {
		$address = apply_filters( 'nca_email_from_address', 'no-reply@' . self::root_domain() );
		return is_email( $address ) ? $address : 'no-reply@' . self::root_domain();
	}

	/** Strip subdomains while keeping two-part public suffixes such as co.ke. */
	public static function root_domain(): string {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		if ( '' === $host || filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return $host;
		}
		$parts = array_values( array_filter( explode( '.', $host ), 'strlen' ) );
		if ( count( $parts ) <= 2 ) {
			return $host;
		}
		$two = implode( '.', array_slice( $parts, -2 ) );
		$multi = array( 'co.ke', 'or.ke', 'ac.ke', 'go.ke', 'ne.ke', 'sc.ke', 'co.ug', 'co.tz', 'com.au', 'co.uk' );
		$keep = in_array( $two, $multi, true ) ? 3 : 2;
		return implode( '.', array_slice( $parts, -$keep ) );
	}
}
