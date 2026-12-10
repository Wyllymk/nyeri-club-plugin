<?php
namespace NGB;

use NGB\Core\Roles;
use NGB\Database\Schema;
use NGB\Frontend\Router;
use NGB\Notifications\Scheduler;

defined( 'ABSPATH' ) || exit;

final class Activator {
	public static function activate(): void {
		Schema::install();
		Roles::install();
		Router::add_rules();
		flush_rewrite_rules( false );
		Scheduler::schedule();
		if ( false === get_option( 'ngb_settings', false ) ) {
			add_option( 'ngb_settings', array(), '', true );
		}
	}
}
