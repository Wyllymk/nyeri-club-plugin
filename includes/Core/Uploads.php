<?php
namespace NCA\Core;

defined( 'ABSPATH' ) || exit;

/** Logo and profile picture uploads. JPG, PNG or WebP under 2 MB, checked by content. */
final class Uploads {
	/** @return int|\WP_Error attachment id */
	public static function image( array $file, string $kind ) {
		if ( empty( $file['tmp_name'] ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? 1 ) ) {
			return new \WP_Error( 'nca_upload', 'Choose an image to upload.', array( 'status' => 422 ) );
		}
		if ( (int) $file['size'] > 2 * MB_IN_BYTES ) {
			return new \WP_Error( 'nca_upload', 'Use an image under 2 MB.', array( 'status' => 422 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$up = wp_handle_upload( $file, array( 'test_form' => false, 'mimes' => array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ) ) );
		if ( isset( $up['error'] ) || ! @getimagesize( $up['file'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! empty( $up['file'] ) ) {
				wp_delete_file( $up['file'] );
			}
			return new \WP_Error( 'nca_upload', 'Use a JPG, PNG or WebP image.', array( 'status' => 422 ) );
		}
		$id = wp_insert_attachment( array( 'post_mime_type' => $up['type'], 'post_title' => 'Nyeri golf ' . $kind, 'post_status' => 'inherit' ), $up['file'] );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $up['file'] ) );
		return (int) $id;
	}
}
