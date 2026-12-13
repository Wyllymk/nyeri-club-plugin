<?php
namespace NCA\Notifications;

use NCA\Core\Clock;
use NCA\Core\Security;
use NCA\Core\Settings;
use NCA\Domain\BookingService;
use NCA\Domain\People;

defined( 'ABSPATH' ) || exit;

/** Decides who hears what, then writes rows to the queue. Opted out channels get a "skipped" row and no message. */
final class Dispatcher {
	/* ------------------------------------------------------------- public API */

	public static function confirm( int $booking_id, ?array $refs = null ): void {
		$bk = BookingService::load( $booking_id );
		if ( ! $bk || 'booked' !== $bk['status'] ) {
			return;
		}
		$ctx = self::ctx( $bk );
		foreach ( self::contacts( $bk, $refs ) as $c ) {
			self::send_event( 'confirmed', $c, $ctx, $booking_id, null );
		}
		if ( null === $bk['linked_booking_id'] ) {
			self::schedule_reminders( $bk, $ctx, $refs );
		}
	}

	public static function moved( int $booking_id ): void {
		$bk = BookingService::load( $booking_id );
		if ( ! $bk ) {
			return;
		}
		Queue::cancel_pending( $booking_id );
		foreach ( $bk['children'] as $cid ) {
			Queue::cancel_pending( $cid );
		}
		$ctx = self::ctx( $bk );
		foreach ( self::contacts( $bk, null ) as $c ) {
			self::send_event( 'moved', $c, $ctx, $booking_id, null );
		}
		self::schedule_reminders( $bk, $ctx, null );
		foreach ( $bk['children'] as $cid ) {
			self::schedule_back9_reminder( $cid );
		}
	}

	/** Call before the rows change so players are still readable. */
	public static function cancelled( int $booking_id, ?array $refs = null ): void {
		$bk = BookingService::load( $booking_id );
		if ( ! $bk ) {
			return;
		}
		Queue::cancel_pending( $booking_id, $refs );
		foreach ( $bk['children'] as $cid ) {
			Queue::cancel_pending( $cid, $refs );
		}
		if ( null !== $bk['linked_booking_id'] ) {
			return; // Back 9 only cancellations stay quiet.
		}
		$ctx = self::ctx( $bk );
		foreach ( self::contacts( $bk, $refs ) as $c ) {
			self::send_event( 'cancelled', $c, $ctx, $booking_id, null );
		}
	}

	public static function schedule_back9_reminder( int $back_id ): void {
		if ( ! Settings::get( 'notifications.back9_reminder_enabled', false ) ) {
			return;
		}
		$bk = BookingService::load( $back_id );
		if ( ! $bk || 'booked' !== $bk['status'] ) {
			return;
		}
		$start = Clock::at( $bk['booking_date'], $bk['start_time'] );
		$at    = $start->modify( '-' . (int) Settings::get( 'notifications.back9_reminder_minutes', 45 ) . ' minutes' );
		if ( $at <= Clock::now() ) {
			return;
		}
		$ctx         = self::ctx( $bk );
		$ctx['time'] = $start->format( 'g:i A' );
		foreach ( self::contacts( $bk, null ) as $c ) {
			self::send_event( 'back9_reminder', $c, $ctx, $back_id, $at );
		}
	}

	/* ---------------------------------------------------------------- helpers */

	private static function schedule_reminders( array $bk, array $ctx, ?array $refs ): void {
		$start = Clock::at( $bk['booking_date'], $bk['start_time'] );
		$now   = Clock::now();
		$n     = Settings::group( 'notifications' );
		$times = array();
		if ( $n['email_reminder_enabled'] ) {
			$times['email'] = $start->modify( '-' . (int) $n['email_reminder_hours'] . ' hours' );
		}
		if ( $n['sms_reminder_enabled'] ) {
			$times['sms'] = $start->modify( '-' . (int) $n['sms_reminder_hours'] . ' hours' );
		}
		foreach ( self::contacts( $bk, $refs ) as $c ) {
			foreach ( $times as $channel => $at ) {
				$at = self::quiet( $at );
				if ( $at <= $now || $at >= $start ) {
					continue;
				}
				self::send_event( 'reminder', $c, $ctx, (int) $bk['id'], $at, $channel );
			}
		}
		foreach ( $bk['children'] as $cid ) {
			self::schedule_back9_reminder( $cid );
		}
	}

