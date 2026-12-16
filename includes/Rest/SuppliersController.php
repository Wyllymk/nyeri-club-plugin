<?php
namespace NCA\Rest;

use NCA\Core\Clock;
use NCA\Domain\Suppliers;

defined( 'ABSPATH' ) || exit;

final class SuppliersController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$this->route(
			'/suppliers',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'list' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => array_merge( $this->page_args(), array( 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'active', 'suspended', 'banned' ) ) ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_suppliers' ) ),
			)
		);
		$this->route(
			'/suppliers/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'can_suppliers' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete' ), 'permission_callback' => array( __CLASS__, 'can_suppliers' ) ),
			)
		);
		$this->route( '/suppliers/(?P<id>\d+)/visits', array( 'methods' => 'POST', 'callback' => array( $this, 'add_visit' ), 'permission_callback' => array( __CLASS__, 'can_register_visits' ) ) );
		$this->route(
			'/supplier-visits',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'visits' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => array_merge( $this->page_args(), array( 'date' => $date ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'add_visit_body' ), 'permission_callback' => array( __CLASS__, 'can_register_visits' ) ),
			)
		);
		foreach ( array( 'signin' => true, 'signout' => false ) as $path => $in ) {
			$this->route( '/supplier-visits/(?P<id>\d+)/' . $path, array( 'methods' => 'POST', 'callback' => function ( \WP_REST_Request $r ) use ( $in ) {
				if ( $e = $this->limit( 'desk_punch', 60 ) ) {
					return $e;
				}
				$b = $this->body( $r );
				return $this->out( Suppliers::punch( (int) $r['id'], $in, $this->user(), (string) ( $b['id_number'] ?? '' ) ) );
			}, 'permission_callback' => array( __CLASS__, 'can_desk' ) ) );
		}
	}

	public function list( \WP_REST_Request $r ) {
		return $this->out( Suppliers::list( array( 'q' => $r['q'], 'status' => $r['status'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) ) );
	}

	public function get( \WP_REST_Request $r ) {
		$s = Suppliers::find( (int) $r['id'] );
		if ( ! $s ) {
			return $this->fail( 'nca_missing', 'Supplier not found.', 404 );
		}
		$out            = Suppliers::payload( $s );
		$out['history'] = Suppliers::history( (int) $s['id'] );
		return $this->out( $out );
	}

	public function create( \WP_REST_Request $r ) {
		return $this->out( Suppliers::save( 0, $this->body( $r ), $this->user() ), 201 );
	}

	public function update( \WP_REST_Request $r ) {
		return $this->out( Suppliers::save( (int) $r['id'], $this->body( $r ), $this->user() ) );
	}

	public function delete( \WP_REST_Request $r ) {
		return $this->out( Suppliers::delete( (int) $r['id'], $this->user() ) );
	}

	public function add_visit( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'visit_write' ) ) {
			return $e;
		}
		return $this->out( Suppliers::register_visit( (int) $r['id'], $this->body( $r ), $this->user() ), 201 );
	}

	public function add_visit_body( \WP_REST_Request $r ) {
		if ( $e = $this->limit( 'visit_write' ) ) {
			return $e;
		}
		$b = $this->body( $r );
		return $this->out( Suppliers::register_visit( (int) ( $b['supplier_id'] ?? 0 ), $b, $this->user() ), 201 );
	}

	public function visits( \WP_REST_Request $r ) {
		global $wpdb;
		$t = \NCA\Database\Schema::t( 'supplier_visits' );
		$w = array( '1=1' );
		$x = array();
		if ( $r['date'] ) {
			$w[] = 'visit_date = %s';
			$x[] = $r['date'];
		}
		if ( $r['q'] ) {
			$like = \NCA\Domain\Db::like( $r['q'] );
			$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Suppliers::table() . ' WHERE company_name LIKE %s OR contact_first_name LIKE %s OR contact_last_name LIKE %s', $like, $like, $like ) ); // phpcs:ignore WordPress.DB
			$w[]  = 'supplier_id IN (' . ( $ids ? implode( ',', array_map( 'absint', $ids ) ) : '0' ) . ')';
		}
		$page          = \NCA\Domain\Db::page( $t, implode( ' AND ', $w ), $x, 'visit_date DESC, id DESC', (int) $r['page'], (int) $r['per_page'] );
		$page['items'] = array_map( array( Suppliers::class, 'visit_payload' ), $page['items'] );
		return $this->out( $page );
	}
}
