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
