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
		return $this->out( self::page_data() );
	}

	/** Built once per 30 seconds per user. Any write bumps the version in Logger::log(). */
	public static function page_data(): array {
		$key = 'dashboard:' . Clock::today() . ':' . get_current_user_id() . ':' . Cache::version( 'dashboard' );
		return Cache::remember( $key, 30, static fn() => self::build_for( wp_get_current_user() ) );
	}

	public function build(): array {
		return self::build_for( $this->user() );
	}

	private static function build_for( \WP_User $user ): array {
		global $wpdb;
		$today = Clock::today();
		$golf  = \NCA\Core\Modules::enabled( 'golf' );
		$sum   = $golf ? BookingService::summary( $today, $user ) : array( 'closed' => false, 'flights' => 0, 'players' => 0, 'open_spots' => 0, 'reciprocal' => 0, 'next' => array() );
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
		if ( $user->has_cap( 'nca_view_visitors' ) ) {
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
			'closed'      => $sum['closed'],
			'flights'     => $sum['flights'],
			'players'     => $sum['players'],
			'open_spots'  => $sum['open_spots'],
			'reciprocal'  => $sum['reciprocal'],
			'members'     => $active_members,
			'next'        => $sum['next'],
			'visitors'    => $v,
			'roster'      => $visits,
			'sms_failed'  => $failed,
			'queued'      => $queued,
		);
	}
}
