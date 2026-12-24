<?php
namespace NCA\Database;

defined( 'ABSPATH' ) || exit;

final class Schema {
	public static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'nca_' . $name;
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'nca_db_version' ) !== NCA_DB_VERSION ) {
			self::install();
		}
	}

	/** Renames tables that a copy of the old system left behind. Safe to run again. */
	private static function rename_legacy_tables(): void {
		global $wpdb;
		foreach ( array( 'bookings', 'booking_players', 'reciprocal_members', 'schedule_rules', 'blocks', 'reserved_slots', 'reserved_allowed', 'notifications', 'audit_log', 'login_tokens' ) as $name ) {
			$old = $wpdb->prefix . 'ngb_' . $name;
			$new = self::t( $name );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) && ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) ) ) {
				$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
			}
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$sql   = array();
		$sql[] = "CREATE TABLE " . self::t( 'bookings' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_date date NOT NULL,
  start_time time NOT NULL,
  nine varchar(5) NOT NULL DEFAULT 'front',
  status varchar(12) NOT NULL DEFAULT 'booked',
  linked_booking_id bigint(20) unsigned DEFAULT NULL,
  flight_closed tinyint(1) NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL,
  notes varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY slot (booking_date,start_time,status),
  KEY linked (linked_booking_id)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'booking_players' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL,
  player_type varchar(12) NOT NULL,
  member_user_id bigint(20) unsigned DEFAULT NULL,
  reciprocal_id bigint(20) unsigned DEFAULT NULL,
  notify tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY booking (booking_id),
  KEY member (member_user_id),
  KEY reciprocal (reciprocal_id)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'reciprocal_members' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(120) NOT NULL,
  home_club varchar(120) NOT NULL,
  home_member_no varchar(40) DEFAULT NULL,
  phone varchar(20) DEFAULT NULL,
  email varchar(120) DEFAULT NULL,
  valid_from date DEFAULT NULL,
  valid_to date DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'active',
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY name (name),
  KEY status (status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'schedule_rules' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(10) NOT NULL,
  date_from date DEFAULT NULL,
  date_to date DEFAULT NULL,
  weekday tinyint(1) DEFAULT NULL,
  open_time time DEFAULT NULL,
  close_time time DEFAULT NULL,
  interval_minutes smallint(5) unsigned DEFAULT NULL,
  is_closed tinyint(1) NOT NULL DEFAULT 0,
  label varchar(80) DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY scope (scope,date_from,date_to)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'blocks' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  block_date date NOT NULL,
  start_time time NOT NULL,
  end_time time NOT NULL,
  reason varchar(160) NOT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY day (block_date)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'reserved_slots' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(10) NOT NULL,
  date_from date DEFAULT NULL,
  date_to date DEFAULT NULL,
  weekday tinyint(1) DEFAULT NULL,
  start_time time NOT NULL,
  end_time time NOT NULL,
  label varchar(80) NOT NULL,
  access varchar(10) NOT NULL DEFAULT 'staff',
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY scope (scope,date_from,date_to)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'reserved_allowed' ) . " (
  reserved_id bigint(20) unsigned NOT NULL,
  member_user_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (reserved_id,member_user_id)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'notifications' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned DEFAULT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  reciprocal_id bigint(20) unsigned DEFAULT NULL,
  channel varchar(5) NOT NULL,
  event varchar(24) NOT NULL,
  recipient varchar(120) NOT NULL,
  subject varchar(200) DEFAULT NULL,
  message text NOT NULL,
  payload longtext DEFAULT NULL,
  status varchar(10) NOT NULL DEFAULT 'queued',
  scheduled_at datetime NOT NULL,
  sent_at datetime DEFAULT NULL,
  provider_message_id varchar(80) DEFAULT NULL,
  provider_status varchar(30) DEFAULT NULL,
  provider_reason varchar(200) DEFAULT NULL,
  provider_checked_at datetime DEFAULT NULL,
  error varchar(200) DEFAULT NULL,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY due (status,scheduled_at),
  KEY booking (booking_id),
  KEY channel (channel,created_at),
  KEY channel_scheduled (channel,scheduled_at),
  KEY scheduled (scheduled_at,id),
  KEY poll (channel,provider_status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'audit_log' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned DEFAULT NULL,
  role varchar(40) DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  user_agent varchar(250) DEFAULT NULL,
  action varchar(60) NOT NULL,
  object_type varchar(30) DEFAULT NULL,
  object_id bigint(20) unsigned DEFAULT NULL,
  summary varchar(250) DEFAULT NULL,
  before_json longtext DEFAULT NULL,
  after_json longtext DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created_id (created_at,id),
  KEY user_created (user_id,created_at),
  KEY action_created (action,created_at)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'login_tokens' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  token_hash char(64) NOT NULL,
  code_hash char(64) NOT NULL,
  channel varchar(5) NOT NULL,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  expires_at datetime NOT NULL,
  used_at datetime DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY token (token_hash),
  KEY user (user_id,expires_at)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'guests' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  first_name varchar(100) NOT NULL,
  last_name varchar(100) NOT NULL,
  email varchar(191) DEFAULT NULL,
  phone varchar(20) NOT NULL,
  id_number varchar(50) DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'active',
  notes text DEFAULT NULL,
  aliases text DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY phone (phone),
  UNIQUE KEY id_number (id_number),
  KEY status (status),
  KEY name (last_name,first_name)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'guest_visits' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  guest_id bigint(20) unsigned NOT NULL,
  host_member_id bigint(20) unsigned DEFAULT NULL,
  courtesy varchar(191) DEFAULT NULL,
  visit_date date NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'approved',
  sign_in_time datetime DEFAULT NULL,
  sign_out_time datetime DEFAULT NULL,
  signed_in_by bigint(20) unsigned DEFAULT NULL,
  signed_out_by bigint(20) unsigned DEFAULT NULL,
  notes text DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY date_status (visit_date,status),
  KEY guest_date (guest_id,visit_date),
  KEY host_date (host_member_id,visit_date)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'suppliers' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  company_name varchar(191) NOT NULL,
  contact_first_name varchar(100) NOT NULL,
  contact_last_name varchar(100) NOT NULL,
  email varchar(191) DEFAULT NULL,
  phone varchar(20) NOT NULL,
  id_number varchar(50) DEFAULT NULL,
  vehicle_reg varchar(20) DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'active',
  notes text DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY phone (phone),
  KEY company (company_name),
  KEY status (status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'supplier_visits' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  supplier_id bigint(20) unsigned NOT NULL,
  visit_date date NOT NULL,
  purpose varchar(255) DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'approved',
  sign_in_time datetime DEFAULT NULL,
  sign_out_time datetime DEFAULT NULL,
  signed_in_by bigint(20) unsigned DEFAULT NULL,
  signed_out_by bigint(20) unsigned DEFAULT NULL,
  notes text DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY supplier_date (supplier_id,visit_date),
  KEY date_status (visit_date,status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'recip_clubs' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  club_name varchar(191) NOT NULL,
  club_email varchar(191) DEFAULT NULL,
  club_phone varchar(20) DEFAULT NULL,
  club_website varchar(255) DEFAULT NULL,
  club_address text DEFAULT NULL,
  country varchar(100) DEFAULT NULL,
  is_reciprocating tinyint(1) NOT NULL DEFAULT 1,
  status varchar(12) NOT NULL DEFAULT 'active',
  notes text DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY club_name (club_name),
  KEY status (status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'recip_members' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  club_id bigint(20) unsigned NOT NULL,
  first_name varchar(100) NOT NULL,
  last_name varchar(100) NOT NULL,
  email varchar(191) DEFAULT NULL,
  phone varchar(20) DEFAULT NULL,
  id_number varchar(50) DEFAULT NULL,
  member_number varchar(50) DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY club (club_id),
  KEY club_member (club_id,member_number),
  KEY status (status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'recip_visits' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  member_id bigint(20) unsigned NOT NULL,
  visit_date date NOT NULL,
  visit_reason varchar(50) DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'approved',
  notes text DEFAULT NULL,
  sign_in_time datetime DEFAULT NULL,
  sign_out_time datetime DEFAULT NULL,
  signed_in_by bigint(20) unsigned DEFAULT NULL,
  signed_out_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY member_date (member_id,visit_date),
  KEY date_status (visit_date,status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'accom_guests' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  first_name varchar(100) NOT NULL,
  last_name varchar(100) NOT NULL,
  email varchar(191) DEFAULT NULL,
  phone varchar(20) NOT NULL,
  id_number varchar(50) DEFAULT NULL,
  vehicle_reg varchar(20) DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'active',
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY phone (phone),
  KEY status (status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'accom_visits' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  guest_id bigint(20) unsigned NOT NULL,
  check_in_date date NOT NULL,
  check_out_date date DEFAULT NULL,
  room_number varchar(20) DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'approved',
  notes text DEFAULT NULL,
  sign_in_time datetime DEFAULT NULL,
  sign_out_time datetime DEFAULT NULL,
  temp_out_time datetime DEFAULT NULL,
  reentry_count int(10) unsigned NOT NULL DEFAULT 0,
  signed_in_by bigint(20) unsigned DEFAULT NULL,
  signed_out_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY guest_checkin (guest_id,check_in_date),
  KEY date_status (check_in_date,status)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'import_map' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(20) NOT NULL DEFAULT 'vms',
  entity varchar(30) NOT NULL,
  old_id bigint(20) unsigned NOT NULL,
  new_id bigint(20) unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source_entity_old (source,entity,old_id),
  KEY entity_new (entity,new_id)
) $c;";

		$sql[] = "CREATE TABLE " . self::t( 'app_tokens' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  token_hash char(64) NOT NULL,
  device varchar(80) DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  last_used_at datetime DEFAULT NULL,
  expires_at datetime NOT NULL,
  revoked_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token_hash),
  KEY user (user_id,revoked_at)
) $c;";

		/** Hash of the old core table names, renamed once at version 1.3.0. */
		self::rename_legacy_tables();

		$old = get_option( 'nca_db_version' );
		foreach ( $sql as $q ) {
			dbDelta( $q );
		}
		update_option( 'nca_db_version', NCA_DB_VERSION, true );
		// Installs from before 1.2 had SMS on by default. Switch it off until a provider is set up.
		if ( $old && version_compare( (string) $old, '1.2.0', '<' ) && ! \NCA\Notifications\Channels\SmsChannel::gateway()->configured() ) {
			\NCA\Core\Settings::put( 'notifications', 'sms_enabled', false );
		}
	}
}
