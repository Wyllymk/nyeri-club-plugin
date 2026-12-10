<?php
namespace NGB\Rest;

use NGB\Audit\Logger;
use NGB\Auth\Passwordless;
use NGB\Core\Roles;
use NGB\Domain\MemberService;
use NGB\Domain\People;

defined( 'ABSPATH' ) || exit;

final class StaffController extends BaseController {
	public function register(): void {
		$this->route(
			'/staff',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'list' ), 'permission_callback' => array( __CLASS__, 'can_members' ), 'args' => $this->page_args() ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
			)
		);
		$this->route(
			'/staff/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
			)
		);
		$this->route( '/staff/(?P<id>\d+)/invite', array( 'methods' => 'POST', 'callback' => array( $this, 'invite' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ) );
	}

	public function list( \WP_REST_Request $r ) {
		return $this->out( MemberService::list_members( array( 'role' => 'staff', 'q' => $r['q'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function get( \WP_REST_Request $r ) {
		$u = get_userdata( (int) $r['id'] );
		if ( ! $u || ! Roles::is_staff( $u ) ) {
			return $this->fail( 'ngb_missing', 'Staff member not found.', 404 );
		}
		return $this->out( People::user_payload( $u ) );
	}

	public function create( \WP_REST_Request $r ) {
		return $this->out( MemberService::create_staff( $this->body( $r ), $this->user() ), 201 );
	}

	public function update( \WP_REST_Request $r ) {
		return $this->out( MemberService::update_staff( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function invite( \WP_REST_Request $r ) {
		$u = get_userdata( (int) $r['id'] );
		if ( ! $u || ! in_array( Roles::STAFF, (array) $u->roles, true ) ) {
			return $this->fail( 'ngb_missing', 'Staff member not found.', 404 );
		}
		Passwordless::send_invite( $u, 'staff' );
		Logger::log( 'staff.invited', 'user', $u->ID, 'Sent sign in invite to ' . $u->display_name );
		return $this->out( array( 'ok' => true ) );
	}
}
