<?php
namespace NCA\Domain;

use NCA\Core\Clock;

defined( 'ABSPATH' ) || exit;

/** Small database helpers shared by the visitor records. */
final class Db {
	/** One page of rows. Where and args come from the caller, already prepared. */
	public static function page( string $table, string $where, array $args, string $order, int $page, int $per ): array {
		global $wpdb;
		$per   = max( 1, min( 100, $per ) );
		$page  = max( 1, $page );
		$total = (int) ( $args
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE $where", $args ) ) // phpcs:ignore WordPress.DB
			: $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" ) ); // phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE $where ORDER BY $order LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB
				array_merge( $args, array( $per, ( $page - 1 ) * $per ) )
			),
			ARRAY_A
		);
		return array(
			'items' => $rows ?: array(),
			'total' => $total,
			'pages' => (int) max( 1, (int) ceil( $total / $per ) ),
			'page'  => $page,
		);
	}

	/** A LIKE term that is safe to pass as a prepare argument. */
	public static function like( string $q ): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( $q ) . '%';
	}

	/**
	 * A phone search that ignores the way the number was typed.
	 * 0712 345 678, 254712345678 and +254712345678 all find the same record.
	 * Adds each value to $args and returns a WHERE part wrapped in brackets.
	 */
	public static function phone_where( string $column, string $q, array &$args ): string {
		$parts = array( $column . ' LIKE %s' );
		$args[] = self::like( $q );
		$digits = self::phone( $q );
		if ( strlen( $digits ) >= 9 ) {
			$last = substr( $digits, -9 );
			foreach ( array_unique( array( $digits, '0' . $last, '254' . $last, '+254' . $last, $last ) ) as $v ) {
				$parts[] = $column . ' LIKE %s';
				$args[]  = self::like( $v );
			}
		}
		return '(' . implode( ' OR ', $parts ) . ')';
	}

	public static function now(): string {
		return current_time( 'mysql' );
	}

	public static function today(): string {
		return Clock::today();
	}

	/** Phone numbers are stored as digits, with a leading zero for Kenyan numbers. */
	public static function phone( string $raw ): string {
		$d = preg_replace( '/\D+/', '', $raw );
		if ( '' === $d ) {
			return '';
		}
		if ( 0 === strpos( $d, '254' ) && strlen( $d ) >= 12 ) {
			$d = '0' . substr( $d, 3 );
		}
		if ( 0 === strpos( $d, '00254' ) ) {
			$d = '0' . substr( $d, 5 );
		}
		return mb_substr( $d, 0, 20 );
	}

	public static function phone_ok( string $phone ): bool {
		return (bool) preg_match( '/^0[17]\d{8}$/', $phone );
	}

	public static function email_ok( string $email ): bool {
		return '' === $email || (bool) is_email( $email );
	}

	public static function id_ok( string $id ): bool {
		return '' === $id || (bool) preg_match( '/^[A-Za-z0-9\-\/]{4,50}$/', $id );
	}
}
