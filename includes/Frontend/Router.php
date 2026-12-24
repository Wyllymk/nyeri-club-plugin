<?php
namespace NCA\Frontend;

use NCA\Core\Clock;
use NCA\Core\Modules;
use NCA\Core\Roles;
use NCA\Core\Settings;
use NCA\Domain\BookingService;
use NCA\Domain\Visits;

defined( 'ABSPATH' ) || exit;

/** Virtual pages. No WordPress pages needed. The theme draws them. */
final class Router {
	const RULES_VERSION = '5';

	const PAGES = array(
		'login'             => array( 'tpl' => 'login', 'access' => 'guest' ),
		'login-verify'      => array( 'tpl' => 'login-verify', 'access' => 'guest' ),
		'home'              => array( 'tpl' => 'member-home', 'access' => 'member_only' ),
		'my-guests'         => array( 'tpl' => 'my-guests', 'access' => 'member_only', 'module' => 'guests' ),
		'profile'           => array( 'tpl' => 'profile', 'access' => 'user' ),
		'book'              => array( 'tpl' => 'book', 'access' => 'member', 'module' => 'golf' ),
		'staff'             => array( 'tpl' => 'staff-dashboard', 'access' => 'staff' ),
		'staff-tee-sheet'   => array( 'tpl' => 'staff-tee-sheet', 'access' => 'sheet', 'module' => 'golf' ),
		'staff-members'     => array( 'tpl' => 'staff-members', 'access' => 'staff' ),
		'staff-reciprocal'  => array( 'tpl' => 'staff-reciprocal', 'access' => 'visitor', 'module' => 'reciprocal' ),
		'staff-staff'       => array( 'tpl' => 'staff-staff', 'access' => 'staff_admin' ),
		'staff-settings'    => array( 'tpl' => 'staff-settings', 'access' => 'staff' ),
		'staff-sms-logs'    => array( 'tpl' => 'staff-sms-logs', 'access' => 'staff' ),
		'staff-audit-logs'  => array( 'tpl' => 'staff-audit-logs', 'access' => 'staff' ),
		'desk'              => array( 'tpl' => 'desk-home', 'access' => 'desk' ),
		'staff-visitors'    => array( 'tpl' => 'staff-visitors', 'access' => 'desk' ),
		'staff-guests'      => array( 'tpl' => 'staff-guests', 'access' => 'visitor', 'module' => 'guests' ),
		'staff-suppliers'   => array( 'tpl' => 'staff-suppliers', 'access' => 'visitor', 'module' => 'suppliers' ),
		'staff-accommodation' => array( 'tpl' => 'staff-accommodation', 'access' => 'visitor', 'module' => 'accommodation' ),
		'staff-clubs'       => array( 'tpl' => 'staff-clubs', 'access' => 'visitor', 'module' => 'reciprocal' ),
		'staff-reports'     => array( 'tpl' => 'staff-reports', 'access' => 'reports', 'module' => 'reports' ),
		'help'              => array( 'tpl' => 'help', 'access' => 'user' ),
		'privacy'           => array( 'tpl' => 'privacy', 'access' => 'any' ),
		'terms'             => array( 'tpl' => 'terms', 'access' => 'any' ),
		'offline'           => array( 'tpl' => 'offline', 'access' => 'any' ),
		'legacy'            => array( 'tpl' => 'offline', 'access' => 'any' ),
	);

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'add_rules' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'guard' ), 5 );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 99 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'no_canonical' ) );
	}

	public static function add_rules(): void {
		add_rewrite_rule( '^login/verify/?$', 'index.php?nca_page=login-verify', 'top' );
		add_rewrite_rule( '^login/?$', 'index.php?nca_page=login', 'top' );
		add_rewrite_rule( '^home/?$', 'index.php?nca_page=home', 'top' );
		add_rewrite_rule( '^my-guests/?$', 'index.php?nca_page=my-guests', 'top' );
		add_rewrite_rule( '^profile/?$', 'index.php?nca_page=profile', 'top' );
		add_rewrite_rule( '^book/?$', 'index.php?nca_page=book', 'top' );
		add_rewrite_rule( '^offline/?$', 'index.php?nca_page=offline', 'top' );
		add_rewrite_rule( '^desk/?$', 'index.php?nca_page=desk', 'top' );
		foreach ( array( 'dashboard' => 'staff', 'tee-sheet' => 'staff-tee-sheet', 'members' => 'staff-members', 'reciprocal' => 'staff-reciprocal', 'team' => 'staff-staff', 'settings' => 'staff-settings', 'sms-logs' => 'staff-sms-logs', 'audit-logs' => 'staff-audit-logs', 'visitors' => 'staff-visitors', 'guests' => 'staff-guests', 'suppliers' => 'staff-suppliers', 'accommodation' => 'staff-accommodation', 'clubs' => 'staff-clubs', 'reports' => 'staff-reports', 'help' => 'help', 'privacy' => 'privacy', 'terms' => 'terms' ) as $path => $slug ) {
			add_rewrite_rule( '^' . $path . '/?$', 'index.php?nca_page=' . $slug, 'top' );
		}
		// Old /staff/... links keep working.
		add_rewrite_rule( '^staff(?:/(.*))?$', 'index.php?nca_page=legacy&nca_path=$matches[1]', 'top' );
		add_rewrite_rule( '^manifest\.webmanifest$', 'index.php?nca_asset=manifest', 'top' );
		add_rewrite_rule( '^sw\.js$', 'index.php?nca_asset=sw', 'top' );
	}

	public static function maybe_flush(): void {
		if ( get_option( 'nca_rules_ver' ) !== self::RULES_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'nca_rules_ver', self::RULES_VERSION, true );
		}
	}

	public static function query_vars( array $v ): array {
		$v[] = 'nca_page';
		$v[] = 'nca_asset';
		$v[] = 'nca_path';
		return $v;
	}

	public static function no_canonical( $url ) {
		return get_query_var( 'nca_page' ) || get_query_var( 'nca_asset' ) ? false : $url;
	}

	public static function current(): string {
		return (string) get_query_var( 'nca_page' );
	}

	/** Access rules and the front page redirect. */
	public static function guard(): void {
		$slug = self::current();
		if ( '' === $slug ) {
			if ( is_front_page() || is_home() ) {
				wp_safe_redirect( is_user_logged_in() ? Roles::home_for( wp_get_current_user() ) : home_url( '/login' ) );
				exit;
			}
			return;
		}
		if ( ! isset( self::PAGES[ $slug ] ) ) {
			return;
		}
		if ( 'legacy' === $slug ) {
			$map = array( '' => 'dashboard', 'staff' => 'team' );
			$p   = trim( (string) get_query_var( 'nca_path' ), '/' );
			wp_safe_redirect( home_url( '/' . ( $map[ $p ] ?? $p ) ), 301 );
			exit;
		}
		$access = self::PAGES[ $slug ]['access'];
		$user   = wp_get_current_user();
		if ( 'guest' === $access && is_user_logged_in() ) {
			wp_safe_redirect( Roles::home_for( $user ) );
			exit;
		}
		if ( in_array( $access, array( 'member', 'member_only', 'staff', 'staff_admin', 'sheet', 'user', 'desk', 'visitor', 'reports' ), true ) ) {
			if ( ! is_user_logged_in() ) {
				$next = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
				wp_safe_redirect( add_query_arg( 'next', rawurlencode( $next ), home_url( '/login' ) ) );
				exit;
			}
			if ( 'staff' === $access && ! Roles::is_staff( $user ) ) {
				wp_safe_redirect( Roles::home_for( $user ) );
				exit;
			}
			if ( 'staff_admin' === $access && ! $user->has_cap( 'nca_manage_staff' ) ) {
				wp_die( 'You do not have access to this page.', 'Access denied', array( 'response' => 403 ) );
			}
			if ( 'sheet' === $access && ! $user->has_cap( 'nca_view_sheet' ) ) {
				if ( $user->has_cap( 'nca_book' ) ) {
					wp_safe_redirect( home_url( '/book' ) );
					exit;
				}
				wp_die( 'You do not have access to this page.', 'Access denied', array( 'response' => 403 ) );
			}
			if ( 'member' === $access && ! $user->has_cap( 'nca_book' ) ) {
				wp_die( 'You do not have access to this page.', 'Access denied', array( 'response' => 403 ) );
			}
			if ( 'member_only' === $access ) {
				if ( ! $user->has_cap( 'nca_book' ) ) {
					wp_die( 'You do not have access to this page.', 'Access denied', array( 'response' => 403 ) );
				}
				if ( Roles::is_staff( $user ) ) {
					wp_safe_redirect( Roles::home_for( $user ) );
					exit;
				}
			}
			if ( 'desk' === $access && ! $user->has_cap( 'nca_desk_signin' ) ) {
				wp_die( 'You do not have access to this page.', 'Access denied', array( 'response' => 403 ) );
			}
			if ( 'visitor' === $access && ! $user->has_cap( 'nca_view_visitors' ) ) {
				wp_die( 'You do not have access to this page.', 'Access denied', array( 'response' => 403 ) );
			}
			if ( 'reports' === $access && ! $user->has_cap( 'nca_view_reports' ) ) {
				wp_die( 'You do not have access to this page.', 'Access denied', array( 'response' => 403 ) );
			}
		}
		if ( ! empty( self::PAGES[ $slug ]['module'] ) && ! \NCA\Core\Modules::enabled( self::PAGES[ $slug ]['module'] ) ) {
			$to = is_user_logged_in() ? Roles::home_for( wp_get_current_user() ) : home_url( '/login' );
			wp_safe_redirect( $to );
			exit;
		}
		if ( is_user_logged_in() && 'any' !== $access && false === get_transient( $k = 'nca_pv_' . $user->ID . $slug ) ) {
			set_transient( $k, 1, 300 );
			\NCA\Audit\Logger::log( 'page.view', 'page', null, 'Opened ' . wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) );
		}
		global $wp_query;
		$wp_query->is_404 = false;
		status_header( 200 );
		nocache_headers();
	}

	public static function template( $template ) {
		$slug = self::current();
		if ( '' === $slug || ! isset( self::PAGES[ $slug ] ) ) {
			return $template;
		}
		$file = locate_template( 'templates/' . self::PAGES[ $slug ]['tpl'] . '.php' );
		if ( ! $file ) {
			wp_die( 'The Nyeri Club theme is missing. Activate nyeri-club-app.', 'Theme missing', array( 'response' => 500 ) );
		}
		return $file;
	}

	/** Data the browser needs on every page. Printed as JSON, never as inline script. */
	public static function boot_data(): array {
		$user = wp_get_current_user();
		$data = array(
			'rest'     => esc_url_raw( rest_url( 'nyeri-club/v1/' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'home'     => home_url( '/' ),
			'page'     => self::current(),
			'today'    => Clock::today(),
			'sw'       => home_url( '/?nca_asset=sw' ),
			'settings' => Settings::public_view(),
			'modules'  => \NCA\Core\Modules::enabled_map(),
			'user'     => null,
			'caps'     => array(
				'desk'              => current_user_can( 'nca_desk_signin' ),
				'register_visits'   => current_user_can( 'nca_register_visits' ),
				'manage_guests'     => current_user_can( 'nca_manage_guests' ),
				'manage_suppliers'  => current_user_can( 'nca_manage_suppliers' ),
				'manage_accom'      => current_user_can( 'nca_manage_accommodation' ),
				'manage_reciprocal' => current_user_can( 'nca_manage_reciprocal' ),
				'manage_members'    => current_user_can( 'nca_manage_members' ),
				'manage_settings'   => current_user_can( 'nca_manage_settings' ),
				'view_sheet'        => current_user_can( 'nca_view_sheet' ),
				'book_for_others'   => current_user_can( 'nca_book_for_others' ),
				'export'            => current_user_can( 'nca_export' ),
			),
		);
		if ( $user->exists() ) {
			$data['user'] = array(
				'id'    => $user->ID,
				'name'  => $user->display_name,
				'first' => $user->first_name ?: $user->display_name,
				'role'  => Roles::uses_staff_app( $user ) ? 'staff' : 'member',
				'title' => Roles::label( $user ),
				'avatar' => \NCA\Core\Branding::avatar_url( $user->ID ),
				'admin'    => current_user_can( 'manage_options' ),
				'courtesy' => current_user_can( 'nca_courtesy_guest' ),
			);
			$page_data = self::page_data( self::current(), $user );
			if ( $page_data ) {
				$data['page_data'] = $page_data;
			}
		}
		return $data;
	}

	/**
	 * First-screen data for the current page, put into the HTML boot block so the
	 * page can draw it at once without a second API request. Falls back to the API
	 * when data is missing.
	 */
	private static function page_data( string $slug, \WP_User $user ): array {
		try {
			switch ( $slug ) {
				case 'staff':
					return Roles::is_staff( $user ) ? array( 'dashboard' => \NCA\Rest\DashboardController::page_data() ) : array();
				case 'desk':
					return $user->has_cap( 'nca_desk_signin' ) ? array( 'desk' => \NCA\Rest\DeskController::home_data( $user ) ) : array();
				case 'staff-tee-sheet':
					if ( ! Modules::enabled( 'golf' ) || ! $user->has_cap( 'nca_view_sheet' ) ) {
						return array();
					}
					$raw  = isset( $_GET['date'] ) ? wp_unslash( $_GET['date'] ) : '';
					$date = Clock::valid_date( $raw ) ? $raw : Clock::today();
					return array( 'sheet' => BookingService::sheet( $date, $user ) );
				case 'book':
					if ( ! Modules::enabled( 'golf' ) || ! $user->has_cap( 'nca_book' ) ) {
						return array();
					}
					return array(
						'book' => array(
							'sheet' => BookingService::sheet( Clock::today(), $user ),
							'mine'  => BookingService::mine( $user ),
						),
					);
				case 'home':
					if ( ! $user->has_cap( 'nca_book' ) ) {
						return array();
					}
					$mine   = Modules::enabled( 'golf' ) ? BookingService::mine( $user ) : array();
					$visits = array();
					if ( Modules::enabled( 'guests' ) ) {
						$v      = Visits::list( array( 'host' => $user->ID, 'from' => Clock::today(), 'to' => '', 'page' => 1, 'per_page' => 20 ) );
						$visits = $v['items'] ?? array();
					}
					return array( 'home' => array( 'mine' => $mine, 'visits' => $visits ) );
				case 'staff-visitors':
					return $user->has_cap( 'nca_desk_signin' ) ? array( 'visitors' => array( 'date' => Clock::today(), 'items' => Visits::roster( Clock::today() ) ) ) : array();
				case 'staff-settings':
					return $user->has_cap( 'nca_manage_settings' ) ? array( 'settings' => ( new \NCA\Rest\SettingsController() )->bootstrap_payload() ) : array();
			}
		} catch ( \Throwable $e ) {
			// The page still works: the screen loads its data from the API instead.
			return array();
		}
		return array();
	}
}
