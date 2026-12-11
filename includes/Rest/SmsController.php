<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Security;
use NCA\Core\Settings;
use NCA\Database\Schema;
use NCA\Notifications\Channels\SmsChannel;
use NCA\Notifications\Delivery;
use NCA\Notifications\Gateways\SmsLeopard;
use NCA\Notifications\Queue;

defined( 'ABSPATH' ) || exit;

final class SmsController extends BaseController {
	public function register(): void {
		$this->route( '/sms/balance', array( 'methods' => 'GET', 'callback' => array( $this, 'balance' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ) );
		$this->route( '/sms/test', array( 'methods' => 'POST', 'callback' => array( $this, 'test' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ) );
		$this->route( '/sms/check/(?P<id>\d+)', array( 'methods' => 'POST', 'callback' => array( $this, 'check' ), 'permission_callback' => array( __CLASS__, 'can_logs' ) ) );
		$this->route( '/sms/callback', array( 'methods' => 'POST', 'callback' => array( $this, 'callback' ), 'permission_callback' => array( __CLASS__, 'pub' ) ) );
	}

	public function balance() {
		$b = SmsChannel::gateway()->balance();
		return $b['ok'] ? $this->out( array( 'balance' => $b['balance'], 'currency' => $b['currency'] ) ) : $this->fail( 'nca_sms', $b['error'], 502 );
	}

	public function test( \WP_REST_Request $r ) {
		$phone = Security::phone( (string) ( $this->body( $r )['phone'] ?? '' ) );
		if ( '' === $phone ) {
			return $this->fail( 'nca_invalid', 'Enter a Kenyan number like 0712 345 678.', 422, array( 'fields' => array( 'phone' => 'Enter a Kenyan number like 0712 345 678.' ) ) );
		}
		if ( ! Security::hit( 'sms-test:' . get_current_user_id(), 5, HOUR_IN_SECONDS ) ) {
			return $this->fail( 'nca_limit', 'Test limit reached. Try again in an hour.', 429 );
		}
		$text = 'Nyeri Club Golf: this is a test message from your booking system.';
		$res  = SmsChannel::send_raw( $phone, $text );
		Queue::add(
			array(
				'user_id'             => get_current_user_id(),
				'channel'             => 'sms',
				'event'               => 'test',
				'recipient'           => $phone,
				'message'             => $text,
				'status'              => $res['ok'] ? 'sent' : 'failed',
				'sent_at'             => $res['ok'] ? gmdate( 'Y-m-d H:i:s' ) : null,
				'provider_message_id' => $res['id'] ?: null,
				'provider_status'     => $res['status'] ?: null,
				'provider_checked_at' => $res['ok'] ? gmdate( 'Y-m-d H:i:s' ) : null,
				'error'               => $res['ok'] ? null : $res['error'],
				'attempts'            => 1,
			)
		);
		Logger::log( 'sms.test', 'sms', null, 'Sent a test SMS to ' . substr( $phone, 0, 6 ) . '***' . ( $res['ok'] ? '' : ' (failed)' ) );
		return $res['ok'] ? $this->out( array( 'ok' => true, 'status' => $res['status'] ) ) : $this->fail( 'nca_sms', $res['error'], 502 );
	}

	/** Ask the provider for the delivery report of one logged message. */
	public function check( \WP_REST_Request $r ) {
		global $wpdb;
		$t   = Schema::t( 'notifications' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id=%d AND channel='sms'", (int) $r['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row || empty( $row['provider_message_id'] ) ) {
			return $this->fail( 'nca_missing', 'This message has no provider id to check.', 422 );
		}
		$res = Delivery::check( $row );
		return $res['ok'] ? $this->out( array( 'status' => $res['status'], 'reason' => $res['reason'] ) ) : $this->fail( 'nca_sms', $res['error'], 502 );
	}

	/** Delivery reports pushed by SMS Leopard. The URL carries a secret token. */
	public function callback( \WP_REST_Request $r ) {
		if ( ! hash_equals( SmsLeopard::token(), (string) $r->get_param( 'k' ) ) ) {
			return $this->fail( 'nca_forbidden', 'Not allowed.', 403 );
		}
		$p    = $r->get_json_params();
		$p    = is_array( $p ) && $p ? $p : $r->get_body_params();
		$list = isset( $p['data'] ) && is_array( $p['data'] ) ? $p['data'] : ( isset( $p['id'] ) ? array( $p ) : $p );
		foreach ( $list as $item ) {
			if ( is_array( $item ) && ! empty( $item['id'] ) && ! empty( $item['status'] ) ) {
				Delivery::apply( sanitize_text_field( (string) $item['id'] ), sanitize_text_field( (string) $item['status'] ), sanitize_text_field( (string) ( $item['reason'] ?? '' ) ) );
			}
		}
		return $this->out( array( 'ok' => true ) );
	}
}
