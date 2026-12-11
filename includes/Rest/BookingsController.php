<?php
namespace NCA\Rest;

use NCA\Domain\BookingService;

defined( 'ABSPATH' ) || exit;

final class BookingsController extends BaseController {
	public function register(): void {
		$this->route( '/bookings', array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ) );
		$this->route(
			'/bookings/(?P<id>\d+)',
			array(
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'cancel' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ),
			)
		);
		$this->route( '/me/bookings', array( 'methods' => 'GET', 'callback' => array( $this, 'mine' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ) );
	}

	public function create( \WP_REST_Request $r ) {
		return $this->out( BookingService::create( $this->body( $r ), $this->user() ), 201 );
	}

	public function update( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		$b  = $this->body( $r );
		$u  = $this->user();
		if ( array_key_exists( 'note', $b ) ) {
			$n = BookingService::set_note( $id, $b['note'], $u );
			if ( is_wp_error( $n ) || ( ! isset( $b['players'] ) && ! isset( $b['time'] ) ) ) {
				return $this->out( $n );
			}
		}
		$override = ! empty( $b['override_limit'] );
		if ( isset( $b['players'] ) ) {
			return $this->out( BookingService::replace_players( $id, (array) $b['players'], $u, $override ) );
		}
		return $this->out( BookingService::move( $id, (string) ( $b['date'] ?? '' ), (string) ( $b['time'] ?? '' ), $u, $override ) );
	}

	public function cancel( \WP_REST_Request $r ) {
		return $this->out( BookingService::cancel( (int) $r['id'], $this->user() ) );
	}

	public function mine() {
		return $this->out( array( 'items' => BookingService::mine( $this->user() ) ) );
	}
}
