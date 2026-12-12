<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Domain\VisitorReports;

defined( 'ABSPATH' ) || exit;

final class VisitorReportsController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$this->route(
			'/reports/visitors',
			array( 'methods' => 'GET', 'callback' => array( $this, 'summary' ), 'permission_callback' => array( __CLASS__, 'can_reports' ), 'args' => array( 'from' => $date, 'to' => $date ) )
		);
		$this->route(
			'/reports/visitors/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'export' ),
				'permission_callback' => array( __CLASS__, 'can_export' ),
				'args'                => array(
					'type' => array( 'type' => 'string', 'default' => 'guests', 'enum' => array( 'guests', 'suppliers', 'reciprocal', 'accommodation' ) ),
					'from' => $date,
					'to'   => $date,
				),
			)
		);
	}

	public function summary( \WP_REST_Request $r ) {
		$data         = VisitorReports::summary( (string) $r['from'], (string) $r['to'] );
		$data['golf'] = \NCA\Export\Exporter::golfStats( $data['from'], $data['to'] );
		return $this->out( $data );
	}

	public function export( \WP_REST_Request $r ) {
		$data = VisitorReports::export( (string) $r['type'], (string) $r['from'], (string) $r['to'] );
		$fh   = fopen( 'php://temp', 'r+' );
		fputcsv( $fh, $data['head'] );
		foreach ( $data['rows'] as $row ) {
			fputcsv( $fh, $row );
		}
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh );
		Logger::log( 'visitors.exported', 'report', null, 'Exported ' . $r['type'] . ' visitor records' );
		$res = new \WP_REST_Response( $csv, 200 );
		$res->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$res->header( 'Content-Disposition', 'attachment; filename="nyeri-club-' . $r['type'] . '-' . gmdate( 'Ymd' ) . '.csv"' );
		$res->header( 'Cache-Control', 'no-store, max-age=0' );
		return $res;
	}
}
