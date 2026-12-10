<?php
namespace NGB\Notifications;

use NGB\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Queue {
	private static bool $flush_hooked = false;

	public static function add( array $row ): int {
		global $wpdb;
		$defaults = array(
			'booking_id'    => null,
			'user_id'       => null,
			'reciprocal_id' => null,
			'subject'       => null,
			'payload'       => null,
			'status'        => 'queued',
			'error'         => null,
			'scheduled_at'  => gmdate( 'Y-m-d H:i:s' ),
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		$wpdb->insert( Schema::t( 'notifications' ), array_merge( $defaults, $row ) );
		if ( 'queued' === ( $row['status'] ?? 'queued' ) && ( $row['scheduled_at'] ?? gmdate( 'Y-m-d H:i:s' ) ) <= gmdate( 'Y-m-d H:i:s' ) ) {
			self::flush_soon();
		}
		return (int) $wpdb->insert_id;
	}

	/** Drop reminders that no longer apply. $refs limits it to some players. */
	public static function cancel_pending( int $booking_id, ?array $refs = null, array $events = array( 'reminder', 'back9_reminder' ) ): void {
		global $wpdb;
		$t   = Schema::t( 'notifications' );
		$in  = implode( ',', array_fill( 0, count( $events ), '%s' ) );
		$sql = "UPDATE $t SET status='cancelled', error='booking_changed' WHERE booking_id=%d AND status='queued' AND event IN ($in)";
		$args = array_merge( array( $booking_id ), $events );
		if ( null !== $refs ) {
			$parts = array();
			foreach ( $refs as $r ) {
				if ( 'member' === $r['type'] ) {
					$parts[] = $wpdb->prepare( 'user_id=%d', $r['id'] );
				} else {
					$parts[] = $wpdb->prepare( 'reciprocal_id=%d', $r['id'] );
				}
			}
			if ( ! $parts ) {
				return;
			}
			$sql .= ' AND (' . implode( ' OR ', $parts ) . ')';
		}
		$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB
	}

	public static function due( int $limit ): array {
		global $wpdb;
		$t = Schema::t( 'notifications' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE status='queued' AND scheduled_at <= %s ORDER BY scheduled_at,id LIMIT %d", gmdate( 'Y-m-d H:i:s' ), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( Schema::t( 'notifications' ), $data, array( 'id' => $id ) );
	}

	public static function flush_soon(): void {
		if ( self::$flush_hooked ) {
			return;
		}
		self::$flush_hooked = true;
		add_action(
			'shutdown',
			static function () {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}
				Scheduler::run( 12 );
			}
		);
	}
}
