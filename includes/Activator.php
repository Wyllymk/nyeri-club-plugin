<?php
namespace NCA;

use NCA\Core\Roles;
use NCA\Database\Schema;
use NCA\Frontend\Router;
use NCA\Notifications\Scheduler;

defined( 'ABSPATH' ) || exit;

final class Activator {
	public static function activate(): void {
		Schema::install();
		Roles::install();
		Router::add_rules();
		flush_rewrite_rules( false );
		Scheduler::schedule();
		if ( false === get_option( 'nca_settings', false ) ) {
			add_option( 'nca_settings', array(), '', true );
		}
	}
}
