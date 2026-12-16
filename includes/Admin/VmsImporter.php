<?php
namespace NCA\Admin;

use NCA\Core\Roles;
use NCA\Core\Secrets;
use NCA\Core\Settings;
use NCA\Database\Schema;
use NCA\Domain\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Brings data from the old VMS database into the app.
 *
 * It reads staging tables named {prefix}vms_* in the same database:
 * guests, guest_visits, recip_clubs, recip_members, recip_visits,
 * accom_guests, accom_visits, suppliers, supplier_visits, audit_logs, sms_logs,
 * plus optional vms_users, vms_usermeta, vms_options and vms_posts.
 * When vms_users is missing it reads the current users/usermeta (in-place use).
 *
 * It can run again and again: the import_map table remembers old id to new id,
 * so new records are added, changed records are updated, and nothing doubles.
 */
final class VmsImporter {
	/** @var array<string, array<int,int>> */
	private static array $map = array();
	/** @var string[] */
	private static array $errors = array();
	private static string $user_table = '';
	private static string $usermeta_table = '';
	private static bool $staged_users = false;

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nca import-vms', array( __CLASS__, 'cli' ) );
		}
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

	public static function cli(): void {
		$summary = self::run();
		foreach ( $summary as $key => $counts ) {
			if ( ! is_array( $counts ) ) {
				continue;
			}
			\WP_CLI::line( sprintf( '%-15s created %d, updated %d, skipped %d, failed %d', $key, $counts['created'] ?? 0, $counts['updated'] ?? 0, $counts['skipped'] ?? 0, $counts['failed'] ?? 0 ) );
		}
		foreach ( self::$errors as $e ) {
			\WP_CLI::warning( $e );
		}
		\WP_CLI::success( 'VMS import finished.' );
	}

	private static function src( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'vms_' . $name;
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	private static function vms_option( string $name, $default = null ) {
		global $wpdb;
		$table = self::src( 'options' );
		if ( self::table_exists( $table ) ) {
			$val = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s LIMIT 1", $name ) );
			if ( null !== $val ) {
				return maybe_unserialize( $val );
			}
		}
		$val = get_option( $name, null );
		return null !== $val ? $val : $default;
	}

	private static function load_map(): void {
		global $wpdb;
		self::$map = array();
		$table = Schema::t( 'import_map' );
		$rows  = $wpdb->get_results( "SELECT entity, old_id, new_id FROM {$table}", ARRAY_A ) ?: array();
		foreach ( $rows as $r ) {
			self::$map[ $r['entity'] ][ (int) $r['old_id'] ] = (int) $r['new_id'];
		}
	}

	private static function mapped( string $entity, int $old_id ): int {
		return (int) ( self::$map[ $entity ][ $old_id ] ?? 0 );
	}

	private static function remember( string $entity, int $old_id, int $new_id ): void {
		if ( $old_id <= 0 || $new_id <= 0 ) {
			return;
		}
		if ( self::mapped( $entity, $old_id ) === $new_id ) {
			return;
		}
		global $wpdb;
		self::$map[ $entity ][ $old_id ] = $new_id;
		$wpdb->replace(
			Schema::t( 'import_map' ),
			array(
				'source'     => 'vms',
				'entity'     => $entity,
				'old_id'     => $old_id,
				'new_id'     => $new_id,
				'updated_at' => Db::now(),
			)
		);
	}

	private static function bump( array &$summary, string $key, string $field ): void {
		if ( ! isset( $summary[ $key ] ) ) {
			$summary[ $key ] = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 );
		}
		$summary[ $key ][ $field ] = ( $summary[ $key ][ $field ] ?? 0 ) + 1;
	}

	private static function find_id( string $table, array $where ): int {
		global $wpdb;
		$parts = array();
		$vals  = array();
		foreach ( $where as $col => $val ) {
			if ( null === $val || '' === $val ) {
				continue;
			}
			$parts[] = "`{$col}` = %s";
			$vals[]  = (string) $val;
		}
		if ( ! $parts ) {
			return 0;
		}
		$sql = "SELECT id FROM {$table} WHERE " . implode( ' AND ', $parts ) . ' LIMIT 1';
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $vals ) );
	}

	private static function id_exists( string $table, int $id ): bool {
		global $wpdb;
		if ( $id <= 0 ) {
			return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", $id ) );
	}

	/**
	 * Insert or update one row.
	 *
	 * @param array<string,mixed> $row
	 * @param array<string,mixed> $summary
	 */
	private static function save_row( string $entity, string $table, int $old_id, int $existing_id, array $row, string $key, array &$summary, bool $update_existing = true ): int {
		global $wpdb;
		if ( $existing_id > 0 && ! self::id_exists( $table, $existing_id ) ) {
			$existing_id = 0;
		}
		if ( $existing_id > 0 ) {
			if ( $update_existing ) {
				$ok = $wpdb->update( $table, $row, array( 'id' => $existing_id ) );
				if ( false === $ok ) {
					self::bump( $summary, $key, 'failed' );
					self::$errors[] = "{$entity} {$old_id}: " . $wpdb->last_error;
					return $existing_id;
				}
				self::bump( $summary, $key, 'updated' );
			} else {
				self::bump( $summary, $key, 'skipped' );
			}
			self::remember( $entity, $old_id, $existing_id );
			return $existing_id;
		}
		$ok = $wpdb->insert( $table, $row );
		if ( ! $ok ) {
			self::bump( $summary, $key, 'failed' );
			self::$errors[] = "{$entity} {$old_id}: " . $wpdb->last_error;
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		self::remember( $entity, $old_id, $id );
		self::bump( $summary, $key, 'created' );
		return $id;
	}

	private static function rows( string $table ): array {
		global $wpdb;
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		return $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ) ?: array();
	}

	private static function dt( $v, ?string $fallback = null ): string {
		$v = trim( (string) $v );
		return '' !== $v ? $v : ( $fallback ?? Db::now() );
	}

	private static function dtn( $v ): ?string {
		$v = trim( (string) $v );
		return '' !== $v ? $v : null;
	}

	private static function status( $v, array $allowed = array( 'active', 'suspended', 'banned' ) ): string {
		$v = strtolower( trim( (string) $v ) );
		return in_array( $v, $allowed, true ) ? $v : $allowed[0];
	}

	/** @return array<string,array<string,int>> */
	public static function run(): array {
		global $wpdb;
		@set_time_limit( 0 );
		self::$errors = array();
		Schema::maybe_upgrade();
		self::load_map();

		$summary = array();
		foreach ( array( 'users', 'recip_clubs', 'recip_members', 'guests', 'guest_visits', 'recip_visits', 'suppliers', 'supplier_visits', 'accom_guests', 'accom_visits' ) as $k ) {
			$summary[ $k ] = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 );
		}
		$summary['settings'] = array( 'changed' => 0 );

		self::import_users( $summary );
		self::import_clubs( $summary );
		self::import_recip_members( $summary );
		self::import_guests( $summary );
		self::import_suppliers( $summary );
		self::import_accom_guests( $summary );
		self::import_guest_visits( $summary );
		self::import_recip_visits( $summary );
		self::import_supplier_visits( $summary );
		self::import_accom_visits( $summary );
		self::import_settings( $summary );

		wp_cache_flush();
		return $summary;
	}

	private static function user_source(): bool {
		global $wpdb;
		$u  = self::src( 'users' );
		$um = self::src( 'usermeta' );
		if ( self::table_exists( $u ) ) {
			self::$user_table     = $u;
			self::$usermeta_table = $um;
			self::$staged_users   = true;
			return true;
		}
		self::$user_table     = $wpdb->users;
		self::$usermeta_table = $wpdb->usermeta;
		self::$staged_users   = false;
		return true;
	}

	private static function user_meta_allowed( string $k ): bool {
		// Copy every piece of user metadata, except the old role map and session tokens.
		if ( in_array( $k, array( 'wp_capabilities', 'wp_user_level', 'session_tokens' ), true ) ) {
			return false;
		}
		if ( 0 === strpos( $k, '_transient' ) ) {
			return false;
		}
		return true;
	}

	private static function apply_role( int $uid, string $role, bool $chairman ): void {
		$u = new \WP_User( $uid );
		if ( ! $u->exists() ) {
			return;
		}
		$current = (array) $u->roles;
		if ( in_array( Roles::ADMIN, $current, true ) && Roles::ADMIN === $role ) {
			// Keep the site owner as administrator.
		} elseif ( Roles::ADMIN !== $role ) {
			if ( in_array( Roles::ADMIN, $current, true ) ) {
				return;
			}
			$u->set_role( $chairman ? Roles::MEMBER : $role );
		} else {
			$u->set_role( Roles::ADMIN );
		}
		if ( $chairman ) {
			update_user_meta( $uid, 'nca_chairman', 1 );
			$u = new \WP_User( $uid );
			$member_caps = Roles::caps_for( Roles::MEMBER );
			foreach ( array_keys( Roles::caps_for( Roles::CHAIRMAN ) ) as $cap ) {
				if ( ! isset( $member_caps[ $cap ] ) ) {
					$u->add_cap( $cap );
				}
			}
		} else {
			delete_user_meta( $uid, 'nca_chairman' );
		}
	}

	private static function import_users( array &$summary ): void {
		global $wpdb;
		self::user_source();
		$users = $wpdb->get_results( 'SELECT * FROM ' . self::$user_table, ARRAY_A ) ?: array();
		$meta  = array();
		if ( self::table_exists( self::$usermeta_table ) ) {
			$metarows = $wpdb->get_results( 'SELECT user_id, meta_key, meta_value FROM ' . self::$usermeta_table, ARRAY_A ) ?: array();
			foreach ( $metarows as $m ) {
				$meta[ (int) $m['user_id'] ][ $m['meta_key'] ][] = $m['meta_value'];
			}
		}
		$legacy = Roles::legacy_map();

		foreach ( $users as $u ) {
			$old_id = (int) $u['ID'];
			$um     = $meta[ $old_id ] ?? array();
			$mv     = static function ( string $k ) use ( $um ) {
				if ( empty( $um[ $k ] ) ) {
					return '';
				}
				$v = maybe_unserialize( $um[ $k ][0] );
				return is_scalar( $v ) ? (string) $v : '';
			};

			// Read the VMS role from the capabilities meta. The helper above only
			// returns scalar values, so capabilities (an array) must be read raw.
			$caps_raw = '';
			if ( ! empty( $um['wp_capabilities'] ) && is_array( $um['wp_capabilities'] ) ) {
				$caps_raw = (string) $um['wp_capabilities'][0];
			} elseif ( ! empty( $um[ $wpdb->prefix . 'capabilities' ] ) && is_array( $um[ $wpdb->prefix . 'capabilities' ] ) ) {
				$caps_raw = (string) $um[ $wpdb->prefix . 'capabilities' ][0];
			}
			$caps_arr = maybe_unserialize( $caps_raw );
			$roles    = is_array( $caps_arr ) ? array_keys( array_filter( $caps_arr ) ) : array();
			$chairman = in_array( 'chairman', $roles, true );
			$mapped_role = Roles::MEMBER;
			foreach ( $roles as $r ) {
				if ( 'chairman' === $r ) {
					continue;
				}
				if ( ! isset( $legacy[ $r ] ) ) {
					continue;
				}
				$candidate = $legacy[ $r ];
				// Prefer a staff or admin role over a plain member role.
				if ( in_array( $candidate, Roles::staff_roles(), true ) || in_array( $candidate, array( Roles::ADMIN, Roles::GOLF_ADMIN, Roles::CLUB_ADMIN, Roles::GENERAL_MANAGER ), true ) ) {
					$mapped_role = $candidate;
					break;
				}
				if ( Roles::MEMBER === $mapped_role ) {
					$mapped_role = $candidate;
				}
			}
			// Staff accounts in VMS carry vms_staff_status; make sure they land
			// on a staff role even when their WP role slug is missing or unknown.
			$staff_status = $mv( 'vms_staff_status' );
			if ( '' !== $staff_status && Roles::MEMBER === $mapped_role ) {
				$mapped_role = Roles::RECEPTION;
			}
			if ( $chairman ) {
				$mapped_role = Roles::MEMBER;
			}

			$uid     = self::mapped( 'user', $old_id );
			$created = false;
			if ( $uid > 0 && ! get_userdata( $uid ) ) {
				$uid = 0;
			}
			if ( ! $uid ) {
				$u_login = sanitize_user( (string) $u['user_login'], true );
				$found   = $u_login ? get_user_by( 'login', $u_login ) : false;
				if ( ! $found && ! empty( $u['user_email'] ) ) {
					$found = get_user_by( 'email', sanitize_email( (string) $u['user_email'] ) );
				}
				if ( $found ) {
					$uid = (int) $found->ID;
				}
			}

			if ( ! $uid ) {
				$login = sanitize_user( (string) $u['user_login'], true );
				if ( '' === $login ) {
					$login = 'vms_user_' . $old_id;
				}
				$base = $login;
				$i    = 1;
				while ( username_exists( $login ) ) {
					$login = $base . '_' . $old_id . ( $i > 1 ? '_' . $i : '' );
					++$i;
				}
				$email = sanitize_email( (string) $u['user_email'] );
				if ( $email && email_exists( $email ) ) {
					$email = '';
				}
				$display = trim( (string) ( $u['display_name'] ?: $u['user_login'] ) );
				$uid = wp_insert_user(
					array(
						'user_login'      => $login,
						'user_pass'       => wp_generate_password( 32, true ),
						'user_email'      => $email,
						'display_name'    => $display ?: $login,
						'user_nicename'   => sanitize_title( $login ),
						'user_registered' => self::dt( $u['user_registered'] ?? '' ),
						'role'            => $mapped_role,
					)
				);
				if ( is_wp_error( $uid ) ) {
					self::bump( $summary, 'users', 'failed' );
					self::$errors[] = 'user ' . $old_id . ': ' . $uid->get_error_message();
					continue;
				}
				$wpdb->update(
					$wpdb->users,
					array(
						'user_pass'           => (string) $u['user_pass'],
						'user_nicename'       => sanitize_title( (string) ( $u['user_nicename'] ?: $login ) ),
						'user_url'            => (string) ( $u['user_url'] ?? '' ),
						'user_activation_key' => '',
						'user_status'         => 0,
					),
					array( 'ID' => $uid )
				);
				if ( $email ) {
					$wpdb->update( $wpdb->users, array( 'user_email' => $email ), array( 'ID' => $uid ) );
				}
				clean_user_cache( $uid );
				$created = true;
			}

			self::remember( 'user', $old_id, (int) $uid );

			// Keep the VMS password hash, so imported accounts can sign in.
			if ( $uid && ! empty( $u['user_pass'] ) ) {
				$wpdb->update( $wpdb->users, array( 'user_pass' => (string) $u['user_pass'] ), array( 'ID' => $uid ) );
			}
			// Keep the VMS email address when it is usable.
			$vms_email = sanitize_email( (string) ( $u['user_email'] ?? '' ) );
			if ( $uid && $vms_email && is_email( $vms_email ) ) {
				$owner = email_exists( $vms_email );
				if ( ! $owner || (int) $owner === (int) $uid ) {
					wp_update_user( array( 'ID' => $uid, 'user_email' => $vms_email ) );
				}
			}
			// Keep names from the VMS record.
			$first_name = $mv( 'first_name' );
			$last_name  = $mv( 'last_name' );
			if ( '' === $first_name ) {
				$first_name = trim( (string) ( $u['display_name'] ?? '' ) );
			}
			if ( $uid && ( '' !== $first_name || '' !== $last_name ) ) {
				$upd = array( 'ID' => $uid );
				if ( '' !== $first_name ) {
					$upd['first_name'] = $first_name;
				}
				if ( '' !== $last_name ) {
					$upd['last_name'] = $last_name;
				}
				if ( '' !== $first_name || '' !== $last_name ) {
					$upd['display_name'] = trim( $first_name . ' ' . $last_name );
				}
				wp_update_user( $upd );
			}

			self::apply_role( (int) $uid, $mapped_role, $chairman );

			// Make sure every imported account can sign in by default.
			if ( $uid && '' === (string) get_user_meta( $uid, 'nca_status', true ) ) {
				update_user_meta( $uid, 'nca_status', 'active' );
			}

			// Copy all VMS user metadata, so imported accounts keep their details.
			foreach ( $um as $k => $vals ) {
				if ( ! self::user_meta_allowed( (string) $k ) || empty( $vals ) ) {
					continue;
				}
				$val = maybe_unserialize( $vals[0] );
				update_user_meta( (int) $uid, (string) $k, $val );
			}

			// Then set the app's own meta keys.
			$phone = $mv( 'vms_phone' );
			if ( '' === $phone ) {
				$phone = $mv( 'phone_number' );
			}
			if ( '' !== $phone ) {
				$norm = Db::phone( $phone );
				if ( '' !== $norm ) {
					update_user_meta( (int) $uid, 'nca_phone', $norm );
				}
			}
			$member_no = $mv( 'vms_member_number' );
			if ( '' === $member_no ) {
				$member_no = $mv( 'vms_staff_number' );
			}
			if ( '' === $member_no ) {
				$member_no = $mv( 'member_number' );
			}
			if ( '' !== $member_no ) {
				$clean = preg_replace( '/[^A-Za-z0-9\-\/]/', '', $member_no );
				if ( '' !== $clean ) {
					update_user_meta( (int) $uid, 'nca_member_no', $clean );
				}
			}
			$vstatus = $mv( 'vms_member_status' );
			if ( '' === $vstatus ) {
				$vstatus = $mv( 'vms_staff_status' );
			}
			if ( '' !== $vstatus ) {
				update_user_meta( (int) $uid, 'nca_status', self::status( $vstatus ) );
			}
			if ( in_array( $mapped_role, Roles::staff_roles(), true ) ) {
				$labels = Roles::all();
				update_user_meta( (int) $uid, 'nca_staff_title', $labels[ $mapped_role ] ?? $mapped_role );
			}
			foreach ( array( 'vms_receive_sms' => 'nca_optout_sms', 'vms_receive_email' => 'nca_optout_email' ) as $src_key => $dst_key ) {
				if ( isset( $um[ $src_key ] ) ) {
					$v = strtolower( trim( (string) maybe_unserialize( $um[ $src_key ][0] ) ) );
					$optout = in_array( $v, array( '0', 'no', 'false', '' ), true ) ? 1 : 0;
					update_user_meta( (int) $uid, $dst_key, $optout );
				}
			}

			self::bump( $summary, 'users', $created ? 'created' : 'updated' );
		}
	}

	private static function import_clubs( array &$summary ): void {
		global $wpdb;
		$src = self::src( 'recip_clubs' );
		$dst = Schema::t( 'recip_clubs' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id = (int) $r['id'];
			$name   = mb_substr( trim( (string) $r['club_name'] ), 0, 191 );
			if ( '' === $name ) {
				self::bump( $summary, 'recip_clubs', 'skipped' );
				continue;
			}
			$existing = self::mapped( 'recip_club', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_id( $dst, array( 'club_name' => $name ) );
			}
			$row = array(
				'club_name'        => $name,
				'club_email'       => '' !== trim( (string) $r['club_email'] ) ? mb_substr( strtolower( trim( (string) $r['club_email'] ) ), 0, 191 ) : null,
				'club_phone'       => Db::phone( (string) $r['club_phone'] ) ?: null,
				'club_website'     => '' !== trim( (string) $r['club_website'] ) ? mb_substr( esc_url_raw( (string) $r['club_website'] ), 0, 255 ) : null,
				'club_address'     => '' !== trim( (string) $r['club_address'] ) ? mb_substr( sanitize_textarea_field( (string) $r['club_address'] ), 0, 1000 ) : null,
				'country'          => '' !== trim( (string) $r['country'] ) ? mb_substr( sanitize_text_field( (string) $r['country'] ), 0, 100 ) : null,
				'is_reciprocating' => empty( $r['is_reciprocating'] ) ? 0 : 1,
				'status'           => self::status( $r['club_status'] ?? '' ),
				'notes'            => '' !== trim( (string) $r['notes'] ) ? mb_substr( sanitize_textarea_field( (string) $r['notes'] ), 0, 2000 ) : null,
				'created_at'       => self::dt( $r['created_at'] ?? '' ),
				'updated_at'       => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'recip_club', $dst, $old_id, $existing, $row, 'recip_clubs', $summary );
		}
	}

	private static function import_recip_members( array &$summary ): void {
		$src = self::src( 'recip_members' );
		$dst = Schema::t( 'recip_members' );
		$clubs = Schema::t( 'recip_clubs' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id     = (int) $r['id'];
			$raw_club   = (int) ( $r['club_id'] ?? 0 );
			$club_id    = $raw_club > 0 ? self::mapped( 'recip_club', $raw_club ) : 0;
			if ( ! $club_id && $raw_club > 0 ) {
				$club_id = $raw_club;
			}
			if ( $club_id > 0 && ! self::id_exists( $clubs, $club_id ) ) {
				$club_id = 0;
			}
			$first = mb_substr( trim( (string) $r['first_name'] ), 0, 100 );
			$last  = mb_substr( trim( (string) $r['last_name'] ), 0, 100 );
			$idno  = strtoupper( trim( (string) $r['id_number'] ) );
			$mno   = '' !== trim( (string) $r['member_number'] ) ? mb_substr( trim( (string) $r['member_number'] ), 0, 50 ) : null;
			$email = '' !== trim( (string) $r['email'] ) ? mb_substr( strtolower( trim( (string) $r['email'] ) ), 0, 191 ) : null;
			$phone = Db::phone( (string) $r['phone_number'] ) ?: null;

			$existing = self::mapped( 'recip_member', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = 0;
				if ( '' !== $idno ) {
					$existing = self::find_id( $dst, array( 'club_id' => $club_id, 'id_number' => $idno ) );
				}
				if ( ! $existing && $mno ) {
					$existing = self::find_id( $dst, array( 'club_id' => $club_id, 'member_number' => $mno ) );
				}
				if ( ! $existing && $email ) {
					$existing = self::find_id( $dst, array( 'club_id' => $club_id, 'email' => $email ) );
				}
				if ( ! $existing && $phone ) {
					$existing = self::find_id( $dst, array( 'club_id' => $club_id, 'phone' => $phone ) );
				}
				if ( ! $existing && ( $first || $last ) ) {
					$existing = self::find_id( $dst, array( 'club_id' => $club_id, 'first_name' => $first, 'last_name' => $last ) );
				}
			}
			$row = array(
				'club_id'       => $club_id,
				'first_name'    => $first,
				'last_name'     => $last,
				'email'         => $email,
				'phone'         => $phone,
				'id_number'     => '' !== $idno ? $idno : null,
				'member_number' => $mno,
				'status'        => self::status( $r['member_status'] ?? '' ),
				'created_at'    => self::dt( $r['created_at'] ?? '' ),
				'updated_at'    => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'recip_member', $dst, $old_id, $existing, $row, 'recip_members', $summary );
		}
	}

	private static function import_guests( array &$summary ): void {
		$src = self::src( 'guests' );
		$dst = Schema::t( 'guests' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id = (int) $r['id'];
			$phone  = Db::phone( (string) $r['phone_number'] );
			if ( '' === $phone ) {
				self::bump( $summary, 'guests', 'skipped' );
				continue;
			}
			$idno  = strtoupper( trim( (string) $r['id_number'] ) );
			$email = '' !== trim( (string) $r['email'] ) ? mb_substr( strtolower( trim( (string) $r['email'] ) ), 0, 191 ) : null;

			$existing = self::mapped( 'guest', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_id( $dst, array( 'phone' => $phone ) );
				if ( ! $existing && '' !== $idno ) {
					$existing = self::find_id( $dst, array( 'id_number' => $idno ) );
				}
			}
			$row = array(
				'first_name' => mb_substr( trim( (string) $r['first_name'] ), 0, 100 ),
				'last_name'  => mb_substr( trim( (string) $r['last_name'] ), 0, 100 ),
				'email'      => $email,
				'phone'      => $phone,
				'id_number'  => '' !== $idno ? $idno : null,
				'status'     => self::status( $r['guest_status'] ?? '' ),
				'notes'      => '' !== trim( (string) $r['notes'] ) ? mb_substr( sanitize_textarea_field( (string) $r['notes'] ), 0, 2000 ) : null,
				'aliases'    => '' !== trim( (string) $r['aliases'] ) ? mb_substr( sanitize_textarea_field( (string) $r['aliases'] ), 0, 2000 ) : null,
				'created_by' => self::mapped( 'user', (int) $r['created_by'] ) ?: null,
				'created_at' => self::dt( $r['created_at'] ?? '' ),
				'updated_at' => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'guest', $dst, $old_id, $existing, $row, 'guests', $summary );
		}
	}

	private static function import_suppliers( array &$summary ): void {
		$src = self::src( 'suppliers' );
		$dst = Schema::t( 'suppliers' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id = (int) $r['id'];
			$phone  = Db::phone( (string) $r['phone_number'] );
			if ( '' === $phone ) {
				self::bump( $summary, 'suppliers', 'skipped' );
				continue;
			}
			$first   = trim( (string) ( $r['contact_first_name'] ?: $r['first_name'] ) );
			$last    = trim( (string) ( $r['contact_last_name'] ?: $r['last_name'] ) );
			$company = trim( (string) ( $r['company_name'] ?? '' ) );
			if ( '' === $company ) {
				$company = trim( $first . ' ' . $last ) ?: 'Supplier';
			}
			$idno   = strtoupper( trim( (string) $r['id_number'] ) );
			$status = $r['supplier_status'] ?? ( $r['guest_status'] ?? 'active' );

			$existing = self::mapped( 'supplier', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_id( $dst, array( 'phone' => $phone ) );
			}
			$row = array(
				'company_name'       => mb_substr( $company, 0, 191 ),
				'contact_first_name' => mb_substr( $first, 0, 100 ),
				'contact_last_name'  => mb_substr( $last, 0, 100 ),
				'email'              => '' !== trim( (string) $r['email'] ) ? mb_substr( strtolower( trim( (string) $r['email'] ) ), 0, 191 ) : null,
				'phone'              => $phone,
				'id_number'          => '' !== $idno ? $idno : null,
				'vehicle_reg'        => '' !== trim( (string) $r['vehicle_reg'] ) ? mb_substr( strtoupper( trim( (string) $r['vehicle_reg'] ) ), 0, 20 ) : null,
				'status'             => self::status( $status ),
				'notes'              => null,
				'created_at'         => self::dt( $r['created_at'] ?? '' ),
				'updated_at'         => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'supplier', $dst, $old_id, $existing, $row, 'suppliers', $summary );
		}
	}

	private static function import_accom_guests( array &$summary ): void {
		$src = self::src( 'accom_guests' );
		$dst = Schema::t( 'accom_guests' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id = (int) $r['id'];
			$phone  = Db::phone( (string) $r['phone_number'] );
			if ( '' === $phone ) {
				self::bump( $summary, 'accom_guests', 'skipped' );
				continue;
			}
			$existing = self::mapped( 'accom_guest', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_id( $dst, array( 'phone' => $phone ) );
			}
			$row = array(
				'first_name'  => mb_substr( trim( (string) $r['first_name'] ), 0, 100 ),
				'last_name'   => mb_substr( trim( (string) $r['last_name'] ), 0, 100 ),
				'email'       => '' !== trim( (string) $r['email'] ) ? mb_substr( strtolower( trim( (string) $r['email'] ) ), 0, 191 ) : null,
				'phone'       => $phone,
				'id_number'   => '' !== trim( (string) $r['id_number'] ) ? mb_substr( strtoupper( trim( (string) $r['id_number'] ) ), 0, 50 ) : null,
				'vehicle_reg' => '' !== trim( (string) $r['vehicle_reg'] ) ? mb_substr( strtoupper( trim( (string) $r['vehicle_reg'] ) ), 0, 20 ) : null,
				'status'      => self::status( $r['guest_status'] ?? '' ),
				'created_by'  => self::mapped( 'user', (int) $r['created_by'] ) ?: null,
				'created_at'  => self::dt( $r['created_at'] ?? '' ),
				'updated_at'  => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'accom_guest', $dst, $old_id, $existing, $row, 'accom_guests', $summary );
		}
	}

	private static function find_visit( string $table, array $where ): int {
		return self::find_id( $table, $where );
	}

	private static function import_guest_visits( array &$summary ): void {
		$src = self::src( 'guest_visits' );
		$dst = Schema::t( 'guest_visits' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id  = (int) $r['id'];
			$guest_id = self::mapped( 'guest', (int) $r['guest_id'] );
			if ( ! $guest_id ) {
				self::bump( $summary, 'guest_visits', 'skipped' );
				continue;
			}
			$existing = self::mapped( 'guest_visit', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_visit( $dst, array( 'guest_id' => $guest_id, 'visit_date' => (string) $r['visit_date'], 'created_at' => self::dt( $r['created_at'] ?? '' ) ) );
			}
			$row = array(
				'guest_id'       => $guest_id,
				'host_member_id' => self::mapped( 'user', (int) $r['host_member_id'] ) ?: null,
				'courtesy'       => '' !== trim( (string) $r['courtesy'] ) ? mb_substr( (string) $r['courtesy'], 0, 191 ) : null,
				'visit_date'     => (string) $r['visit_date'],
				'status'         => self::status( $r['status'] ?? '', array( 'approved', 'unapproved', 'cancelled', 'suspended', 'banned', 'completed' ) ),
				'sign_in_time'   => self::dtn( $r['sign_in_time'] ?? '' ),
				'sign_out_time'  => self::dtn( $r['sign_out_time'] ?? '' ),
				'signed_in_by'   => self::mapped( 'user', (int) $r['signed_in_by'] ) ?: null,
				'signed_out_by'  => self::mapped( 'user', (int) $r['signed_out_by'] ) ?: null,
				'notes'          => '' !== trim( (string) $r['notes'] ) ? mb_substr( (string) $r['notes'], 0, 2000 ) : null,
				'created_at'     => self::dt( $r['created_at'] ?? '' ),
				'updated_at'     => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'guest_visit', $dst, $old_id, $existing, $row, 'guest_visits', $summary );
		}
	}

	private static function import_recip_visits( array &$summary ): void {
		$src = self::src( 'recip_visits' );
		$dst = Schema::t( 'recip_visits' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id    = (int) $r['id'];
			$member_id = self::mapped( 'recip_member', (int) $r['member_id'] );
			if ( ! $member_id ) {
				self::bump( $summary, 'recip_visits', 'skipped' );
				continue;
			}
			$existing = self::mapped( 'recip_visit', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_visit( $dst, array( 'member_id' => $member_id, 'visit_date' => (string) $r['visit_date'], 'created_at' => self::dt( $r['created_at'] ?? '' ) ) );
			}
			$row = array(
				'member_id'     => $member_id,
				'visit_date'    => (string) $r['visit_date'],
				'visit_reason'  => '' !== trim( (string) $r['visit_reason'] ) ? mb_substr( (string) $r['visit_reason'], 0, 50 ) : null,
				'status'        => self::status( $r['status'] ?? '', array( 'approved', 'unapproved', 'cancelled', 'suspended', 'banned', 'completed' ) ),
				'notes'         => '' !== trim( (string) $r['notes'] ) ? mb_substr( (string) $r['notes'], 0, 2000 ) : null,
				'sign_in_time'  => self::dtn( $r['sign_in_time'] ?? '' ),
				'sign_out_time' => self::dtn( $r['sign_out_time'] ?? '' ),
				'signed_in_by'  => null,
				'signed_out_by' => null,
				'created_at'    => self::dt( $r['created_at'] ?? '' ),
				'updated_at'    => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'recip_visit', $dst, $old_id, $existing, $row, 'recip_visits', $summary );
		}
	}

	private static function import_supplier_visits( array &$summary ): void {
		$src = self::src( 'supplier_visits' );
		$dst = Schema::t( 'supplier_visits' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id      = (int) $r['id'];
			$supplier_id = self::mapped( 'supplier', (int) ( $r['supplier_id'] ?? 0 ) );
			if ( ! $supplier_id && ! empty( $r['guest_id'] ) ) {
				$supplier_id = self::mapped( 'supplier', (int) $r['guest_id'] );
			}
			if ( ! $supplier_id ) {
				self::bump( $summary, 'supplier_visits', 'skipped' );
				continue;
			}
			$existing = self::mapped( 'supplier_visit', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_visit( $dst, array( 'supplier_id' => $supplier_id, 'visit_date' => (string) $r['visit_date'], 'created_at' => self::dt( $r['created_at'] ?? '' ) ) );
			}
			$row = array(
				'supplier_id'   => $supplier_id,
				'visit_date'    => (string) $r['visit_date'],
				'purpose'       => '' !== trim( (string) $r['purpose'] ) ? mb_substr( (string) $r['purpose'], 0, 255 ) : null,
				'status'        => self::status( $r['status'] ?? '', array( 'approved', 'unapproved', 'cancelled', 'suspended', 'banned', 'completed' ) ),
				'sign_in_time'  => self::dtn( $r['sign_in_time'] ?? '' ),
				'sign_out_time' => self::dtn( $r['sign_out_time'] ?? '' ),
				'signed_in_by'  => self::mapped( 'user', (int) ( $r['signed_in_by'] ?? 0 ) ) ?: null,
				'signed_out_by' => self::mapped( 'user', (int) ( $r['signed_out_by'] ?? 0 ) ) ?: null,
				'notes'         => '' !== trim( (string) ( $r['notes'] ?? '' ) ) ? mb_substr( (string) $r['notes'], 0, 2000 ) : null,
				'created_at'    => self::dt( $r['created_at'] ?? '' ),
				'updated_at'    => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'supplier_visit', $dst, $old_id, $existing, $row, 'supplier_visits', $summary );
		}
	}

	private static function import_accom_visits( array &$summary ): void {
		$src = self::src( 'accom_visits' );
		$dst = Schema::t( 'accom_visits' );
		foreach ( self::rows( $src ) as $r ) {
			$old_id   = (int) $r['id'];
			$guest_id = self::mapped( 'accom_guest', (int) $r['guest_id'] );
			if ( ! $guest_id ) {
				self::bump( $summary, 'accom_visits', 'skipped' );
				continue;
			}
			$existing = self::mapped( 'accom_visit', $old_id );
			if ( ! $existing || ! self::id_exists( $dst, $existing ) ) {
				$existing = self::find_visit( $dst, array( 'guest_id' => $guest_id, 'check_in_date' => (string) $r['check_in_date'], 'created_at' => self::dt( $r['created_at'] ?? '' ) ) );
			}
			$row = array(
				'guest_id'      => $guest_id,
				'check_in_date' => (string) $r['check_in_date'],
				'check_out_date'=> self::dtn( $r['check_out_date'] ?? '' ),
				'room_number'   => '' !== trim( (string) $r['room_number'] ) ? mb_substr( (string) $r['room_number'], 0, 20 ) : null,
				'status'        => self::status( $r['status'] ?? '', array( 'approved', 'unapproved', 'cancelled', 'suspended', 'banned', 'completed' ) ),
				'notes'         => '' !== trim( (string) $r['notes'] ) ? mb_substr( (string) $r['notes'], 0, 2000 ) : null,
				'sign_in_time'  => self::dtn( $r['sign_in_time'] ?? '' ),
				'sign_out_time' => self::dtn( $r['sign_out_time'] ?? '' ),
				'temp_out_time' => self::dtn( $r['temp_out_time'] ?? '' ),
				'reentry_count' => (int) ( $r['reentry_count'] ?? 0 ),
				'signed_in_by'  => null,
				'signed_out_by' => null,
				'created_at'    => self::dt( $r['created_at'] ?? '' ),
				'updated_at'    => self::dt( $r['updated_at'] ?? '' ),
			);
			self::save_row( 'accom_visit', $dst, $old_id, $existing, $row, 'accom_visits', $summary );
		}
	}

	/* Audit history and SMS history from the old system are not copied. */

	private static function set_if( array &$group, string $key, $value, bool $nonempty = false ): void {
		if ( $nonempty && ( null === $value || '' === $value ) ) {
			return;
		}
		if ( null !== $value && '' !== $value ) {
			$group[ $key ] = $value;
		}
	}

	private static function import_settings( array &$summary ): void {
		$all     = Settings::all();
		$changed = 0;
		$set = static function ( string $group, string $key, $value, bool $nonempty = true ) use ( &$all, &$changed ): void {
			if ( $nonempty && ( null === $value || '' === $value ) ) {
				return;
			}
			if ( ( $all[ $group ][ $key ] ?? null ) !== $value ) {
				$all[ $group ][ $key ] = $value;
				++$changed;
			}
		};
		$bool = static function ( $v ): bool {
			if ( is_bool( $v ) ) {
				return $v;
			}
			return in_array( strtolower( trim( (string) $v ) ), array( '1', 'yes', 'true', 'on' ), true );
		};

		$set( 'display', 'club_name', (string) self::vms_option( 'vms_club_name', '' ) );
		$set( 'display', 'club_phone', (string) self::vms_option( 'vms_club_phone', '' ) );
		$set( 'display', 'club_email', (string) self::vms_option( 'vms_club_email', '' ) );
		$set( 'display', 'club_address', (string) self::vms_option( 'vms_club_address', '' ) );

		$mods = array(
			'guests'        => 'vms_module_guests',
			'suppliers'     => 'vms_module_suppliers',
			'accommodation' => 'vms_module_accommodation',
			'reciprocal'    => 'vms_module_reciprocation',
			'reports'       => 'vms_module_reports',
		);
		foreach ( $mods as $key => $opt ) {
			$v = self::vms_option( $opt, null );
			if ( null !== $v ) {
				$set( 'modules', $key, $bool( $v ), false );
			}
		}

		$num = static function ( $v ): ?int {
			return is_numeric( $v ) ? (int) $v : null;
		};
		$set( 'visitors', 'max_visits_month', $num( self::vms_option( 'vms_max_guest_visits_month' ) ), false );
		$set( 'visitors', 'max_visits_year', $num( self::vms_option( 'vms_max_guest_visits_year' ) ), false );
		$set( 'visitors', 'max_recip_casual_visits_month', $num( self::vms_option( 'vms_max_recip_casual_visits_month' ) ), false );
		$set( 'visitors', 'max_recip_casual_visits_year', $num( self::vms_option( 'vms_max_recip_casual_visits_year' ) ), false );
		$set( 'visitors', 'max_host_guests_day', $num( self::vms_option( 'vms_max_host_guests_day' ) ), false );
		$auto = (string) self::vms_option( 'vms_auto_signout_time', '' );
		if ( preg_match( '/^(\d{1,2}):/', $auto, $m ) ) {
			$set( 'visitors', 'auto_signout_hour', max( 0, min( 23, (int) $m[1] ) ), false );
		}
		$set( 'retention', 'audit_days', $num( self::vms_option( 'vms_audit_log_retention_days' ) ), false );
		$set( 'retention', 'sms_days', $num( self::vms_option( 'vms_sms_log_retention_days' ) ), false );
		$set( 'notifications', 'email_enabled', $bool( self::vms_option( 'vms_enable_email_notifications', 1 ) ), false );
		$sms_on = $bool( self::vms_option( 'vms_enable_sms_notifications', 0 ) );
		$set( 'notifications', 'sms_enabled', $sms_on, false );
		$sender = strtoupper( preg_replace( '/[^A-Za-z0-9 ]/', '', (string) ( self::vms_option( 'vms_sms_leopard_sender_id', '' ) ?: self::vms_option( 'vms_sms_sender_id', '' ) ) ) );
		if ( '' !== $sender ) {
			$set( 'sms', 'sender_name', substr( $sender, 0, 11 ) );
		}
		$set( 'sms', 'low_balance', $num( self::vms_option( 'vms_sms_low_balance_threshold' ) ), false );
		$provider = (string) self::vms_option( 'vms_captcha_provider', '' );
		$site_key = trim( (string) self::vms_option( 'vms_captcha_site_key', '' ) );
		if ( 'turnstile' === $provider && '' !== $site_key ) {
			$set( 'turnstile', 'site_key', $site_key );
			$set( 'turnstile', 'enabled', $bool( self::vms_option( 'vms_captcha_on_login', 0 ) ), false );
		}

		if ( $changed ) {
			update_option( Settings::OPTION, $all, true );
		}

		$secrets = array(
			'sms_key'          => (string) self::vms_option( 'vms_sms_leopard_api_key', '' ),
			'sms_secret'       => (string) self::vms_option( 'vms_sms_leopard_api_secret', '' ),
			'turnstile_secret' => (string) self::vms_option( 'vms_captcha_secret_key', '' ),
		);
		foreach ( $secrets as $name => $val ) {
			if ( '' !== trim( $val ) && Secrets::get( $name ) !== $val ) {
				Secrets::set( $name, trim( $val ) );
				++$changed;
			}
		}

		// Copy the club logo once, if the old site can be reached.
		$summary['settings']['changed'] = $changed;
		self::import_logo();
	}

	private static function import_logo(): void {
		global $wpdb;
		$logo_id = (int) self::vms_option( 'vms_club_logo_id', 0 );
		if ( $logo_id <= 0 ) {
			return;
		}
		$posts = self::src( 'posts' );
		if ( ! self::table_exists( $posts ) ) {
			return;
		}
		$guid = (string) $wpdb->get_var( $wpdb->prepare( "SELECT guid FROM {$posts} WHERE ID = %d LIMIT 1", $logo_id ) );
		if ( '' === $guid || get_option( 'nca_vms_logo_url' ) === $guid ) {
			return;
		}
		if ( (int) Settings::get( 'display.logo_id', 0 ) > 0 ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = download_url( $guid, 8 );
		if ( is_wp_error( $tmp ) ) {
			return;
		}
		$name = basename( (string) wp_parse_url( $guid, PHP_URL_PATH ) );
		if ( '' === $name ) {
			$name = 'club-logo.png';
		}
		$file = array( 'name' => $name, 'tmp_name' => $tmp );
		$att  = media_handle_sideload( $file, 0, 'Club logo' );
		if ( is_wp_error( $att ) ) {
			@unlink( $tmp );
			return;
		}
		Settings::put( 'display', 'logo_id', (int) $att );
		update_option( 'nca_vms_logo_url', $guid, false );
	}

	private static function cli_table_label( string $key ): string {
		$labels = array(
			'users'           => 'Users (members and staff)',
			'recip_clubs'     => 'Reciprocal clubs',
			'recip_members'   => 'Reciprocal members',
			'guests'          => 'Guests',
			'guest_visits'    => 'Guest visits',
			'recip_visits'    => 'Reciprocal visits',
			'suppliers'       => 'Suppliers',
			'supplier_visits' => 'Supplier visits',
			'accom_guests'    => 'Accommodation guests',
			'accom_visits'    => 'Accommodation stays',
		);
		return $labels[ $key ] ?? $key;
	}

	/** Rename one table token in a dump to the app's staging table name. */
	private static function map_table_name( string $table, string $prefix ): string {
		if ( preg_match( '/^(?:.*_)?vms_(.+)$/', $table, $m ) ) {
			return $prefix . 'vms_' . $m[1];
		}
		if ( preg_match( '/^(?:wp_)?(users|usermeta|options|posts)$/', $table, $m ) ) {
			return $prefix . 'vms_' . $m[1];
		}
		return $table;
	}

	/** Rewrite the table name after CREATE/DROP/INSERT/ALTER. */
	private static function rewrite_statement_table( string $stmt, string $prefix ): string {
		return (string) preg_replace_callback(
			'/^(CREATE TABLE|DROP TABLE IF EXISTS|INSERT INTO|REPLACE INTO|ALTER TABLE)(\s+)`([^`]+)`/i',
			static function ( $m ) use ( $prefix ) {
				return $m[1] . $m[2] . '`' . self::map_table_name( $m[3], $prefix ) . '`';
			},
			$stmt,
			1
		);
	}

	/** Split one big multi-row INSERT into smaller ones so shared hosting accepts it. */
	private static function split_insert( string $stmt ): array {
		if ( ! preg_match( '/^(INSERT INTO\s+`[^`]+`\s+(?:\([^)]*\)\s*)?VALUES\s+)/i', $stmt, $m ) ) {
			return array( $stmt );
		}
		$head = $m[1];
		$body = trim( substr( $stmt, strlen( $head ) ) );
		if ( ';' === substr( $body, -1 ) ) {
			$body = substr( $body, 0, -1 );
		}
		$tuples = array();
		$depth  = 0;
		$in_str = false;
		$esc    = false;
		$start  = 0;
		$len    = strlen( $body );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $body[ $i ];
			if ( $in_str ) {
				if ( $esc ) {
					$esc = false;
				} elseif ( '\\' === $ch ) {
					$esc = true;
				} elseif ( "'" === $ch ) {
					if ( $i + 1 < $len && "'" === $body[ $i + 1 ] ) {
						++$i;
					} else {
						$in_str = false;
					}
				}
				continue;
			}
			if ( "'" === $ch ) {
				$in_str = true;
			} elseif ( '(' === $ch ) {
				if ( 0 === $depth ) {
					$start = $i;
				}
				++$depth;
			} elseif ( ')' === $ch ) {
				--$depth;
				if ( 0 === $depth ) {
					$tuples[] = substr( $body, $start, $i - $start + 1 );
				}
			}
		}
		if ( ! $tuples ) {
			return array( $stmt );
		}
		$out = array();
		foreach ( array_chunk( $tuples, 200 ) as $chunk ) {
			$out[] = $head . implode( ',', $chunk ) . ';';
		}
		return $out;
	}

	/** Path of the VMS data file bundled with the plugin. */
	public static function bundled_file(): string {
		return dirname( __DIR__, 2 ) . '/assets/vms/vms-data.sql.gz';
	}

	/** Details of the bundled VMS snapshot. */
	public static function bundled_manifest(): array {
		$file = dirname( __DIR__, 2 ) . '/assets/vms/manifest.json';
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : array();
	}

	/** Load the bundled VMS snapshot into the staging tables. */
	public static function load_bundled(): array {
		$file = self::bundled_file();
		if ( ! is_readable( $file ) ) {
			return array( 'ok' => false, 'message' => 'The bundled VMS data file is missing. Reinstall the plugin.', 'statements' => 0 );
		}
		$handle = @gzopen( $file, 'rb' );
		if ( ! $handle ) {
			return array( 'ok' => false, 'message' => 'The bundled VMS data file could not be opened.', 'statements' => 0 );
		}
		return self::load_handle( $handle, true );
	}

	/** Load the bundled snapshot and insert it into the app tables. */
	public static function import_bundled(): array {
		$load = self::load_bundled();
		if ( empty( $load['ok'] ) ) {
			return array( 'load' => $load, 'summary' => null );
		}
		return array( 'load' => $load, 'summary' => self::run() );
	}

	/** Load an uploaded VMS export (.sql / .sql.gz) into the staging wp_vms_* tables. */
	private static function load_upload( array $file ): array {
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return array( 'ok' => false, 'message' => 'The file did not upload. Check the size limit, then try again.', 'statements' => 0 );
		}
		$name = strtolower( (string) $file['name'] );
		$gz   = (bool) preg_match( '/\.gz$/', $name );
		if ( ! preg_match( '/\.(sql|sql\.gz|gz)$/', $name ) ) {
			return array( 'ok' => false, 'message' => 'Upload a .sql or .sql.gz file exported from the old site.', 'statements' => 0 );
		}
		$handle = $gz ? @gzopen( $file['tmp_name'], 'rb' ) : @fopen( $file['tmp_name'], 'rb' );
		if ( ! $handle ) {
			return array( 'ok' => false, 'message' => 'The file could not be opened. Try a plain .sql file.', 'statements' => 0 );
		}
		return self::load_handle( $handle, $gz );
	}

	/** Read a VMS SQL stream into the staging tables. */
	private static function load_handle( $handle, bool $gz ): array {
		global $wpdb;
		$prefix    = $wpdb->prefix;
		$allowed   = $prefix . 'vms_';
		$buffer    = '';
		$count     = 0;
		$errors    = array();
		$suppress  = $wpdb->suppress_errors( true );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );

		while ( true ) {
			if ( $gz ) {
				if ( gzeof( $handle ) ) {
					break;
				}
				$line = gzgets( $handle, 65536 );
			} else {
				if ( feof( $handle ) ) {
					break;
				}
				$line = fgets( $handle, 65536 );
			}
			if ( false === $line ) {
				break;
			}
			$trim = ltrim( $line );
			if ( '' === $trim || 0 === strpos( $trim, '--' ) || 0 === strpos( $trim, '/*' ) || 0 === strpos( $trim, '#' ) ) {
				continue;
			}
			$buffer .= $line;
			if ( ';' !== substr( rtrim( $line ), -1 ) ) {
				continue;
			}
			$stmt   = trim( $buffer );
			$buffer = '';
			if ( ! preg_match( '/^(CREATE TABLE|DROP TABLE IF EXISTS|INSERT INTO|REPLACE INTO|ALTER TABLE)\s+/i', $stmt ) ) {
				continue;
			}
			$stmt = self::rewrite_statement_table( $stmt, $prefix );
			if ( ! preg_match( '/^(?:CREATE TABLE|DROP TABLE IF EXISTS|INSERT INTO|REPLACE INTO|ALTER TABLE)\s+`([^`]+)`/i', $stmt, $tm ) ) {
				continue;
			}
			if ( 0 !== strpos( $tm[1], $allowed ) ) {
				continue;
			}
			$parts = ( 0 === stripos( $stmt, 'INSERT INTO' ) ) ? self::split_insert( $stmt ) : array( $stmt );
			foreach ( $parts as $part ) {
				++$count;
				$ok = $wpdb->query( $part );
				if ( false === $ok ) {
					$errors[] = $tm[1] . ': ' . $wpdb->last_error;
					if ( count( $errors ) >= 10 ) {
						break 2;
					}
				}
			}
		}
		if ( $gz ) {
			gzclose( $handle );
		} else {
			fclose( $handle );
		}
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		$wpdb->suppress_errors( $suppress );

		if ( $errors ) {
			return array( 'ok' => false, 'message' => 'The file loaded partly. ' . implode( ' | ', array_slice( $errors, 0, 3 ) ), 'statements' => $count );
		}
		if ( 0 === $count ) {
			return array( 'ok' => false, 'message' => 'No VMS tables were found in this file. Export wp_vms_guests, the other wp_vms_* tables, and wp_users, wp_usermeta, wp_options and wp_posts.', 'statements' => 0 );
		}
		return array( 'ok' => true, 'message' => 'VMS data loaded into staging tables.', 'statements' => $count );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have access to this page.' );
		}
		$summary = null;
		$upload  = null;
		if ( isset( $_POST['nca_vms_import'] ) && check_admin_referer( 'nca_vms_import' ) ) {
			@set_time_limit( 0 );
			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'admin' );
			}
			if ( ! empty( $_POST['nca_vms_bundle'] ) ) {
				$upload = self::load_bundled();
				if ( ! empty( $upload['ok'] ) ) {
					$summary = self::run();
				}
			} else {
				if ( ! empty( $_FILES['nca_vms_file']['name'] ) ) {
					$upload = self::load_upload( $_FILES['nca_vms_file'] );
				}
				if ( ! $upload || ! empty( $upload['ok'] ) ) {
					$summary = self::run();
				}
			}
		}

		$manifest = self::bundled_manifest();
		$bundled  = is_readable( self::bundled_file() );
		$tables   = array( 'guests', 'guest_visits', 'recip_clubs', 'recip_members', 'recip_visits', 'accom_guests', 'accom_visits', 'suppliers', 'supplier_visits', 'users', 'usermeta', 'options', 'posts' );
		echo '<div class="wrap">';
		echo '<h1>Import VMS data</h1>';
		echo '<p>Copies data from the old VMS site into the app. You do not need WP-CLI or a database file.</p>';

		echo '<div style="max-width:820px;margin:16px 0;padding:16px 20px;border:1px solid #c3c4c7;background:#fff;">';
		echo '<h2 style="margin-top:0">Insert bundled VMS data</h2>';
		if ( $bundled ) {
			echo '<p>The VMS data is already processed and included in this plugin. Click the button below to insert it into the app tables.</p>';
			if ( $manifest ) {
				$labels = array(
					'users'           => 'users',
					'guests'          => 'guests',
					'guest_visits'    => 'guest visits',
					'recip_clubs'     => 'reciprocal clubs',
					'recip_members'   => 'reciprocal members',
					'recip_visits'    => 'reciprocal visits',
					'suppliers'       => 'suppliers',
					'supplier_visits' => 'supplier visits',
					'accom_guests'    => 'accommodation guests',
					'accom_visits'    => 'accommodation stays',
				);
				$bits = array();
				foreach ( $labels as $key => $label ) {
					$n = (int) ( $manifest['tables'][ $key ] ?? 0 );
					if ( $n > 0 ) {
						$bits[] = number_format_i18n( $n ) . ' ' . $label;
					}
				}
				if ( $bits ) {
					echo '<p><strong>Snapshot:</strong> ' . esc_html( (string) ( $manifest['generated'] ?? '' ) . ' — ' . implode( ', ', $bits ) . '.' ) . '</p>';
				}
			}
			echo '<p>Audit logs and SMS history are not included. You can run this again safely: new records are added, changed records are updated, and nothing is doubled.</p>';
			echo '<form method="post">';
			wp_nonce_field( 'nca_vms_import' );
			echo '<input type="hidden" name="nca_vms_import" value="1">';
			echo '<input type="hidden" name="nca_vms_bundle" value="1">';
			echo '<p><button type="submit" class="button button-primary button-hero">Insert bundled data</button></p>';
			echo '</form>';
		} else {
			echo '<p>The bundled VMS data file is missing from this plugin build. Reinstall the plugin, or upload a VMS export below.</p>';
		}
		echo '</div>';

		if ( $upload ) {
			$class = ! empty( $upload['ok'] ) ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( (string) $upload['message'] ) . ( ! empty( $upload['statements'] ) ? ' (' . (int) $upload['statements'] . ' statements)' : '' ) . '</p></div>';
		}
		if ( $summary ) {
			echo '<div class="notice notice-success"><p><strong>Import finished.</strong></p><table class="widefat striped" style="max-width:720px"><thead><tr><th>Data</th><th>New</th><th>Updated</th><th>Skipped</th><th>Failed</th></tr></thead><tbody>';
			foreach ( $summary as $key => $c ) {
				if ( 'settings' === $key ) {
					echo '<tr><td>Settings and metadata</td><td colspan="4">' . esc_html( (string) ( $c['changed'] ?? 0 ) ) . ' values changed</td></tr>';
					continue;
				}
				echo '<tr><td>' . esc_html( self::cli_table_label( $key ) ) . '</td><td>' . (int) $c['created'] . '</td><td>' . (int) $c['updated'] . '</td><td>' . (int) $c['skipped'] . '</td><td>' . (int) $c['failed'] . '</td></tr>';
			}
			echo '</tbody></table>';
			if ( self::$errors ) {
				echo '<p><strong>Errors:</strong></p><ul>';
				foreach ( array_slice( self::$errors, 0, 20 ) as $e ) {
					echo '<li><code>' . esc_html( $e ) . '</code></li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		}

		echo '<h2>Source tables found</h2><ul>';
		global $wpdb;
		foreach ( $tables as $t ) {
			$name   = self::src( $t );
			$exists = self::table_exists( $name );
			$count  = $exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$name}" ) : 0;
			echo '<li><code>' . esc_html( $name ) . '</code>: ' . ( $exists ? esc_html( $count . ' rows' ) : 'not found' ) . '</li>';
		}
		echo '</ul>';
		echo '<details style="margin-top:16px"><summary><strong>Upload a newer VMS export (optional)</strong></summary>';
		echo '<p>Use this only if you have a newer export from the old site. Export the <code>wp_vms_*</code> tables, plus <code>wp_users</code>, <code>wp_usermeta</code>, <code>wp_options</code> and <code>wp_posts</code>, as a <code>.sql</code> or <code>.sql.gz</code> file.</p>';
		echo '<form method="post" enctype="multipart/form-data">';
		wp_nonce_field( 'nca_vms_import' );
		echo '<input type="hidden" name="nca_vms_import" value="1">';
		echo '<p><label for="nca-vms-file"><strong>VMS database file (.sql or .sql.gz)</strong></label><br><input type="file" id="nca-vms-file" name="nca_vms_file" accept=".sql,.gz,application/sql,application/gzip"></p>';
		echo '<p><button type="submit" class="button">Import uploaded file</button></p>';
		echo '</form>';
		echo '<p>If the staging tables are already loaded, leave the file empty and click <strong>Import uploaded file</strong> to import again.</p>';
		echo '</details>';
		echo '</div>';
	}
}
