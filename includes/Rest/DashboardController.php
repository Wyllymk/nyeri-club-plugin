<?php
namespace NGB\Rest;

use NGB\Core\Clock;
use NGB\Database\Schema;
use NGB\Domain\BookingService;

defined( 'ABSPATH' ) || exit;

final class DashboardController extends BaseController {
	public function register(): void {
		$this->route( '/dashboard', array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'is_staff' ) ) );
	}

	public function get() {
		global $wpdb;
		$today = Clock::today();
		$sheet = BookingService::sheet( $today, $this->user() );
		$flights = 0;
		$players = 0;
		$free    = 0;
		$recip   = 0;
		$next    = array();
		$now     = Clock::now()->format( 'H:i' );
		foreach ( $sheet['slots'] as $s ) {
			$players += $s['taken'];
			if ( ! in_array( $s['status'], array( 'past', 'blocked' ), true ) ) {
				$free += $s['free'];
			}
			foreach ( $s['flights'] as $f ) {
				if ( 'front' === $f['nine'] || null === $f['linked'] ) {
					$flights++;
				}
				foreach ( $f['players'] as $p ) {
					if ( 'reciprocal' === $p['type'] ) {
						$recip++;
					}
				}
				if ( $s['time'] >= $now && count( $next ) < 6 ) {
					$next[] = array( 'time' => $s['time'], 'nine' => $f['nine'], 'players' => array_map( static fn( $p ) => array( 'name' => $p['name'], 'type' => $p['type'] ), $f['players'] ) );
				}
			}
		}
		$members = new \WP_User_Query(
			array(
				'role'        => 'club_member',
				'fields'      => 'ID',
				'number'      => 1,
				'count_total' => true,
				'meta_query'  => array( 'relation' => 'OR', array( 'key' => 'ngb_status', 'compare' => 'NOT EXISTS' ), array( 'key' => 'ngb_status', 'value' => 'suspended', 'compare' => '!=' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$n       = Schema::t( 'notifications' );
		$failed  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $n WHERE status='failed' AND created_at > %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		$queued  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $n WHERE status='queued'" ); // phpcs:ignore WordPress.DB
		return $this->out(
			array(
				'date'        => $today,
				'closed'      => $sheet['closed'],
				'flights'     => $flights,
				'players'     => $players,
				'open_spots'  => $free,
				'reciprocal'  => $recip,
				'members'     => (int) $members->get_total(),
				'next'        => $next,
				'sms_failed'  => $failed,
				'queued'      => $queued,
			)
		);
	}
}
