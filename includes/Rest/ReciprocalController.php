<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Core\Security;
use NCA\Database\Schema;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

final class ReciprocalController extends BaseController {
	public function register(): void {
		$this->route(
			'/reciprocal',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'list' ), 'permission_callback' => array( __CLASS__, 'is_staff' ), 'args' => array_merge( $this->page_args(), array( 'status' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'active', 'archived' ) ) ) ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
			)
		);
		$this->route(
			'/reciprocal/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'is_staff' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'can_members' ) ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete' ), 'permission_callback' => array( LogsController::class, 'is_admin' ) ),
			)
		);
	}

	public function list( \WP_REST_Request $r ) {
		global $wpdb;
		$t     = Schema::t( 'reciprocal_members' );
		$where = '1=1';
		$args  = array();
		if ( $r['q'] ) {
			$like    = '%' . $wpdb->esc_like( $r['q'] ) . '%';
			$where  .= ' AND (name LIKE %s OR home_club LIKE %s OR home_member_no LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		if ( $r['status'] ) {
			$where .= ' AND status=%s';
			$args[] = $r['status'];
		}
		$per   = (int) $r['per_page'];
		$off   = ( (int) $r['page'] - 1 ) * $per;
		$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE $where", $args ) : "SELECT COUNT(*) FROM $t WHERE $where" ); // phpcs:ignore WordPress.DB
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE $where ORDER BY name ASC LIMIT %d OFFSET %d", array_merge( $args, array( $per, $off ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $this->out(
			array(
				'items' => array_map( array( People::class, 'reciprocal_payload' ), $rows ),
				'total' => $total,
				'pages' => (int) max( 1, ceil( $total / $per ) ),
				'page'  => (int) $r['page'],
			)
		);
	}

	public function get( \WP_REST_Request $r ) {
		$p = People::reciprocal( (int) $r['id'] );
		return $p ? $this->out( $p ) : $this->fail( 'nca_missing', 'Reciprocal member not found.', 404 );
	}

	private function clean( array $in ) {
		$e   = array();
		$out = array(
			'name'           => sanitize_text_field( $in['name'] ?? '' ),
			'home_club'      => sanitize_text_field( $in['home_club'] ?? '' ),
			'home_member_no' => preg_replace( '/[^A-Za-z0-9\-\/ ]/', '', (string) ( $in['home_member_no'] ?? '' ) ),
			'phone'          => '',
			'email'          => '',
			'valid_from'     => null,
			'valid_to'       => null,
			'status'         => ( $in['status'] ?? 'active' ) === 'archived' ? 'archived' : 'active',
		);
		if ( '' === $out['name'] ) {
			$e['name'] = 'Enter the visitor name.';
		}
		if ( '' === $out['home_club'] ) {
			$e['home_club'] = 'Enter their home club.';
		}
		$phone = trim( (string) ( $in['phone'] ?? '' ) );
		if ( '' !== $phone ) {
			$n = Security::phone( $phone );
			if ( '' === $n ) {
				$e['phone'] = 'Use a Kenyan number like 0712 345 678.';
			}
			$out['phone'] = $n;
		}
		$email = trim( (string) ( $in['email'] ?? '' ) );
		if ( '' !== $email ) {
			if ( ! is_email( $email ) ) {
				$e['email'] = 'Enter a valid email address.';
			}
			$out['email'] = sanitize_email( $email );
		}
		foreach ( array( 'valid_from', 'valid_to' ) as $k ) {
			$v = $in[ $k ] ?? '';
			if ( '' !== $v && null !== $v ) {
				if ( ! Clock::valid_date( $v ) ) {
					$e[ $k ] = 'Use a valid date.';
				} else {
					$out[ $k ] = $v;
				}
			}
		}
		if ( $out['valid_from'] && $out['valid_to'] && $out['valid_to'] < $out['valid_from'] ) {
			$e['valid_to'] = 'The end date comes before the start date.';
		}
		return array( $out, $e );
	}

	public function create( \WP_REST_Request $r ) {
		global $wpdb;
		list( $d, $e ) = $this->clean( $this->body( $r ) );
		if ( $e ) {
			return $this->fail( 'nca_invalid', 'Some details need fixing.', 422, array( 'fields' => $e ) );
		}
		$d['created_by'] = get_current_user_id();
		$d['created_at'] = current_time( 'mysql' );
		$wpdb->insert( Schema::t( 'reciprocal_members' ), $d );
		$id = (int) $wpdb->insert_id;
		Logger::log( 'reciprocal.created', 'reciprocal', $id, 'Added reciprocal member ' . $d['name'] . ' (' . $d['home_club'] . ')', null, $d );
		return $this->out( People::reciprocal( $id ), 201 );
	}

	public function update( \WP_REST_Request $r ) {
		global $wpdb;
		$id     = (int) $r['id'];
		$before = People::reciprocal( $id );
		if ( ! $before ) {
			return $this->fail( 'nca_missing', 'Reciprocal member not found.', 404 );
		}
		list( $d, $e ) = $this->clean( array_merge( $before, $this->body( $r ) ) );
		if ( $e ) {
			return $this->fail( 'nca_invalid', 'Some details need fixing.', 422, array( 'fields' => $e ) );
		}
		$wpdb->update( Schema::t( 'reciprocal_members' ), $d, array( 'id' => $id ) );
		$after = People::reciprocal( $id );
		Logger::log( 'reciprocal.updated', 'reciprocal', $id, 'Updated reciprocal member ' . $d['name'], $before, $after );
		return $this->out( $after );
	}

	public function delete( \WP_REST_Request $r ) {
		global $wpdb;
		$id  = (int) $r['id'];
		$rec = People::reciprocal( $id );
		if ( ! $rec ) {
			return $this->fail( 'nca_missing', 'Reciprocal member not found.', 404 );
		}
		\NCA\Domain\BookingService::drop_player( 'reciprocal', $id );
		$wpdb->delete( Schema::t( 'reciprocal_members' ), array( 'id' => $id ) );
		Logger::log( 'reciprocal.deleted', 'reciprocal', $id, 'Deleted reciprocal member ' . $rec['name'], $rec, null );
		return $this->out( array( 'ok' => true ) );
	}
}
