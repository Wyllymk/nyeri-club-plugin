<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Cache;
use NCA\Core\Clock;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class LogsController extends BaseController {
	public function register(): void {
		$date = array( 'type' => 'string', 'default' => '', 'validate_callback' => static fn( $v ) => '' === $v || Clock::valid_date( $v ) );
		$txt  = array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' );
		$base = array_merge( $this->page_args(), array( 'from' => $date, 'to' => $date ) );
		$a    = array_merge( $base, array( 'action' => $txt, 'user' => array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint' ), 'id' => array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint' ) ) );
		$s    = array_merge( $base, array( 'channel' => array( 'type' => 'string', 'default' => 'sms', 'enum' => array( 'sms', 'email', 'all' ) ), 'status' => $txt, 'id' => array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint' ) ) );
		$this->route( '/logs/audit', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'audit' ), 'permission_callback' => array( __CLASS__, 'can_logs' ), 'args' => $a ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'purge_audit' ), 'permission_callback' => array( __CLASS__, 'is_admin' ), 'args' => $a ),
		) );
		$this->route( '/logs/sms', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'sms' ), 'permission_callback' => array( __CLASS__, 'can_logs' ), 'args' => $s ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'purge_sms' ), 'permission_callback' => array( __CLASS__, 'is_admin' ), 'args' => $s ),
		) );
	}

	public static function is_admin(): bool {
		return current_user_can( 'manage_options' );
	}

	private function utc( string $date, bool $end ): string {
		return Clock::utc( new \DateTimeImmutable( $date . ( $end ? ' 23:59:59' : ' 00:00:00' ), Clock::tz() ) );
	}

	/** @return array{0:string,1:array} where clause and its arguments */
	private function where( string $kind, \WP_REST_Request $r ): array {
		global $wpdb;
		$w = array( '1=1' );
		$a = array();
		$col = 'audit' === $kind ? 'created_at' : 'scheduled_at';
		if ( $r['id'] ) {
			return array( 'id = %d', array( $r['id'] ) );
		}
		if ( $r['q'] ) {
			$like = '%' . $wpdb->esc_like( $r['q'] ) . '%';
			$w[]  = 'audit' === $kind ? '(summary LIKE %s OR action LIKE %s OR ip LIKE %s)' : '(recipient LIKE %s OR message LIKE %s OR event LIKE %s)';
			array_push( $a, $like, $like, $like );
		}
		if ( 'audit' === $kind ) {
			if ( $r['action'] ) {
				$w[] = 'action LIKE %s';
				$a[] = $wpdb->esc_like( $r['action'] ) . '%';
			}
			if ( $r['user'] ) {
				$w[] = 'user_id = %d';
				$a[] = $r['user'];
			}
		} else {
			if ( 'all' !== $r['channel'] ) {
				$w[] = 'channel = %s';
				$a[] = $r['channel'];
			}
			if ( $r['status'] ) {
				// A status filter matches the provider's word when there is one, else our own state.
				$w[] = "(LOWER(COALESCE(provider_status, status)) = %s)";
				$a[] = strtolower( $r['status'] );
			}
		}
		if ( $r['from'] ) {
			$w[] = "$col >= %s";
			$a[] = $this->utc( $r['from'], false );
		}
		if ( $r['to'] ) {
			$w[] = "$col <= %s";
			$a[] = $this->utc( $r['to'], true );
		}
		return array( implode( ' AND ', $w ), $a );
	}

	private function page( string $table, string $order, \WP_REST_Request $r, string $kind ): array {
		global $wpdb;
		list( $w, $a ) = $this->where( $kind, $r );
		$per = (int) $r['per_page'];
		if ( $a ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE $w", $a ) ); // phpcs:ignore WordPress.DB
		} else {
			// The unfiltered count is the slow one on a large log. Keep it for 30 seconds.
			$total = (int) Cache::remember(
				'logs:count:' . $kind . ':' . Cache::version( 'logs' ),
				30,
				static function () use ( $wpdb, $table, $w ) {
					return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $w" ); // phpcs:ignore WordPress.DB
				}
			);
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $w ORDER BY $order LIMIT %d OFFSET %d", array_merge( $a, array( $per, ( (int) $r['page'] - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array( $rows, $total, (int) max( 1, ceil( $total / $per ) ) );
	}

	public function audit( \WP_REST_Request $r ) {
		list( $rows, $total, $pages ) = $this->page( Schema::t( 'audit_log' ), 'id DESC', $r, 'audit' );
		$user_ids = array();
		foreach ( $rows as $x ) {
			if ( $x['user_id'] ) {
				$user_ids[ (int) $x['user_id'] ] = (int) $x['user_id'];
			}
		}
		if ( $user_ids ) {
			cache_users( array_values( $user_ids ) );
		}
		$out = array();
		foreach ( $rows as $x ) {
			$u     = $x['user_id'] ? get_userdata( (int) $x['user_id'] ) : null;
			$out[] = array(
				'id'      => (int) $x['id'],
				'at'      => str_replace( ' ', 'T', $x['created_at'] ) . 'Z',
				'user'    => $u ? $u->display_name : ( $x['user_id'] ? 'Deleted user ' . $x['user_id'] : 'Not signed in' ),
				'role'    => $x['role'],
				'ip'      => $x['ip'],
				'action'  => $x['action'],
				'summary' => $x['summary'],
				'object'  => $x['object_type'] ? $x['object_type'] . ( $x['object_id'] ? ' #' . $x['object_id'] : '' ) : '',
				'before'  => $x['before_json'] ? json_decode( $x['before_json'], true ) : null,
				'after'   => $x['after_json'] ? json_decode( $x['after_json'], true ) : null,
				'agent'   => $x['user_agent'],
			);
		}
		return $this->out( array( 'items' => $out, 'total' => $total, 'pages' => $pages, 'page' => (int) $r['page'] ) );
	}

	public function sms( \WP_REST_Request $r ) {
		list( $rows, $total, $pages ) = $this->page( Schema::t( 'notifications' ), 'scheduled_at DESC,id DESC', $r, 'sms' );
		$user_ids = array();
		foreach ( $rows as $x ) {
			if ( $x['user_id'] ) {
				$user_ids[ (int) $x['user_id'] ] = (int) $x['user_id'];
			}
		}
		if ( $user_ids ) {
			cache_users( array_values( $user_ids ) );
		}
		$out = array();
		foreach ( $rows as $x ) {
			$u     = $x['user_id'] ? get_userdata( (int) $x['user_id'] ) : null;
			$out[] = array(
				'id'          => (int) $x['id'],
				'channel'     => $x['channel'],
				'event'       => $x['event'],
				'to'          => $x['recipient'],
				'person'      => $u ? $u->display_name : '',
				'message'     => $x['message'],
				'status'      => $x['status'],
				'provider'    => $x['provider_status'],
				'reason'      => $x['provider_reason'],
				'checked'     => $x['provider_checked_at'] ? str_replace( ' ', 'T', $x['provider_checked_at'] ) . 'Z' : null,
				'scheduled'   => str_replace( ' ', 'T', $x['scheduled_at'] ) . 'Z',
				'sent'        => $x['sent_at'] ? str_replace( ' ', 'T', $x['sent_at'] ) . 'Z' : null,
				'provider_id' => $x['provider_message_id'],
				'error'       => $x['error'],
				'attempts'    => (int) $x['attempts'],
				'booking_id'  => $x['booking_id'] ? (int) $x['booking_id'] : null,
			);
		}
		return $this->out( array( 'items' => $out, 'total' => $total, 'pages' => $pages, 'page' => (int) $r['page'] ) );
	}

	private function purge( string $kind, string $table, string $label, \WP_REST_Request $r ) {
		global $wpdb;
		list( $w, $a ) = $this->where( $kind, $r );
		$n = (int) $wpdb->query( $a ? $wpdb->prepare( "DELETE FROM $table WHERE $w", $a ) : "DELETE FROM $table WHERE $w" ); // phpcs:ignore WordPress.DB
		Cache::bump( 'logs' );
		// The deletion itself is recorded, after the rows are gone.
		Logger::log( 'logs.deleted', $kind, null, "Deleted $n $label entr" . ( 1 === $n ? 'y' : 'ies' ) );
		return $this->out( array( 'deleted' => $n ) );
	}

	public function purge_audit( \WP_REST_Request $r ) {
		return $this->purge( 'audit', Schema::t( 'audit_log' ), 'audit log', $r );
	}

	public function purge_sms( \WP_REST_Request $r ) {
		return $this->purge( 'sms', Schema::t( 'notifications' ), 'message log', $r );
	}
}
