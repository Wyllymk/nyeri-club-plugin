<?php
namespace NCA\Rest;

use NCA\Core\Cache;
use NCA\Core\Clock;
use NCA\Database\Schema;
use NCA\Domain\BookingService;
use NCA\Domain\Guests;
use NCA\Domain\Visits;

defined( 'ABSPATH' ) || exit;

final class DashboardController extends BaseController {
	public function register(): void {
		$this->route( '/dashboard', array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'is_staff' ) ) );
	}

	public function get() {
		$key = 'dashboard:' . Clock::today() . ':' . get_current_user_id() . ':' . Cache::version( 'dashboard' );
		return $this->out( Cache::remember( $key, 30, array( $this, 'build' ) ) );
	}

	/** Built once per 30 seconds per user. Any write bumps the version in Logger::log(). */
	public function build(): array {
		global $wpdb;
		$today = Clock::today();
		$sheet = \NCA\Core\Modules::enabled( 'golf' ) ? BookingService::sheet( $today, $this->user() ) : array( 'slots' => array(), 'closed' => false, 'capacity' => 4 );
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
		$active_members = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} r ON r.user_id = u.ID AND r.meta_key = %s AND r.meta_value LIKE %s LEFT JOIN {$wpdb->usermeta} s ON s.user_id = u.ID AND s.meta_key = %s WHERE (s.meta_value IS NULL OR s.meta_value <> %s)",
				$wpdb->prefix . 'capabilities',
				'%"member"%',
				'nca_status',
				'suspended'
			)
		); // phpcs:ignore WordPress.DB
		// Visitors: the same day, counted in one place with golf.
		$v      = array( 'expected' => 0, 'inside' => 0, 'waiting' => 0, 'unapproved' => 0, 'suppliers' => 0, 'reciprocal' => 0, 'stays' => 0, 'register' => 0 );
		$visits = array();
		if ( current_user_can( 'nca_view_visitors' ) ) {
			$roster = Visits::roster( $today );
			foreach ( $roster as $row ) {
				++$v['expected'];
				if ( $row['in'] && ! $row['out'] ) {
					++$v['inside'];
				} elseif ( ! $row['out'] ) {
					++$v['waiting'];
				}
				if ( 'guest' === $row['kind'] && 'unapproved' === $row['status'] ) {
					++$v['unapproved'];
				}
				if ( 'supplier' === $row['kind'] ) {
					++$v['suppliers'];
				}
				if ( 'reciprocal' === $row['kind'] ) {
					++$v['reciprocal'];
				}
				if ( 'stay' === $row['kind'] ) {
					++$v['stays'];
				}
				if ( count( $visits ) < 8 ) {
					$visits[] = array(
						'id'     => $row['id'],
						'kind'   => $row['kind'],
						'name'   => $row['name'],
						'detail' => $row['detail'],
						'status' => $row['status'],
						'in'     => (bool) $row['in'],
						'out'    => (bool) $row['out'],
					);
				}
			}
			$v['register'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Guests::table() . " WHERE status = 'active'" ); // phpcs:ignore WordPress.DB
		}

		$n       = Schema::t( 'notifications' );
		$failed  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $n WHERE status='failed' AND created_at > %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		$queued  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $n WHERE status='queued'" ); // phpcs:ignore WordPress.DB
		return array(
			'date'        => $today,
			'closed'      => $sheet['closed'],
			'flights'     => $flights,
			'players'     => $players,
			'open_spots'  => $free,
			'reciprocal'  => $recip,
			'members'     => $active_members,
			'next'        => $next,
			'visitors'    => $v,
			'roster'      => $visits,
			'sms_failed'  => $failed,
			'queued'      => $queued,
		);
	}
}