	/** Moves a time out of quiet hours to the start of quiet hours. */
	private static function quiet( \DateTimeImmutable $t ): \DateTimeImmutable {
		$qs = Clock::to_min( (string) Settings::get( 'notifications.quiet_start', '21:00' ) );
		$qe = Clock::to_min( (string) Settings::get( 'notifications.quiet_end', '05:00' ) );
		$tm = (int) $t->format( 'G' ) * 60 + (int) $t->format( 'i' );
		$in = $qs > $qe ? ( $tm >= $qs || $tm < $qe ) : ( $tm >= $qs && $tm < $qe );
		if ( ! $in ) {
			return $t;
		}
		$day = $tm >= $qs ? $t : $t->modify( '-1 day' );
		return Clock::at( $day->format( 'Y-m-d' ), Clock::from_min( $qs ) );
	}

	/** One message on one or both channels for one person. */
	private static function send_event( string $event, array $c, array $ctx, int $booking_id, ?\DateTimeImmutable $at, ?string $only = null ): void {
		$n        = Settings::group( 'notifications' );
		$channels = null !== $only ? array( $only ) : array( 'email', 'sms' );
		if ( 'back9_reminder' === $event ) {
			$channels = array( 'sms' );
		}
		$sched = $at ? Clock::utc( $at ) : gmdate( 'Y-m-d H:i:s' );

		foreach ( $channels as $ch ) {
			$base = array(
				'booking_id'    => $booking_id,
				'user_id'       => $c['user_id'],
				'reciprocal_id' => $c['reciprocal_id'],
				'channel'       => $ch,
				'event'         => $event,
				'scheduled_at'  => $sched,
			);
			$to = 'sms' === $ch ? $c['phone'] : $c['email'];

			$skip = '';
			if ( ! $n[ $ch . '_enabled' ] ) {
				$skip = 'channel_off';
			} elseif ( 'sms' === $ch && ! Channels\SmsChannel::gateway()->configured() ) {
				$skip = 'no_provider';
			} elseif ( 'sms' === $ch ? $c['optout_sms'] : $c['optout_email'] ) {
				$skip = 'opted_out';
			} elseif ( '' === $to ) {
				$skip = 'no_contact';
			}

			if ( 'sms' === $ch ) {
				$msg = self::sms_text( $event, $ctx );
				Queue::add( array_merge( $base, array( 'recipient' => $to ?: '-', 'message' => $msg, 'status' => $skip ? 'skipped' : 'queued', 'error' => $skip ?: null ) ) );
			} else {
				$vars              = $ctx;
				$vars['name']      = $c['name'];
				$vars['intro']     = (string) ( $n[ 'email_intro_' . $event ] ?? '' );
				$payload           = wp_json_encode( array( 'event' => $event, 'vars' => $vars ) );
				$subject           = self::email_subject( $event, $ctx );
				Queue::add( array_merge( $base, array( 'recipient' => $to ?: '-', 'subject' => $subject, 'message' => $subject, 'payload' => $payload, 'status' => $skip ? 'skipped' : 'queued', 'error' => $skip ?: null ) ) );
			}
		}
	}

	private static function email_subject( string $event, array $ctx ): string {
		switch ( $event ) {
			case 'moved':
				return 'Tee time moved: ' . $ctx['date'] . ', ' . $ctx['time'];
			case 'cancelled':
				return 'Tee time cancelled: ' . $ctx['date'] . ', ' . $ctx['time'];
			case 'reminder':
				return 'Reminder: tee time ' . $ctx['when'] . ' at ' . $ctx['time'];
			default:
				return 'Tee time confirmed: ' . $ctx['date'] . ', ' . $ctx['time'];
		}
	}

	public static function sms_text( string $event, array $ctx ): string {
		$key = array(
			'confirmed'      => 'sms_confirmed',
			'moved'          => 'sms_moved',
			'cancelled'      => 'sms_cancelled',
			'reminder'       => 'sms_reminder',
			'back9_reminder' => 'sms_back9',
		);
		$tpl = (string) Settings::get( 'notifications.' . ( $key[ $event ] ?? 'sms_confirmed' ), '' );
		$map = array(
			'{club}'      => 'Nyeri Club',
			'{date}'      => $ctx['date'],
			'{time}'      => $ctx['time'],
			'{when}'      => $ctx['when'],
			'{players}'   => $ctx['players_sms'],
			'{back9}'     => $ctx['back9_sentence'],
			'{cancel_by}' => $ctx['cancel_by'],
		);
		$out = strtr( $tpl, $map );
		return self::gsm( trim( preg_replace( '/\s+/', ' ', $out ) ) );
	}

