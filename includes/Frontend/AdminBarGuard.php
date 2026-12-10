<?php
namespace NGB\Frontend;

defined( 'ABSPATH' ) || exit;

/** Only the administrator sees the WordPress top bar. */
final class AdminBarGuard {
	public static function init(): void {
		add_filter( 'show_admin_bar', array( __CLASS__, 'filter' ), 999 );
	}

	public static function filter( $show ) {
		return is_user_logged_in() && current_user_can( 'manage_options' ) ? $show : false;
	}
}
