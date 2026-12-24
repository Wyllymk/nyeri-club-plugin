<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Updates from GitHub releases.
 *
 * The plugin downloads the release asset straight from GitHub. When the repo
 * is private, the server-side token is attached to the download request, so
 * the token never reaches a browser. The zip is built by GitHub Actions on a
 * tag and named nyeri-club-plugin.zip.
 */
final class Updater {
	const REPO  = 'Wyllymk/nyeri-club-plugin';
	const SLUG  = 'nyeri-club-plugin';
	const ASSET = 'nyeri-club-plugin.zip';
	const CACHE = 'nca_release_plugin_v2';

	public static function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 10, 3 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth_download' ), 10, 2 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_action( 'load-update-core.php', array( __CLASS__, 'refresh_check' ) );
		add_action( 'load-plugins.php', array( __CLASS__, 'refresh_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'token_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'check_notice' ) );
		add_action( 'admin_post_nca_check_updates', array( __CLASS__, 'manual_check' ) );
	}

	/** Drop a stale WordPress update cache, so the Plugins and Updates screens ask GitHub again. */
	public static function refresh_check(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$t = get_site_transient( 'update_plugins' );
		if ( is_object( $t ) && ! empty( $t->last_checked ) && ( time() - (int) $t->last_checked ) < 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		delete_site_transient( 'update_plugins' );
		delete_transient( self::CACHE );
	}

	/** Say why updates cannot be checked, instead of failing in silence. */
	public static function token_notice(): void {
		if ( ! current_user_can( 'update_plugins' ) || '' !== self::token() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>Nyeri Club App updates:</strong> add <code>define( \'NCA_GITHUB_TOKEN\', \'github_pat_...\' );</code> to wp-config.php so WordPress can read the private GitHub releases.</p></div>';
	}

	public static function repo(): string {
		return defined( 'NCA_GITHUB_REPO' ) && NCA_GITHUB_REPO ? (string) NCA_GITHUB_REPO : self::REPO;
	}

	public static function token(): string {
		return defined( 'NCA_GITHUB_TOKEN' ) ? (string) NCA_GITHUB_TOKEN : '';
	}

	/** Headers for every GitHub call. */
	public static function headers( bool $asset = false ): array {
		$h = array(
			'Accept'     => $asset ? 'application/octet-stream' : 'application/vnd.github+json',
			'User-Agent' => 'nyeri-club-plugin/' . NCA_VERSION,
		);
		$t = self::token();
		if ( '' !== $t ) {
			$h['Authorization'] = 'Bearer ' . $t;
		}
		return $h;
	}

	/** Latest release, cached for six hours. Null when GitHub cannot be reached. */
	public static function release( bool $fresh = false ): ?array {
		if ( ! $fresh ) {
			$hit = get_transient( self::CACHE );
			if ( is_array( $hit ) ) {
				if ( isset( $hit['version'] ) ) {
					return $hit;
				}
				if ( ! empty( $hit['error'] ) ) {
					return null;
				}
			}
		}
		$res = wp_remote_get(
			'https://api.github.com/repos/' . self::repo() . '/releases/latest',
			array( 'timeout' => 15, 'headers' => self::headers() )
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			set_transient( self::CACHE, array( 'error' => 1 ), 15 * MINUTE_IN_SECONDS );
			return null;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
			return null;
		}
		$out = array(
			'version' => ltrim( (string) $body['tag_name'], 'vV' ),
			'notes'   => (string) ( $body['body'] ?? '' ),
			'url'     => (string) ( $body['html_url'] ?? '' ),
			'date'    => (string) ( $body['published_at'] ?? '' ),
			'asset'   => '',
		);
		foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
			if ( self::ASSET === ( $asset['name'] ?? '' ) && ! empty( $asset['browser_download_url'] ) ) {
				$out['asset'] = (string) $asset['browser_download_url'];
				break;
			}
		}
		set_transient( self::CACHE, $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	/** Signed key for the download link, so only this site can ask for the zip. */
	public static function key( string $kind, string $version ): string {
		return wp_hash( 'nca-upgrade|' . $kind . '|' . $version );
	}

	public static function package_url( string $version ): string {
		return add_query_arg(
			array(
				'nca_update' => 'plugin',
				'v'          => rawurlencode( $version ),
				'key'        => self::key( 'plugin', $version ),
			),
			home_url( '/' )
		);
	}

	/** Offers the update when GitHub has a newer tag. */
	public static function check( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		// Ask GitHub on every check, so a new release appears at once, like the theme.
		$rel = self::release( true );
		if ( ! $rel || empty( $rel['asset'] ) || ! version_compare( NCA_VERSION, $rel['version'], '<' ) ) {
			return $transient;
		}
		$file                          = plugin_basename( NCA_FILE );
		$transient->response[ $file ] = (object) array(
			'slug'         => self::SLUG,
			'plugin'       => $file,
			'new_version'  => $rel['version'],
			'url'          => $rel['url'],
			'package'      => $rel['asset'],
			'tested'       => get_bloginfo( 'version' ),
			'requires_php' => '8.0',
			'icons'        => array(),
			'banners'      => array(),
		);
		return $transient;
	}

	/** The "View details" panel. */
	public static function info( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$rel     = self::release();
		$version = $rel['version'] ?? NCA_VERSION;
		$date    = $rel['date'] ?? '';
		$download = $rel['asset'] ?? '';
		$base = NCA_URL . 'assets/';
		$screenshots = array(
			array( 'src' => $base . 'screenshots/01-dashboard.png', 'caption' => 'Dashboard' ),
			array( 'src' => $base . 'screenshots/02-teetime-sheet.png', 'caption' => 'Tee sheet' ),
			array( 'src' => $base . 'screenshots/03-members.png', 'caption' => 'Members' ),
			array( 'src' => $base . 'screenshots/04-guests.png', 'caption' => 'Guests' ),
			array( 'src' => $base . 'screenshots/05-reports.png', 'caption' => 'Reports' ),
			array( 'src' => $base . 'screenshots/06-settings.png', 'caption' => 'Settings' ),
			array( 'src' => $base . 'screenshots/07-login.png', 'caption' => 'Sign in' ),
		);
		$changelog = '<h4>2.9.26 — 21 December 2026</h4><ul><li>First-screen data for the dashboard, desk, tee sheet, book, member home, front desk and settings is in the HTML boot block, so those screens do not wait for a second API call.</li><li>Dashboard uses a lighter summary query instead of building the full tee sheet.</li><li>Reserved and block lists are cached for 45 seconds and clear on writes.</li><li>Desk home loads visitors, counts and the tee sheet in one request; roster also includes summary counts.</li><li>Database 1.6.0 adds composite indexes for audit and message logs. Large timed transients over 64 KB are skipped to keep wp_options small.</li></ul>'
			. '<h4>2.9.25 — 21 December 2026</h4><ul><li>Cache now lasts across requests without Redis by using WordPress transients. With Redis or Memcached it still uses the object cache.</li><li>Dashboard is cached for 30 seconds per user and reports for 60 seconds. Any booking, visitor, member or settings write clears them at once.</li><li>The unfiltered audit and message log totals are cached for 30 seconds and clear on delete and new entries.</li><li>New reciprocal-bootstrap and clubs-bootstrap routes load the Reciprocal Members page and Clubs page in one API call each instead of two.</li></ul>'
			. '<h4>2.9.24 — 20 December 2026</h4><ul><li>Version aligned with the theme. No plugin changes.</li></ul>'
			. '<h4>2.9.23 — 20 December 2026</h4><ul><li>Session length now has a setting for each role in days. Member and chairman default to 180 days (about 6 months); staff roles default to 30 days; any role can be set from 1 to 3650 days.</li><li>Keep me signed in now works: unticked gives a browser-session sign in, ticked uses the role length. Sign in links and app tokens use the same role length.</li><li>Dashboard member count uses one direct query. Reserved slots, visitor roster and audit and SMS logs no longer look up the same user table once per row.</li><li>New settings-bootstrap route loads Settings in one request instead of four.</li><li>Content Security Policy now allows Cloudflare Turnstile and Web Analytics. The logo uses the small thumbnail size. The service worker is served with no-store headers.</li><li>Help now explains session length for each role and how to update the app.</li></ul>'
			. '<h4>2.9.22 — 20 December 2026</h4><ul><li>"My bookings" now keeps today\'s bookings after tee off, so walk-in slots booked within the grace window still show.</li><li>Renamed Reciprocal members to Reciprocal Members in modules, import labels and docs.</li></ul>'
			. '<h4>2.9.21 — 19 December 2026</h4><ul><li>Reception, gate, club admin and chairman now use the staff layout and a help guide filtered to their capabilities.</li><li>Page access and menus now follow capabilities: reception can open Reciprocal, and visitor, desk, tee sheet and menu items match each role.</li><li>Tee sheet access hides edit actions for read-only roles, and the open-spots summary skips past, blocked and reserved slots.</li></ul>'
			. '<h4>2.9.20 — 16 December 2026</h4><ul><li>VMS import now assigns each imported account its real role, including staff roles.</li></ul>'
			. '<h4>2.9.19 — 16 December 2026</h4><ul><li>Version aligned with the theme. No plugin changes.</li></ul>'
			. '<h4>2.9.17 — 16 December 2026</h4><ul><li>Version aligned with the theme.</li></ul>'
			. '<h4>2.9.16 — 16 December 2026</h4><ul><li>Documentation: pages, roles and VMS import details.</li></ul>'
			. '<h4>2.9.15 — 16 December 2026</h4><ul><li>Editing now works for legacy VMS records with duplicate or invalid phone or ID values.</li><li>Reciprocal visits use casual and tournament reasons; only casual visits have monthly and yearly limits, enforced at sign-in.</li></ul>'
			. '<h4>2.9.13 — 15 December 2026</h4><ul><li>Version aligned with the theme. No plugin changes.</li></ul>'
			. '<h4>2.9.12 — 15 December 2026</h4><ul><li>New Golf admin role for golf bookings, the tee sheet, schedule, blocks, reserved slots, members, settings and logs.</li><li>Club admin now handles visitors, guests, suppliers, accommodation, reciprocal, reports and export.</li><li>Staff management stays with the general manager.</li></ul>'
			. '<h4>2.9.11 — 15 December 2026</h4><ul><li>WordPress can now auto-update the plugin, like the theme.</li></ul>'
			. '<h4>2.9.10 — 15 December 2026</h4><ul><li>Plugin updates now ask GitHub on every check, so a new release appears at once.</li><li>The plugin site link points to the GitHub repository.</li></ul>'
			. '<h4>2.9.9 — 15 December 2026</h4><ul><li>Added a View details link on the Plugins screen.</li><li>Added a Check for updates link that runs a fresh check.</li><li>The details panel has a banner, screenshots, description, FAQ and changelog.</li><li>The plugin reports the current WordPress version as tested.</li><li>The author is Wilson Mbuthia, with a link to wilsondevops.com.</li><li>Email names use Nyeri Club App.</li></ul>'
			. '<h4>2.9.8 — 15 December 2026</h4><ul><li>Version aligned with the theme. No plugin changes.</li></ul>'
			. '<h4>2.9.7 — 15 December 2026</h4><ul><li>Version aligned with the theme. No plugin changes.</li></ul>'
			. '<h4>2.9.3 — 14 December 2026</h4><ul><li>Updates now download the release asset straight from GitHub, so updates work even when the site is not live.</li><li>The server-side token is attached to the download request only, when the repo is private.</li></ul>'
			. '<h4>2.9.2 — 14 December 2026</h4><ul><li>The activity trail now covers clubs, suppliers and accommodation as well as members and guests.</li><li>New route GET /accommodation/guests/{id} returns one guest with the full stay history.</li><li>Registering a guest with a phone number already on record returns that guest with a 409.</li></ul>';
		$faq = '<h4>Does it update itself?</h4><p>Yes. It checks GitHub releases and downloads the zip straight from GitHub, so it works even when this site is not reachable from the internet. Use the Check for updates link on the Plugins screen to check at once.</p>'
			. '<h4>Is a token needed?</h4><p>Only if the repo is private. Set NCA_GITHUB_TOKEN in wp-config.php. The token stays on the server.</p>'
			. '<h4>What does it include?</h4><p>Tee times and the tee sheet, members, reciprocal golfers, guests and visits, the gate desk (sign in and sign out), suppliers, accommodation, reciprocating clubs, reports, exports, SMS and email, staff, settings and the audit log. The theme nyeri-club-app and the Android app use the same data.</p>';
		$shots = '';
		foreach ( $screenshots as $shot ) {
			$shots .= '<li><img src="' . esc_url( $shot['src'] ) . '" alt="' . esc_attr( $shot['caption'] ) . '"><p>' . esc_html( $shot['caption'] ) . '</p></li>';
		}
		return (object) array(
			'name'              => 'Nyeri Club App',
			'slug'              => self::SLUG,
			'version'           => $version,
			'author'            => '<a href="https://wilsondevops.com">Wilson Mbuthia</a>',
			'author_profile'    => 'https://wilsondevops.com',
			'homepage'          => 'https://github.com/Wyllymk/nyeri-club-plugin',
			'download_link'     => $download,
			'last_updated'      => $date,
			'requires'          => '6.4',
			'requires_php'      => '8.0',
			'tested'            => get_bloginfo( 'version' ),
			'rating'            => 100,
			'num_ratings'       => 1,
			'active_installs'   => 1,
			'sections'          => array(
				'description'    => '<h3>One club system for Nyeri Club</h3>'
					. '<p>Nyeri Club App is the club system for Nyeri Club. It runs the tee sheet, members, guests, the gate desk, suppliers, accommodation and club reports from one place. The plugin is the back end. The companion theme nyeri-club-app is the interface. The Android app and the installable PWA use the same site and the same account.</p>'
					. '<h3>What the plugin does</h3>'
					. '<ul>'
					. '<li><strong>Tee times and tee sheet:</strong> book, move and cancel tee times, manage slots, reserved blocks and back nine starts.</li>'
					. '<li><strong>Members and reciprocal golfers:</strong> member records, member numbers, roles, reciprocal clubs and visits.</li>'
					. '<li><strong>Guests and visits:</strong> register guests, record visits and export the visitor list.</li>'
					. '<li><strong>Gate desk:</strong> sign visitors in and out at the gate.</li>'
					. '<li><strong>Suppliers, accommodation and clubs:</strong> supplier records, accommodation bookings and reciprocating clubs.</li>'
					. '<li><strong>Reports and exports:</strong> club reports, CSV and PDF exports, and the activity trail.</li>'
					. '<li><strong>Messages:</strong> email and SMS sign-in codes, invites and booking messages. SMS uses SMS Leopard.</li>'
					. '<li><strong>Security:</strong> WordPress roles, REST API permissions, optional Cloudflare Turnstile on sign-in, rate limits and the audit log.</li>'
					. '<li><strong>Updates:</strong> checks GitHub releases and updates the plugin and theme from the WordPress admin.</li>'
					. '</ul>'
					. '<h3>How the system fits together</h3>'
					. '<p>The plugin creates its own tables and REST routes. The theme nyeri-club-app provides the screens, the light and dark design, the phone bottom menu and the PWA manifest. The Android app opens the same website in a WebView, so a member signs in with the same account and sees the same data. The website also installs as a PWA on a phone.</p>'
					. '<h3>Requirements</h3>'
					. '<p>WordPress 6.4 or newer (tested on WordPress ' . esc_html( get_bloginfo( 'version' ) ) . ') and PHP 8.0 or newer. The plugin is the back end. The theme nyeri-club-app is required for the interface.</p>',
				'installation'   => 'Put the folder nyeri-club-plugin in wp-content/plugins/ and activate it in Plugins. Activate the theme nyeri-club-app. The plugin creates its own tables on first load. The Android app and the PWA open the same site.',
				'faq'            => $faq,
				'screenshots'    => '<ol>' . $shots . '</ol>',
				'changelog'      => $changelog,
			),
			'screenshots'       => $screenshots,
			'banners'           => array(
				'low'  => $base . 'banner.jpg',
				'high' => $base . 'banner.jpg',
			),
			'icons'             => array(
				'1x' => $base . 'screenshots/07-login.png',
				'2x' => $base . 'screenshots/07-login.png',
			),
		);
	}

	/** Adds the details, manual update check and releases links on the Plugins screen. */
	public static function row_meta( array $meta, string $file ): array {
		if ( plugin_basename( NCA_FILE ) === $file ) {
			$upd = get_site_transient( 'update_plugins' );
			$has_update = is_object( $upd ) && isset( $upd->response[ plugin_basename( NCA_FILE ) ] );
			if ( ! $has_update ) {
				$meta[] = '<a href="' . esc_url( admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . self::SLUG . '&TB_iframe=true&width=600&height=550' ) ) . '" class="thickbox open-plugin-details-modal" data-title="More information about Nyeri Club App" aria-label="More information about Nyeri Club App">View details</a>';
			}
			$meta[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=nca_check_updates' ), 'nca_check_updates' ) ) . '">Check for updates</a>';
			$meta[] = '<a href="https://github.com/' . self::repo() . '/releases">Releases</a>';
		}
		return $meta;
	}

	/** Runs a fresh GitHub check and returns to the Plugins screen with a notice. */
	public static function manual_check(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to check for updates.', 'nyeri-club' ) );
		}
		check_admin_referer( 'nca_check_updates' );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'plugins_api_' . self::SLUG );
		delete_transient( self::CACHE );
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		wp_update_plugins();
		$rel = self::release();
		$new = $rel && version_compare( NCA_VERSION, $rel['version'], '<' );
		set_transient( 'nca_check_result', array( 'ok' => (bool) $rel, 'version' => $rel['version'] ?? '', 'new' => $new ), 60 );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/** Shows the result of the manual update check. */
	public static function check_notice(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$r = get_transient( 'nca_check_result' );
		if ( ! is_array( $r ) ) {
			return;
		}
		delete_transient( 'nca_check_result' );
		if ( empty( $r['ok'] ) ) {
			echo '<div class="notice notice-error"><p><strong>Nyeri Club App:</strong> Could not check for updates. Try again later.</p></div>';
			return;
		}
		if ( ! empty( $r['new'] ) ) {
			echo '<div class="notice notice-success"><p><strong>Nyeri Club App:</strong> Version ' . esc_html( (string) $r['version'] ) . ' is available. Reload the page to see the update.</p></div>';
			return;
		}
		echo '<div class="notice notice-success"><p><strong>Nyeri Club App:</strong> You have the latest version (' . esc_html( NCA_VERSION ) . ').</p></div>';
	}

	/** Let WordPress update this plugin on its own, like the theme. */
	public static function auto_update( $update, $item ) {
		return ( is_object( $item ) && isset( $item->plugin ) && plugin_basename( NCA_FILE ) === $item->plugin ) ? true : $update;
	}

	/** Attach the server-side token to GitHub download requests. */
	public static function auth_download( $args, $url ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$urlStr = (string) $url;
		if ( false === strpos( $urlStr, 'github.com/' . self::repo() ) && false === strpos( $urlStr, 'api.github.com/repos/' . self::repo() ) ) {
			return $args;
		}
		$t = self::token();
		if ( '' === $t ) {
			return $args;
		}
		if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
			$args['headers'] = array();
		}
		if ( empty( $args['headers']['Authorization'] ) ) {
			$args['headers']['Authorization'] = 'Bearer ' . $t;
		}
		return $args;
	}
}
