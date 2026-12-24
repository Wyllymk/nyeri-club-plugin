<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Cache;
use NCA\Core\Clock;
use NCA\Database\Schema;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

final class ReservedController extends BaseController {
	public function register(): void {
		$this->route(
			'/reserved',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'list' ), 'permission_callback' => array( __CLASS__, 'is_staff' ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_reserved' ) ),
			)
		);
		$this->route( '/reserved/(?P<id>\d+)', array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete' ), 'permission_callback' => array( __CLASS__, 'can_reserved' ) ) );
	}

	/** All current reserved slots. Cached briefly; writes bump the reserved version. */
	public static function items(): array {
		return Cache::remember(
			'reserved:items:' . Cache::version( 'reserved' ),
			45,
			static function () {
				global $wpdb;
				$t     = Schema::t( 'reserved_slots' );
				$a     = Schema::t( 'reserved_allowed' );
				$rows  = $wpdb->get_results( "SELECT * FROM $t WHERE scope IN ('weekday') OR date_to >= CURDATE() OR (scope='date' AND date_from >= CURDATE()) ORDER BY scope, date_from, weekday, start_time", ARRAY_A ); // phpcs:ignore WordPress.DB
				$links = $wpdb->get_results( "SELECT reserved_id, member_user_id FROM $a", ARRAY_A ); // phpcs:ignore WordPress.DB
				$by    = array();
				$ids   = array();
				foreach ( (array) $links as $l ) {
					$rid = (int) $l['reserved_id'];
					$uid = (int) $l['member_user_id'];
					$by[ $rid ][] = $uid;
					$ids[ $uid ]  = $uid;
				}
				if ( $ids ) {
					cache_users( array_values( $ids ) );
				}
				$out = array();
				foreach ( (array) $rows as $r ) {
					$allowed = array();
					foreach ( $by[ (int) $r['id'] ] ?? array() as $uid ) {
						$u = get_userdata( $uid );
						if ( $u ) {
							$name      = trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name;
							$allowed[] = array( 'id' => $uid, 'name' => $name );
						}
					}
					$out[] = array(
						'id'         => (int) $r['id'],
						'scope'      => $r['scope'],
						'date_from'  => $r['date_from'],
						'date_to'    => $r['date_to'],
						'weekday'    => null === $r['weekday'] ? null : (int) $r['weekday'],
						'start_time' => substr( $r['start_time'], 0, 5 ),
						'end_time'   => substr( $r['end_time'], 0, 5 ),
						'label'      => $r['label'],
						'access'     => $r['access'],
						'allowed'    => $allowed,
					);
				}
				return $out;
			}
		);
	}

	public function list() {
		return $this->out( array( 'items' => self::items() ) );
	}

	public function create( \WP_REST_Request $r ) {
		global $wpdb;
		$b     = $this->body( $r );
		$scope = in_array( $b['scope'] ?? '', array( 'date', 'range', 'weekday' ), true ) ? $b['scope'] : '';
		$e     = array();
		$row   = array(
			'scope'      => $scope,
			'date_from'  => null,
			'date_to'    => null,
			'weekday'    => null,
			'start_time' => '',
			'end_time'   => '',
			'label'      => mb_substr( sanitize_text_field( $b['label'] ?? '' ), 0, 80 ),
			'access'     => ( $b['access'] ?? 'staff' ) === 'members' ? 'members' : 'staff',
			'created_by' => get_current_user_id(),
			'created_at' => current_time( 'mysql' ),
		);
		if ( '' === $scope ) {
			$e['scope'] = 'Pick date, range or weekday.';
		}
		if ( 'date' === $scope || 'range' === $scope ) {
			if ( ! Clock::valid_date( $b['date_from'] ?? '' ) ) {
				$e['date_from'] = 'Pick a start date.';
			} else {
				$row['date_from'] = $b['date_from'];
				$row['date_to']   = 'date' === $scope ? $b['date_from'] : null;
			}
			if ( 'range' === $scope ) {
				if ( ! Clock::valid_date( $b['date_to'] ?? '' ) || ( $row['date_from'] && $b['date_to'] < $row['date_from'] ) ) {
					$e['date_to'] = 'Pick an end date on or after the start.';
				} else {
					$row['date_to'] = $b['date_to'];
				}
			}
		}
		if ( 'weekday' === $scope ) {
			$w = isset( $b['weekday'] ) ? (int) $b['weekday'] : -1;
			if ( $w < 0 || $w > 6 ) {
				$e['weekday'] = 'Pick a weekday.';
			} else {
				$row['weekday'] = $w;
			}
		}
		foreach ( array( 'start_time', 'end_time' ) as $k ) {
			if ( ! Clock::valid_time( $b[ $k ] ?? '' ) ) {
				$e[ $k ] = 'Use a time like 7:00 AM.';
			} else {
				$row[ $k ] = $b[ $k ] . ':00';
			}
		}
		if ( empty( $e['start_time'] ) && empty( $e['end_time'] ) && $row['start_time'] >= $row['end_time'] ) {
			$e['end_time'] = 'The end must come after the start.';
		}
		$allowed = array();
		if ( 'members' === $row['access'] ) {
			foreach ( (array) ( $b['allowed'] ?? array() ) as $uid ) {
				$uid = (int) $uid;
				if ( $uid > 0 && People::member( $uid ) ) {
					$allowed[] = $uid;
				}
			}
			if ( ! $allowed ) {
				$e['allowed'] = 'Pick at least one member, or choose staff only.';
			}
		}
		if ( $e ) {
			return $this->fail( 'nca_invalid', 'Some details need fixing.', 422, array( 'fields' => $e ) );
		}
		$wpdb->insert( Schema::t( 'reserved_slots' ), $row );
		$id = (int) $wpdb->insert_id;
		foreach ( array_unique( $allowed ) as $uid ) {
			$wpdb->insert( Schema::t( 'reserved_allowed' ), array( 'reserved_id' => $id, 'member_user_id' => $uid ) );
		}
		Cache::bump( 'reserved' );
		Cache::bump( 'sheet' );
		Logger::log( 'reserved.created', 'reserved', $id, 'Reserved ' . ( '' !== $row['label'] ? $row['label'] : 'a slot' ), null, array_merge( $row, array( 'allowed' => $allowed ) ) );
		return $this->out( array( 'id' => $id ), 201 );
	}

	public function delete( \WP_REST_Request $r ) {
		global $wpdb;
		$id  = (int) $r['id'];
		$t   = Schema::t( 'reserved_slots' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id=%d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return $this->fail( 'nca_missing', 'Reservation not found.', 404 );
		}
		$wpdb->delete( $t, array( 'id' => $id ) );
		$wpdb->delete( Schema::t( 'reserved_allowed' ), array( 'reserved_id' => $id ) );
		Cache::bump( 'reserved' );
		Cache::bump( 'sheet' );
		Logger::log( 'reserved.removed', 'reserved', $id, 'Removed reservation ' . ( '' !== $row['label'] ? $row['label'] : 'a slot' ), $row, null );
		return $this->out( array( 'ok' => true ) );
	}
}
