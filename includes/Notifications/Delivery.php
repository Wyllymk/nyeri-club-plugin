<?php
namespace NGB\Notifications;

use NGB\Database\Schema;
use NGB\Notifications\Channels\SmsChannel;

defined( 'ABSPATH' ) || exit;

/** Keeps SMS rows in step with what the provider says. No guesses: only provider words are stored. */
final class Delivery {
	const FINAL = array( 'delivrd', 'delivered', 'undeliv', 'undelivered', 'undeliverable', 'expired', 'rejectd', 'rejected', 'failed', 'deleted', 'cancelled', 'canceled', 'error', 'invalid', 'blocked', 'invalid_phone' );

	public static function apply( string $provider_id, string $status, string $reason = '' ): int {
		global $wpdb;
		return (int) $wpdb->update(
			Schema::t( 'notifications' ),
			array( 'provider_status' => mb_substr( $status, 0, 30 ), 'provider_reason' => $reason ? mb_substr( $reason, 0, 200 ) : null, 'provider_checked_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'provider_message_id' => $provider_id )
		);
	}

	/** Ask the provider about one stored row. */
	public static function check( array $row ): array {
		$r = SmsChannel::gateway()->status( (string) $row['provider_message_id'] );
		if ( $r['ok'] ) {
			self::apply( (string) $row['provider_message_id'], $r['status'], $r['reason'] );
		} else {
			Queue::update( (int) $row['id'], array( 'provider_checked_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}
		return $r;
	}

	/** Cron: look up messages the provider has not finished with. */
	public static function poll( int $limit = 25 ): void {
		global $wpdb;
		$t   = Schema::t( 'notifications' );
		$in  = "'" . implode( "','", self::FINAL ) . "'";
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT * FROM $t WHERE channel='sms' AND provider_message_id IS NOT NULL AND provider_message_id<>'' AND created_at > %s
				 AND (provider_status IS NULL OR LOWER(provider_status) NOT IN ($in))
				 AND (provider_checked_at IS NULL OR provider_checked_at < %s) ORDER BY id LIMIT %d",
				gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', time() - 300 ),
				$limit
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			self::check( $row );
		}
	}
}
