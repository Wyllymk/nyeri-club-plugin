<?php
namespace NCA\Domain;

use NCA\Audit\Logger;
use NCA\Core\Cache;
use NCA\Core\Clock;
use NCA\Core\Roles;
use NCA\Core\Settings;
use NCA\Database\Schema;
use NCA\Notifications\Dispatcher;

defined( 'ABSPATH' ) || exit;

final class BookingService {
	const CAP = 4;

	/** @var string[] */
	private static array $held = array();

	/* ------------------------------------------------------------------ reads */

	/** Booked flights for one day with their players. Cached, version bumped on every write. */
	public static function raw( string $date ): array {
		return Cache::remember(
			'sheet:' . $date . ':' . Cache::version( 'sheet' ),
			60,
			static function () use ( $date ) {
				global $wpdb;
				$b    = Schema::t( 'bookings' );
				$p    = Schema::t( 'booking_players' );
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
					$wpdb->prepare(
						"SELECT b.id,b.start_time,b.nine,b.linked_booking_id,b.flight_closed,b.created_by,b.notes,p.player_type,p.member_user_id,p.reciprocal_id,p.notify
						 FROM $b b LEFT JOIN $p p ON p.booking_id=b.id
						 WHERE b.booking_date=%s AND b.status='booked' ORDER BY b.start_time,b.id,p.id",
						$date
					),
					ARRAY_A
				);
				$out = array();
				foreach ( $rows as $r ) {
					$id = (int) $r['id'];
					if ( ! isset( $out[ $id ] ) ) {
						$out[ $id ] = array(
							'id'         => $id,
							'time'       => substr( $r['start_time'], 0, 5 ),
							'nine'       => $r['nine'],
							'linked'     => $r['linked_booking_id'] ? (int) $r['linked_booking_id'] : null,
							'closed'     => (bool) $r['flight_closed'],
							'created_by' => (int) $r['created_by'],
							'notes'      => (string) $r['notes'],
							'players'    => array(),
						);
					}
					if ( $r['player_type'] ) {
						$out[ $id ]['players'][] = $r;
					}
				}
				return array_values( $out );
			}
		);
	}

	/** Players currently in a slot, any flight. Direct query, safe inside locks. */
	public static function occupancy( string $date, string $time, int $exclude_booking = 0, array $exclude_children_of = array() ): array {
		global $wpdb;
		$b   = Schema::t( 'bookings' );
		$p   = Schema::t( 'booking_players' );
		$sql = $wpdb->prepare(
			"SELECT p.player_type,p.member_user_id,p.reciprocal_id,b.id AS bid,b.linked_booking_id
			 FROM $b b JOIN $p p ON p.booking_id=b.id
			 WHERE b.booking_date=%s AND b.start_time=%s AND b.status='booked'",
			$date,
			$time . ':00'
		); // phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
		$keys = array();
		foreach ( $rows as $r ) {
			if ( $exclude_booking && (int) $r['bid'] === $exclude_booking ) {
				continue;
			}
			if ( $r['linked_booking_id'] && in_array( (int) $r['linked_booking_id'], $exclude_children_of, true ) ) {
				continue;
			}
			$keys[] = 'member' === $r['player_type'] ? 'member:' . $r['member_user_id'] : 'reciprocal:' . $r['reciprocal_id'];
		}
		return array( 'count' => count( $keys ), 'keys' => $keys );
	}

	public static function free_spots( string $date, string $time ): int {
		$o = self::occupancy( $date, $time );
		return max( 0, self::CAP - $o['count'] );
	}

	/** The tee sheet for one day, shaped for the viewer. */
	public static function sheet( string $date, \WP_User $viewer ): array {
		$staff     = Roles::is_staff( $viewer );
		$view_all  = $staff || $viewer->has_cap( 'nca_view_sheet' );
		$can_book  = $viewer->has_cap( 'nca_book' );
		$res     = ScheduleResolver::for_date( $date );
		$now     = Clock::now();
		$today   = Clock::today();
		$adv     = (int) Settings::get( 'rules.advance_days', 7 );
		$cutoff  = $staff ? 0 : (int) Settings::get( 'rules.same_day_cutoff_min', 10 );
		$grace   = $staff ? (int) Settings::get( 'rules.walkin_grace_min', 60 ) : 0;
		$maxdate = gmdate( 'Y-m-d', strtotime( $today . ' +' . $adv . ' days' ) );
		$in_win  = $staff ? $date >= $today : ( $date >= $today && $date <= $maxdate );
		$join    = (bool) Settings::get( 'rules.allow_join', true );

		$by_time = array();
		foreach ( self::raw( $date ) as $bk ) {
			$by_time[ $bk['time'] ][] = $bk;
		}
		$reserved_rows = ReservedService::for_date( $date );

		$slots = array();
		foreach ( SlotGenerator::day( $date ) as $time ) {
			$flights = $by_time[ $time ] ?? array();
			$taken   = 0;
			$mine    = false;
			$out_fl  = array();
			foreach ( $flights as $f ) {
				$n      = count( $f['players'] );
				$taken += $n;
				$is_mine = false;
				$players = array();
				foreach ( $f['players'] as $p ) {
					$own = 'member' === $p['player_type'] && (int) $p['member_user_id'] === $viewer->ID;
					$is_mine = $is_mine || $own;
					if ( $view_all ) {
						$d         = People::player( $p );
						$d['mine'] = $own;
						$players[] = $d;
					} elseif ( $own ) {
						$d         = People::player( $p );
						$d['mine'] = true;
						$players[] = $d;
					}
				}
				$mine = $mine || $is_mine;
				if ( $view_all || $is_mine ) {
					$out_fl[] = array(
						'id'      => $f['id'],
						'nine'    => $f['nine'],
						'linked'  => $f['linked'],
						'closed'  => $f['closed'],
						'mine'    => $is_mine,
						'count'   => $n,
						'note'    => $view_all ? $f['notes'] : '',
						'players' => $players,
					);
				}
			}

			$free    = max( 0, self::CAP - $taken );
			$block   = SlotGenerator::block_for( $date, $time );
			$rv      = null;
			$m       = Clock::to_min( $time );
			foreach ( $reserved_rows as $r ) {
				if ( Clock::to_min( $r['start_time'] ) <= $m && Clock::to_min( $r['end_time'] ) > $m ) {
					$rv = $r;
					break;
				}
			}
			$rv_ok   = ! $rv || ReservedService::allows( $rv, $viewer );
			$starts  = Clock::at( $date, $time );
			$past    = $staff ? $starts <= $now->modify( '-' . $grace . ' minutes' ) : $starts <= $now->modify( '+' . $cutoff . ' minutes' );
			$started = $staff && ! $past && $starts <= $now;
			$joinbad = ! $staff && $taken > 0 && ( ! $join || self::any_closed( $flights ) );
			$can     = $can_book && $in_win && ! $past && ! $mine && ! $block && $rv_ok && $free > 0 && ! $joinbad;

			if ( $block ) {
				$status = 'blocked';
			} elseif ( $rv && ! $rv_ok ) {
				$status = 'reserved';
			} elseif ( $free < 1 ) {
				$status = 'full';
			} elseif ( $past ) {
				$status = 'past';
			} elseif ( $taken > 0 ) {
				$status = 'partial';
			} else {
				$status = 'open';
			}

			$slots[] = array(
				'time'     => $time,
				'taken'    => $taken,
				'free'     => $free,
				'status'   => $status,
				'can_book' => $can,
				'mine'     => $mine,
				'started'  => $started,
				'block'    => $block ? array( 'reason' => $block['reason'], 'id' => (int) $block['id'] ) : null,
				'reserved' => $rv ? array( 'id' => (int) $rv['id'], 'label' => $rv['label'], 'access' => $rv['access'], 'open_to_you' => $rv_ok ) : null,
				'flights'  => $out_fl,
			);
		}

		return array(
			'date'         => $date,
			'closed'       => $res['closed'],
			'closed_label' => $res['label'],
			'interval'     => $res['interval'],
			'open'         => $res['open'],
			'close'        => $res['close'],
			'capacity'     => self::CAP,
			'in_window'    => $in_win,
			'can_manage'   => $staff,
			'back9'        => Back9Service::enabled(),
			'slots'        => $slots,
		);
	}

	/**
	 * Counts for the dashboard without building the full tee sheet.
	 * Reads the cached raw bookings and returns the same totals as walking the sheet.
	 */
	public static function summary( string $date, \WP_User $viewer ): array {
		$staff    = Roles::is_staff( $viewer );
		$view_all = $staff || $viewer->has_cap( 'nca_view_sheet' );
		$res      = ScheduleResolver::for_date( $date );
		$now      = Clock::now();
		$now_time = $now->format( 'H:i' );
		$cutoff   = $staff ? 0 : (int) Settings::get( 'rules.same_day_cutoff_min', 10 );
		$grace    = $staff ? (int) Settings::get( 'rules.walkin_grace_min', 60 ) : 0;
		$by_time  = array();
		foreach ( self::raw( $date ) as $bk ) {
			$by_time[ $bk['time'] ][] = $bk;
		}
		$blocks  = SlotGenerator::blocks( $date );
		$flights = 0;
		$players = 0;
		$free    = 0;
		$recip   = 0;
		$next    = array();
		foreach ( SlotGenerator::day( $date ) as $time ) {
			$at    = $by_time[ $time ] ?? array();
			$taken = 0;
			foreach ( $at as $f ) {
				$taken += count( $f['players'] );
				if ( 'front' === $f['nine'] || null === $f['linked'] ) {
					$flights++;
				}
				$row = array();
				foreach ( $f['players'] as $p ) {
					if ( 'reciprocal' === $p['player_type'] ) {
						$recip++;
					}
					if ( $time >= $now_time && count( $next ) < 6 ) {
						$own = 'member' === $p['player_type'] && (int) $p['member_user_id'] === $viewer->ID;
						if ( $view_all || $own ) {
							$d     = People::player( $p );
							$row[] = array( 'name' => $d['name'], 'type' => $d['type'] );
						}
					}
				}
				if ( $time >= $now_time && count( $next ) < 6 ) {
					$next[] = array( 'time' => $time, 'nine' => $f['nine'], 'players' => $row );
				}
			}
			$players += $taken;
			$blocked  = false;
			$m        = Clock::to_min( $time );
			foreach ( $blocks as $b ) {
				if ( Clock::to_min( $b['start_time'] ) <= $m && Clock::to_min( $b['end_time'] ) > $m ) {
					$blocked = true;
					break;
				}
			}
			$starts = Clock::at( $date, $time );
			$past   = $staff ? $starts <= $now->modify( '-' . $grace . ' minutes' ) : $starts <= $now->modify( '+' . $cutoff . ' minutes' );
			if ( ! $blocked && ! $past ) {
				$free += max( 0, self::CAP - $taken );
			}
		}
		return array(
			'closed'     => $res['closed'],
			'flights'    => $flights,
			'players'    => $players,
			'open_spots' => $free,
			'reciprocal' => $recip,
			'next'       => $next,
		);
	}

	private static function any_closed( array $flights ): bool {
		foreach ( $flights as $f ) {
			if ( $f['closed'] ) {
				return true;
			}
		}
		return false;
	}

	public static function load( int $id ): ?array {
		global $wpdb;
		$b   = Schema::t( 'bookings' );
		$p   = Schema::t( 'booking_players' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $b WHERE id=%d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return null;
		}
		$row['players']  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $p WHERE booking_id=%d ORDER BY id", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$row['children'] = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $b WHERE linked_booking_id=%d AND status='booked'", $id ) ) ); // phpcs:ignore WordPress.DB
		return $row;
	}

	/**
	 * Bookings for one user: today and later, newest last.
	 * Today's bookings stay in the list after tee off so a walk-in slot booked
	 * within the grace window still shows up. Each row says whether it started.
	 */
	public static function mine( \WP_User $user ): array {
		global $wpdb;
		$b     = Schema::t( 'bookings' );
		$p     = Schema::t( 'booking_players' );
		$now   = Clock::now();
		$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT DISTINCT b.id FROM $b b JOIN $p p ON p.booking_id=b.id
				 WHERE p.member_user_id=%d AND b.status='booked' AND b.booking_date>=%s
				 ORDER BY b.booking_date,b.start_time LIMIT 40",
				$user->ID,
				$now->format( 'Y-m-d' )
			)
		);
		$hours = (int) Settings::get( 'rules.cancel_cutoff_hours', 2 );
		$out   = array();
		foreach ( $ids as $id ) {
			$bk = self::load( (int) $id );
			if ( ! $bk ) {
				continue;
			}
			$when      = Clock::at( $bk['booking_date'], $bk['start_time'] );
			$others    = 0;
			foreach ( $bk['players'] as $pl ) {
				if ( ! ( 'member' === $pl['player_type'] && (int) $pl['member_user_id'] === $user->ID ) ) {
					$others++;
				}
			}
			$out[] = array(
				'id'         => (int) $bk['id'],
				'date'       => $bk['booking_date'],
				'time'       => substr( $bk['start_time'], 0, 5 ),
				'nine'       => $bk['nine'],
				'linked'     => $bk['linked_booking_id'] ? (int) $bk['linked_booking_id'] : null,
				'others'     => $others,
				'started'    => $when <= $now,
				'can_cancel' => Roles::is_staff( $user ) || $when > $now->modify( '+' . $hours . ' hours' ),
				'can_move'   => 0 === $others && null === $bk['linked_booking_id'] && ( Roles::is_staff( $user ) || $when > $now->modify( '+' . $hours . ' hours' ) ),
			);
		}
		return $out;
	}

	/* ----------------------------------------------------------------- helpers */

	private static function key( array $p ): string {
		return $p['type'] . ':' . $p['id'];
	}

	private static function lock( array $names ): bool {
		global $wpdb;
		$names = array_values( array_unique( $names ) );
		sort( $names );
		foreach ( $names as $n ) {
			$ok = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $n ) ); // phpcs:ignore WordPress.DB
			if ( 1 !== (int) $ok ) {
				self::unlock();
				return false;
			}
			self::$held[] = $n;
		}
		return true;
	}

	private static function unlock(): void {
		global $wpdb;
		foreach ( self::$held as $n ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $n ) ); // phpcs:ignore WordPress.DB
		}
		self::$held = array();
	}

	private static function lock_name( string $date, string $time ): string {
		return 'nca:' . DB_NAME . ':' . $date . ' ' . $time;
	}

	/** Checks and cleans the player list. */
	private static function normalize( $raw, \WP_User $actor, string $date ) {
		if ( ! is_array( $raw ) || ! $raw ) {
			return new \WP_Error( 'nca_players', 'Add at least one player.', array( 'status' => 422 ) );
		}
		$staff = Roles::is_staff( $actor );
		$out   = array();
		$seen  = array();
		foreach ( $raw as $p ) {
			$type = isset( $p['type'] ) && 'reciprocal' === $p['type'] ? 'reciprocal' : 'member';
			$id   = isset( $p['id'] ) ? (int) $p['id'] : 0;
			if ( $id < 1 ) {
				return new \WP_Error( 'nca_players', 'One of the players is not valid.', array( 'status' => 422 ) );
			}
			if ( 'reciprocal' === $type ) {
				if ( ! $staff ) {
					return new \WP_Error( 'nca_forbidden', 'Only staff add reciprocal members.', array( 'status' => 403 ) );
				}
				$r = People::reciprocal( $id );
				if ( ! $r || 'active' !== $r['status'] ) {
					return new \WP_Error( 'nca_players', 'That reciprocal member is not active.', array( 'status' => 422 ) );
				}
				if ( ( $r['valid_from'] && $date < $r['valid_from'] ) || ( $r['valid_to'] && $date > $r['valid_to'] ) ) {
					return new \WP_Error( 'nca_players', $r['name'] . ' is not valid on this date.', array( 'status' => 422 ) );
				}
				$item = array( 'type' => 'reciprocal', 'id' => $id, 'notify' => ! empty( $p['notify'] ) ? 1 : 0, 'name' => $r['name'] );
			} else {
				$u = get_userdata( $id );
				if ( ! $u || ! $u->has_cap( 'nca_book' ) || ! People::is_active( $id ) ) {
					return new \WP_Error( 'nca_players', 'One of the members is not active.', array( 'status' => 422 ) );
				}
				$item = array( 'type' => 'member', 'id' => $id, 'notify' => 1, 'name' => trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name );
			}
			$k = self::key( $item );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $item;
		}
		if ( count( $out ) > self::CAP ) {
			return new \WP_Error( 'nca_players', 'A flight holds up to ' . self::CAP . ' players.', array( 'status' => 422 ) );
		}
		if ( ! $staff && ! isset( $seen[ 'member:' . $actor->ID ] ) ) {
			return new \WP_Error( 'nca_players', 'Include yourself in the flight.', array( 'status' => 422 ) );
		}
		return $out;
	}

	private static function check_window( string $date, string $time, bool $staff ) {
		$now    = Clock::now();
		$today  = Clock::today();
		$limit  = $staff
			? $now->modify( '-' . (int) Settings::get( 'rules.walkin_grace_min', 60 ) . ' minutes' )
			: $now->modify( '+' . (int) Settings::get( 'rules.same_day_cutoff_min', 10 ) . ' minutes' );
		if ( Clock::at( $date, $time ) <= $limit ) {
			return new \WP_Error( 'nca_past', 'That time has passed. Pick a later slot.', array( 'status' => 422 ) );
		}
		$adv = (int) Settings::get( 'rules.advance_days', 7 );
		if ( ! $staff && $date > gmdate( 'Y-m-d', strtotime( $today . ' +' . $adv . ' days' ) ) ) {
			return new \WP_Error( 'nca_window', 'Booking opens ' . $adv . ' days ahead.', array( 'status' => 422 ) );
		}
		return true;
	}

	private static function active_count( int $uid ): int {
		global $wpdb;
		$b   = Schema::t( 'bookings' );
		$p   = Schema::t( 'booking_players' );
		$now = Clock::now();
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT b.id) FROM $b b JOIN $p p ON p.booking_id=b.id
				 WHERE p.member_user_id=%d AND b.status='booked' AND b.linked_booking_id IS NULL
				 AND (b.booking_date>%s OR (b.booking_date=%s AND b.start_time>=%s))",
				$uid,
				$now->format( 'Y-m-d' ),
				$now->format( 'Y-m-d' ),
				$now->format( 'H:i:s' )
			)
		);
	}

	/** Name of the first person who already has a slot that day, when the club allows one per day. */
	private static function daily_conflict( array $people, string $date, int $exclude = 0 ): ?string {
		global $wpdb;
		if ( ! Settings::get( 'rules.one_per_day', false ) ) {
			return null;
		}
		$b = Schema::t( 'bookings' );
		$p = Schema::t( 'booking_players' );
		foreach ( $people as $x ) {
			$col = 'member' === $x['type'] ? 'member_user_id' : 'reciprocal_id';
			$n   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT b.id) FROM $b b JOIN $p p ON p.booking_id=b.id WHERE b.booking_date=%s AND b.status='booked' AND b.linked_booking_id IS NULL AND p.$col=%d AND b.id<>%d", $date, $x['id'], $exclude ) ); // phpcs:ignore WordPress.DB
			if ( $n > 0 ) {
				return (string) $x['name'];
			}
		}
		return null;
	}

	private static function daily_error( string $name, string $date, bool $staff ): \WP_Error {
		return new \WP_Error( 'nca_daily_limit', $name . ' already has a slot on ' . Clock::day_label( $date ) . '. The club allows one slot per day.', array( 'status' => 409, 'can_override' => $staff ) );
	}

	/** Staff only. An empty note clears it. */
	public static function set_note( int $id, $note, \WP_User $actor ) {
		global $wpdb;
		if ( ! Roles::is_staff( $actor ) ) {
			return new \WP_Error( 'nca_forbidden', 'Only staff add notes.', array( 'status' => 403 ) );
		}
		$note = trim( sanitize_textarea_field( (string) $note ) );
		if ( mb_strlen( $note ) > 200 ) {
			return new \WP_Error( 'nca_note', 'Keep the note under 200 characters.', array( 'status' => 422, 'fields' => array( 'note' => 'Keep the note under 200 characters.' ) ) );
		}
		$bk = self::load( $id );
		if ( ! $bk || 'booked' !== $bk['status'] ) {
			return new \WP_Error( 'nca_missing', 'That booking no longer exists.', array( 'status' => 404 ) );
		}
		if ( (string) $bk['notes'] === $note ) {
			return array( 'note' => $note );
		}
		$wpdb->update( Schema::t( 'bookings' ), array( 'notes' => '' === $note ? null : $note, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $id ) );
		self::touch_cache();
		Logger::log( 'booking.note', 'booking', $id, ( '' === $note ? 'Cleared' : 'Changed' ) . ' the note on ' . Clock::day_label( $bk['booking_date'] ) . ' at ' . Clock::label( $bk['start_time'] ), array( 'note' => (string) $bk['notes'] ), array( 'note' => $note ) );
		return array( 'note' => $note );
	}

	/** Puts players into one slot. Call inside a transaction with locks held. */
	private static function place( string $date, string $time, string $nine, array $players, \WP_User $actor, bool $closed, ?int $linked, string $note = '' ) {
		global $wpdb;
		$b     = Schema::t( 'bookings' );
		$pl    = Schema::t( 'booking_players' );
		$staff = Roles::is_staff( $actor );

		$occ = self::occupancy( $date, $time );
		if ( count( $players ) > self::CAP - $occ['count'] ) {
			return new \WP_Error( 'nca_full', 'Not enough free spots at ' . Clock::label( $time ) . '.', array( 'status' => 409 ) );
		}
		foreach ( $players as $p ) {
			if ( in_array( self::key( $p ), $occ['keys'], true ) ) {
				return new \WP_Error( 'nca_dup', $p['name'] . ' is already booked at ' . Clock::label( $time ) . '.', array( 'status' => 409 ) );
			}
		}
		$blk = SlotGenerator::block_for( $date, $time );
		if ( $blk ) {
			return new \WP_Error( 'nca_blocked', 'That time is blocked: ' . $blk['reason'] . '.', array( 'status' => 409 ) );
		}
		$rv = ReservedService::match( $date, $time );
		if ( $rv && ! ReservedService::allows( $rv, $actor ) ) {
			return new \WP_Error( 'nca_reserved', '' !== $rv['label'] ? 'That slot is reserved for ' . $rv['label'] . '.' : 'That slot is reserved.', array( 'status' => 403 ) );
		}

		$row = null;
		if ( null === $linked ) {
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB
				$wpdb->prepare( "SELECT id,flight_closed FROM $b WHERE booking_date=%s AND start_time=%s AND nine=%s AND status='booked' AND linked_booking_id IS NULL ORDER BY id LIMIT 1", $date, $time . ':00', $nine ),
				ARRAY_A
			);
		}
		$now = current_time( 'mysql' );
		if ( $row ) {
			if ( ! $staff && ( (int) $row['flight_closed'] || ! Settings::get( 'rules.allow_join', true ) ) ) {
				return new \WP_Error( 'nca_closed', 'That flight is closed to new players.', array( 'status' => 409 ) );
			}
			$bid    = (int) $row['id'];
			$joined = true;
		} else {
			$ok = $wpdb->insert(
				$b,
				array(
					'booking_date'      => $date,
					'start_time'        => $time . ':00',
					'nine'              => $nine,
					'status'            => 'booked',
					'linked_booking_id' => $linked,
					'flight_closed'     => $closed ? 1 : 0,
					'notes'             => '' !== $note ? $note : null,
					'created_by'        => $actor->ID,
					'created_at'        => $now,
					'updated_at'        => $now,
				)
			);
			if ( ! $ok ) {
				return new \WP_Error( 'nca_db', 'Could not save the booking. Try again.', array( 'status' => 500 ) );
			}
			$bid    = (int) $wpdb->insert_id;
			$joined = false;
		}
		foreach ( $players as $p ) {
			$wpdb->insert(
				$pl,
				array(
					'booking_id'     => $bid,
					'player_type'    => $p['type'],
					'member_user_id' => 'member' === $p['type'] ? $p['id'] : null,
					'reciprocal_id'  => 'reciprocal' === $p['type'] ? $p['id'] : null,
					'notify'         => (int) $p['notify'],
				)
			);
		}
		return array( 'id' => $bid, 'joined' => $joined );
	}

	private static function touch_cache(): void {
		Cache::bump( 'sheet' );
	}

	/** Removes a person from every upcoming flight. Empty flights are cancelled. Used when a record is deleted. */
	public static function drop_player( string $type, int $id ): void {
		global $wpdb;
		$b   = Schema::t( 'bookings' );
		$p   = Schema::t( 'booking_players' );
		$col = 'member' === $type ? 'member_user_id' : 'reciprocal_id';
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT b.id FROM $b b JOIN $p p ON p.booking_id=b.id WHERE p.$col=%d AND b.status='booked' AND b.booking_date>=%s", $id, Clock::today() ) ); // phpcs:ignore WordPress.DB
		foreach ( $ids as $bid ) {
			$wpdb->delete( $p, array( 'booking_id' => $bid, $col => $id ) );
			if ( ! (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $p WHERE booking_id=%d", $bid ) ) ) { // phpcs:ignore WordPress.DB
				$wpdb->update( $b, array( 'status' => 'cancelled', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $bid ) );
			}
			\NCA\Notifications\Queue::cancel_pending( (int) $bid, array( array( 'type' => $type, 'id' => $id ) ) );
		}
		self::touch_cache();
	}

	/* ------------------------------------------------------------------ writes */

	public static function create( array $a, \WP_User $actor ) {
		global $wpdb;
		$date  = $a['date'] ?? '';
		$time  = $a['time'] ?? '';
		$staff = Roles::is_staff( $actor );

		if ( ! Clock::valid_date( $date ) || ! Clock::valid_time( $time ) ) {
			return new \WP_Error( 'nca_input', 'Pick a valid date and time.', array( 'status' => 422 ) );
		}
		if ( ! SlotGenerator::has( $date, $time ) ) {
			return new \WP_Error( 'nca_slot', 'That time is not on the tee sheet.', array( 'status' => 422 ) );
		}
		$players = self::normalize( $a['players'] ?? array(), $actor, $date );
		if ( is_wp_error( $players ) ) {
			return $players;
		}
		$w = self::check_window( $date, $time, $staff );
		if ( is_wp_error( $w ) ) {
			return $w;
		}
		$note = $staff ? trim( sanitize_textarea_field( (string) ( $a['note'] ?? '' ) ) ) : '';
		if ( mb_strlen( $note ) > 200 ) {
			return new \WP_Error( 'nca_note', 'Keep the note under 200 characters.', array( 'status' => 422, 'fields' => array( 'note' => 'Keep the note under 200 characters.' ) ) );
		}
		if ( ! ( $staff && ! empty( $a['override_limit'] ) ) && ( $who = self::daily_conflict( $players, $date ) ) ) {
			return self::daily_error( $who, $date, $staff );
		}
		if ( ! $staff && self::active_count( $actor->ID ) >= (int) Settings::get( 'rules.max_active_bookings', 3 ) ) {
			return new \WP_Error( 'nca_limit', 'You have reached the limit of upcoming bookings. Cancel one to book another.', array( 'status' => 409 ) );
		}

		$nine      = ( $a['nine'] ?? 'front' ) === 'back' ? 'back' : 'front';
		$want_back = 'front' === $nine && Back9Service::enabled() && empty( $a['skip_back9'] );
		$back_time = null;
		if ( $want_back ) {
			$asked     = $a['back9_time'] ?? '';
			$back_time = ( $asked && Clock::valid_time( $asked ) && SlotGenerator::has( $date, $asked ) && Clock::to_min( $asked ) > Clock::to_min( $time ) )
				? $asked
				: Back9Service::target( $date, $time );
			if ( null === $back_time ) {
				$want_back = false;
			}
		}

		$names = array( self::lock_name( $date, $time ) );
		if ( $want_back ) {
			$names[] = self::lock_name( $date, $back_time );
		}
		if ( ! self::lock( $names ) ) {
			return new \WP_Error( 'nca_busy', 'The sheet is busy. Try again in a moment.', array( 'status' => 503 ) );
		}

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB
		$front = self::place( $date, $time, $nine, $players, $actor, ! empty( $a['flight_closed'] ), null, $note );
		if ( is_wp_error( $front ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB
			self::unlock();
			return $front;
		}
		$back = null;
		if ( $want_back ) {
			$back = self::place( $date, $back_time, 'back', $players, $actor, false, $front['id'] );
			if ( is_wp_error( $back ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB
				self::unlock();
				return new \WP_Error(
					'nca_back9_conflict',
					'The back 9 slot at ' . Clock::label( $back_time ) . ' is not free. ' . $back->get_error_message(),
					array(
						'status'      => 409,
						'back9_time'  => $back_time,
						'suggestions' => Back9Service::suggestions( $date, $back_time, count( $players ) ),
					)
				);
			}
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB
		self::unlock();
		self::touch_cache();

		Logger::log(
			'booking.created',
			'booking',
			$front['id'],
			'Booked ' . Clock::day_label( $date ) . ' at ' . Clock::label( $time ) . ' (' . count( $players ) . ' players)',
			null,
			array( 'date' => $date, 'time' => $time, 'nine' => $nine, 'players' => array_map( static fn( $p ) => $p['type'] . ':' . $p['id'], $players ), 'back9' => $back ? $back_time : null, 'note' => $note )
		);
		Dispatcher::confirm( $front['id'] );
		if ( $back && empty( $back['joined'] ) ) {
			Dispatcher::schedule_back9_reminder( $back['id'] );
		}

		return array(
			'id'            => $front['id'],
			'back_id'       => $back ? $back['id'] : null,
			'back_time'     => $back ? $back_time : null,
			'back_skipped'  => $want_back ? false : ( 'front' === $nine && Back9Service::enabled() && empty( $a['skip_back9'] ) ),
		);
	}

	/** Staff cancel whole flights. Members remove themselves. */
	public static function cancel( int $id, \WP_User $actor ) {
		global $wpdb;
		$bk = self::load( $id );
		if ( ! $bk || 'booked' !== $bk['status'] ) {
			return new \WP_Error( 'nca_missing', 'That booking no longer exists.', array( 'status' => 404 ) );
		}
		$staff = Roles::is_staff( $actor );
		$mine  = false;
		foreach ( $bk['players'] as $p ) {
			if ( 'member' === $p['player_type'] && (int) $p['member_user_id'] === $actor->ID ) {
				$mine = true;
			}
		}
		if ( ! $staff && ! $mine ) {
			return new \WP_Error( 'nca_forbidden', 'You cannot change this booking.', array( 'status' => 403 ) );
		}
		if ( ! $staff ) {
			$hours = (int) Settings::get( 'rules.cancel_cutoff_hours', 2 );
			if ( Clock::at( $bk['booking_date'], $bk['start_time'] ) <= Clock::now()->modify( '+' . $hours . ' hours' ) ) {
				return new \WP_Error( 'nca_cutoff', 'Cancellations close ' . $hours . ' hours before tee off. Call the club.', array( 'status' => 409 ) );
			}
		}

		$rows = array_merge( array( $id ), 'front' === $bk['nine'] ? $bk['children'] : array() );
		$b    = Schema::t( 'bookings' );
		$pl   = Schema::t( 'booking_players' );
		$refs = $staff ? null : array( array( 'type' => 'member', 'id' => $actor->ID ) );
		$now  = current_time( 'mysql' );

		// Tell people before the rows change.
		Dispatcher::cancelled( $id, $refs );

		foreach ( $rows as $rid ) {
			if ( $staff ) {
				$wpdb->update( $b, array( 'status' => 'cancelled', 'updated_at' => $now ), array( 'id' => $rid ) );
			} else {
				$wpdb->delete( $pl, array( 'booking_id' => $rid, 'player_type' => 'member', 'member_user_id' => $actor->ID ) );
				$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $pl WHERE booking_id=%d", $rid ) ); // phpcs:ignore WordPress.DB
				if ( 0 === $left ) {
					$wpdb->update( $b, array( 'status' => 'cancelled', 'updated_at' => $now ), array( 'id' => $rid ) );
				}
			}
		}
		self::touch_cache();
		Logger::log( 'booking.cancelled', 'booking', $id, 'Cancelled ' . Clock::day_label( $bk['booking_date'] ) . ' at ' . Clock::label( $bk['start_time'] ), array( 'rows' => $rows ), null );
		return array( 'cancelled' => $rows );
	}

	/** Move a flight to another date or time. */
	public static function move( int $id, string $date, string $time, \WP_User $actor, bool $override = false ) {
		global $wpdb;
		$bk = self::load( $id );
		if ( ! $bk || 'booked' !== $bk['status'] ) {
			return new \WP_Error( 'nca_missing', 'That booking no longer exists.', array( 'status' => 404 ) );
		}
		if ( null !== $bk['linked_booking_id'] ) {
			return new \WP_Error( 'nca_linked', 'Move the front 9 booking. The back 9 follows it.', array( 'status' => 422 ) );
		}
		$staff = Roles::is_staff( $actor );
		if ( ! $staff ) {
			$sole = 1 === count( $bk['players'] ) && 'member' === $bk['players'][0]['player_type'] && (int) $bk['players'][0]['member_user_id'] === $actor->ID;
			if ( ! $sole ) {
				return new \WP_Error( 'nca_forbidden', 'Ask the club to move a shared flight.', array( 'status' => 403 ) );
			}
			$hours = (int) Settings::get( 'rules.cancel_cutoff_hours', 2 );
			if ( Clock::at( $bk['booking_date'], $bk['start_time'] ) <= Clock::now()->modify( '+' . $hours . ' hours' ) ) {
				return new \WP_Error( 'nca_cutoff', 'Changes close ' . $hours . ' hours before tee off. Call the club.', array( 'status' => 409 ) );
			}
		}
		if ( ! Clock::valid_date( $date ) || ! Clock::valid_time( $time ) || ! SlotGenerator::has( $date, $time ) ) {
			return new \WP_Error( 'nca_slot', 'That time is not on the tee sheet.', array( 'status' => 422 ) );
		}
		$w = self::check_window( $date, $time, $staff );
		if ( is_wp_error( $w ) ) {
			return $w;
		}

		if ( $date !== $bk['booking_date'] && ! ( $staff && $override ) ) {
			$people = array();
			foreach ( $bk['players'] as $pl ) {
				$d        = People::player( $pl );
				$people[] = array( 'type' => $d['type'], 'id' => $d['id'], 'name' => $d['name'] );
			}
			if ( $who = self::daily_conflict( $people, $date, $id ) ) {
				return self::daily_error( $who, $date, $staff );
			}
		}
		$old_date = $bk['booking_date'];
		$old_time = substr( $bk['start_time'], 0, 5 );
		$count    = count( $bk['players'] );
		$blk      = SlotGenerator::block_for( $date, $time );
		if ( $blk ) {
			return new \WP_Error( 'nca_blocked', 'That time is blocked: ' . $blk['reason'] . '.', array( 'status' => 409 ) );
		}
		$rv = ReservedService::match( $date, $time );
		if ( $rv && ! ReservedService::allows( $rv, $actor ) ) {
			return new \WP_Error( 'nca_reserved', '' !== $rv['label'] ? 'That slot is reserved for ' . $rv['label'] . '.' : 'That slot is reserved.', array( 'status' => 403 ) );
		}

		$back_time = null;
		if ( $bk['children'] ) {
			$back_time = Back9Service::target( $date, $time );
			if ( null === $back_time ) {
				return new \WP_Error( 'nca_back9_conflict', 'The back 9 would start after closing. Pick an earlier time.', array( 'status' => 409 ) );
			}
		}
		$names = array( self::lock_name( $date, $time ) );
		if ( $back_time ) {
			$names[] = self::lock_name( $date, $back_time );
		}
		if ( ! self::lock( $names ) ) {
			return new \WP_Error( 'nca_busy', 'The sheet is busy. Try again in a moment.', array( 'status' => 503 ) );
		}

		$keys = array();
		foreach ( $bk['players'] as $p ) {
			$keys[] = 'member' === $p['player_type'] ? 'member:' . $p['member_user_id'] : 'reciprocal:' . $p['reciprocal_id'];
		}
		$check = static function ( string $d, string $t, array $exclude_ids ) use ( $count, $keys ) {
			global $wpdb;
			$occ = BookingService::occupancy( $d, $t );
			// Remove this flight's own players from the count when it already sits in that slot.
			$own = 0;
			$b   = Schema::t( 'bookings' );
			$p   = Schema::t( 'booking_players' );
			foreach ( $exclude_ids as $eid ) {
				$own += (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
					$wpdb->prepare( "SELECT COUNT(*) FROM $p p JOIN $b b ON b.id=p.booking_id WHERE b.id=%d AND b.booking_date=%s AND b.start_time=%s AND b.status='booked'", $eid, $d, $t . ':00' )
				);
			}
			if ( $count > BookingService::CAP - ( $occ['count'] - $own ) ) {
				return new \WP_Error( 'nca_full', 'Not enough free spots at ' . Clock::label( $t ) . '.', array( 'status' => 409 ) );
			}
			return true;
		};

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB
		$c1 = $check( $date, $time, array( $id ) );
		if ( is_wp_error( $c1 ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB
			self::unlock();
			return $c1;
		}
		if ( $back_time ) {
			$c2 = $check( $date, $back_time, $bk['children'] );
			if ( is_wp_error( $c2 ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB
				self::unlock();
				return new \WP_Error( 'nca_back9_conflict', 'The back 9 slot at ' . Clock::label( $back_time ) . ' is not free.', array( 'status' => 409, 'suggestions' => Back9Service::suggestions( $date, $back_time, $count ) ) );
			}
		}
		$b   = Schema::t( 'bookings' );
		$now = current_time( 'mysql' );
		$wpdb->update( $b, array( 'booking_date' => $date, 'start_time' => $time . ':00', 'updated_at' => $now ), array( 'id' => $id ) );
		foreach ( $bk['children'] as $cid ) {
			$wpdb->update( $b, array( 'booking_date' => $date, 'start_time' => $back_time . ':00', 'updated_at' => $now ), array( 'id' => $cid ) );
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB
		self::unlock();
		self::touch_cache();

		Logger::log( 'booking.moved', 'booking', $id, 'Moved to ' . Clock::day_label( $date ) . ' at ' . Clock::label( $time ), array( 'date' => $old_date, 'time' => $old_time ), array( 'date' => $date, 'time' => $time ) );
		Dispatcher::moved( $id );
		return array( 'id' => $id, 'date' => $date, 'time' => $time, 'back_time' => $back_time );
	}

	/** Staff replace the player list of a flight. */
	public static function replace_players( int $id, array $raw, \WP_User $actor, bool $override = false ) {
		global $wpdb;
		if ( ! Roles::is_staff( $actor ) ) {
			return new \WP_Error( 'nca_forbidden', 'Only staff edit flights.', array( 'status' => 403 ) );
		}
		$bk = self::load( $id );
		if ( ! $bk || 'booked' !== $bk['status'] ) {
			return new \WP_Error( 'nca_missing', 'That booking no longer exists.', array( 'status' => 404 ) );
		}
		$players = self::normalize( $raw, $actor, $bk['booking_date'] );
		if ( is_wp_error( $players ) ) {
			return $players;
		}
		$date  = $bk['booking_date'];
		$time  = substr( $bk['start_time'], 0, 5 );
		if ( ! $override ) {
			$had = array();
			foreach ( $bk['players'] as $pl ) {
				$had[] = 'member' === $pl['player_type'] ? 'member:' . $pl['member_user_id'] : 'reciprocal:' . $pl['reciprocal_id'];
			}
			$new = array_filter( $players, static fn( $p ) => ! in_array( $p['type'] . ':' . $p['id'], $had, true ) );
			if ( $who = self::daily_conflict( array_values( $new ), $date, $id ) ) {
				return self::daily_error( $who, $date, true );
			}
		}
		$rows  = array( array( 'id' => $id, 'time' => $time ) );
		foreach ( $bk['children'] as $cid ) {
			$c = self::load( $cid );
			if ( $c ) {
				$rows[] = array( 'id' => $cid, 'time' => substr( $c['start_time'], 0, 5 ) );
			}
		}
		$names = array();
		foreach ( $rows as $r ) {
			$names[] = self::lock_name( $date, $r['time'] );
		}
		if ( ! self::lock( $names ) ) {
			return new \WP_Error( 'nca_busy', 'The sheet is busy. Try again in a moment.', array( 'status' => 503 ) );
		}
		$pl = Schema::t( 'booking_players' );
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $r ) {
			$occ  = self::occupancy( $date, $r['time'], $r['id'] );
			if ( count( $players ) > self::CAP - $occ['count'] ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB
				self::unlock();
				return new \WP_Error( 'nca_full', 'Not enough free spots at ' . Clock::label( $r['time'] ) . '.', array( 'status' => 409 ) );
			}
			foreach ( $players as $p ) {
				if ( in_array( self::key( $p ), $occ['keys'], true ) ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB
					self::unlock();
					return new \WP_Error( 'nca_dup', $p['name'] . ' is already booked at ' . Clock::label( $r['time'] ) . '.', array( 'status' => 409 ) );
				}
			}
		}
		$before = array();
		foreach ( $bk['players'] as $p ) {
			$before[] = 'member' === $p['player_type'] ? 'member:' . $p['member_user_id'] : 'reciprocal:' . $p['reciprocal_id'];
		}
		foreach ( $rows as $r ) {
			$wpdb->delete( $pl, array( 'booking_id' => $r['id'] ) );
			foreach ( $players as $p ) {
				$wpdb->insert(
					$pl,
					array(
						'booking_id'     => $r['id'],
						'player_type'    => $p['type'],
						'member_user_id' => 'member' === $p['type'] ? $p['id'] : null,
						'reciprocal_id'  => 'reciprocal' === $p['type'] ? $p['id'] : null,
						'notify'         => (int) $p['notify'],
					)
				);
			}
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB
		self::unlock();
		self::touch_cache();

		$after = array_map( static fn( $p ) => $p['type'] . ':' . $p['id'], $players );
		Logger::log( 'booking.players_changed', 'booking', $id, 'Changed players on ' . Clock::day_label( $date ) . ' at ' . Clock::label( $time ), $before, $after );

		$added   = array();
		$removed = array();
		foreach ( $players as $p ) {
			if ( ! in_array( $p['type'] . ':' . $p['id'], $before, true ) ) {
				$added[] = array( 'type' => $p['type'], 'id' => $p['id'] );
			}
		}
		foreach ( $before as $k ) {
			if ( ! in_array( $k, $after, true ) ) {
				list( $t, $i ) = explode( ':', $k );
				$removed[]     = array( 'type' => $t, 'id' => (int) $i );
			}
		}
		if ( $removed ) {
			Dispatcher::cancelled( $id, $removed );
		}
		if ( $added ) {
			Dispatcher::confirm( $id, $added );
		}
		return array( 'id' => $id );
	}
}
