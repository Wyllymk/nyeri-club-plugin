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
		add_action( 'load-update-core.php', array( __CLASS__, 'refresh_check' ) );
		add_action( 'load-plugins.php', array( __CLASS__, 'refresh_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'token_notice' ) );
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
		// A new release appears when the Plugins or Updates screen clears the cache.
		$rel = self::release();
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
		$rel = self::release();
		if ( ! $rel ) {
			return $result;
		}
		$base = 'https://raw.githubusercontent.com/' . self::repo() . '/main/assets/';
		$screenshots = array(
			array( 'src' => $base . 'screenshots/01-dashboard.png', 'caption' => 'Dashboard' ),
			array( 'src' => $base . 'screenshots/02-teetime-sheet.png', 'caption' => 'Tee sheet' ),
			array( 'src' => $base . 'screenshots/03-members.png', 'caption' => 'Members' ),
			array( 'src' => $base . 'screenshots/04-guests.png', 'caption' => 'Guests' ),
			array( 'src' => $base . 'screenshots/05-reports.png', 'caption' => 'Reports' ),
			array( 'src' => $base . 'screenshots/06-settings.png', 'caption' => 'Settings' ),
			array( 'src' => $base . 'screenshots/07-login.png', 'caption' => 'Sign in' ),
		);
		$changelog = '<h4>2.9.8 — 15 December 2026</h4><ul><li>Version aligned with the theme. No plugin changes.</li></ul>'
			. '<h4>2.9.7 — 15 December 2026</h4><ul><li>Version aligned with the theme. No plugin changes.</li></ul>'
			. '<h4>2.9.3 — 14 December 2026</h4><ul><li>Updates now download the release asset straight from GitHub, so updates work even when the site is not live.</li><li>The server-side token is attached to the download request only, when the repo is private.</li></ul>'
			. '<h4>2.9.2 — 14 December 2026</h4><ul><li>The activity trail now covers clubs, suppliers and accommodation as well as members and guests.</li><li>New route GET /accommodation/guests/{id} returns one guest with the full stay history.</li><li>Registering a guest with a phone number already on record returns that guest with a 409.</li></ul>';
		$faq = '<h4>Does it update itself?</h4><p>Yes. It checks GitHub releases and downloads the zip straight from GitHub, so it works even when this site is not reachable from the internet.</p>'
			. '<h4>Is a token needed?</h4><p>Only if the repo is private. Set NCA_GITHUB_TOKEN in wp-config.php. The token stays on the server.</p>'
			. '<h4>What does it include?</h4><p>Tee times and the tee sheet, members, reciprocal golfers, guests and visits, the gate desk (sign in and sign out), suppliers, accommodation, reciprocating clubs, reports, exports, SMS and email, staff, settings and the audit log.</p>';
		return (object) array(
			'name'              => 'Nyeri Club App',
			'slug'              => self::SLUG,
			'version'           => $rel['version'],
			'author'            => '<a href="https://wilsondevops.com">Wilson Mbuthia</a>',
			'author_profile'    => 'https://wilsondevops.com',
			'homepage'          => 'https://wilsondevops.com',
			'download_link'     => $rel['asset'],
			'last_updated'      => $rel['date'],
			'requires'          => '6.4',
			'requires_php'      => '8.0',
			'tested'            => '6.7',
			'rating'            => 100,
			'num_ratings'       => 1,
			'active_installs'   => 1,
			'sections'          => array(
				'description'    => 'One app for Nyeri Club: tee times and the tee sheet, members, reciprocal golfers, guests and visits, the gate desk (sign in and sign out), suppliers, accommodation, reciprocating clubs, reports, exports, SMS and email, staff, settings and the audit log. The interface lives in the companion theme nyeri-club-app.',
				'installation'   => 'Put the folder nyeri-club-plugin in wp-content/plugins/ and activate it in Plugins. Activate the theme nyeri-club-app. The plugin creates its own tables on first load.',
				'faq'            => $faq,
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

	/** Shows the version and the releases link on the Plugins screen. */
	public static function row_meta( array $meta, string $file ): array {
		if ( plugin_basename( NCA_FILE ) === $file ) {
			$meta[] = 'Version ' . NCA_VERSION;
			$meta[] = '<a href="https://github.com/' . self::repo() . '/releases">Releases</a>';
		}
		return $meta;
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
