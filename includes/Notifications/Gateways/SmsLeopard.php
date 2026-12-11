<?php
namespace NCA\Notifications\Gateways;

use NCA\Core\Secrets;
use NCA\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * SMS Leopard. Docs: https://docs.smsleopard.com/
 * Basic auth with API key and secret. Keys come from Settings (stored encrypted)
 * or from NCA_SMSLEOPARD_KEY and NCA_SMSLEOPARD_SECRET in wp-config.php, which win.
 * Statuses are the provider's own. Nothing here guesses.
 */
final class SmsLeopard implements GatewayInterface {
	const BASE   = 'https://api.smsleopard.com/v1';
	const TEST   = 'SMS_Leopard';
	const REJECT = array( 'invalid_phone', 'invalid_number', 'failed', 'rejected', 'rejectd', 'error', 'invalid', 'blocked' );

	private function key(): string {
		return defined( 'NCA_SMSLEOPARD_KEY' ) && NCA_SMSLEOPARD_KEY ? (string) NCA_SMSLEOPARD_KEY : Secrets::get( 'sms_key' );
	}

	private function secret(): string {
		return defined( 'NCA_SMSLEOPARD_SECRET' ) && NCA_SMSLEOPARD_SECRET ? (string) NCA_SMSLEOPARD_SECRET : Secrets::get( 'sms_secret' );
	}

	public function configured(): bool {
		return '' !== $this->key() && '' !== $this->secret();
	}

	/** @return array|\WP_Error decoded body */
	private function call( string $method, string $path, ?array $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $this->key() . ':' . $this->secret() ), 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::BASE . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = is_array( $json ) && ! empty( $json['message'] ) ? (string) $json['message'] : 'The provider answered HTTP ' . $code . '.';
			return new \WP_Error( 'http_' . $code, $msg );
		}
		return is_array( $json ) ? $json : array();
	}

	/** Leopard refuses a whole send for characters outside GSM-7. */
	public static function gsm( string $m ): string {
		$m = strtr( $m, array( '—' => '-', '–' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '…' => '...', '•' => '-', '·' => '-', "\u{00A0}" => ' ', "\u{200B}" => '' ) );
		if ( function_exists( 'iconv' ) ) {
			$t = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $m ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$m = $t ? $t : $m;
		}
		return (string) preg_replace( '/[^\x20-\x7E\r\n]/', '', $m );
	}

	private function explain( string $e ): string {
		$l = strtolower( $e );
		if ( false !== strpos( $l, 'no valid recipients' ) ) {
			return 'The provider refused the message: no valid recipients. Check the phone number, then the message text. Nothing was charged.';
		}
		if ( false !== strpos( $l, 'sender id' ) ) {
			return 'The provider does not know this sender name (' . $e . '). Use an approved sender name from your SMS Leopard dashboard.';
		}
		if ( false !== strpos( $l, 'insufficient' ) || false !== strpos( $l, 'balance' ) ) {
			return 'The provider refused the message for lack of credit (' . $e . '). Top up the SMS balance.';
		}
		return $e;
	}

	/** Delivery callbacks only work when the site is reachable from the internet. */
	private function callback(): array {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_ssl() || preg_match( '/(\.site|\.local|\.test|\.localhost|localhost)$/', $host ) || filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array();
		}
		return array(
			'status_url'    => add_query_arg( 'k', self::token(), rest_url( 'nyeri-club/v1/sms/callback' ) ),
			'status_secret' => substr( Security::hash( 'sms-secret' ), 0, 32 ),
		);
	}

	public static function token(): string {
		return substr( Security::hash( 'sms-callback' ), 0, 32 );
	}

	public function send( string $to, string $message, string $sender ): array {
		$fail = static fn( string $e ) => array( 'ok' => false, 'id' => '', 'status' => '', 'error' => $e );
		if ( ! $this->configured() ) {
			return $fail( 'SMS Leopard keys are not set. Add them under Settings, SMS Leopard.' );
		}
		$body = array_merge(
			array( 'source' => '' !== $sender ? $sender : self::TEST, 'message' => self::gsm( $message ), 'destination' => array( array( 'number' => ltrim( $to, '+' ) ) ) ),
			$this->callback()
		);
		$r = $this->call( 'POST', '/sms/send', $body );
		if ( is_wp_error( $r ) && 0 !== strpos( (string) $r->get_error_code(), 'http_' ) ) { // network failure: retry once
			sleep( 1 );
			$r = $this->call( 'POST', '/sms/send', $body );
		}
		if ( is_wp_error( $r ) ) {
			return $fail( $this->explain( $r->get_error_message() ) );
		}
		if ( empty( $r['success'] ) ) {
			return $fail( $this->explain( (string) ( $r['message'] ?? 'The provider did not accept the message.' ) ) );
		}
		$rc     = $r['recipients'][0] ?? array();
		$status = trim( (string) ( $rc['status'] ?? '' ) );
		$id     = trim( (string) ( $rc['id'] ?? '' ) );
		// A refused number still returns success with no message id. Never log that as pending.
		if ( '' === $id || in_array( strtolower( $status ), self::REJECT, true ) ) {
			return $fail( 'The provider rejected ' . ( $rc['number'] ?? $to ) . ' (' . ( '' !== $status ? $status : 'no message id' ) . '). Check the number and the sender name.' );
		}
		return array( 'ok' => true, 'id' => $id, 'status' => $status, 'error' => '' );
	}

	public function status( string $id ): array {
		$none = static fn( string $e ) => array( 'ok' => false, 'status' => '', 'reason' => '', 'error' => $e );
		if ( ! $this->configured() || '' === $id ) {
			return $none( 'Not configured.' );
		}
		$r = $this->call( 'GET', '/delivery_reports/' . rawurlencode( $id ) );
		if ( is_wp_error( $r ) ) {
			return $none( $r->get_error_message() );
		}
		$e = isset( $r['data'] ) && is_array( $r['data'] ) ? $r['data'] : $r;
		$s = trim( (string) ( $e['status'] ?? $e['Status'] ?? '' ) );
		return '' === $s ? $none( 'The provider has no report yet.' ) : array( 'ok' => true, 'status' => $s, 'reason' => trim( (string) ( $e['reason'] ?? '' ) ), 'error' => '' );
	}

	public function balance(): array {
		if ( ! $this->configured() ) {
			return array( 'ok' => false, 'balance' => null, 'currency' => '', 'error' => 'Keys are not set.' );
		}
		$r = $this->call( 'GET', '/balance' );
		if ( is_wp_error( $r ) ) {
			return array( 'ok' => false, 'balance' => null, 'currency' => '', 'error' => $r->get_error_message() );
		}
		$e = isset( $r['data'] ) && is_array( $r['data'] ) ? $r['data'] : $r;
		$b = $e['balance'] ?? $e['Balance'] ?? $e['credits'] ?? null;
		return array( 'ok' => null !== $b, 'balance' => null === $b ? null : (float) $b, 'currency' => (string) ( $e['currency'] ?? 'KES' ), 'error' => null === $b ? 'No balance in the reply.' : '' );
	}
}
