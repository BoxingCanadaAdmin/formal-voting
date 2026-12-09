<?php
/**
 * How long meetings ran, in minutes.
 *
 * Worked out from the meeting log: from "Start meeting" to the adjournment (the motion to adjourn carrying, the
 * Adjourn / End meeting button, or the end time entered with "End this meeting"). A meeting reopened and closed
 * again counts each session. Sessions under a minute (clicked by mistake) are ignored; a session over 12 hours
 * means the meeting was left open, so its length is unknown unless an end time was entered with "End this meeting".
 * Test-mode rehearsals are not counted.
 */
defined( 'ABSPATH' ) || exit;

class FV_Durations {

	const MAX_SESSION = 12 * HOUR_IN_SECONDS;

	private static $cache = array();
	private static $times = array();

	/**
	 * When the meeting actually started and finished (UTC 'Y-m-d H:i:s'), from the same log: the first
	 * "Start meeting" and the last adjournment. Either may be null (not started / still running / left open
	 * with no end time entered).
	 * @return array{start:?string, end:?string}
	 */
	public static function times( $m ) {
		if ( ! $m ) {
			return array( 'start' => null, 'end' => null );
		}
		self::minutes( $m );
		return self::$times[ (int) $m->id ] ?? array( 'start' => null, 'end' => null );
	}

	/** Minutes the meeting ran, or null when unknown (not started, still running, or left open). */
	public static function minutes( $m ) {
		if ( ! $m ) {
			return null;
		}
		$id = (int) $m->id;
		if ( array_key_exists( $id, self::$cache ) ) {
			return self::$cache[ $id ];
		}
		return self::$cache[ $id ] = self::compute( $m );
	}

	private static function compute( $m ) {
		global $wpdb;
		if ( FV_Async::is_async( $m ) ) {
			// Open over several days: its times are its opening and closing; it has no meeting "length".
			self::$times[ (int) $m->id ] = array(
				'start' => 'scheduled' !== $m->status ? $m->starts_at : null,
				'end'   => 'adjourned' === $m->status ? $m->async_closes_at : null,
			);
			return null;
		}
		$first = null;
		$any   = null;
		$last  = null;
		$ok    = true;
		$keep  = function () use ( $m, &$first, &$last, &$ok ) {
			self::$times[ (int) $m->id ] = array(
				'start' => $first ? gmdate( 'Y-m-d H:i:s', $first ) : null,
				'end'   => $last && $ok ? gmdate( 'Y-m-d H:i:s', $last ) : null,
			);
		};
		$events = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT action, detail, created_at FROM ' . FV_DB::t( 'audit' ) . " WHERE meeting_id = %d AND action IN ('meeting_in_progress','meeting_adjourned','meeting_ended_without_motion','test_mode_on','test_mode_off_reset','test_mode_off_kept') ORDER BY created_at, id",
			$m->id
		) );
		$secs  = 0;
		$known = false;
		$start = null;
		$test  = false;
		$saved = null;
		foreach ( $events as $e ) {
			$t = strtotime( $e->created_at . ' UTC' );
			switch ( $e->action ) {
				case 'test_mode_on':
					// Rehearsal: what happens until test mode is turned off is not counted.
					$test  = true;
					$saved = $start;
					break;
				case 'test_mode_off_reset':
				case 'test_mode_off_kept':
					$test  = false;
					$start = $saved;
					break;
				case 'meeting_in_progress':
					if ( ! $test && null === $start ) {
						$start = $t;
						$any   = null === $any ? $t : $any;
					}
					break;
				case 'meeting_adjourned':
				case 'meeting_ended_without_motion':
					if ( $test ) {
						break;
					}
					$end = $t;
					if ( 'meeting_ended_without_motion' === $e->action && preg_match( '/ended (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', (string) $e->detail, $mm ) ) {
						$end = strtotime( $mm[1] . ' UTC' );
					}
					if ( null === $start && $m->starts_at ) {
						// Adjourned without a recorded start: use the scheduled start if it is plausible.
						$s = strtotime( $m->starts_at . ' UTC' );
						$start = ( $s < $end && $end - $s <= self::MAX_SESSION ) ? $s : null;
					}
					if ( null !== $start ) {
						$any   = null === $any ? $start : $any;
						$len   = $end - $start;
						if ( $len > self::MAX_SESSION ) {
							$ok = false; // Left open: the real end (and length) can't be told.
						}
						if ( $len >= 60 ) {
							// Times come from real sessions, not a start/stop clicked by mistake.
							$first = null === $first ? $start : $first;
							$last  = $end;
						}
						if ( $len >= 60 && $len <= self::MAX_SESSION ) {
							$secs += $len;
							$known = true;
						}
					}
					$start = null;
					break;
			}
		}
		if ( null === $first ) {
			$first = $any;
		}
		if ( 'adjourned' !== $m->status ) {
			$last  = null; // Still running: started, not finished.
			$first = null !== $start ? ( null !== $first ? $first : $start ) : $first;
		}
		$keep();
		return $known && $ok && 'adjourned' === $m->status ? (int) round( $secs / 60 ) : null;
	}

	/** "42 min", "1 h 35 min". */
	public static function short( $min, $lang = 'en' ) {
		$min = (int) $min;
		if ( $min < 60 ) {
			return $min . ' min';
		}
		$r = $min % 60;
		return intdiv( $min, 60 ) . ' h' . ( $r ? ' ' . ( 'fr' === $lang ? sprintf( '%02d', $r ) : $r . ' min' ) : '' );
	}

	/** "45 min", "95 min (1 h 35 min)". */
	public static function fmt( $min, $lang = 'en' ) {
		if ( null === $min ) {
			return '—';
		}
		$min = (int) $min;
		$s   = number_format_i18n( $min ) . ' min';
		if ( $min >= 60 ) {
			$h  = intdiv( $min, 60 );
			$r  = $min % 60;
			$s .= ' (' . $h . ' h' . ( $r ? ' ' . ( 'fr' === $lang ? sprintf( '%02d', $r ) : $r . ' min' ) : '' ) . ')';
		}
		return $s;
	}

	/**
	 * Totals over a set of meetings.
	 * @return array{total:int|null, avg:int|null, timed:int, longest:object|null, shortest:object|null, long_min:int|null, short_min:int|null}
	 */
	public static function summary( $meetings ) {
		$out = array( 'total' => null, 'avg' => null, 'timed' => 0, 'longest' => null, 'shortest' => null, 'long_min' => null, 'short_min' => null );
		foreach ( $meetings as $m ) {
			$n = self::minutes( $m );
			if ( null === $n ) {
				continue;
			}
			$out['total'] = (int) $out['total'] + $n;
			$out['timed']++;
			if ( null === $out['long_min'] || $n > $out['long_min'] ) {
				$out['long_min'] = $n;
				$out['longest']  = $m;
			}
			if ( null === $out['short_min'] || $n < $out['short_min'] ) {
				$out['short_min'] = $n;
				$out['shortest']  = $m;
			}
		}
		if ( $out['timed'] ) {
			$out['avg'] = (int) round( $out['total'] / $out['timed'] );
		}
		return $out;
	}
}
