<?php
namespace NCA\Rest;

use NCA\Domain\Activity;

defined( 'ABSPATH' ) || exit;

final class ActivityController extends BaseController {
	public function register(): void {
		$this->route( '/activity', array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'is_user' ) ) );
	}

	public function get( \WP_REST_Request $r ) {
		$type = sanitize_key( (string) $r->get_param( 'type' ) );
		$id   = (int) $r->get_param( 'id' );
		if ( ! in_array( $type, Activity::KINDS, true ) || $id < 1 ) {
			return $this->fail( 'nca_invalid', 'Pick a person first.', 422 );
		}
		$staff = in_array( $type, array( 'member', 'staff' ), true );
		$clubs = 'club' === $type;
		$allowed = $staff
			? current_user_can( 'nca_manage_members' )
			: ( $clubs ? ( current_user_can( 'nca_view_visitors' ) || current_user_can( 'nca_manage_reciprocal' ) ) : current_user_can( 'nca_view_visitors' ) );
		if ( ! $allowed ) {
			return $this->fail( 'nca_forbidden', 'You cannot see this record.', 403 );
		}
		$who = Activity::subject( $type, $id );
		if ( ! $who ) {
			return $this->fail( 'nca_missing', 'That record is gone.', 404 );
		}
		$feed = Activity::feed( $type, $id, 200 );
		return $this->out( array( 'subject' => $who, 'items' => $feed['items'], 'count' => $feed['count'] ) );
	}
}
