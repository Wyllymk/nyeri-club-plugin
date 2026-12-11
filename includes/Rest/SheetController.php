<?php
namespace NCA\Rest;

use NCA\Core\Clock;
use NCA\Domain\BookingService;

defined( 'ABSPATH' ) || exit;

final class SheetController extends BaseController {
	public function register(): void {
		$this->route(
			'/sheet',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get' ),
				'permission_callback' => array( __CLASS__, 'can_view_sheet' ),
				'args'                => array( 'date' => array( 'type' => 'string', 'validate_callback' => array( __CLASS__, 'date_ok' ) ) ),
			)
		);
	}

	public function get( \WP_REST_Request $r ) {
		$date = $r->get_param( 'date' ) ?: Clock::today();
		return $this->out( BookingService::sheet( $date, $this->user() ) );
	}
}
