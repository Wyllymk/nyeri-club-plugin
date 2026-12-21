<?php
namespace NCA\Rest;

use NCA\Core\Clock;
use NCA\Domain\Reciprocation;

defined( 'ABSPATH' ) || exit;

/** Reciprocating clubs, their members and their visits. */
final class ClubsController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$this->route(
			'/clubs',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'clubs' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => array_merge( $this->page_args(), array( 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'active', 'suspended', 'banned' ) ) ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create_club' ), 'permission_callback' => array( __CLASS__, 'can_reciprocal' ) ),
			)
		);
		$this->route(
			'/clubs/(?P<id>\d+)',
			array(
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update_club' ), 'permission_callback' => array( __CLASS__, 'can_reciprocal' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete_club' ), 'permission_callback' => array( __CLASS__, 'can_reciprocal' ) ),
			)
		);
		$this->route(
			'/clubs-bootstrap',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'bootstrap' ),
				'permission_callback' => array( __CLASS__, 'can_view_visitors' ),
				'args'                => array_merge(
					$this->page_args(),
					array(
						'status'          => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'active', 'suspended', 'banned' ) ),
						'visits_page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint' ),
						'visits_per_page' => array( 'type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 50, 'sanitize_callback' => 'absint' ),
					)
				),
			)
		);
		$this->route(
			'/club-members',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'members' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => array_merge( $this->page_args(), array( 'club_id' => array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint' ) ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create_member' ), 'permission_callback' => array( __CLASS__, 'can_reciprocal' ) ),
			)
		);
		$this->route(
			'/club-members/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'member' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update_member' ), 'permission_callback' => array( __CLASS__, 'can_reciprocal' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete_member' ), 'permission_callback' => array( __CLASS__, 'can_reciprocal' ) ),
			)
		);
		$this->route(
			'/club-visits',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'visits' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => array_merge( $this->page_args(), array( 'q' => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ), 'date' => $date, 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'approved', 'cancelled', 'completed' ) ) ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create_visit' ), 'permission_callback' => array( __CLASS__, 'can_register_visits' ) ),
			)
		);
		foreach ( array( 'signin' => true, 'signout' => false ) as $path => $in ) {
			$this->route( '/club-visits/(?P<id>\d+)/' . $path, array( 'methods' => 'POST', 'callback' => function ( \WP_REST_Request $r ) use ( $in ) {
				if ( $e = $this->limit( 'desk_punch', 60 ) ) {
					return $e;
				}
				$b = $this->body( $r );
				return $this->out( Reciprocation::punch( (int) $r['id'], $in, $this->user(), (string) ( $b['id_number'] ?? '' ) ) );
			}, 'permission_callback' => array( __CLASS__, 'can_desk' ) ) );
		}
	}

	public function clubs( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::list_clubs( array( 'q' => $r['q'], 'status' => $r['status'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	/** The Clubs page in one request: the club list and the first page of reciprocal visits. */
	public function bootstrap( \WP_REST_Request $r ) {
		return $this->out(
			array(
				'clubs'  => Reciprocation::list_clubs( array( 'q' => $r['q'], 'status' => $r['status'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ),
				'visits' => Reciprocation::list_visits( array( 'q' => '', 'date' => '', 'status' => '', 'page' => $r['visits_page'], 'per_page' => $r['visits_per_page'] ) ),
			)
		);
	}

	public function create_club( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::save_club( 0, $this->body( $r ), $this->user() ), 201 );
	}

	public function update_club( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::save_club( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function delete_club( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::delete_club( (int) $r['id'], $this->user() ) );
	}

	public function members( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::list_members( array( 'q' => $r['q'], 'club_id' => $r['club_id'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function member( \WP_REST_Request $r ) {
		$m = Reciprocation::member( (int) $r['id'] );
		if ( ! $m ) {
			return $this->fail( 'nca_missing', 'Reciprocal member not found.', 404 );
		}
		$out                  = Reciprocation::member_payload( $m );
		$out['history']       = Reciprocation::member_visits( (int) $m['id'], 50 );
		$out['casual_usage']  = Reciprocation::casual_usage( (int) $m['id'] );
		return $this->out( $out );
	}

	public function create_member( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::save_member( 0, $this->body( $r ), $this->user() ), 201 );
	}

	public function update_member( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::save_member( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function delete_member( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::delete_member( (int) $r['id'], $this->user() ) );
	}

	public function visits( \WP_REST_Request $r ) {
		return $this->out( Reciprocation::list_visits( array( 'q' => $r['q'], 'date' => $r['date'], 'status' => $r['status'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function create_visit( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'visit_write' ) ) {
			return $e;
		}
		$b = $this->body( $r );
		return $this->out( Reciprocation::register_visit( (int) ( $b['member_id'] ?? 0 ), $b, $this->user() ), 201 );
	}
}
