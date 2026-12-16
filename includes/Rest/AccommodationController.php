<?php
namespace NCA\Rest;

use NCA\Core\Clock;
use NCA\Domain\Accommodation;

defined( 'ABSPATH' ) || exit;

final class AccommodationController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$this->route(
			'/accommodation/guests',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'guests' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => $this->page_args() ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'save_guest' ), 'permission_callback' => array( __CLASS__, 'can_accommodation' ) ),
			)
		);
		$this->route(
			'/accommodation/guests/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'guest' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update_guest' ), 'permission_callback' => array( __CLASS__, 'can_accommodation' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete_guest' ), 'permission_callback' => array( __CLASS__, 'can_accommodation' ) ),
			)
		);
		$this->route(
			'/accommodation/stays',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'stays' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => array_merge( $this->page_args(), array( 'date' => $date, 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'approved', 'unapproved', 'cancelled', 'completed' ) ) ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'save_stay' ), 'permission_callback' => array( __CLASS__, 'can_accommodation' ) ),
			)
		);
		$this->route( '/accommodation/stays/(?P<id>\d+)', array( 'methods' => 'PATCH', 'callback' => array( $this, 'update_stay' ), 'permission_callback' => array( __CLASS__, 'can_accommodation' ) ) );
		$this->route(
			'/accommodation/stays/(?P<id>\d+)/punch',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'punch' ),
				'permission_callback' => array( __CLASS__, 'can_desk' ),
				'args'                => array( 'action' => array( 'type' => 'string', 'required' => true, 'enum' => array( 'in', 'out', 'away', 'back' ) ) ),
			)
		);
	}

	public function guests( \WP_REST_Request $r ) {
		return $this->out( Accommodation::list_guests( array( 'q' => $r['q'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	/** One overnight guest, with their stays. */
	public function guest( \WP_REST_Request $r ) {
		global $wpdb;
		$g = Accommodation::guest( (int) $r['id'] );
		if ( ! $g ) {
			return $this->fail( 'nca_missing', 'Guest not found.', 404 );
		}
		$out            = Accommodation::guest_payload( $g );
		$t              = Accommodation::stays();
		$rows           = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE guest_id = %d ORDER BY check_in_date DESC, id DESC LIMIT 20", (int) $r['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$out['history'] = array();
		foreach ( $rows ?: array() as $s ) {
			$out['history'][] = array( 'id' => (int) $s['id'], 'date' => (string) $s['check_in_date'], 'time' => '', 'status' => (string) $s['status'] );
		}
		return $this->out( $out );
	}

	public function save_guest( \WP_REST_Request $r ) {
		return $this->out( Accommodation::save_guest( 0, $this->body( $r ), $this->user() ), 201 );
	}

	public function update_guest( \WP_REST_Request $r ) {
		return $this->out( Accommodation::save_guest( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function delete_guest( \WP_REST_Request $r ) {
		return $this->out( Accommodation::delete_guest( (int) $r['id'], $this->user() ) );
	}

	public function stays( \WP_REST_Request $r ) {
		return $this->out( Accommodation::list_stays( array( 'q' => $r['q'], 'status' => $r['status'], 'date' => $r['date'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function save_stay( \WP_REST_Request $r ) {
		return $this->out( Accommodation::save_stay( 0, $this->body( $r ), $this->user() ), 201 );
	}

	public function update_stay( \WP_REST_Request $r ) {
		return $this->out( Accommodation::save_stay( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function punch( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'desk_punch', 60 ) ) {
			return $e;
		}
		$b = $this->body( $r );
		$action = (string) ( $b['action'] ?? $r['action'] );
		return $this->out( Accommodation::punch( (int) $r['id'], $action, $this->user(), (string) ( $b['id_number'] ?? '' ) ) );
	}
}
