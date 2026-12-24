<?php
namespace NCA\Rest;

use NCA\Core\Clock;
use NCA\Core\Modules;
use NCA\Domain\BookingService;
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
		$this->route( '/desk/home', array( 'methods' => 'GET', 'callback' => array( $this, 'home' ), 'permission_callback' => array( __CLASS__, 'can_desk' ) ) );
	}

	/** Roster with its header counts. The summary is included so callers do not need a second request. */
	public function roster( \WP_REST_Request $r ) {
		$date  = $r['date'] ?: Db::today();
		$items = Visits::roster( $date );
		return $this->out( array( 'date' => $date, 'items' => $items, 'summary' => self::summary_of( $items, $date ) ) );
	}

	/** Desk home: today's visitors, their counts and today's tee sheet in one request. */
	public function home() {
		return $this->out( self::home_data( $this->user() ) );
	}

	public static function home_data( \WP_User $user ): array {
		$date  = Db::today();
		$items = Visits::roster( $date );
		$sheet = null;
		if ( Modules::enabled( 'golf' ) && $user->has_cap( 'nca_view_sheet' ) ) {
			$sheet = BookingService::sheet( $date, $user );
		}
		return array(
			'date'    => $date,
			'items'   => $items,
			'summary' => self::summary_of( $items, $date ),
			'sheet'   => $sheet,
		);
	}

	/** The desk header: who is expected, who is inside, who is late. */
	public function summary() {
		$date  = Db::today();
		$items = Visits::roster( $date );
		return $this->out( self::summary_of( $items, $date ) );
	}

	private static function summary_of( array $items, string $date ): array {
		$ins  = 0;
		$out  = 0;
		$wait = 0;
		foreach ( $items as $i ) {
			if ( $i['in'] && ! $i['out'] ) {
				++$ins;
			} elseif ( $i['out'] ) {
				++$out;
			} else {
				++$wait;
			}
		}
		return array(
			'date'       => $date,
			'expected'   => count( $items ),
			'inside'     => $ins,
			'signed_out' => $out,
			'waiting'    => $wait,
			'unapproved' => count( array_filter( $items, static fn( $i ) => 'guest' === $i['kind'] && 'unapproved' === $i['status'] ) ),
		);
	}
}
