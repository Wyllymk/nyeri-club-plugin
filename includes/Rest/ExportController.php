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
					'subject_type' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'member', 'staff', 'guest', 'reciprocal' ) ),
					'subject_id'   => array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint' ),
				),
			)
		);
	}

	public function pdf( \WP_REST_Request $r ) {
		$type = (string) $r['type'];
		$user = $this->user();
		$subject_type = (string) $r['subject_type'];
		$subject_id   = (int) $r['subject_id'];
		if ( 'profile' === $type && ( '' === $subject_type || $subject_id < 1 ) ) {
			return $this->fail( 'nca_invalid', 'Pick a person first.', 422 );
		}
		if ( ! Exporter::allowed( $type, $user, $subject_type ) ) {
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
				'subject_type' => $subject_type,
				'subject_id'   => $subject_id,
			)
		);
		Logger::log( 'export.pdf', 'report', null, 'Made a PDF of ' . $type . ' records' );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		header( 'X-NCA-Filename: ' . rawurlencode( $file['filename'] ) );
		header( 'Content-Length: ' . strlen( $file['data'] ) );
		header( 'Cache-Control: no-store, private' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $file['data']; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}
