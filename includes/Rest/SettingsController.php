<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Cache;
use NCA\Core\Clock;
use NCA\Core\Secrets;
use NCA\Core\Uploads;
use NCA\Core\Settings;
use NCA\Database\Schema;
use NCA\Notifications\Channels\SmsChannel;

defined( 'ABSPATH' ) || exit;

final class SettingsController extends BaseController {
	public function register(): void {
		$this->route( '/settings', array( 'methods' => 'GET', 'callback' => array( $this, 'all' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ) );
		$this->route( '/settings-bootstrap', array( 'methods' => 'GET', 'callback' => array( $this, 'bootstrap' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ) );
		$this->route( '/settings/(?P<group>[a-z0-9_]+)', array( 'methods' => 'PUT', 'callback' => array( $this, 'save' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ) );
		$this->route(
			'/schedule-rules',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'rules' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'add_rule' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ),
			)
		);
		$this->route( '/logo', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'logo' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'drop_logo' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ),
		) );
		$this->route( '/schedule-rules/(?P<id>\d+)', array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete_rule' ), 'permission_callback' => array( __CLASS__, 'can_settings' ) ) );
	}

	private function payload(): array {
		$key = defined( 'NCA_SMSLEOPARD_KEY' ) && NCA_SMSLEOPARD_KEY ? (string) NCA_SMSLEOPARD_KEY : Secrets::get( 'sms_key' );
		return array(
			'settings' => Settings::all(),
			'sms'      => array(
				'configured'  => SmsChannel::gateway()->configured(),
				'key_set'     => '' !== $key,
				'secret_set'  => defined( 'NCA_SMSLEOPARD_SECRET' ) && NCA_SMSLEOPARD_SECRET ? true : Secrets::has( 'sms_secret' ),
				'key_hint'    => '' !== $key ? '...' . substr( $key, -4 ) : '',
				'from_config' => defined( 'NCA_SMSLEOPARD_KEY' ) && NCA_SMSLEOPARD_KEY,
			),
			'turnstile' => array( 'secret_set' => '' !== \NCA\Core\Turnstile::secret(), 'active' => \NCA\Core\Turnstile::active() ),
			'logo'     => Settings::get( 'display.logo_id', 0 ) ? \NCA\Core\Branding::logo_url() : '',
		);
	}

	public function all() {
		return $this->out( $this->payload() );
	}

	/** Everything the Settings page needs in one request instead of four. */
	public function bootstrap() {
		return $this->out( $this->bootstrap_payload() );
	}

	/** The bootstrap payload, shared by the REST route and the HTML boot block. */
	public function bootstrap_payload(): array {
		return array_merge(
			$this->payload(),
			array(
				'rules'    => array( 'items' => $this->rules_items() ),
				'reserved' => array( 'items' => ReservedController::items() ),
				'blocks'   => array( 'items' => BlocksController::items() ),
			)
		);
	}

