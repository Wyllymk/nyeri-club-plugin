<?php
namespace NGB;

use NGB\Audit\Logger;
use NGB\Audit\RestAudit;
use NGB\Core\Roles;
use NGB\Core\Updater;
use NGB\Database\Schema;
use NGB\Frontend\AdminBarGuard;
use NGB\Frontend\Headers;
use NGB\Frontend\LoginGuard;
use NGB\Frontend\Manifest;
use NGB\Frontend\Router;
use NGB\Frontend\ServiceWorkerRoute;
use NGB\Frontend\UpdateEndpoint;
use NGB\Notifications\Scheduler;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function boot(): void {
		Schema::maybe_upgrade();

		Router::init();
		Manifest::init();
		Updater::init();
		UpdateEndpoint::init();
		ServiceWorkerRoute::init();
		Headers::init();
		AdminBarGuard::init();
		LoginGuard::init();
		Logger::init();
		RestAudit::init();
		Scheduler::init();
		Roles::init_hooks();

		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
	}

	public static function register_rest(): void {
		$controllers = array(
			Rest\AuthController::class,
			Rest\SheetController::class,
			Rest\BookingsController::class,
			Rest\ProfileController::class,
			Rest\DashboardController::class,
			Rest\MembersController::class,
			Rest\ReciprocalController::class,
			Rest\StaffController::class,
			Rest\SettingsController::class,
			Rest\ReservedController::class,
			Rest\BlocksController::class,
			Rest\LogsController::class,
			Rest\SmsController::class,
		);
		foreach ( $controllers as $c ) {
			( new $c() )->register();
		}
	}
}
