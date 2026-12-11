<?php
namespace NCA\Notifications\Channels;

use NCA\Core\Settings;
use NCA\Notifications\Gateways\GatewayInterface;
use NCA\Notifications\Gateways\SmsLeopard;

defined( 'ABSPATH' ) || exit;

final class SmsChannel {
	public static function gateway(): GatewayInterface {
		return apply_filters( 'nca_sms_gateway', new SmsLeopard() );
	}

	private static function sender(): string {
		return (string) Settings::get( 'sms.sender_name', 'NYERICLUB' );
	}

	public static function send( array $row ): array {
		return self::gateway()->send( $row['recipient'], $row['message'], self::sender() );
	}

	public static function send_raw( string $to, string $message ): array {
		return self::gateway()->send( $to, $message, self::sender() );
	}
}
