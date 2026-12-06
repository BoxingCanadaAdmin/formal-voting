<?php
/**
 * Leaderboards: who attends the most meetings, moves the most motions, seconds the most motions and votes most often
 * — for a whole committee (all its meetings held) and for a single meeting. People are matched across meetings by
 * email. Motions count when the mover / seconder was recorded as a person on the meeting's list (members' buttons
 * or the chair's drop-down). Votes count ballots taken part in (never how someone voted). Guests and the test voter
 * are left out.
 */
defined( 'ABSPATH' ) || exit;

class FV_Leaderboard {

	const SHOW     = 5; // Places shown per board (more when tied)…
	const MAX_ROWS = 8; // …but never more than this many names.

	/** @return array{meetings:int, attend:array, moved:array, seconded:array, votes:array} rows: key, n */
	public static function data( $committee_id, $meeting_id = 0 ) {
		global $wpdb;
		$v  = FV_DB::t( 'voters' );
		$m  = FV_DB::t( 'meetings' );
		$b  = FV_DB::t( 'ballots' );
		$p  = FV_DB::t( 'participation' );
		$where_m = $meeting_id ? $wpdb->prepare( 'm.id = %d', $meeting_id ) : $wpdb->prepare( "m.committee_id = %d AND m.status <> 'scheduled'", $committee_id );
		$people  = $wpdb->prepare( "v.kind = 'member' AND v.email <> %s", FV_Preview::TEST_EMAIL );
		$q = function ( $sql ) use ( $wpdb ) {
			return (array) $wpdb->get_results( $sql ); // phpcs:ignore -- built from prepared parts.
		};
		return array(
			'meetings' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$m} m WHERE {$where_m}" ), // phpcs:ignore
			'attend'   => $meeting_id ? array() : $q( "SELECT LOWER(v.email) k, COUNT(DISTINCT v.meeting_id) n FROM {$v} v JOIN {$m} m ON m.id = v.meeting_id WHERE {$where_m} AND {$people} AND v.present = 1 GROUP BY k ORDER BY n DESC" ),
			'moved'    => $q( "SELECT LOWER(v.email) k, COUNT(*) n FROM {$b} b JOIN {$v} v ON v.id = b.mover_voter_id JOIN {$m} m ON m.id = b.meeting_id WHERE {$where_m} AND {$people} GROUP BY k ORDER BY n DESC" ),
			'seconded' => $q( "SELECT LOWER(v.email) k, COUNT(*) n FROM {$b} b JOIN {$v} v ON v.id = b.seconder_voter_id JOIN {$m} m ON m.id = b.meeting_id WHERE {$where_m} AND {$people} GROUP BY k ORDER BY n DESC" ),
			'votes'    => $q( "SELECT LOWER(v.email) k, COUNT(DISTINCT pa.ballot_id) n FROM {$p} pa JOIN {$v} v ON v.id = pa.voter_id JOIN {$b} b ON b.id = pa.ballot_id JOIN {$m} m ON m.id = b.meeting_id WHERE {$where_m} AND {$people} GROUP BY k ORDER BY n DESC" ),
			'present'  => $meeting_id ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$v} v JOIN {$m} m ON m.id = v.meeting_id WHERE {$where_m} AND {$people} AND v.present = 1" ) : 0, // phpcs:ignore
		);
	}

	/** email => "Name (ON)" from the committee's members, falling back to the name on the meeting lists. */
	private static function names( $committee_id ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT LOWER(v.email) k, v.name, v.province FROM ' . FV_DB::t( 'voters' ) . ' v JOIN ' . FV_DB::t( 'meetings' ) . ' m ON m.id = v.meeting_id WHERE m.committee_id = %d ORDER BY v.id', $committee_id ) ) as $r ) {
			$out[ $r->k ] = array( $r->name, $r->province );
		}
		foreach ( FV_Committees::members( $committee_id ) as $mem ) {
			$out[ strtolower( $mem->email ) ] = array( $mem->name, $mem->province );
		}
		return $out;
	}

	/** Top places with ties: [ rank, key, n ]. */
	private static function ranked( $rows ) {
		$out  = array();
		$rank = 0;
		$last = null;
		foreach ( $rows as $i => $r ) {
			$n = (int) $r->n;
			if ( $n !== $last ) {
				$rank = $i + 1;
				$last = $n;
			}
			if ( $rank > self::SHOW ) {
				break;
			}
			$out[] = array( $rank, $r->k, $n );
		}
		return $out;
	}

	private static function board( $title, $rows, $names, $unit, $lang ) {
		$h = '<div class="fv-lb-board"><h4>' . esc_html( $title ) . '</h4>';
		$r = self::ranked( $rows );
		if ( ! $r ) {
			return $h . '<p class="fv-meta">' . esc_html( FV_I18n::t( 'lb_none' ) ) . '</p></div>';
		}
		$more = 0;
		if ( count( $r ) > self::MAX_ROWS ) {
			$more = count( $r ) - self::MAX_ROWS;
			$r    = array_slice( $r, 0, self::MAX_ROWS );
		}
		$h .= '<ol class="fv-lb-list">';
		foreach ( $r as $row ) {
			list( $rank, $k, $n ) = $row;
			$nm    = $names[ $k ] ?? array( '', '' );
			$name  = $nm[0] ? $nm[0] : $k;
			$medal = array( 1 => '🥇', 2 => '🥈', 3 => '🥉' );
			$h    .= '<li class="fv-lb-rank-' . (int) $rank . '"><span class="fv-lb-pos">' . ( isset( $medal[ $rank ] ) ? $medal[ $rank ] : (int) $rank . '.' ) . '</span><span class="fv-lb-name">' . esc_html( $name ) . ( $nm[1] ? ' <span class="fv-meta">(' . esc_html( $nm[1] ) . ')</span>' : '' ) . '</span><span class="fv-lb-n">' . esc_html( call_user_func( $unit, $n ) ) . '</span></li>';
		}
		return $h . '</ol>' . ( $more ? '<p class="fv-meta fv-lb-more">' . esc_html( FV_I18n::t( 1 === $more ? 'lb_more_1' : 'lb_more', $more ) ) . '</p>' : '' ) . '</div>';
	}

	/** "Meeting time" panel: total / average / longest / shortest, or this meeting against the committee average. */
	private static function time_board( $c, $m, $lang ) {
		global $wpdb;
		$held = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'meetings' ) . " WHERE committee_id = %d AND status <> 'scheduled' ORDER BY starts_at", $c->id ) );
		$s    = FV_Durations::summary( $held );
		$row  = function ( $label, $val, $sub = '' ) {
			return '<li><span class="fv-lb-name">' . esc_html( $label ) . ( '' !== $sub ? ' <span class="fv-meta">' . esc_html( $sub ) . '</span>' : '' ) . '</span><span class="fv-lb-n">' . esc_html( $val ) . '</span></li>';
		};
		$date = function ( $x ) use ( $lang ) {
			return $x && $x->starts_at ? '(' . FV_Projects::fmt_date( get_date_from_gmt( $x->starts_at, "Y-m-d" ), $lang ) . ')' : '';
		};
		$h = '<div class="fv-lb-board fv-lb-time"><h4>&#9201; ' . esc_html( FV_I18n::t( 'lb_time' ) ) . '</h4>';
		if ( $m ) {
			$len = FV_Durations::minutes( $m );
			if ( null === $len && ! $s['timed'] ) {
				return $h . '<p class="fv-meta">' . esc_html( FV_I18n::t( 'lb_none' ) ) . '</p></div>';
			}
			$h .= '<ul class="fv-lb-list">' . $row( FV_I18n::t( 'lb_t_this' ), FV_Durations::fmt( $len, $lang ) );
			if ( $s['timed'] > 1 ) {
				$h .= $row( FV_I18n::t( 'lb_t_cmp' ), FV_Durations::fmt( $s['avg'], $lang ) );
			}
			return $h . '</ul></div>';
		}
		if ( ! $s['timed'] ) {
			return $h . '<p class="fv-meta">' . esc_html( FV_I18n::t( 'lb_none' ) ) . '</p></div>';
		}
		$h .= '<ul class="fv-lb-list">' . $row( FV_I18n::t( 'lb_t_total' ), FV_Durations::fmt( $s['total'], $lang ) ) . $row( FV_I18n::t( 'lb_t_avg' ), FV_Durations::fmt( $s['avg'], $lang ) );
		if ( $s['timed'] > 1 ) {
			$h .= $row( FV_I18n::t( 'lb_t_long' ), FV_Durations::fmt( $s['long_min'], $lang ), $date( $s['longest'] ) ) . $row( FV_I18n::t( 'lb_t_short' ), FV_Durations::fmt( $s['short_min'], $lang ), $date( $s['shortest'] ) );
		}
		$h .= '</ul>';
		if ( $s['timed'] < count( $held ) ) {
			$h .= '<p class="fv-meta fv-lb-more">' . esc_html( FV_I18n::t( 'lb_t_timed', $s['timed'], count( $held ) ) ) . '</p>';
		}
		return $h . '</div>';
	}

	/** The leaderboard card for a committee (all meetings held) or, with $m, for one meeting. */
	public static function render( $c, $m = null ) {
		$d = self::data( (int) $c->id, $m ? (int) $m->id : 0 );
		if ( ! $d['meetings'] ) {
			return '';
		}
		$len = $m ? FV_Durations::minutes( $m ) : null;
		if ( $m && ! $d['moved'] && ! $d['seconded'] && ! $d['votes'] && null === $len ) {
			return '';
		}
		$lang  = FV_I18n::lang();
		$names = self::names( (int) $c->id );
		$total = $d['meetings'];
		$h     = '<details class="fv-card fv-leaderboard"' . ( $m ? '' : ' open' ) . '><summary><h3>&#127942; ' . esc_html( FV_I18n::t( $m ? 'lb_meeting' : 'lb_committee' ) ) . '</h3>'
			. ( $m ? ( $d['present'] ? ' <span class="fv-meta">· ' . esc_html( FV_I18n::t( 'lb_present', $d['present'] ) ) . '</span>' : '' ) . ( null !== $len ? ' <span class="fv-meta">· ' . esc_html( FV_I18n::t( 'lb_length', FV_Durations::fmt( $len, $lang ) ) ) . '</span>' : '' ) : ' <span class="fv-meta">· ' . esc_html( FV_I18n::t( 1 === $total ? 'lb_meetings_1' : 'lb_meetings', $total ) ) . '</span>' ) . '</summary><div class="fv-lb-grid">';
		$h    .= self::time_board( $c, $m, $lang );
		if ( ! $m ) {
			$h .= self::board( FV_I18n::t( 'lb_attend' ), $d['attend'], $names, function ( $n ) use ( $total ) { return FV_I18n::t( 'lb_of', $n, $total ); }, $lang );
		}
		$h .= self::board( FV_I18n::t( 'lb_moved' ), $d['moved'], $names, function ( $n ) { return (string) $n; }, $lang );
		$h .= self::board( FV_I18n::t( 'lb_seconded' ), $d['seconded'], $names, function ( $n ) { return (string) $n; }, $lang );
		$h .= self::board( FV_I18n::t( 'lb_votes' ), $d['votes'], $names, function ( $n ) { return (string) $n; }, $lang );
		return $h . '</div><p class="fv-meta fv-lb-note">' . esc_html( FV_I18n::t( 'lb_note' ) . ' ' . FV_I18n::t( 'lb_t_note' ) ) . '</p></details>';
	}
}
