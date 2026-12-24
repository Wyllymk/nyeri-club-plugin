<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Cache;
use NCA\Core\Clock;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class BlocksController extends BaseController {
	public function register(): void {
		$this->route(
			'/blocks',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'list' ), 'permission_callback' => array( __CLASS__, 'is_staff' ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_reserved' ) ),
			)
		);
		$this->route( '/blocks/(?P<id>\d+)', array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete' ), 'permission_callback' => array( __CLASS__, 'can_reserved' ) ) );
	}

	/** Upcoming blocked times, shared by the blocks route and the Settings page load. Cached briefly; writes bump the blocks version. */
	public static function items( string $from = '' ): array {
		$from = Clock::valid_date( $from ) ? $from : Clock::today();
		return Cache::remember(
			'blocks:items:' . $from . ':' . Cache::version( 'blocks' ),
			45,
			static function () use ( $from ) {
				global $wpdb;
				$t    = Schema::t( 'blocks' );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,block_date,start_time,end_time,reason FROM $t WHERE block_date >= %s ORDER BY block_date,start_time LIMIT 200", $from ), ARRAY_A ); // phpcs:ignore WordPress.DB
				foreach ( $rows as &$x ) {
					$x['start_time'] = substr( $x['start_time'], 0, 5 );
					$x['end_time']   = substr( $x['end_time'], 0, 5 );
				}
				unset( $x );
				return (array) $rows;
			}
		);
	}

	public function list( \WP_REST_Request $r ) {
		return $this->out( array( 'items' => self::items( (string) ( $r['from'] ?? '' ) ) ) );
	}

	public function create( \WP_REST_Request $r ) {
		global $wpdb;
		$b = $this->body( $r );
		$e = array();
		if ( ! Clock::valid_date( $b['date'] ?? '' ) ) {
			$e['date'] = 'Pick a date.';
		}
		foreach ( array( 'start_time', 'end_time' ) as $k ) {
			if ( ! Clock::valid_time( $b[ $k ] ?? '' ) ) {
				$e[ $k ] = 'Use a time like 7:00 AM.';
			}
		}
		if ( ! $e && $b['start_time'] >= $b['end_time'] ) {
			$e['end_time'] = 'The end must come after the start.';
		}
		$reason = mb_substr( sanitize_text_field( $b['reason'] ?? '' ), 0, 160 );
		if ( '' === $reason ) {
			$e['reason'] = 'Give a reason, like Course maintenance.';
		}
		if ( $e ) {
			return $this->fail( 'nca_invalid', 'Some details need fixing.', 422, array( 'fields' => $e ) );
		}
		$row = array(
			'block_date' => $b['date'],
			'start_time' => $b['start_time'] . ':00',
			'end_time'   => $b['end_time'] . ':00',
			'reason'     => $reason,
			'created_by' => get_current_user_id(),
			'created_at' => current_time( 'mysql' ),
		);
		$wpdb->insert( Schema::t( 'blocks' ), $row );
		$id = (int) $wpdb->insert_id;
		Cache::bump( 'blocks' );
		Cache::bump( 'sheet' );
		Logger::log( 'block.created', 'block', $id, 'Blocked ' . $b['date'] . ' ' . $b['start_time'] . ' to ' . $b['end_time'] . ': ' . $reason, null, $row );
		$bt       = Schema::t( 'bookings' );
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $bt WHERE status='booked' AND booking_date=%s AND start_time >= %s AND start_time < %s", $b['date'], $row['start_time'], $row['end_time'] ) ); // phpcs:ignore WordPress.DB
		return $this->out( array( 'id' => $id, 'existing' => $existing ), 201 );
	}

	public function delete( \WP_REST_Request $r ) {
		global $wpdb;
		$id  = (int) $r['id'];
		$t   = Schema::t( 'blocks' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id=%d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return $this->fail( 'nca_missing', 'Block not found.', 404 );
		}
		$wpdb->delete( $t, array( 'id' => $id ) );
		Cache::bump( 'blocks' );
		Cache::bump( 'sheet' );
		Logger::log( 'block.removed', 'block', $id, 'Removed block on ' . $row['block_date'], $row, null );
		return $this->out( array( 'ok' => true ) );
	}
}
