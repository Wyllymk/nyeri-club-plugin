<?php
namespace NGB\Domain;

use NGB\Core\Cache;
use NGB\Core\Settings;
use NGB\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the rules for one date. Order: single date, date range, weekday, system default.
 * Within one level the newest rule wins.
 */
final class ScheduleResolver {
	private static function rules(): array {
		return Cache::remember(
			'rules:' . Cache::version( 'rules' ),
			600,
			static function () {
				global $wpdb;
				$t = Schema::t( 'schedule_rules' );
				return $wpdb->get_results( "SELECT * FROM $t ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB
			}
		);
	}

	public static function for_date( string $date ): array {
		$def = Settings::group( 'schedule' );
		$out = array(
			'closed'   => false,
			'open'     => $def['open_time'],
			'close'    => $def['close_time'],
			'interval' => (int) $def['interval'],
			'source'   => 'default',
			'label'    => '',
		);
		$w     = (int) gmdate( 'w', strtotime( $date . ' 12:00:00 UTC' ) );
		$rules = self::rules();
		foreach ( array( 'date', 'range', 'weekday' ) as $scope ) {
			foreach ( $rules as $r ) {
				if ( $r['scope'] !== $scope ) {
					continue;
				}
				$hit = false;
				if ( 'date' === $scope ) {
					$hit = $r['date_from'] === $date;
				} elseif ( 'range' === $scope ) {
					$hit = $r['date_from'] <= $date && $r['date_to'] >= $date;
				} else {
					$hit = (int) $r['weekday'] === $w;
				}
				if ( ! $hit ) {
					continue;
				}
				$out['source'] = $scope;
				$out['label']  = (string) $r['label'];
				if ( (int) $r['is_closed'] ) {
					$out['closed'] = true;
					return $out;
				}
				if ( $r['open_time'] ) {
					$out['open'] = substr( $r['open_time'], 0, 5 );
				}
				if ( $r['close_time'] ) {
					$out['close'] = substr( $r['close_time'], 0, 5 );
				}
				if ( $r['interval_minutes'] ) {
					$out['interval'] = (int) $r['interval_minutes'];
				}
				return $out;
			}
		}
		return $out;
	}
}
