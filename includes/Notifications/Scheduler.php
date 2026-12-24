<?php
namespace NCA\Notifications;

use NCA\Audit\Logger;
use NCA\Core\Settings;
use NCA\Database\Schema;
use NCA\Domain\Accommodation;
use NCA\Domain\People;
use NCA\Notifications\Channels\EmailChannel;
use NCA\Notifications\Channels\SmsChannel;

defined( 'ABSPATH' ) || exit;

final class Scheduler {
	const HOOK = 'nca_process_queue';

	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedules( array $s ): array {
		$s['nca_five_minutes'] = array( 'interval' => 300, 'display' => 'Every 5 minutes' );
		return $s;
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'nca_five_minutes', self::HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function cron(): void {
		self::run( 40 );
		Delivery::poll( 25 );
		Accommodation::auto_checkout();
		if ( get_transient( 'nca_purged' ) === false ) {
			set_transient( 'nca_purged', 1, DAY_IN_SECONDS );
			Logger::purge();
		}
	}

	public static function run( int $limit = 40 ): void {
		if ( get_transient( 'nca_queue_lock' ) ) {
			return;
		}
		set_transient( 'nca_queue_lock', 1, 120 );
		foreach ( Queue::due( $limit ) as $row ) {
			self::process( $row );
		}
		delete_transient( 'nca_queue_lock' );
	}

	private static function process( array $row ): void {
		global $wpdb;
		$id = (int) $row['id'];

		// Re-check at send time. Things change between booking and tee off.
		$skip = '';
		$n    = Settings::group( 'notifications' );
		if ( ! $n[ $row['channel'] . '_enabled' ] ) {
			$skip = 'channel_off';
		} elseif ( 'sms' === $row['channel'] && ! SmsChannel::gateway()->configured() ) {
			$skip = 'no_provider';
		} elseif ( $row['user_id'] ) {
			$m = People::member( (int) $row['user_id'] );
			if ( ! $m || 'suspended' === $m['status'] ) {
				$skip = 'inactive';
			} elseif ( 'sms' === $row['channel'] ? $m['optout_sms'] : $m['optout_email'] ) {
				$skip = 'opted_out';
			}
		}
		if ( ! $skip && in_array( $row['event'], array( 'reminder', 'back9_reminder' ), true ) && $row['booking_id'] ) {
			$b  = Schema::t( 'bookings' );
			$p  = Schema::t( 'booking_players' );
			$ok = $row['user_id']
				? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $b b JOIN $p p ON p.booking_id=b.id WHERE b.id=%d AND b.status='booked' AND p.member_user_id=%d", $row['booking_id'], $row['user_id'] ) ) // phpcs:ignore WordPress.DB
				: $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $b b JOIN $p p ON p.booking_id=b.id WHERE b.id=%d AND b.status='booked' AND p.reciprocal_id=%d", $row['booking_id'], $row['reciprocal_id'] ) ); // phpcs:ignore WordPress.DB
			if ( ! (int) $ok ) {
				$skip = 'booking_changed';
			}
		}
		if ( $skip ) {
			Queue::update( $id, array( 'status' => 'skipped', 'error' => $skip ) );
			return;
		}

		$res = 'sms' === $row['channel'] ? SmsChannel::send( $row ) : EmailChannel::send( $row );
		if ( $res['ok'] ) {
			Queue::update( $id, array( 'status' => 'sent', 'sent_at' => gmdate( 'Y-m-d H:i:s' ), 'provider_message_id' => $res['id'] ?: null, 'provider_status' => $res['status'] ?? null, 'provider_checked_at' => 'sms' === $row['channel'] ? gmdate( 'Y-m-d H:i:s' ) : null, 'attempts' => (int) $row['attempts'] + 1, 'error' => null ) );
			return;
		}
		$attempts = (int) $row['attempts'] + 1;
		if ( $attempts < 3 ) {
			Queue::update( $id, array( 'attempts' => $attempts, 'error' => $res['error'], 'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 600 ) ) );
		} else {
			Queue::update( $id, array( 'status' => 'failed', 'attempts' => $attempts, 'error' => $res['error'] ) );
		}
	}
}