	public function logo( \WP_REST_Request $r ) {
		$f  = $r->get_file_params();
		$id = Uploads::image( $f['file'] ?? array(), 'logo' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$old = (int) Settings::get( 'display.logo_id', 0 );
		Settings::put( 'display', 'logo_id', $id );
		if ( $old ) {
			wp_delete_attachment( $old, true );
		}
		Logger::log( 'settings.logo', 'settings', null, 'Changed the club logo' );
		return $this->out( array( 'logo' => \NCA\Core\Branding::logo_url() ) );
	}

	public function drop_logo() {
		$old = (int) Settings::get( 'display.logo_id', 0 );
		Settings::put( 'display', 'logo_id', 0 );
		if ( $old ) {
			wp_delete_attachment( $old, true );
		}
		Logger::log( 'settings.logo', 'settings', null, 'Removed the club logo' );
		return $this->out( array( 'logo' => '' ) );
	}

	public function save( \WP_REST_Request $r ) {
		$g    = (string) $r['group'];
		$body = $this->body( $r );
		if ( 'turnstile' === $g ) {
			$v = trim( (string) ( $body['secret_key'] ?? '' ) );
			if ( '' !== $v ) {
				// Stop the common lockout: the public site key (0x4…) pasted into the secret box,
				// or a secret Cloudflare rejects. Check against the site key saved in this same save.
				$SITE = ''; $secret_v = $v;
				$sk = trim( (string) ( $body['site_key'] ?? Settings::get( 'turnstile.site_key', '' ) ) );
				if ( '' !== $sk && $v === $sk ) {
					return $this->fail( 'nca_invalid', 'That is the site key, not the secret key. In the Cloudflare dashboard, open this widget and copy the secret key (not the site key), then save again.', 422, array( 'fields' => array( 'secret_key' => 'Paste the secret key, not the site key.' ) ) );
				}
				if ( ! \NCA\Core\Turnstile::looks_like_secret( $v ) ) {
					return $this->fail( 'nca_invalid', 'That does not look like a Cloudflare secret key. It starts with 0x4 and ends with A. Copy the secret key for this widget from the Cloudflare dashboard.', 422, array( 'fields' => array( 'secret_key' => 'Paste the secret key from the Cloudflare dashboard.' ) ) );
				}
				$se = \NCA\Core\Turnstile::secret_error( $v );
				if ( 'invalid-input-secret' === $se ) {
					return $this->fail( 'nca_invalid', 'Cloudflare does not know that secret key. Paste the secret key for the site key saved here, from the same widget in the Cloudflare dashboard.', 422, array( 'fields' => array( 'secret_key' => 'Cloudflare rejected this secret key.' ) ) );
				}
				Secrets::set( 'turnstile_secret', $v );
				Logger::log( 'settings.turnstile_secret', 'settings', null, 'Changed the Cloudflare Turnstile secret key' );
			}
			unset( $body['secret_key'] );
		}
		if ( 'sms' === $g ) {
			// Keys are encrypted and never sent back to the browser. Empty means keep the saved value.
			foreach ( array( 'api_key' => 'sms_key', 'api_secret' => 'sms_secret' ) as $field => $name ) {
				$v = trim( (string) ( $body[ $field ] ?? '' ) );
				if ( '' !== $v ) {
					Secrets::set( $name, $v );
					Logger::log( 'settings.sms_keys', 'settings', null, 'Changed the SMS Leopard ' . ( 'sms_key' === $name ? 'API key' : 'API secret' ) );
				}
				unset( $body[ $field ] );
			}
		}
		$res = Settings::save_group( $g, $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$changed_before = array();
		$changed_after  = array();
		foreach ( $res['after'] as $k => $v ) {
			if ( ( $res['before'][ $k ] ?? null ) !== $v ) {
				$changed_before[ $k ] = $res['before'][ $k ] ?? null;
				$changed_after[ $k ]  = $v;
			}
		}
		if ( $changed_after ) {
			Logger::log( 'settings.changed', 'settings', null, 'Changed ' . $g . ' settings: ' . implode( ', ', array_keys( $changed_after ) ), $changed_before, $changed_after );
		}
		return $this->out( array( 'group' => $g, 'values' => $res['after'] ) );
	}

	private function rules_items(): array {
		global $wpdb;
		$t = Schema::t( 'schedule_rules' );
		return (array) $wpdb->get_results( "SELECT id,scope,date_from,date_to,weekday,open_time,close_time,interval_minutes,is_closed,label FROM $t ORDER BY scope,date_from,weekday", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public function rules() {
		return $this->out( array( 'items' => $this->rules_items() ) );
	}

	public function add_rule( \WP_REST_Request $r ) {
		global $wpdb;
		$b     = $this->body( $r );
		$scope = in_array( $b['scope'] ?? '', array( 'date', 'range', 'weekday' ), true ) ? $b['scope'] : '';
		$e     = array();
		if ( '' === $scope ) {
			$e['scope'] = 'Pick date, range or weekday.';
		}
		$row = array(
			'scope'            => $scope,
			'date_from'        => null,
			'date_to'          => null,
			'weekday'          => null,
			'open_time'        => null,
			'close_time'       => null,
			'interval_minutes' => null,
			'is_closed'        => ! empty( $b['is_closed'] ) ? 1 : 0,
			'label'            => mb_substr( sanitize_text_field( $b['label'] ?? '' ), 0, 80 ),
			'created_by'       => get_current_user_id(),
			'created_at'       => current_time( 'mysql' ),
		);
		if ( 'date' === $scope || 'range' === $scope ) {
			if ( ! Clock::valid_date( $b['date_from'] ?? '' ) ) {
				$e['date_from'] = 'Pick a start date.';
			} else {
				$row['date_from'] = $b['date_from'];
			}
			if ( 'range' === $scope ) {
				if ( ! Clock::valid_date( $b['date_to'] ?? '' ) || ( $row['date_from'] && $b['date_to'] < $row['date_from'] ) ) {
					$e['date_to'] = 'Pick an end date on or after the start.';
				} else {
					$row['date_to'] = $b['date_to'];
				}
			}
		}
		if ( 'weekday' === $scope ) {
			$w = isset( $b['weekday'] ) ? (int) $b['weekday'] : -1;
			if ( $w < 0 || $w > 6 ) {
				$e['weekday'] = 'Pick a weekday.';
			} else {
				$row['weekday'] = $w;
			}
		}
		if ( ! $row['is_closed'] ) {
			foreach ( array( 'open_time', 'close_time' ) as $k ) {
				if ( ! empty( $b[ $k ] ) ) {
					if ( ! Clock::valid_time( $b[ $k ] ) ) {
						$e[ $k ] = 'Use a time like 6:30 AM.';
					} else {
						$row[ $k ] = $b[ $k ] . ':00';
					}
				}
			}
			if ( $row['open_time'] && $row['close_time'] && $row['open_time'] >= $row['close_time'] ) {
				$e['close_time'] = 'Closing time must be after opening time.';
			}
			if ( ! empty( $b['interval_minutes'] ) ) {
				$i = (int) $b['interval_minutes'];
				if ( $i < 1 || $i > 60 ) {
					$e['interval_minutes'] = 'Enter 1 to 60 minutes.';
				} else {
					$row['interval_minutes'] = $i;
				}
			}
			if ( ! $row['open_time'] && ! $row['close_time'] && ! $row['interval_minutes'] ) {
				$e['interval_minutes'] = 'Set an interval, opening or closing time, or mark the day closed.';
			}
		}
		if ( $e ) {
			return $this->fail( 'nca_invalid', 'Some details need fixing.', 422, array( 'fields' => $e ) );
		}
		$wpdb->insert( Schema::t( 'schedule_rules' ), $row );
		$id = (int) $wpdb->insert_id;
		Cache::bump( 'rules' );
		Cache::bump( 'sheet' );
		Logger::log( 'schedule.rule_added', 'schedule_rule', $id, 'Added ' . $scope . ' schedule rule', null, $row );
		$existing = 0;
		if ( $row['is_closed'] && $row['date_from'] ) {
			$bt       = Schema::t( 'bookings' );
			$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $bt WHERE status='booked' AND linked_booking_id IS NULL AND booking_date BETWEEN %s AND %s", $row['date_from'], $row['date_to'] ?: $row['date_from'] ) ); // phpcs:ignore WordPress.DB
		}
		return $this->out( array( 'id' => $id, 'existing' => $existing ), 201 );
	}

	public function delete_rule( \WP_REST_Request $r ) {
		global $wpdb;
		$t   = Schema::t( 'schedule_rules' );
		$id  = (int) $r['id'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id=%d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return $this->fail( 'nca_missing', 'Rule not found.', 404 );
		}
		$wpdb->delete( $t, array( 'id' => $id ) );
		Cache::bump( 'rules' );
		Cache::bump( 'sheet' );
		Logger::log( 'schedule.rule_removed', 'schedule_rule', $id, 'Removed ' . $row['scope'] . ' schedule rule', $row, null );
		return $this->out( array( 'ok' => true ) );
	}
}
