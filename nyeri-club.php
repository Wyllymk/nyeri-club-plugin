<?php
/**
 * Plugin Name: Nyeri Club App
 * Description: One app for Nyeri Club: tee times, members, guests, the gate desk, suppliers, accommodation, reports and settings.
 * Version: 2.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: Wilson
 * Text Domain: nyeri-club
 */

defined( 'ABSPATH' ) || exit;

define( 'NGB_VERSION', '2.1.0' );
define( 'NGB_DB_VERSION', '1.2.0' );
define( 'NGB_FILE', __FILE__ );
define( 'NGB_PATH', plugin_dir_path( __FILE__ ) );
define( 'NGB_URL', plugin_dir_url( __FILE__ ) );

require_once NGB_PATH . 'includes/Autoloader.php';
NGB\Autoloader::register( NGB_PATH . 'includes/' );

register_activation_hook( __FILE__, array( 'NGB\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'NGB\\Deactivator', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'NGB\\Plugin', 'boot' ) );
