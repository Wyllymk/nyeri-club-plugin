<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Switchable modules. Turn one off to hide its pages, menus and REST routes.
 * The database tables stay, so turning it back on works at once with old data.
 */
final class Modules {
	const ALL = array(
		'golf'          => array(
			'label'       => 'Tee sheet and bookings',
			'description' => 'Tee times, the tee sheet, bookings, reserved slots and blocked times.',
			'controllers' => array( 'SheetController', 'BookingsController' ),
			'pages'       => array( 'book', 'staff-tee-sheet' ),
		),
		'guests'        => array(
			'label'       => 'Guests and guest visits',
			'description' => 'Guest records, guest visits, the guest desk and a member\'s own guests.',
			'controllers' => array( 'GuestsController', 'VisitsController' ),
			'pages'       => array( 'staff-guests', 'my-guests' ),
		),
		'suppliers'     => array(
			'label'       => 'Suppliers',
			'description' => 'Supplier records and supplier visits.',
			'controllers' => array( 'SuppliersController' ),
			'pages'       => array( 'staff-suppliers' ),
		),
		'accommodation' => array(
			'label'       => 'Accommodation',
			'description' => 'Rooms, stays and overnight guests.',
			'controllers' => array( 'AccommodationController' ),
			'pages'       => array( 'staff-accommodation' ),
		),
		'reciprocal'    => array(
			'label'       => 'Reciprocal Members',
			'description' => 'Reciprocal clubs, their members and club visits.',
			'controllers' => array( 'ReciprocalController', 'ClubsController' ),
			'pages'       => array( 'staff-reciprocal', 'staff-clubs' ),
		),
		'reports'       => array(
			'label'       => 'Visitor reports',
			'description' => 'Visitor totals, daily charts and CSV exports.',
			'controllers' => array( 'VisitorReportsController' ),
			'pages'       => array( 'staff-reports' ),
		),
	);

	/** True when a module is switched on. Unknown ids stay on. */
	public static function enabled( string $id ): bool {
		if ( ! isset( self::ALL[ $id ] ) ) {
			return true;
		}
		$v = Settings::get( 'modules.' . $id, true );
		return (bool) $v;
	}

	/** Map of every module id to on/off for the browser. */
	public static function enabled_map(): array {
		$out = array();
		foreach ( array_keys( self::ALL ) as $id ) {
			$out[ $id ] = self::enabled( $id );
		}
		return $out;
	}

	/** True when a REST controller belongs to no switched-off module. */
	public static function controller_enabled( string $class ): bool {
		$short = substr( strrchr( '\\' . $class, '\\' ), 1 );
		foreach ( self::ALL as $id => $m ) {
			if ( in_array( $short, $m['controllers'], true ) && ! self::enabled( $id ) ) {
				return false;
			}
		}
		return true;
	}

	/** True when a page is not tied to a switched-off module. */
	public static function page_enabled( string $page ): bool {
		foreach ( self::ALL as $id => $m ) {
			if ( in_array( $page, $m['pages'], true ) && ! self::enabled( $id ) ) {
				return false;
			}
		}
		return true;
	}
}
