<?php
namespace NCA\Rest;

use NCA\Core\Clock;
use NCA\Domain\Db;
use NCA\Domain\Visits;

defined( 'ABSPATH' ) || exit;

/**
 * The front desk roster. It stays on even when a visitor module is off, because
 * the desk and the dashboard show every enabled kind together.
 */
final class DeskController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$this->route( '/desk/roster', array( 'methods' => 'GET', 'callback' => array( $this, 'roster' ), 'permission_callback' => array( __CLASS__, 'can_desk' ), 'args' => array( 'date' => $date ) ) );
		$this->route( '/desk/summary', array( 'methods' => 'GET', 'callback' => array( $this, 'summary' ), 'permission_callback' => array( __CLASS__, 'can_desk' ) ) );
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
				'date'       => $date,
				'expected'   => count( $items ),
				'inside'     => $ins,
				'signed_out' => $out,
				'waiting'    => $wait,
				'unapproved' => count( array_filter( $items, static fn( $i ) => 'guest' === $i['kind'] && 'unapproved' === $i['status'] ) ),
			)
		);
	}
}
