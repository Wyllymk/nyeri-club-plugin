<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Export\Exporter;

defined( 'ABSPATH' ) || exit;

/** Branded PDF files for every list in the app. */
final class ExportController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$this->route(
			'/export/pdf',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'pdf' ),
				'permission_callback' => array( __CLASS__, 'is_user' ),
				'args'                => array(
					'type' => array( 'type' => 'string', 'default' => 'visitors', 'enum' => Exporter::TYPES ),
					'from' => $date,
					'to'   => $date,
					'q'    => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);
	}

	public function pdf( \WP_REST_Request $r ) {
		$type = (string) $r['type'];
		$user = $this->user();
		if ( ! Exporter::allowed( $type, $user ) ) {
			return $this->fail( 'nca_forbidden', 'You cannot make this file.', 403 );
		}
		if ( $e = $this->limit( 'export_pdf', 40 ) ) {
			return $e;
		}
		$file = Exporter::pdf(
			$type,
			array(
				'from' => (string) $r['from'],
				'to'   => (string) $r['to'],
				'q'    => (string) $r['q'],
			)
		);
		Logger::log( 'export.pdf', 'report', null, 'Made a PDF of ' . $type . ' records' );
		$res = new \WP_REST_Response( $file['data'], 200 );
		$res->header( 'Content-Type', 'application/pdf' );
		$res->header( 'Content-Disposition', 'attachment; filename="' . $file['filename'] . '"' );
		$res->header( 'Cache-Control', 'no-store, max-age=0' );
		return $res;
	}
}
