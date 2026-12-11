<?php
namespace NCA\Rest;

use NCA\Audit\Logger;
use NCA\Core\Security;
use NCA\Core\Uploads;
use NCA\Domain\MemberService;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

final class ProfileController extends BaseController {
	public function register(): void {
		$this->route(
			'/me',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'get' ), 'permission_callback' => array( __CLASS__, 'is_user' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => array( __CLASS__, 'is_user' ) ),
			)
		);
		$this->route( '/me/avatar', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'avatar' ), 'permission_callback' => array( __CLASS__, 'is_user' ) ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'drop_avatar' ), 'permission_callback' => array( __CLASS__, 'is_user' ) ),
		) );
		$this->route( '/partners', array( 'methods' => 'GET', 'callback' => array( $this, 'partners' ), 'permission_callback' => array( __CLASS__, 'can_book' ), 'args' => array( 'q' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ) ) ) );
	}

	public function get() {
		return $this->out( People::user_payload( $this->user() ) );
	}

	public function update( \WP_REST_Request $r ) {
		$u = $this->user();
		$b = $this->body( $r );
		$errors = array();

		if ( isset( $b['first_name'] ) || isset( $b['last_name'] ) || isset( $b['email'] ) ) {
			$fn = sanitize_text_field( $b['first_name'] ?? $u->first_name );
			$ln = sanitize_text_field( $b['last_name'] ?? $u->last_name );
			$em = sanitize_email( $b['email'] ?? $u->user_email );
			if ( '' === $fn ) {
				$errors['first_name'] = 'Enter your first name.';
			}
			if ( '' === $ln ) {
				$errors['last_name'] = 'Enter your last name.';
			}
			if ( ! is_email( $em ) ) {
				$errors['email'] = 'Enter a valid email address.';
			} elseif ( strtolower( $em ) !== strtolower( $u->user_email ) && email_exists( $em ) ) {
				$errors['email'] = 'That email is already in use.';
			}
			if ( ! $errors && ( $fn !== $u->first_name || $ln !== $u->last_name || $em !== $u->user_email ) ) {
				wp_update_user( array( 'ID' => $u->ID, 'first_name' => $fn, 'last_name' => $ln, 'display_name' => trim( "$fn $ln" ), 'user_email' => $em ) );
				Logger::log( 'profile.updated', 'user', $u->ID, 'Updated name or email', array( 'name' => trim( $u->first_name . ' ' . $u->last_name ), 'email' => $u->user_email ), array( 'name' => trim( "$fn $ln" ), 'email' => $em ) );
			}
		}

		if ( array_key_exists( 'phone', $b ) ) {
			$raw = trim( (string) $b['phone'] );
			$n   = '' === $raw ? '' : Security::phone( $raw );
			if ( '' !== $raw && '' === $n ) {
				$errors['phone'] = 'Use a Kenyan number like 0712 345 678.';
			} else {
				$old = (string) get_user_meta( $u->ID, 'nca_phone', true );
				if ( $old !== $n ) {
					update_user_meta( $u->ID, 'nca_phone', $n );
					Logger::log( 'profile.phone', 'user', $u->ID, 'Changed phone number', null, null );
				}
			}
		}
		foreach ( array( 'optout_sms', 'optout_email' ) as $k ) {
			if ( array_key_exists( $k, $b ) ) {
				MemberService::set_optout( $u->ID, $k, (bool) $b[ $k ], $u );
			}
		}
		if ( ! empty( $b['new_password'] ) ) {
			$new  = (string) $b['new_password'];
			$knew = (bool) get_user_meta( $u->ID, 'nca_pw_set', true );
			if ( ! Security::hit( 'pw-change:' . $u->ID, 8, HOUR_IN_SECONDS ) ) {
				return $this->fail( 'nca_limit', 'Too many attempts. Try again in an hour.', 429 );
			}
			if ( $knew && ! wp_check_password( (string) ( $b['current_password'] ?? '' ), $u->user_pass, $u->ID ) ) {
				$errors['current_password'] = 'Your current password is not right.';
			} elseif ( strlen( $new ) < 10 ) {
				$errors['new_password'] = 'Use at least 10 characters.';
			} elseif ( isset( $b['confirm_password'] ) && (string) $b['confirm_password'] !== $new ) {
				$errors['confirm_password'] = 'The two passwords do not match.';
			} else {
				wp_set_password( $new, $u->ID );
				\NCA\Auth\AppTokens::revoke_all( $u->ID );
				update_user_meta( $u->ID, 'nca_pw_set', 1 );
				wp_set_auth_cookie( $u->ID, true, is_ssl() );
				Logger::log( 'profile.password', 'user', $u->ID, $knew ? 'Changed password' : 'Set a password' );
			}
		}
		if ( $errors ) {
			return $this->fail( 'nca_invalid', 'Some details need fixing.', 422, array( 'fields' => $errors ) );
		}
		return $this->out( People::user_payload( get_userdata( $u->ID ) ) );
	}

	/** Members look up playing partners by name or number. Few fields, few results. */
	public function partners( \WP_REST_Request $r ) {
		$q = trim( (string) $r->get_param( 'q' ) );
		if ( mb_strlen( $q ) < 2 ) {
			return $this->out( array( 'items' => array() ) );
		}
		$res = MemberService::list_members( array( 'q' => $q, 'status' => 'active', 'per_page' => 8 ) );
		$out = array();
		foreach ( $res['items'] as $m ) {
			$out[] = array( 'id' => $m['id'], 'name' => $m['name'], 'member_no' => $m['member_no'] );
		}
		return $this->out( array( 'items' => $out ) );
	}

	public function avatar( \WP_REST_Request $r ) {
		$f  = $r->get_file_params();
		$id = Uploads::image( $f['file'] ?? array(), 'avatar' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$old = (int) get_user_meta( get_current_user_id(), 'nca_avatar', true );
		update_user_meta( get_current_user_id(), 'nca_avatar', $id );
		if ( $old ) {
			wp_delete_attachment( $old, true );
		}
		Logger::log( 'profile.avatar', 'user', get_current_user_id(), 'Changed profile picture' );
		return $this->out( array( 'avatar' => \NCA\Core\Branding::avatar_url( get_current_user_id() ) ) );
	}

	public function drop_avatar() {
		$old = (int) get_user_meta( get_current_user_id(), 'nca_avatar', true );
		delete_user_meta( get_current_user_id(), 'nca_avatar' );
		if ( $old ) {
			wp_delete_attachment( $old, true );
		}
		Logger::log( 'profile.avatar', 'user', get_current_user_id(), 'Removed profile picture' );
		return $this->out( array( 'avatar' => '' ) );
	}
}
