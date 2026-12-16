<?php
namespace NCA\Domain;

use NCA\Audit\Logger;
use NCA\Core\Clock;
use NCA\Database\Schema;

defined( 'ABSPATH' ) || exit;

/** Companies and people who come to deliver, repair or sell. */
final class Suppliers {
	public static function table(): string {
		return Schema::t( 'suppliers' );
	}

	public static function find( int $id ): ?array {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	public static function payload( array $s ): array {
		return array(
			'id'         => (int) $s['id'],
			'company'    => (string) $s['company_name'],
			'name'       => trim( $s['contact_first_name'] . ' ' . $s['contact_last_name'] ),
			'contact_first_name' => (string) $s['contact_first_name'],
			'contact_last_name'  => (string) $s['contact_last_name'],
			'email'      => (string) $s['email'],
			'phone'      => (string) $s['phone'],
			'id_number'  => (string) $s['id_number'],
			'vehicle'    => (string) $s['vehicle_reg'],
			'status'     => (string) $s['status'],
			'notes'      => (string) $s['notes'],
			'visits'     => self::visit_count( (int) $s['id'] ),
		);
	}

	public static function visit_count( int $id ): int {
		global $wpdb;
		$t = Schema::t( 'supplier_visits' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE supplier_id = %d", $id ) ); // phpcs:ignore WordPress.DB
	}

	public static function list( array $a ): array {
		global $wpdb;
		$t = self::table();
		$w = array( '1=1' );
		$x = array();
		if ( ! empty( $a['q'] ) ) {
			$like  = Db::like( $a['q'] );
			$pargs = array();
			$phone = Db::phone_where( 'phone', (string) $a['q'], $pargs );
			$w[]   = "(company_name LIKE %s OR contact_first_name LIKE %s OR contact_last_name LIKE %s OR CONCAT(contact_first_name,' ',contact_last_name) LIKE %s OR email LIKE %s OR vehicle_reg LIKE %s OR id_number LIKE %s OR $phone)";
			array_push( $x, $like, $like, $like, $like, $like, $like, $like );
			$x = array_merge( $x, $pargs );
		}
		if ( ! empty( $a['status'] ) ) {
			$w[] = 'status = %s';
			$x[] = $a['status'];
		}
		$page          = Db::page( $t, implode( ' AND ', $w ), $x, 'company_name ASC', (int) $a['page'], (int) $a['per_page'] );
		$page['items'] = array_map( array( __CLASS__, 'payload' ), $page['items'] );
		return $page;
	}

	public static function history( int $id, int $limit = 10 ): array {
		global $wpdb;
		$t    = Schema::t( 'supplier_visits' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE supplier_id = %d ORDER BY visit_date DESC, id DESC LIMIT %d", $id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( array( self::class, 'visit_payload' ), $rows ?: array() );
	}

	public static function visit_payload( array $v ): array {
		$s = self::find( (int) $v['supplier_id'] );
		return array(
			'id'       => (int) $v['id'],
			'supplier_id' => (int) $v['supplier_id'],
			'company'  => $s ? (string) $s['company_name'] : '',
			'contact'  => $s ? trim( $s['contact_first_name'] . ' ' . $s['contact_last_name'] ) : '',
			'phone'    => $s ? (string) $s['phone'] : '',
			'vehicle'  => $s ? (string) $s['vehicle_reg'] : '',
			'date'     => (string) $v['visit_date'],
			'purpose'  => (string) $v['purpose'],
			'status'   => (string) $v['status'],
			'in'       => $v['sign_in_time'] ? str_replace( ' ', 'T', $v['sign_in_time'] ) : null,
			'out'      => $v['sign_out_time'] ? str_replace( ' ', 'T', $v['sign_out_time'] ) : null,
			'notes'    => (string) $v['notes'],
		);
	}

	private static function validate( array $d, int $exclude = 0, ?array $before = null ): array {
		$e       = array();
		$company = trim( (string) ( $d['company'] ?? '' ) );
		$first   = trim( (string) ( $d['contact_first_name'] ?? '' ) );
		$last    = trim( (string) ( $d['contact_last_name'] ?? '' ) );
		$company_changed = ! $before || $company !== trim( (string) ( $before['company_name'] ?? '' ) );
		$first_changed   = ! $before || $first !== trim( (string) ( $before['contact_first_name'] ?? '' ) );
		$last_changed    = ! $before || $last !== trim( (string) ( $before['contact_last_name'] ?? '' ) );
		if ( '' === $company && $company_changed ) {
			$e['company'] = 'Enter the company name.';
		}
		if ( '' === $first && $first_changed ) {
			$e['contact_first_name'] = 'Enter the first name.';
		}
		if ( '' === $last && $last_changed ) {
			$e['contact_last_name'] = 'Enter the last name.';
		}
		$phone_in      = trim( (string) ( $d['phone'] ?? '' ) );
		$old_phone     = $before ? trim( (string) ( $before['phone'] ?? '' ) ) : '';
		$phone_changed = ! $before || $phone_in !== $old_phone;
		$phone         = $phone_changed ? Db::phone( $phone_in ) : $old_phone;
		if ( $phone_changed && ( '' === $phone || ! Db::phone_ok( $phone ) ) ) {
			$e['phone'] = 'Enter a Kenyan mobile number.';
		}
		$email_in      = strtolower( trim( (string) ( $d['email'] ?? '' ) ) );
		$old_email     = $before ? strtolower( trim( (string) ( $before['email'] ?? '' ) ) ) : '';
		$email_changed = ! $before || $email_in !== $old_email;
		if ( $email_changed && ! Db::email_ok( $email_in ) ) {
			$e['email'] = 'Enter a valid email address.';
		}
		if ( ! $e && $phone_changed ) {
			global $wpdb;
			$dup = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE phone = %s AND id <> %d', $phone, $exclude ) ); // phpcs:ignore WordPress.DB
			if ( $dup ) {
				$e['phone'] = 'Another supplier already uses this phone number.';
			}
		}
		return $e;
	}

	/** @return array|\\WP_Error */
	public static function save( int $id, array $d, \WP_User $actor ) {
		global $wpdb;
		$before = null;
		if ( $id ) {
			$before = self::find( $id );
			if ( ! $before ) {
				return new \WP_Error( 'nca_missing', 'Supplier not found.', array( 'status' => 404 ) );
			}
		}
		$phone_in      = trim( (string) ( $d['phone'] ?? '' ) );
		$old_phone     = $before ? trim( (string) ( $before['phone'] ?? '' ) ) : '';
		$phone_changed = ! $before || $phone_in !== $old_phone;
		$phone         = $phone_changed ? Db::phone( $phone_in ) : $old_phone;
		if ( $phone_changed && '' !== $phone && Db::phone_ok( $phone ) ) {
			$dup = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE phone = %s AND id <> %d', $phone, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
			if ( $dup ) {
				return new \WP_Error( 'nca_duplicate_phone', 'A supplier with this phone number is already on record.', array( 'status' => 409, 'supplier' => self::payload( $dup ) ) );
			}
		}
		$e = self::validate( $d, $id, $before );
		if ( $e ) {
			return new \WP_Error( 'nca_invalid', 'Some details need fixing.', array( 'status' => 422, 'fields' => $e ) );
		}
		$row = array(
			'company_name'       => mb_substr( trim( (string) $d['company'] ), 0, 191 ),
			'contact_first_name' => mb_substr( trim( (string) $d['contact_first_name'] ), 0, 100 ),
			'contact_last_name'  => mb_substr( trim( (string) $d['contact_last_name'] ), 0, 100 ),
			'email'              => mb_substr( strtolower( trim( (string) ( $d['email'] ?? '' ) ) ), 0, 191 ) ?: null,
			'phone'              => $phone ?: null,
			'id_number'          => mb_substr( strtoupper( trim( (string) ( $d['id_number'] ?? '' ) ) ), 0, 50 ) ?: null,
			'vehicle_reg'        => mb_substr( strtoupper( trim( (string) ( $d['vehicle'] ?? '' ) ) ), 0, 20 ) ?: null,
			'status'             => in_array( $d['status'] ?? '', array( 'active', 'suspended', 'banned' ), true ) ? $d['status'] : 'active',
			'notes'              => mb_substr( sanitize_textarea_field( (string) ( $d['notes'] ?? '' ) ), 0, 2000 ) ?: null,
			'updated_at'         => Db::now(),
		);
		if ( $id ) {
			$wpdb->update( self::table(), $row, array( 'id' => $id ) );
			Logger::log( 'supplier.updated', 'supplier', $id, 'Changed supplier ' . $row['company_name'], $before, $row );
		} else {
			$row['created_at'] = Db::now();
			$wpdb->insert( self::table(), $row );
			$id = (int) $wpdb->insert_id;
			Logger::log( 'supplier.created', 'supplier', $id, 'Added supplier ' . $row['company_name'], null, $row );
		}
		return self::payload( self::find( $id ) );
	}

	public static function delete( int $id, \WP_User $actor ) {
		$row = self::find( $id );
		if ( ! $row ) {
			return new \WP_Error( 'nca_missing', 'Supplier not found.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$vt = Schema::t( 'supplier_visits' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $vt WHERE supplier_id = %d", $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( self::table(), array( 'id' => $id ) );
		Logger::log( 'supplier.deleted', 'supplier', $id, 'Deleted supplier ' . $row['company_name'], $row, null );
		return array( 'deleted' => true );
	}

	/** @return array|\\WP_Error */
	public static function register_visit( int $supplier_id, array $d, \WP_User $actor ) {
		$s = self::find( $supplier_id );
		if ( ! $s ) {
			return new \WP_Error( 'nca_missing', 'Supplier not found.', array( 'status' => 404 ) );
		}
		if ( 'active' !== $s['status'] ) {
			return new \WP_Error( 'nca_blocked', 'This supplier is ' . $s['status'] . '.', array( 'status' => 409 ) );
		}
		$date = (string) ( $d['visit_date'] ?? Db::today() );
		if ( ! Clock::valid_date( $date ) ) {
			return new \WP_Error( 'nca_invalid', 'Pick a valid date.', array( 'status' => 422, 'fields' => array( 'visit_date' => 'Pick a valid date.' ) ) );
		}
		global $wpdb;
		$row = array(
			'supplier_id' => $supplier_id,
			'visit_date'  => $date,
			'purpose'     => mb_substr( sanitize_text_field( (string) ( $d['purpose'] ?? '' ) ), 0, 255 ) ?: null,
			'status'      => 'approved',
			'notes'       => mb_substr( sanitize_textarea_field( (string) ( $d['notes'] ?? '' ) ), 0, 2000 ) ?: null,
			'created_at'  => Db::now(),
			'updated_at'  => Db::now(),
		);
		$wpdb->insert( Schema::t( 'supplier_visits' ), $row );
		$id = (int) $wpdb->insert_id;
		Logger::log( 'supplier.visit', 'supplier_visit', $id, 'Booked ' . $s['company_name'] . ' for ' . $date );
		return self::visit_payload( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::t( 'supplier_visits' ) . ' WHERE id = %d', $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB
	}

	/** Sign a supplier in or out. $in false signs out. */
	public static function punch( int $visit_id, bool $in, \WP_User $actor, string $id_number = '' ) {
		global $wpdb;
		$t   = Schema::t( 'supplier_visits' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $visit_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return new \WP_Error( 'nca_missing', 'Supplier visit not found.', array( 'status' => 404 ) );
		}
		if ( $in ) {
			$s = self::find( (int) $row['supplier_id'] );
			if ( ! $s ) {
				return new \WP_Error( 'nca_missing', 'Supplier record not found.', array( 'status' => 404 ) );
			}
			if ( 'active' !== $s['status'] ) {
				return new \WP_Error( 'nca_blocked', 'This supplier is ' . $s['status'] . '.', array( 'status' => 409 ) );
			}
			if ( $row['sign_in_time'] ) {
				return new \WP_Error( 'nca_signed', 'This supplier is already inside.', array( 'status' => 409 ) );
			}
			if ( (string) $row['visit_date'] !== Db::today() ) {
				return new \WP_Error( 'nca_date', 'This visit is for ' . $row['visit_date'] . ', not today.', array( 'status' => 409 ) );
			}
			if ( 'approved' !== $row['status'] ) {
				return new \WP_Error( 'nca_state', 'This visit cannot be signed in.', array( 'status' => 409 ) );
			}
			$given  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $id_number ) );
			$stored = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $s['id_number'] ) );
			if ( in_array( $stored, array( '', 'NA', 'NONE' ), true ) ) {
				$stored = '';
			}
			if ( '' === $given ) {
				return new \WP_Error( 'nca_id', 'Enter the identity number to sign this supplier in.', array( 'status' => 422, 'fields' => array( 'id_number' => 'Enter the identity number.' ) ) );
			}
			if ( '' !== $stored && $given !== $stored ) {
				return new \WP_Error( 'nca_id', 'The identity number does not match.', array( 'status' => 403, 'fields' => array( 'id_number' => 'Check the identity number.' ) ) );
			}
			if ( '' === $stored ) {
				$wpdb->update( self::table(), array( 'id_number' => $given, 'updated_at' => Db::now() ), array( 'id' => (int) $s['id'] ) );
			}
		} elseif ( ! $row['sign_in_time'] ) {
			return new \WP_Error( 'nca_state', 'This supplier is not inside.', array( 'status' => 409 ) );
		}
		$data = $in
			? array( 'sign_in_time' => Db::now(), 'signed_in_by' => $actor->ID, 'updated_at' => Db::now() )
			: array( 'sign_out_time' => Db::now(), 'signed_out_by' => $actor->ID, 'status' => 'completed', 'updated_at' => Db::now() );
		$wpdb->update( $t, $data, array( 'id' => $visit_id ) );
		Logger::log( $in ? 'supplier.signin' : 'supplier.signout', 'supplier_visit', $visit_id, $in ? 'Supplier signed in' : 'Supplier signed out' );
		return self::visit_payload( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $visit_id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB
	}
}
