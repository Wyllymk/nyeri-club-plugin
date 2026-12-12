<?php
namespace NCA\Rest;

use NCA\Domain\Guests;

defined( 'ABSPATH' ) || exit;

final class GuestsController extends BaseController {
	public function register(): void {
		$this->route(
			'/guests',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'list' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => array_merge( $this->page_args(), array( 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'active', 'suspended', 'banned' ) ) ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_guests' ) ),
			)
		);
		$this->route( '/guests/search', array( 'methods' => 'GET', 'callback' => array( $this, 'search' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ) ) );
		$this->route( '/hosts', array( 'methods' => 'GET', 'callback' => array( $this, 'hosts' ), 'permission_callback' => array( __CLASS__, 'can_desk' ), 'args' => array( 'q' => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ) ) ) );
		$this->route(
			'/guests/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'can_guests' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete' ), 'permission_callback' => array( __CLASS__, 'can_guests' ) ),
			)
		);
	}

	public function list( \WP_REST_Request $r ) {
		return $this->out( Guests::list( array( 'q' => $r['q'], 'status' => $r['status'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function search( \WP_REST_Request $r ) {
		return $this->out( array( 'items' => Guests::search( (string) $r['q'], (int) ( $r['limit'] ?: 8 ) ) ) );
	}

	/** Members a desk can pick as the host of a guest. */
	public function hosts( \WP_REST_Request $r ) {
		$q = trim( (string) $r['q'] );
		if ( mb_strlen( $q ) < 2 ) {
			return $this->out( array( 'items' => array() ) );
		}
		$users = get_users(
			array(
				'role'           => \NCA\Core\Roles::MEMBER,
				'number'         => 8,
				'search'         => '*' . esc_attr( $q ) . '*',
				'search_columns' => array( 'display_name', 'user_email', 'user_login' ),
				'orderby'        => 'display_name',
			)
		);
		// Member number, first or last name, or phone also find the host.
		$by_meta = get_users(
			array(
				'role'       => \NCA\Core\Roles::MEMBER,
				'number'     => 8,
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'OR',
					array( 'key' => 'nca_member_no', 'value' => $q, 'compare' => 'LIKE' ),
					array( 'key' => 'first_name', 'value' => $q, 'compare' => 'LIKE' ),
					array( 'key' => 'last_name', 'value' => $q, 'compare' => 'LIKE' ),
					array( 'key' => 'nca_phone', 'value' => preg_replace( '/\D/', '', $q ) ?: '@@@', 'compare' => 'LIKE' ),
				),
			)
		);
		$seen = array();
		$out  = array();
		foreach ( array_merge( $users, $by_meta ) as $u ) {
			if ( isset( $seen[ $u->ID ] ) || ! \NCA\Domain\People::is_active( $u->ID ) ) {
				continue;
			}
			$seen[ $u->ID ] = true;
			$out[] = array(
				'id'        => $u->ID,
				'name'      => trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name,
				'member_no' => (string) get_user_meta( $u->ID, 'nca_member_no', true ),
				'chairman'  => \NCA\Core\Roles::is_chairman( $u ),
			);
		}
		return $this->out( array( 'items' => array_slice( $out, 0, 8 ) ) );
	}

	public function get( \WP_REST_Request $r ) {
		$g = Guests::find( (int) $r['id'] );
		if ( ! $g ) {
			return $this->fail( 'nca_missing', 'Guest not found.', 404 );
		}
		$out            = Guests::payload( $g );
		$out['history'] = Guests::history( (int) $g['id'] );
		return $this->out( $out );
	}

	public function create( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'guest_write' ) ) {
			return $e;
		}
		return $this->out( Guests::create( $this->body( $r ), $this->user() ), 201 );
	}

	public function update( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'guest_write' ) ) {
			return $e;
		}
		return $this->out( Guests::update( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function delete( \WP_REST_Request $r ) {
		return $this->out( Guests::delete( (int) $r['id'], $this->user() ) );
	}
}
