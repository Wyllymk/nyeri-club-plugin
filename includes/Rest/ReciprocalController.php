<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Core\Security;
use NCA\Database\Schema;
use NCA\Domain\People;
use NCA\Domain\Reciprocation;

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
			'/reciprocal-bootstrap',
			array( 'methods' => 'GET', 'callback' => array( $this, 'bootstrap' ), 'permission_callback' => array( __CLASS__, 'can_view_visitors' ), 'args' => $this->page_args() )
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

	/** The Reciprocal Members page in one request: the member list and the club picker. */
	public function bootstrap( \WP_REST_Request $r ) {
		$members = Reciprocation::list_members( array( 'q' => $r['q'], 'page' => $r['page'], 'per_page' => $r['per_page'] ) );
		$clubs   = Reciprocation::list_clubs( array( 'q' => '', 'status' => '', 'page' => 1, 'per_page' => 100 ) );
		$options = array();
		foreach ( $clubs['items'] as $c ) {
			$options[] = array( 'id' => (int) $c['id'], 'name' => (string) $c['name'] );
		}
		return $this->out( array( 'members' => $members, 'clubs' => $options ) );
	}

	/**
	 * The people who visit from other clubs. They live in the club directory
	 * (recip_members), the same table the reciprocal PDF and the tee sheet read,
	 * so this list, the PDF and the bookings always agree.
	 */
	public function list( \WP_REST_Request $r ) {
		$page          = Reciprocation::list_members(
			array(
				'q'        => $r['q'],
				'page'     => $r['page'],
				'per_page' => $r['per_page'],
			)
		);
		$page['items'] = array_map( array( __CLASS__, 'visitor_row' ), $page['items'] );
		return $this->out( $page );
	}

	public function get( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		$m  = Reciprocation::member( $id );
		if ( ! $m ) {
			return $this->fail( 'nca_missing', 'Reciprocal member not found.', 404 );
		}
		$out            = self::visitor_row( Reciprocation::member_payload( $m ) );
		$out['history'] = array();
		foreach ( Reciprocation::member_visits( $id, 50 ) as $v ) {
			$out['history'][] = array( 'id' => $v['id'], 'date' => $v['date'], 'time' => $v['in'] ? substr( (string) $v['in'], 11, 5 ) : '', 'status' => $v['status'] );
		}
		return $this->out( $out );
	}

	/** Map one club member to the shape the reciprocal list expects. */
	private static function visitor_row( array $m ): array {
		return array(
			'id'             => (int) $m['id'],
			'name'           => (string) $m['name'],
			'home_club'      => (string) ( $m['club'] ?? '' ),
			'home_member_no' => (string) ( $m['member_number'] ?? '' ),
			'phone'          => (string) $m['phone'],
			'email'          => (string) $m['email'],
			'valid_from'     => null,
			'valid_to'       => null,
			'status'         => (string) $m['status'],
			'club_id'        => (int) ( $m['club_id'] ?? 0 ),
		);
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
