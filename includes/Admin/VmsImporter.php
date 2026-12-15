<?php
namespace NCA\Admin;

use NCA\Core\Roles;
use NCA\Database\Schema;
use NCA\Domain\Db;

defined( 'ABSPATH' ) || exit;

final class VmsImporter {
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
	}

	public static function menu(): void {
		add_management_page(
			'Import VMS data',
			'Import VMS data',
			'manage_options',
			'nca-vms-import',
			array( __CLASS__, 'render' )
		);
	}

	private static function vms_table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'vms_' . $name;
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	private static function map_user_id( int $id ): ?int {
		if ( $id <= 0 ) {
			return null;
		}
		$u = get_userdata( $id );
		return $u ? $id : null;
	}

	/** @return array{clubs:int,club_skipped:int,recip_members:int,recip_skipped:int,guests:int,guest_skipped:int,users:int} */
	public static function run(): array {
		global $wpdb;

		$summary = array(
			'clubs'          => 0,
			'club_skipped'   => 0,
			'recip_members'  => 0,
			'recip_skipped'  => 0,
			'guests'         => 0,
			'guest_skipped'  => 0,
			'users'          => 0,
		);

		// Clubs first so reciprocal members can be mapped.
		$club_map = array();
		$src = self::vms_table( 'recip_clubs' );
		$dst = Schema::t( 'recip_clubs' );
		if ( self::table_exists( $src ) ) {
			$rows = $wpdb->get_results( "SELECT * FROM {$src}", ARRAY_A ) ?: array();
			foreach ( $rows as $r ) {
				$name = (string) $r['club_name'];
				$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$dst} WHERE club_name = %s", $name ) );
				if ( $existing ) {
					$club_map[ (int) $r['id'] ] = $existing;
					$summary['club_skipped']++;
					continue;
				}
				$row = array(
					'club_name'        => mb_substr( $name, 0, 191 ),
					'club_email'       => ( '' !== (string) $r['club_email'] ) ? mb_substr( strtolower( trim( (string) $r['club_email'] ) ), 0, 191 ) : null,
					'club_phone'       => Db::phone( (string) $r['club_phone'] ) ?: null,
					'club_website'     => ( '' !== (string) $r['club_website'] ) ? mb_substr( esc_url_raw( (string) $r['club_website'] ), 0, 255 ) : null,
					'club_address'     => ( '' !== (string) $r['club_address'] ) ? mb_substr( sanitize_textarea_field( (string) $r['club_address'] ), 0, 1000 ) : null,
					'country'          => ( '' !== (string) $r['country'] ) ? mb_substr( sanitize_text_field( (string) $r['country'] ), 0, 100 ) : null,
					'is_reciprocating' => empty( $r['is_reciprocating'] ) ? 0 : 1,
					'status'           => in_array( (string) $r['club_status'], array( 'active', 'suspended', 'banned' ), true ) ? (string) $r['club_status'] : 'active',
					'notes'            => ( '' !== (string) $r['notes'] ) ? mb_substr( sanitize_textarea_field( (string) $r['notes'] ), 0, 2000 ) : null,
					'created_at'       => ( '' !== (string) $r['created_at'] ) ? (string) $r['created_at'] : Db::now(),
					'updated_at'       => ( '' !== (string) $r['updated_at'] ) ? (string) $r['updated_at'] : Db::now(),
				);
				$wpdb->insert( $dst, $row );
				if ( $wpdb->insert_id ) {
					$club_map[ (int) $r['id'] ] = (int) $wpdb->insert_id;
					$summary['clubs']++;
				} else {
					$summary['club_skipped']++;
				}
			}
		}

		// Reciprocal members.
		$src = self::vms_table( 'recip_members' );
		$dst = Schema::t( 'recip_members' );
		if ( self::table_exists( $src ) ) {
			$rows = $wpdb->get_results( "SELECT * FROM {$src}", ARRAY_A ) ?: array();
			foreach ( $rows as $r ) {
				$club_id = $club_map[ (int) $r['club_id'] ] ?? 0;
				if ( ! $club_id ) {
					// Try a direct match by old id in case clubs were already imported.
					$club_id = (int) $r['club_id'];
				}
				// Validate club exists in app.
				$club_ok = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::t( 'recip_clubs' ) . ' WHERE id = %d', $club_id ) );
				if ( ! $club_ok ) {
					$summary['recip_skipped']++;
					continue;
				}
				$member_number = ( '' !== (string) $r['member_number'] ) ? (string) $r['member_number'] : null;
				$id_number     = strtoupper( trim( (string) $r['id_number'] ) );
				$dup = 0;
				if ( '' !== $id_number ) {
					$dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$dst} WHERE club_id = %d AND id_number = %s", $club_id, $id_number ) );
				}
				if ( ! $dup && $member_number ) {
					$dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$dst} WHERE club_id = %d AND member_number = %s", $club_id, $member_number ) );
				}
				if ( $dup ) {
					$summary['recip_skipped']++;
					continue;
				}
				$row = array(
					'club_id'       => $club_id,
					'first_name'    => mb_substr( trim( (string) $r['first_name'] ), 0, 100 ),
					'last_name'     => mb_substr( trim( (string) $r['last_name'] ), 0, 100 ),
					'email'         => ( '' !== (string) $r['email'] ) ? mb_substr( strtolower( trim( (string) $r['email'] ) ), 0, 191 ) : null,
					'phone'         => Db::phone( (string) $r['phone_number'] ) ?: null,
					'id_number'     => $id_number ?: null,
					'member_number' => $member_number,
					'status'        => in_array( (string) $r['member_status'], array( 'active', 'suspended', 'banned' ), true ) ? (string) $r['member_status'] : 'active',
					'created_at'    => ( '' !== (string) $r['created_at'] ) ? (string) $r['created_at'] : Db::now(),
					'updated_at'    => ( '' !== (string) $r['updated_at'] ) ? (string) $r['updated_at'] : Db::now(),
				);
				$wpdb->insert( $dst, $row );
				if ( $wpdb->insert_id ) {
					$summary['recip_members']++;
				} else {
					$summary['recip_skipped']++;
				}
			}
		}

		// Guests.
		$src = self::vms_table( 'guests' );
		$dst = Schema::t( 'guests' );
		if ( self::table_exists( $src ) ) {
			$rows = $wpdb->get_results( "SELECT * FROM {$src}", ARRAY_A ) ?: array();
			foreach ( $rows as $r ) {
				$phone = Db::phone( (string) $r['phone_number'] );
				if ( '' === $phone ) {
					$summary['guest_skipped']++;
					continue;
				}
				$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$dst} WHERE phone = %s", $phone ) );
				if ( $exists ) {
					$summary['guest_skipped']++;
					continue;
				}
				$idno = strtoupper( trim( (string) $r['id_number'] ) );
				if ( '' !== $idno ) {
					$dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$dst} WHERE id_number = %s", $idno ) );
					if ( $dup ) {
						$summary['guest_skipped']++;
						continue;
					}
				}
				$row = array(
					'first_name' => mb_substr( trim( (string) $r['first_name'] ), 0, 100 ),
					'last_name'  => mb_substr( trim( (string) $r['last_name'] ), 0, 100 ),
					'email'      => ( '' !== (string) $r['email'] ) ? mb_substr( strtolower( trim( (string) $r['email'] ) ), 0, 191 ) : null,
					'phone'      => $phone,
					'id_number'  => $idno ?: null,
					'status'     => in_array( (string) $r['guest_status'], array( 'active', 'suspended', 'banned' ), true ) ? (string) $r['guest_status'] : 'active',
					'notes'      => ( '' !== (string) $r['notes'] ) ? mb_substr( sanitize_textarea_field( (string) $r['notes'] ), 0, 2000 ) : null,
					'aliases'    => ( '' !== (string) $r['aliases'] ) ? mb_substr( sanitize_textarea_field( (string) $r['aliases'] ), 0, 2000 ) : null,
					'created_by' => self::map_user_id( (int) $r['created_by'] ),
					'created_at' => ( '' !== (string) $r['created_at'] ) ? (string) $r['created_at'] : Db::now(),
					'updated_at' => ( '' !== (string) $r['updated_at'] ) ? (string) $r['updated_at'] : Db::now(),
				);
				$wpdb->insert( $dst, $row );
				if ( $wpdb->insert_id ) {
					$summary['guests']++;
				} else {
					$summary['guest_skipped']++;
				}
			}
		}

		// Members and staff are WordPress users: copy VMS meta onto app meta keys.
		$users = get_users( array( 'fields' => 'all' ) );
		foreach ( $users as $u ) {
			$touched = false;

			$vms_phone = (string) get_user_meta( $u->ID, 'vms_phone', true );
			if ( '' !== $vms_phone && '' === (string) get_user_meta( $u->ID, 'nca_phone', true ) ) {
				update_user_meta( $u->ID, 'nca_phone', Db::phone( $vms_phone ) );
				$touched = true;
			}

			$vms_member_no = (string) get_user_meta( $u->ID, 'vms_member_number', true );
			if ( '' !== $vms_member_no && '' === (string) get_user_meta( $u->ID, 'nca_member_no', true ) ) {
				update_user_meta( $u->ID, 'nca_member_no', preg_replace( '/[^A-Za-z0-9\-\/]/', '', $vms_member_no ) );
				$touched = true;
			}

			$vms_staff_no = (string) get_user_meta( $u->ID, 'vms_staff_number', true );
			if ( '' === $vms_staff_no ) {
				$vms_staff_no = (string) get_user_meta( $u->ID, 'vms_employee_number', true );
			}
			if ( '' !== $vms_staff_no && '' === (string) get_user_meta( $u->ID, 'nca_member_no', true ) ) {
				update_user_meta( $u->ID, 'nca_member_no', preg_replace( '/[^A-Za-z0-9\-\/]/', '', $vms_staff_no ) );
				$touched = true;
			}

			$vms_status = (string) get_user_meta( $u->ID, 'vms_member_status', true );
			if ( '' === $vms_status ) {
				$vms_status = (string) get_user_meta( $u->ID, 'vms_staff_status', true );
			}
			if ( '' !== $vms_status && '' === (string) get_user_meta( $u->ID, 'nca_status', true ) ) {
				$app_status = ( 'active' === $vms_status ) ? 'active' : 'suspended';
				update_user_meta( $u->ID, 'nca_status', $app_status );
				$touched = true;
			}

			if ( in_array( 'chairman', (array) $u->roles, true ) ) {
				// The chairman is a member who carries the chairman flag, not a staff role.
				if ( ! in_array( Roles::MEMBER, (array) $u->roles, true ) ) {
					$u->set_role( Roles::MEMBER );
				}
				if ( ! get_user_meta( $u->ID, 'nca_chairman', true ) ) {
					update_user_meta( $u->ID, 'nca_chairman', 1 );
				}
				$member_caps = Roles::caps_for( Roles::MEMBER );
				foreach ( array_keys( Roles::caps_for( Roles::CHAIRMAN ) ) as $cap ) {
					if ( ! isset( $member_caps[ $cap ] ) ) {
						$u->add_cap( $cap );
					}
				}
				$touched = true;
			}

			$role = Roles::primary_role( $u );
			if ( in_array( $role, array( Roles::RECEPTION, Roles::GATE, Roles::GOLF_ADMIN, Roles::CLUB_ADMIN, Roles::GENERAL_MANAGER ), true ) ) {
				if ( '' === (string) get_user_meta( $u->ID, 'nca_staff_title', true ) ) {
					$labels = Roles::all();
					update_user_meta( $u->ID, 'nca_staff_title', $labels[ $role ] ?? $role );
					$touched = true;
				}
			}

			// Opt-outs: VMS stores receive flags (1 = receive), app stores optout (1 = opted out).
			$vms_receive_sms = get_user_meta( $u->ID, 'vms_receive_sms', true );
			if ( '' !== (string) $vms_receive_sms && get_user_meta( $u->ID, 'nca_optout_sms', true ) === '' ) {
				update_user_meta( $u->ID, 'nca_optout_sms', ( (int) $vms_receive_sms === 0 ) ? 1 : 0 );
				$touched = true;
			}
			$vms_receive_email = get_user_meta( $u->ID, 'vms_receive_email', true );
			if ( '' !== (string) $vms_receive_email && get_user_meta( $u->ID, 'nca_optout_email', true ) === '' ) {
				update_user_meta( $u->ID, 'nca_optout_email', ( (int) $vms_receive_email === 0 ) ? 1 : 0 );
				$touched = true;
			}

			if ( $touched ) {
				$summary['users']++;
			}
		}

		return $summary;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have access to this page.' );
		}
		$message = '';
		if ( isset( $_POST['nca_vms_import'] ) && check_admin_referer( 'nca_vms_import' ) ) {
			$summary = self::run();
			$message = sprintf(
				'Imported: %d clubs, %d reciprocal members, %d guests, %d users updated. Skipped: %d clubs, %d reciprocal members, %d guests.',
				$summary['clubs'],
				$summary['recip_members'],
				$summary['guests'],
				$summary['users'],
				$summary['club_skipped'],
				$summary['recip_skipped'],
				$summary['guest_skipped']
			);
		}

		$vms_tables = array( 'guests', 'recip_clubs', 'recip_members' );
		echo '<div class="wrap">';
		echo '<h1>Import VMS data</h1>';
		echo '<p>One-time importer. Reads VMS tables (<code>wp_vms_*</code>) and VMS user meta in this database and copies them into the app tables. Existing records are skipped.</p>';
		if ( $message ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $message ) . '</p></div>';
		}
		echo '<h2>VMS tables found</h2><ul>';
		foreach ( $vms_tables as $t ) {
			$name = self::vms_table( $t );
			$exists = self::table_exists( $name );
			$count = 0;
			if ( $exists ) {
				global $wpdb;
				$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$name}" );
			}
			echo '<li><code>' . esc_html( $name ) . '</code>: ' . ( $exists ? esc_html( $count . ' rows' ) : 'not found' ) . '</li>';
		}
		global $wpdb;
		$user_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		echo '<li>WordPress users: ' . esc_html( (string) $user_count ) . '</li>';
		echo '</ul>';
		echo '<form method="post">';
		wp_nonce_field( 'nca_vms_import' );
		echo '<input type="hidden" name="nca_vms_import" value="1">';
		echo '<p><button type="submit" class="button button-primary">Run import</button></p>';
		echo '</form>';
		echo '</div>';
	}
}
