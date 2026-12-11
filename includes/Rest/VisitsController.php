<?php
namespace NCA\Rest;

use NCA\Core\Clock;
use NCA\Domain\Db;
use NCA\Domain\Visits;

defined( 'ABSPATH' ) || exit;

final class VisitsController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$this->route(
			'/visits',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list' ),
					'permission_callback' => array( __CLASS__, 'can_view_visitors' ),
					'args'                => array_merge( $this->page_args(), array( 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'approved', 'unapproved', 'cancelled', 'completed' ) ), 'date' => $date, 'from' => $date, 'to' => $date ) ),
				),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_register_visits' ) ),
			)
		);
		$this->route(
			'/visits/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'can_register_visits' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'cancel' ), 'permission_callback' => array( __CLASS__, 'can_register_visits' ) ),
			)
		);
		foreach ( array(
			'signin'  => 'sign_in',
			'signout' => 'sign_out',
			'cancel'  => 'cancel',
			'approve' => 'approve',
		) as $path => $method ) {
			$this->route( '/visits/(?P<id>\d+)/' . $path, array( 'methods' => 'POST', 'callback' => array( $this, $method ), 'permission_callback' => array( __CLASS__, 'can_desk' ) ) );
		}
		$this->route( '/desk/roster', array( 'methods' => 'GET', 'callback' => array( $this, 'roster' ), 'permission_callback' => array( __CLASS__, 'can_desk' ), 'args' => array( 'date' => $date ) ) );
		$this->route( '/desk/summary', array( 'methods' => 'GET', 'callback' => array( $this, 'summary' ), 'permission_callback' => array( __CLASS__, 'can_desk' ) ) );
		// A member's own guests and visits.
		$this->route(
			'/me/visits',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'mine' ), 'permission_callback' => array( __CLASS__, 'can_book' ), 'args' => array_merge( $this->page_args(), array( 'from' => $date, 'to' => $date ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create_mine' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ),
			)
		);
		$this->route( '/me/visits/(?P<id>\d+)', array( 'methods' => 'DELETE', 'callback' => array( $this, 'cancel_mine' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ) );
		$this->route(
			'/me/guests',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'my_guests' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'add_my_guest' ), 'permission_callback' => array( __CLASS__, 'can_book' ) ),
			)
		);
	}

	/** A member adds a guest of their own. */
	public function add_my_guest( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'guest_write', 20 ) ) {
			return $e;
		}
		$b             = $this->body( $r );
		$b['status']   = \NCA\Domain\Guests::ACTIVE;
		$b['notes']    = '';
		return $this->out( \NCA\Domain\Guests::create( $b, $this->user() ), 201 );
	}

	/** Visits this member hosts. */
	public function mine( \WP_REST_Request $r ) {
		return $this->out(
			Visits::list(
				array(
					'host'     => get_current_user_id(),
					'from'     => $r['from'],
					'to'       => $r['to'],
					'page'     => $r['page'],
					'per_page' => $r['per_page'] ?: 50,
				)
			)
		);
	}

	/** A member registers a visit and hosts the guest themselves. */
	public function create_mine( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'visit_write', 20 ) ) {
			return $e;
		}
		$b    = $this->body( $r );
		$user = $this->user();
		$gid  = (int) ( $b['guest_id'] ?? 0 );
		if ( ! $gid || ! \NCA\Domain\Guests::is_owned( $gid, $user->ID ) ) {
			return $this->fail( 'nca_invalid', 'Pick one of your guests.', 422, array( 'fields' => array( 'guest_id' => 'Pick one of your guests.' ) ) );
		}
		$b['guest_id'] = $gid;
		$b['host_id']  = $user->ID;
		$b['courtesy'] = '';
		return $this->out( Visits::register( $b, $user ), 201 );
	}

	public function cancel_mine( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		if ( ! Visits::owns( $id, $this->user() ) ) {
			return $this->fail( 'nca_forbidden', 'That visit is not yours.', 403 );
		}
		$v = Visits::find( $id );
		if ( $v && $v['visit_date'] < Db::today() ) {
			return $this->fail( 'nca_state', 'A past visit cannot be cancelled.', 409 );
		}
		return $this->out( Visits::cancel( $id, $this->user() ) );
	}

	/** Guests this member added or hosted before. */
	public function my_guests() {
		return $this->out( array( 'items' => \NCA\Domain\Guests::mine( get_current_user_id() ) ) );
	}

	public function list( \WP_REST_Request $r ) {
		return $this->out( Visits::list( array( 'q' => $r['q'], 'status' => $r['status'], 'date' => $r['date'], 'from' => $r['from'], 'to' => $r['to'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function get( \WP_REST_Request $r ) {
		$v = Visits::find( (int) $r['id'] );
		if ( ! $v ) {
			return $this->fail( 'nca_missing', 'Visit not found.', 404 );
		}
		return $this->out( Visits::payload( $v ) );
	}

	public function create( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'visit_write' ) ) {
			return $e;
		}
		return $this->out( Visits::register( $this->body( $r ), $this->user() ), 201 );
	}

	public function update( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'visit_write' ) ) {
			return $e;
		}
		return $this->out( Visits::update( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function sign_in( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'desk_punch', 60 ) ) {
			return $e;
		}
		$b = $this->body( $r );
		return $this->out( Visits::sign_in( (int) $r['id'], (string) ( $b['id_number'] ?? '' ), $this->user() ) );
	}

	public function sign_out( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'desk_punch', 60 ) ) {
			return $e;
		}
		return $this->out( Visits::sign_out( (int) $r['id'], $this->user() ) );
	}

	public function cancel( \WP_REST_Request $r ) {
		return $this->out( Visits::cancel( (int) $r['id'], $this->user() ) );
	}

	public function approve( \WP_REST_Request $r ) {
		return $this->out( Visits::approve( (int) $r['id'], $this->user() ) );
	}

	public function roster( \WP_REST_Request $r ) {
		$date = $r['date'] ?: Db::today();
		return $this->out( array( 'date' => $date, 'items' => Visits::roster( $date ) ) );
	}

	/** The desk header: who is expected, who is inside, who is late. */
	public function summary() {
		$date  = Db::today();
		$items = Visits::roster( $date );
		$ins   = 0;
		$out   = 0;
		$wait  = 0;
		foreach ( $items as $i ) {
			if ( $i['in'] && ! $i['out'] ) {
				++$ins;
			} elseif ( $i['out'] ) {
				++$out;
			} else {
				++$wait;
			}
		}
		return $this->out(
			array(
				'date'         => $date,
				'expected'     => count( $items ),
				'inside'       => $ins,
				'signed_out'   => $out,
				'waiting'      => $wait,
				'unapproved'   => count( array_filter( $items, static fn( $i ) => 'guest' === $i['kind'] && 'unapproved' === $i['status'] ) ),
			)
		);
	}
}
