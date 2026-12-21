<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Cache;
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
		$from = (string) $r['from'];
		$to   = (string) $r['to'];
		$data = Cache::remember(
			'reports:' . $from . ':' . $to . ':' . Cache::version( 'dashboard' ),
			60,
			static function () use ( $from, $to ) {
				$d         = VisitorReports::summary( $from, $to );
				$d['golf'] = \NCA\Export\Exporter::golfStats( $d['from'], $d['to'] );
				return $d;
			}
		);
		return $this->out( $data );
	}

	/** Stop a name or note from running as a formula in a spreadsheet. */
	private static function csv_cell( $value ): string {
		$text = (string) ( null === $value ? '' : $value );
		return preg_match( '/^[=+\-@\t\r]/', $text ) ? "'" . $text : $text;
	}

	public function export( \WP_REST_Request $r ) {
		$data = VisitorReports::export( (string) $r['type'], (string) $r['from'], (string) $r['to'] );
		$fh   = fopen( 'php://temp', 'r+' );
		fputcsv( $fh, array_map( array( __CLASS__, 'csv_cell' ), $data['head'] ), ',', '"', '' );
		foreach ( $data['rows'] as $row ) {
			fputcsv( $fh, array_map( array( __CLASS__, 'csv_cell' ), $row ), ',', '"', '' );
		}
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh );
		Logger::log( 'visitors.exported', 'report', null, 'Exported ' . $r['type'] . ' visitor records' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="nyeri-club-' . $r['type'] . '-' . gmdate( 'Ymd' ) . '.csv"' );
		header( 'Content-Length: ' . strlen( $csv ) );
		header( 'Cache-Control: no-store, private' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}
