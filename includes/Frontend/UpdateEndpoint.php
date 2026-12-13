<?php
namespace NCA\Frontend;

use NCA\Core\Security;
use NCA\Core\Updater;

defined( 'ABSPATH' ) || exit;

/**
 * Hands a release zip to the WordPress updater.
 *
 * The repo is private. This endpoint fetches the asset with the server token
 * and streams it. The link carries a signed key and a version, so a stranger
 * cannot use it as a download mirror.
 */
final class UpdateEndpoint {
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'serve' ), 1 );
	}

	public static function serve(): void {
		if ( ! isset( $_GET['nca_update'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$kind = sanitize_key( wp_unslash( $_GET['nca_update'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'plugin' !== $kind ) {
			return;
		}
		nocache_headers();

		$v   = isset( $_GET['v'] ) ? (string) wp_unslash( $_GET['v'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$key = isset( $_GET['key'] ) ? (string) wp_unslash( $_GET['key'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ( ! Security::hit( 'update:' . Security::ip(), 30, 600 ) ) {
			status_header( 429 );
			exit( 'Too many requests' );
		}
		if ( '' === $v || ! hash_equals( Updater::key( 'plugin', $v ), $key ) ) {
			status_header( 403 );
			exit( 'Forbidden' );
		}

		$rel = Updater::release( true );
		if ( ! $rel || empty( $rel['asset'] ) || version_compare( $rel['version'], $v, '<' ) ) {
			status_header( 404 );
			exit( 'Not found' );
		}

		$res = wp_remote_get(
			$rel['asset'],
			array( 'timeout' => 120, 'headers' => Updater::headers( true ) )
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			status_header( 502 );
			exit( 'Upstream error' );
		}

		$body = (string) wp_remote_retrieve_body( $res );
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . Updater::ASSET . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}
}
