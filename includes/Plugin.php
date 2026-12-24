<?php
namespace NCA;

use NCA\Admin\VmsImporter;
use NCA\Audit\Logger;
use NCA\Audit\RestAudit;
use NCA\Auth\AppTokens;
use NCA\Core\Modules;
use NCA\Core\Roles;
use NCA\Core\Settings;
use NCA\Core\Updater;
use NCA\Database\Schema;
use NCA\Frontend\AdminBarGuard;
use NCA\Frontend\Headers;
use NCA\Frontend\LoginGuard;
use NCA\Frontend\Manifest;
use NCA\Frontend\Router;
use NCA\Frontend\SecurityTxt;
use NCA\Frontend\ServiceWorkerRoute;
use NCA\Frontend\UpdateEndpoint;
use NCA\Notifications\Scheduler;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function boot(): void {
		Schema::maybe_upgrade();
		Settings::migrate_copy();

		Router::init();
		Manifest::init();
		Updater::init();
		UpdateEndpoint::init();
		ServiceWorkerRoute::init();
		SecurityTxt::init();
		Headers::init();
		AdminBarGuard::init();
		LoginGuard::init();
		Logger::init();
		RestAudit::init();
		Scheduler::init();
		Roles::init_hooks();
		AppTokens::init();
		VmsImporter::init();

		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
	}

	public static function register_rest(): void {
		$controllers = array(
			Rest\AuthController::class,
			Rest\AppAuthController::class,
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
			Rest\GuestsController::class,
			Rest\VisitsController::class,
			Rest\DeskController::class,
			Rest\SuppliersController::class,
			Rest\AccommodationController::class,
			Rest\ClubsController::class,
			Rest\VisitorReportsController::class,
			Rest\ExportController::class,
			Rest\ActivityController::class,
		);
		foreach ( $controllers as $c ) {
			if ( ! Modules::controller_enabled( $c ) ) {
				continue;
			}
			( new $c() )->register();
		}
	}
}
