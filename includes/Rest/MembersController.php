<?php
namespace NCA\Rest;

use NCA\Auth\Passwordless;
use NCA\Audit\Logger;
use NCA\Domain\MemberService;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

final class MembersController extends BaseController {
	public function register(): void {
		$this->route(
			'/members',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list' ),
					'permission_callback' => array( __CLASS__, 'is_staff' ),
					'args'                => array_merge( $this->page_args(), array( 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'active', 'suspended' ) ) ) ),
				),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
			)
		);
		$this->route(
			'/members/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'is_staff' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete' ), 'permission_callback' => array( LogsController::class, 'is_admin' ) ),
			)
		);
		$this->route( '/people/(?P<id>\d+)/avatar', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'avatar' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'drop_avatar' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
		) );
		$this->route( '/members/import', array( 'methods' => 'POST', 'callback' => array( $this, 'import' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ) );
		$this->route( '/members/(?P<id>\d+)/invite', array( 'methods' => 'POST', 'callback' => array( $this, 'invite' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ) );
	}

	public function list( \WP_REST_Request $r ) {
		return $this->out( MemberService::list_members( array( 'q' => $r['q'], 'status' => $r['status'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function get( \WP_REST_Request $r ) {
		$m = People::member( (int) $r['id'] );
		if ( ! $m || 'member' !== $m['role'] ) {
			return $this->fail( 'nca_missing', 'Member not found.', 404 );
		}
		$m['history'] = MemberService::history( $m['id'] );
		return $this->out( $m );
	}

	public function create( \WP_REST_Request $r ) {
		return $this->out( MemberService::create_member( $this->body( $r ), $this->user() ), 201 );
	}

	public function update( \WP_REST_Request $r ) {
		return $this->out( MemberService::update_member( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function import( \WP_REST_Request $r ) {
		$b = $this->body( $r );
		return $this->out( array( 'results' => MemberService::import( (array) ( $b['rows'] ?? array() ), ! empty( $b['send_invite'] ), $this->user() ) ) );
	}

	public function delete( \WP_REST_Request $r ) {
		return $this->out( MemberService::delete_member( (int) $r['id'], $this->user() ) );
	}

	/** Staff set pictures for members and other staff. Only an administrator changes an administrator. */
	private function target( int $id ) {
		$u = get_userdata( $id );
		if ( ! $u || ( ! \NCA\Core\Roles::is_staff_role( $u ) && ! \NCA\Core\Roles::is_member( $u ) ) ) {
			return $this->fail( 'nca_missing', 'Person not found.', 404 );
		}
		if ( in_array( 'administrator', (array) $u->roles, true ) && ! current_user_can( 'manage_options' ) ) {
			return $this->fail( 'nca_forbidden', 'Only an administrator can change an administrator.', 403 );
		}
		return $u;
	}

	public function avatar( \WP_REST_Request $r ) {
		$u = $this->target( (int) $r['id'] );
		if ( is_wp_error( $u ) ) {
			return $u;
		}
		$f  = $r->get_file_params();
		$id = \NCA\Core\Uploads::image( $f['file'] ?? array(), 'avatar' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$old = (int) get_user_meta( $u->ID, 'nca_avatar', true );
		update_user_meta( $u->ID, 'nca_avatar', $id );
		if ( $old ) {
			wp_delete_attachment( $old, true );
		}
		Logger::log( 'profile.avatar', 'user', $u->ID, 'Changed the picture of ' . $u->display_name );
		return $this->out( array( 'avatar' => \NCA\Core\Branding::avatar_url( $u->ID ) ) );
	}

	public function drop_avatar( \WP_REST_Request $r ) {
		$u = $this->target( (int) $r['id'] );
		if ( is_wp_error( $u ) ) {
			return $u;
		}
		$old = (int) get_user_meta( $u->ID, 'nca_avatar', true );
		delete_user_meta( $u->ID, 'nca_avatar' );
		if ( $old ) {
			wp_delete_attachment( $old, true );
		}
		Logger::log( 'profile.avatar', 'user', $u->ID, 'Removed the picture of ' . $u->display_name );
		return $this->out( array( 'avatar' => '' ) );
	}

	public function invite( \WP_REST_Request $r ) {
		$u = get_userdata( (int) $r['id'] );
		if ( ! $u || ! \NCA\Core\Roles::is_member( $u ) ) {
			return $this->fail( 'nca_missing', 'Member not found.', 404 );
		}
		Passwordless::send_invite( $u, 'member' );
		Logger::log( 'member.invited', 'user', $u->ID, 'Sent sign in invite to ' . $u->display_name );
		return $this->out( array( 'ok' => true ) );
	}
}
