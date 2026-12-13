<?php
/**
 * Plugin Name: Nyeri Club App
 * Description: One app for Nyeri Club: tee times, members, guests, the gate desk, suppliers, accommodation, reports and settings.
 * Version: 2.9.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: Wilson
 * Text Domain: nyeri-club
 */

defined( 'ABSPATH' ) || exit;

define( 'NCA_VERSION', '2.9.0' );
define( 'NCA_DB_VERSION', '1.4.0' );
define( 'NCA_FILE', __FILE__ );
define( 'NCA_PATH', plugin_dir_path( __FILE__ ) );
define( 'NCA_URL', plugin_dir_url( __FILE__ ) );

if ( file_exists( NCA_PATH . 'vendor/autoload.php' ) ) {
	require_once NCA_PATH . 'vendor/autoload.php';
}

require_once NCA_PATH . 'includes/Autoloader.php';
NCA\Autoloader::register( NCA_PATH . 'includes/' );

register_activation_hook( __FILE__, array( 'NCA\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'NCA\\Deactivator', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'NCA\\Plugin', 'boot' ) );