	/** Keeps SMS in the plain GSM range so one message stays 160 characters. */
	public static function gsm( string $s ): string {
		$s = strtr( $s, array( "\u{2019}" => "'", "\u{2018}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{00A0}" => ' ' ) );
		return $s;
	}

	/** Booking facts shared by every message. */
	private static function ctx( array $bk ): array {
		$start = Clock::at( $bk['booking_date'], $bk['start_time'] );
		$names = array();
		$list  = array();
		foreach ( $bk['players'] as $p ) {
			$d       = People::player( $p );
			$names[] = $d['name'];
			$list[]  = array( 'name' => $d['name'], 'reciprocal' => 'reciprocal' === $d['type'], 'detail' => $d['detail'] );
		}
		$short = array_map( array( People::class, 'short' ), $names );
		$sms_p = count( $short ) > 3 ? count( $short ) . ' players' : implode( ', ', $short );

		$back_time = '';
		foreach ( $bk['children'] as $cid ) {
			$c = BookingService::load( $cid );
			if ( $c ) {
				$back_time = Clock::at( $c['booking_date'], $c['start_time'] )->format( 'g:i A' );
				break;
			}
		}
		$today = Clock::today();
		$when  = $bk['booking_date'] === $today ? 'today' : ( $bk['booking_date'] === gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) ? 'tomorrow' : $start->format( 'D j M' ) );
		$hours = (int) Settings::get( 'rules.cancel_cutoff_hours', 2 );
		$by    = $start->modify( '-' . $hours . ' hours' );
		$by_s  = $by->format( 'Y-m-d' ) === $bk['booking_date'] ? $by->format( 'g:i A' ) : $by->format( 'D j M, g:i A' );

		return array(
			'date'           => $start->format( 'D j M' ),
			'date_long'      => $start->format( 'l j F Y' ),
			'time'           => $start->format( 'g:i A' ),
			'when'           => $when,
			'players'        => $list,
			'players_text'   => implode( ', ', $names ),
			'players_sms'    => $sms_p,
			'nine'           => 'back' === $bk['nine'] ? 'Back 9' : 'Front 9',
			'back9_time'     => $back_time,
			'back9_sentence' => $back_time ? 'Back 9 at ' . $back_time . '. ' : '',
			'cancel_by'      => $by_s,
			'url'            => home_url( '/book' ),
		);
	}

	/** People who should hear about this flight. */
	private static function contacts( array $bk, ?array $refs ): array {
		$out = array();
		foreach ( $bk['players'] as $p ) {
			$type = $p['player_type'];
			$id   = (int) ( 'member' === $type ? $p['member_user_id'] : $p['reciprocal_id'] );
			if ( null !== $refs ) {
				$hit = false;
				foreach ( $refs as $r ) {
					if ( $r['type'] === $type && (int) $r['id'] === $id ) {
						$hit = true;
					}
				}
				if ( ! $hit ) {
					continue;
				}
			}
			if ( 'reciprocal' === $type ) {
				if ( empty( $p['notify'] ) ) {
					continue;
				}
				$r = People::reciprocal( $id );
				if ( ! $r ) {
					continue;
				}
				$out[] = array(
					'user_id'       => null,
					'reciprocal_id' => $id,
					'name'          => $r['name'],
					'email'         => (string) $r['email'],
					'phone'         => Security::phone( (string) $r['phone'] ),
					'optout_sms'    => false,
					'optout_email'  => false,
				);
			} else {
				$m = People::member( $id );
				if ( ! $m ) {
					continue;
				}
				$out[] = array(
					'user_id'       => $id,
					'reciprocal_id' => null,
					'name'          => $m['name'],
					'email'         => $m['email'],
					'phone'         => Security::phone( $m['phone'] ),
					'optout_sms'    => $m['optout_sms'],
					'optout_email'  => $m['optout_email'],
				);
			}
		}
		return $out;
	}
}
