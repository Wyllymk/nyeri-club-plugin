<?php
namespace NCA;

use NCA\Notifications\Scheduler;

defined( 'ABSPATH' ) || exit;

final class Deactivator {
	public static function deactivate(): void {
		Scheduler::unschedule();
		flush_rewrite_rules( false );
	}
}
