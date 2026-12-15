<?php
// Data stays on uninstall by default. Define NCA_PURGE_ON_UNINSTALL as true in wp-config.php to remove everything.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'NCA_PURGE_ON_UNINSTALL' ) || true !== NCA_PURGE_ON_UNINSTALL ) {
	return;
}

global $wpdb;
$tables = array( 'bookings', 'booking_players', 'reciprocal_members', 'schedule_rules', 'blocks', 'reserved_slots', 'reserved_allowed', 'notifications', 'audit_log', 'login_tokens' );
foreach ( $tables as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nca_{$t}" ); // phpcs:ignore WordPress.DB
}
delete_option( 'nca_settings' );
delete_option( 'nca_db_version' );
remove_role( 'member' );
remove_role( 'club_admin' );
remove_role( 'golf_admin' );
