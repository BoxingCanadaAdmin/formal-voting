<?php
/**
 * All committees at a glance (WordPress dashboard, site administrators):
 * - Dashboard: a card per committee — last and next meeting, every project with its status, timeline and latest
 *   update — with totals and flags (no recent meeting, project past its finish date, project with no recent update).
 * - Compare: each committee's meetings held, decisions, votes cast, motions moved, average attendance, last and next
 *   meeting — sortable, with the highest and lowest of each column marked, and "met the most / fewest" lines.
 * - Recent work: for each committee, what happened at its latest meeting(s) — attendance, every agenda item and its
 *   outcome — plus the next meeting. Printable.
 */
defined( 'ABSPATH' ) || exit;

class FV_Overview {

	/** Period filter → UTC start date, or '' for all time. */
	private static function since( $p ) {
		switch ( $p ) {
			case '12m':
				return gmdate( 'Y-m-d H:i:s', strtotime( '-12 months' ) );
			case 'year':
				return get_gmt_from_date( wp_date( 'Y' ) . '-01-01 00:00:00' );
			case '90d':
				return gmdate( 'Y-m-d H:i:s', strtotime( '-90 days' ) );
		}
		return '';
	}

	/** Figures for one committee. */
	public static function stats( $c, $since ) {
		global $wpdb;
		$mt   = FV_DB::t( 'meetings' );
		$held = "m.committee_id = %d AND m.status <> 'scheduled'" . ( $since ? ' AND m.starts_at >= %s' : '' );
		$args = $since ? array( $c->id, $since ) : array( $c->id );
		$q    = function ( $sql ) use ( $wpdb, $args ) {
			return $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore
		};
		$v = FV_DB::t( 'voters' );
		$b = FV_DB::t( 'ballots' );
		$p = FV_DB::t( 'participation' );
		$test = FV_Preview::TEST_EMAIL;
		$att  = $wpdb->get_results( $wpdb->prepare( "SELECT m.id, SUM(v.present) pr, COUNT(v.id) tot FROM {$mt} m JOIN {$v} v ON v.meeting_id = m.id AND v.kind = 'member' AND v.email <> '{$test}' WHERE {$held} GROUP BY m.id", ...$args ) ); // phpcs:ignore
		$pct  = array();
		foreach ( (array) $att as $r ) {
			if ( (int) $r->tot ) {
				$pct[] = 100 * (int) $r->pr / (int) $r->tot;
			}
		}
		$final = "'" . implode( "','", array_map( 'esc_sql', FV_Items::final_states() ) ) . "'";
		$time  = FV_Durations::summary( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$mt} m WHERE {$held}", ...$args ) ) ); // phpcs:ignore
		return array(
			'members'   => count( FV_Committees::members( $c->id ) ),
			'held'      => (int) $q( "SELECT COUNT(*) FROM {$mt} m WHERE {$held}" ),
			'decisions' => (int) $q( "SELECT COUNT(*) FROM {$b} b JOIN {$mt} m ON m.id = b.meeting_id WHERE {$held} AND ( b.status = 'finalized' OR b.motion_state IN ({$final}) OR b.motion_state IN ('acclaimed','unfilled') )" ),
			'votes'     => (int) $q( "SELECT COUNT(*) FROM {$p} pa JOIN {$b} b ON b.id = pa.ballot_id JOIN {$mt} m ON m.id = b.meeting_id WHERE {$held}" ),
			'moved'     => (int) $q( "SELECT COUNT(*) FROM {$b} b JOIN {$mt} m ON m.id = b.meeting_id WHERE {$held} AND ( b.mover_voter_id > 0 OR b.mover_name <> '' )" ),
			'attend'    => $pct ? round( array_sum( $pct ) / count( $pct ) ) : null,
			'minutes'   => $time['total'],
			'avg_min'   => $time['avg'],
			'longest'   => $time['long_min'],
			'shortest'  => $time['short_min'],
			'timed'     => $time['timed'],
			'last'      => $q( "SELECT MAX(m.starts_at) FROM {$mt} m WHERE {$held}" ),
			'next'      => $wpdb->get_var( $wpdb->prepare( "SELECT MIN(starts_at) FROM {$mt} WHERE committee_id = %d AND status = 'scheduled' AND starts_at >= %s", $c->id, gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ) ) ), // phpcs:ignore
		);
	}

	public static function view() {
		if ( ! FV_Perm::is_admin() && ! FV_Perm::is_prov_admin() ) {
			wp_die( esc_html__( 'Only site administrators and provincial administrators can see the committees overview.', 'formal-voting' ), 403 );
		}
		$tab    = isset( $_GET['tab'] ) && in_array( $_GET['tab'], array( 'compare', 'recent' ), true ) ? sanitize_key( $_GET['tab'] ) : 'dashboard'; // phpcs:ignore
		$period = isset( $_GET['period'] ) ? sanitize_key( $_GET['period'] ) : 'all'; // phpcs:ignore
		$last_n = max( 1, min( 3, absint( $_GET['last'] ?? 1 ) ) ); // phpcs:ignore
		FV_Admin::back_link( esc_url( FV_Admin::url( array() ) ), esc_html__( 'Committees', 'formal-voting' ) );
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'All committees', 'formal-voting' ) . '</h1> <button type="button" class="page-title-action fv-noprint" onclick="window.print()">' . esc_html__( 'Print / save as PDF', 'formal-voting' ) . '</button><hr class="wp-header-end">';
		echo '<nav class="nav-tab-wrapper fv-noprint">';
		foreach ( array( 'dashboard' => __( 'Dashboard', 'formal-voting' ), 'compare' => __( 'Compare committees', 'formal-voting' ), 'recent' => __( 'Recent work', 'formal-voting' ) ) as $k => $label ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( FV_Admin::url( array( 'view' => 'overview', 'tab' => $k, 'period' => $period, 'last' => $last_n ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'dashboard' === $tab ) {
			self::dashboard( ! empty( $_GET['done'] ) ); // phpcs:ignore
		} elseif ( 'recent' === $tab ) {
			self::recent( $last_n );
		} else {
			self::compare( $period );
		}
		echo '<p class="description fv-overview-stamp">' . esc_html( sprintf( __( 'Prepared %s.', 'formal-voting' ), FV_DB::local( gmdate( 'Y-m-d H:i:s' ) ) ) ) . '</p>';
	}

	private static function compare( $period ) {
		$periods = array( 'all' => __( 'All time', 'formal-voting' ), '12m' => __( 'Last 12 months', 'formal-voting' ), 'year' => __( 'This calendar year', 'formal-voting' ), '90d' => __( 'Last 90 days', 'formal-voting' ) );
		$period  = isset( $periods[ $period ] ) ? $period : 'all';
		FV_Admin::get_form_open( array( 'view' => 'overview', 'tab' => 'compare' ), 'class="fv-noprint fv-overview-filter"' );
		echo '<label>' . esc_html__( 'Period:', 'formal-voting' ) . ' <select name="period" onchange="this.form.submit()">';
		foreach ( $periods as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $period, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></form>';
		echo '<p class="fv-print-only"><strong>' . esc_html( $periods[ $period ] ) . '</strong></p>';
		$since = self::since( $period );
		$rows  = array();
		foreach ( FV_Perm::overview_committees() as $c ) {
			$rows[] = array( $c, self::stats( $c, $since ) );
		}
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No committees yet.', 'formal-voting' ) . '</p>';
			return;
		}
		$cols = array(
			'held'      => __( 'Meetings held', 'formal-voting' ),
			'decisions' => __( 'Decisions', 'formal-voting' ),
			'moved'     => __( 'Motions moved', 'formal-voting' ),
			'votes'     => __( 'Votes cast', 'formal-voting' ),
			'attend'    => __( 'Average attendance', 'formal-voting' ),
			'minutes'   => __( 'Total meeting time (min)', 'formal-voting' ),
			'avg_min'   => __( 'Average meeting (min)', 'formal-voting' ),
			'longest'   => __( 'Longest meeting (min)', 'formal-voting' ),
			'shortest'  => __( 'Shortest meeting (min)', 'formal-voting' ),
		);
		// Most / fewest lines.
		echo '<div class="fv-overview-ranks">';
		foreach ( array( 'held' => array( __( 'Met the most', 'formal-voting' ), __( 'Met the fewest', 'formal-voting' ) ), 'votes' => array( __( 'Most votes cast', 'formal-voting' ), __( 'Fewest votes cast', 'formal-voting' ) ), 'decisions' => array( __( 'Most decisions', 'formal-voting' ), __( 'Fewest decisions', 'formal-voting' ) ), 'attend' => array( __( 'Best attendance', 'formal-voting' ), __( 'Lowest attendance', 'formal-voting' ) ), 'minutes' => array( __( 'Most time in meetings', 'formal-voting' ), __( 'Least time in meetings', 'formal-voting' ) ), 'avg_min' => array( __( 'Longest meetings on average', 'formal-voting' ), __( 'Shortest meetings on average', 'formal-voting' ) ) ) as $k => $labels ) {
			$vals = array_filter( $rows, function ( $r ) use ( $k ) { return null !== $r[1][ $k ]; } );
			if ( count( $vals ) < 2 ) {
				continue;
			}
			$nums = array_map( function ( $r ) use ( $k ) { return $r[1][ $k ]; }, $vals );
			$max  = max( $nums );
			$min  = min( $nums );
			$who  = function ( $target ) use ( $vals, $k ) {
				return implode( ', ', array_map( function ( $r ) { return $r[0]->name; }, array_filter( $vals, function ( $r ) use ( $k, $target ) { return $r[1][ $k ] == $target; } ) ) ); // phpcs:ignore
			};
			$fmt = function ( $n ) use ( $k ) { return 'attend' === $k ? $n . '%' : ( in_array( $k, array( 'minutes', 'avg_min' ), true ) ? FV_I18n::num( $n, FV_I18n::screen_lang() ) . ' min' : FV_I18n::num( $n, FV_I18n::screen_lang() ) ); };
			echo '<div class="fv-rank-card"><div><span class="fv-rank-top">&#9650; ' . esc_html( $labels[0] ) . '</span> <strong>' . esc_html( $who( $max ) ) . '</strong> (' . esc_html( $fmt( $max ) ) . ')</div>';
			if ( $max != $min ) { // phpcs:ignore
				echo '<div><span class="fv-rank-low">&#9660; ' . esc_html( $labels[1] ) . '</span> <strong>' . esc_html( $who( $min ) ) . '</strong> (' . esc_html( $fmt( $min ) ) . ')</div>';
			}
			echo '</div>';
		}
		echo '</div>';
		// Table.
		$ext = array();
		foreach ( $cols as $k => $l ) {
			$nums      = array_filter( array_map( function ( $r ) use ( $k ) { return $r[1][ $k ]; }, $rows ), function ( $n ) { return null !== $n; } );
			$ext[ $k ] = $nums && count( $rows ) > 1 ? array( max( $nums ), min( $nums ) ) : array( null, null );
		}
		echo '<table class="widefat striped fv-overview-table" id="fv-overview-table"><thead><tr><th><button type="button" class="fv-sort" data-sort="0" data-type="text">' . esc_html__( 'Committee', 'formal-voting' ) . '</button></th><th><button type="button" class="fv-sort" data-sort="1" data-type="num">' . esc_html__( 'Members', 'formal-voting' ) . '</button></th>';
		$i = 2;
		foreach ( $cols as $k => $l ) {
			echo '<th><button type="button" class="fv-sort" data-sort="' . (int) $i++ . '" data-type="num">' . esc_html( $l ) . '</button></th>';
		}
		echo '<th><button type="button" class="fv-sort" data-sort="' . (int) $i++ . '" data-type="num">' . esc_html__( 'Last meeting', 'formal-voting' ) . '</button></th><th><button type="button" class="fv-sort" data-sort="' . (int) $i . '" data-type="num">' . esc_html__( 'Next meeting', 'formal-voting' ) . '</button></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			list( $c, $s ) = $row;
			echo '<tr><td data-v="' . esc_attr( strtolower( $c->name ) ) . '"><a href="' . esc_url( FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) ) ) . '"><strong>' . esc_html( FV_Committees::name( $c, FV_I18n::screen_lang() ) ) . '</strong></a></td><td data-v="' . (int) $s['members'] . '">' . (int) $s['members'] . '</td>';
			foreach ( $cols as $k => $l ) {
				$n   = $s[ $k ];
				$cls = ( null !== $n && null !== $ext[ $k ][0] && $ext[ $k ][0] != $ext[ $k ][1] ) ? ( $n == $ext[ $k ][0] ? ' class="fv-hi"' : ( $n == $ext[ $k ][1] ? ' class="fv-lo"' : '' ) ) : ''; // phpcs:ignore
				echo '<td data-v="' . esc_attr( null === $n ? -1 : $n ) . '"' . $cls . '>' . esc_html( null === $n ? '—' : ( 'attend' === $k ? $n . '%' : FV_I18n::num( $n, FV_I18n::screen_lang() ) ) ) . '</td>'; // phpcs:ignore
			}
			echo '<td data-v="' . esc_attr( $s['last'] ? strtotime( $s['last'] ) : 0 ) . '">' . esc_html( $s['last'] ? FV_DB::local( $s['last'], get_option( 'date_format' ) ) : '—' ) . '</td>';
			echo '<td data-v="' . esc_attr( $s['next'] ? strtotime( $s['next'] ) : 9999999999 ) . '">' . esc_html( $s['next'] ? FV_DB::local( $s['next'], get_option( 'date_format' ) ) : '—' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Green = highest, amber = lowest in that column. Click a heading to sort. Meetings held = meetings started or adjourned in the period. Decisions = items finalized, carried, defeated or otherwise disposed of (including acclamations). Votes cast = ballots cast by members, whatever their weight. Average attendance = members present as a share of the meeting list. Meeting time = from “Start meeting” to adjournment, in minutes; meetings left open with no end time recorded are not counted.', 'formal-voting' ) . '</p>';
		?>
<script>
(function(){
	var t=document.getElementById('fv-overview-table'); if(!t){return;}
	var tb=t.tBodies[0];
	t.querySelectorAll('.fv-sort').forEach(function(b){
		b.addEventListener('click',function(){
			var i=parseInt(b.getAttribute('data-sort'),10), num=b.getAttribute('data-type')==='num', th=b.parentNode;
			var dir=th.getAttribute('aria-sort')==='descending' ? 1 : -1;
			if(!num){ dir=-dir; }
			t.querySelectorAll('th').forEach(function(h){ h.removeAttribute('aria-sort'); });
			th.setAttribute('aria-sort', (num ? dir<0 : dir>0) ? 'descending' : 'ascending');
			var rows=Array.prototype.slice.call(tb.rows);
			rows.sort(function(a,c){
				var x=a.cells[i].getAttribute('data-v'), y=c.cells[i].getAttribute('data-v');
				var r=num ? (parseFloat(x)-parseFloat(y)) : x.localeCompare(y);
				return dir*r;
			});
			rows.forEach(function(r){ tb.appendChild(r); });
		});
	});
})();
</script>
		<?php
	}

	/** One line for an agenda item: what came of it. */
	/* ------------------------------------------------------------------ dashboard */

	const STALE_MEETING_DAYS = 120; // Flag a committee that hasn't met in about four months.
	const STALE_UPDATE_DAYS  = 60;  // Flag an active project with no update in two months.

	/** "today", "yesterday", "12 days ago", "3 months ago", "in 5 days". */
	private static function ago( $ts ) {
		$d = (int) floor( ( strtotime( wp_date( 'Y-m-d' ) . ' 12:00:00' ) - strtotime( wp_date( 'Y-m-d', $ts ) . ' 12:00:00' ) ) / DAY_IN_SECONDS );
		if ( 0 === $d ) {
			return __( 'today', 'formal-voting' );
		}
		if ( $d < 0 ) {
			/* translators: %d: days */
			return -1 === $d ? __( 'tomorrow', 'formal-voting' ) : sprintf( _n( 'in %d day', 'in %d days', -$d, 'formal-voting' ), -$d );
		}
		if ( 1 === $d ) {
			return __( 'yesterday', 'formal-voting' );
		}
		if ( $d < 60 ) {
			/* translators: %d: days */
			return sprintf( _n( '%d day ago', '%d days ago', $d, 'formal-voting' ), $d );
		}
		$mo = (int) round( $d / 30.4 );
		/* translators: %d: months */
		return sprintf( _n( '%d month ago', '%d months ago', $mo, 'formal-voting' ), $mo );
	}

	private static function days_since( $date ) {
		return (int) floor( ( strtotime( wp_date( 'Y-m-d' ) . ' 12:00:00' ) - strtotime( substr( $date, 0, 10 ) . ' 12:00:00' ) ) / DAY_IN_SECONDS );
	}

	private static function dashboard( $show_done ) {
		global $wpdb;
		$mt    = FV_DB::t( 'meetings' );
		$today = wp_date( 'Y-m-d' );
		$rows  = array();
		$tot   = array( 'committees' => 0, 'active' => 0, 'planned' => 0, 'on_hold' => 0, 'done' => 0, 'late' => 0, 'quiet' => 0, 'stale' => 0 );
		foreach ( FV_Perm::overview_committees() as $c ) {
			$last  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$mt} WHERE committee_id = %d AND status <> 'scheduled' ORDER BY starts_at DESC, id DESC LIMIT 1", $c->id ) ); // phpcs:ignore
			$next  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$mt} WHERE committee_id = %d AND status = 'scheduled' AND starts_at >= %s ORDER BY starts_at ASC LIMIT 1", $c->id, gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ) ) ); // phpcs:ignore
			$held  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$mt} WHERE committee_id = %d AND status <> 'scheduled' AND starts_at >= %s", $c->id, gmdate( 'Y-m-d H:i:s', strtotime( '-12 months' ) ) ) ); // phpcs:ignore
			$projs = FV_Projects::for_committee( $c->id );
			$upd   = FV_Projects::updates_by_project( $c->id );
			$quiet = ! $last || ( $last->starts_at && self::days_since( get_date_from_gmt( $last->starts_at ) ) > self::STALE_MEETING_DAYS );
			$tot['committees']++;
			$tot['quiet'] += $quiet ? 1 : 0;
			$plist = array();
			foreach ( $projs as $p ) {
				$tot[ $p->status ] = ( $tot[ $p->status ] ?? 0 ) + 1;
				$latest = $upd[ (int) $p->id ][0] ?? null;
				$late   = 'done' !== $p->status && ! (int) $p->ongoing && $p->end_date && $p->end_date < $today;
				$stale  = 'active' === $p->status && ( $latest ? self::days_since( $latest->update_date ) : ( $p->created_at ? self::days_since( get_date_from_gmt( $p->created_at ) ) : 0 ) ) > self::STALE_UPDATE_DAYS;
				$tot['late']  += $late ? 1 : 0;
				$tot['stale'] += $stale ? 1 : 0;
				$plist[] = array( $p, $latest, count( $upd[ (int) $p->id ] ?? array() ), $late, $stale );
			}
			$time   = FV_Durations::summary( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$mt} WHERE committee_id = %d AND status <> 'scheduled' AND starts_at >= %s", $c->id, gmdate( 'Y-m-d H:i:s', strtotime( '-12 months' ) ) ) ) ); // phpcs:ignore
			$rows[] = compact( 'c', 'last', 'next', 'held', 'plist', 'quiet', 'time' );
		}

		// Totals across all committees.
		$tile = function ( $n, $label, $cls = '' ) {
			return '<div class="fv-dash-tile' . ( $cls ? ' ' . $cls : '' ) . '"><span class="fv-dash-n">' . FV_I18n::num( $n, FV_I18n::screen_lang() ) . '</span><span class="fv-dash-l">' . esc_html( $label ) . '</span></div>';
		};
		echo '<div class="fv-dash-tiles">';
		echo $tile( $tot['committees'], _n( 'committee', 'committees', $tot['committees'], 'formal-voting' ) ); // phpcs:ignore -- escaped in $tile.
		echo $tile( $tot['active'], __( 'projects in progress', 'formal-voting' ), 'is-active' ); // phpcs:ignore
		echo $tile( $tot['planned'], __( 'planned', 'formal-voting' ) ); // phpcs:ignore
		echo $tile( $tot['on_hold'], __( 'on hold', 'formal-voting' ), $tot['on_hold'] ? 'is-warn' : '' ); // phpcs:ignore
		echo $tile( $tot['done'], __( 'completed', 'formal-voting' ), 'is-done' ); // phpcs:ignore
		echo $tile( $tot['late'], __( 'past their finish date', 'formal-voting' ), $tot['late'] ? 'is-bad' : '' ); // phpcs:ignore
		/* translators: %d: days */
		echo $tile( $tot['stale'], sprintf( __( 'in progress, no update in %d days', 'formal-voting' ), self::STALE_UPDATE_DAYS ), $tot['stale'] ? 'is-warn' : '' ); // phpcs:ignore
		/* translators: %d: months */
		echo $tile( $tot['quiet'], sprintf( __( 'committees not met in %d months', 'formal-voting' ), round( self::STALE_MEETING_DAYS / 30 ) ), $tot['quiet'] ? 'is-warn' : '' ); // phpcs:ignore
		echo '</div>';

		$url = FV_Admin::url( array( 'view' => 'overview', 'tab' => 'dashboard', 'done' => $show_done ? 0 : 1 ) );
		echo '<p class="fv-noprint fv-overview-filter"><label><input type="checkbox" ' . checked( $show_done, true, false ) . ' onchange="location.href=' . esc_attr( wp_json_encode( $url ) ) . '"> ' . esc_html__( 'Show completed projects', 'formal-voting' ) . '</label></p>';

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No committees yet.', 'formal-voting' ) . '</p>';
			return;
		}
		echo '<div class="fv-dash-grid">';
		foreach ( $rows as $r ) {
			$c = $r['c'];
			echo '<section class="fv-dash-card' . ( $r['quiet'] ? ' is-quiet' : '' ) . '">';
			echo '<h2><a href="' . esc_url( FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) ) ) . '">' . esc_html( FV_Committees::name( $c, FV_I18n::screen_lang() ) ) . '</a></h2>';

			// Meetings.
			echo '<dl class="fv-dash-meet">';
			echo '<dt>' . esc_html__( 'Last meeting', 'formal-voting' ) . '</dt><dd>';
			if ( $r['last'] ) {
				$m  = $r['last'];
				$ts = strtotime( $m->starts_at . ' UTC' );
				echo '<a href="' . esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ) . '">' . esc_html( FV_DB::local( $m->starts_at, get_option( 'date_format' ) ) ) . '</a> <span class="description">(' . esc_html( self::ago( $ts ) ) . ')</span>';
				if ( 'adjourned' !== $m->status ) {
					echo ' <span class="fv-badge fv-dash-flag-warn">' . esc_html__( 'still in progress', 'formal-voting' ) . '</span>';
				}
				echo '<br><span class="description">' . esc_html( FV_I18n::meeting_title( $m, FV_I18n::screen_lang() ) ) . ' · ' . esc_html( 'approved' === $m->minutes_status ? __( 'minutes approved', 'formal-voting' ) : __( 'minutes in draft', 'formal-voting' ) ) . ( null !== FV_Durations::minutes( $m ) ? ' · ' . esc_html( FV_Durations::fmt( FV_Durations::minutes( $m ) ) ) : '' ) . '</span>';
			} else {
				echo '<span class="description">' . esc_html__( 'No meetings held yet', 'formal-voting' ) . '</span>';
			}
			if ( $r['quiet'] && $r['last'] ) {
				echo ' <span class="fv-badge fv-dash-flag-warn">' . esc_html__( 'no recent meeting', 'formal-voting' ) . '</span>';
			}
			echo '</dd><dt>' . esc_html__( 'Next meeting', 'formal-voting' ) . '</dt><dd>';
			if ( $r['next'] ) {
				$n = $r['next'];
				echo '<a href="' . esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $n->id ) ) ) . '">' . esc_html( FV_DB::local( $n->starts_at ) ) . '</a> <span class="description">(' . esc_html( self::ago( strtotime( $n->starts_at . ' UTC' ) ) ) . ')</span>';
			} else {
				echo '<span class="description">' . esc_html__( 'Not scheduled', 'formal-voting' ) . '</span>';
			}
			/* translators: %d: number of meetings */
			echo '</dd><dt>' . esc_html__( 'Past 12 months', 'formal-voting' ) . '</dt><dd>' . esc_html( sprintf( _n( '%d meeting', '%d meetings', $r['held'], 'formal-voting' ), $r['held'] ) ) . ( null !== $r['time']['total'] ? ' · ' . esc_html( sprintf( __( '%1$s in all, %2$s on average', 'formal-voting' ), FV_Durations::fmt( $r['time']['total'] ), FV_Durations::fmt( $r['time']['avg'] ) ) ) : '' ) . '</dd></dl>';

			// Projects.
			$shown = array_filter( $r['plist'], function ( $x ) use ( $show_done ) { return $show_done || 'done' !== $x[0]->status; } );
			$hidden_done = count( $r['plist'] ) - count( $shown );
			$counts = array();
			foreach ( array( 'active', 'planned', 'on_hold', 'done' ) as $s ) {
				$k = count( array_filter( $r['plist'], function ( $x ) use ( $s ) { return $s === $x[0]->status; } ) );
				if ( $k ) {
					$counts[] = '<span class="fv-badge fv-proj-' . $s . '">' . (int) $k . ' ' . esc_html( FV_Projects::status_label( $s ) ) . '</span>';
				}
			}
			echo '<h3>' . esc_html__( 'Projects', 'formal-voting' ) . ' ' . implode( ' ', $counts ) . '</h3>'; // phpcs:ignore -- built from escaped parts.
			if ( ! $r['plist'] ) {
				echo '<p class="description">' . esc_html__( 'No projects recorded.', 'formal-voting' ) . ' <a class="fv-noprint" href="' . esc_url( FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) ) . '#fv-projects' ) . '">' . esc_html__( 'Add one', 'formal-voting' ) . '</a></p>';
			}
			if ( $shown ) {
				echo '<ul class="fv-dash-projects">';
				foreach ( $shown as $x ) {
					list( $p, $latest, $n_upd, $late, $stale ) = $x;
					echo '<li class="fv-dash-proj is-' . esc_attr( $p->status ) . '"><div class="fv-dash-proj-head"><a href="' . esc_url( FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id, 'fv_project' => $p->id ) ) . '#fv-projects' ) . '"><strong>' . esc_html( $p->title ) . '</strong></a> <span class="fv-badge fv-proj-' . esc_attr( $p->status ) . '">' . esc_html( FV_Projects::status_label( $p->status ) ) . '</span>';
					if ( $late ) {
						echo ' <span class="fv-badge fv-dash-flag-bad">' . esc_html__( 'past finish date', 'formal-voting' ) . '</span>';
					}
					if ( $stale ) {
						echo ' <span class="fv-badge fv-dash-flag-warn">' . esc_html__( 'no recent update', 'formal-voting' ) . '</span>';
					}
					echo '</div><div class="fv-dash-proj-time">' . esc_html( FV_Projects::timeline( $p ) ) . '</div>';
					if ( '' !== trim( (string) $p->kpi ) ) {
						echo '<div class="fv-dash-proj-kpi"><span>' . esc_html__( 'KPI:', 'formal-voting' ) . '</span> ' . esc_html( wp_trim_words( $p->kpi, 25 ) ) . '</div>';
					}
					if ( $latest ) {
						/* translators: 1: date, 2: how long ago */
						echo '<div class="fv-dash-proj-upd"><span class="fv-dash-upd-date">' . esc_html( sprintf( __( 'Latest update %1$s (%2$s)', 'formal-voting' ), FV_Projects::fmt_date( $latest->update_date, FV_I18n::screen_lang() ), self::ago( strtotime( $latest->update_date . ' 12:00:00' ) ) ) ) . ( $latest->author_name ? ' — ' . esc_html( $latest->author_name ) : '' ) . ( $n_upd > 1 ? ' · ' . esc_html( sprintf( _n( '%d update in all', '%d updates in all', $n_upd, 'formal-voting' ), $n_upd ) ) : '' ) . '</span><br>' . esc_html( wp_trim_words( wp_strip_all_tags( (string) $latest->body ), 40 ) ) . '</div>';
					} else {
						echo '<div class="fv-dash-proj-upd is-none">' . esc_html__( 'No updates yet.', 'formal-voting' ) . '</div>';
					}
					echo '</li>';
				}
				echo '</ul>';
			}
			if ( $hidden_done ) {
				/* translators: %d: count */
				echo '<p class="description fv-noprint">' . esc_html( sprintf( _n( '+ %d completed project (hidden)', '+ %d completed projects (hidden)', $hidden_done, 'formal-voting' ), $hidden_done ) ) . '</p>';
			}
			echo '</section>';
		}
		echo '</div>';
	}

	private static function item_line( $b, $m ) {
		$out = FV_Items::outcome_line( $b, $m, FV_I18n::screen_lang() );
		if ( '' !== $out ) {
			return $out;
		}
		if ( FV_Items::is_done( $b ) ) {
			return FV_Items::has_motion( $b ) ? FV_Items::state_label( FV_Items::motion_state( $b ), FV_I18n::screen_lang() ) : __( 'Dealt with', 'formal-voting' );
		}
		if ( 'open' === $b->status ) {
			return __( 'Voting open', 'formal-voting' );
		}
		if ( ! FV_Items::has_motion( $b ) && ! FV_Items::is_votable( $b ) ) {
			// Reports and discussions are often presented without being ticked off.
			return 'adjourned' === $m->status ? __( 'No outcome recorded', 'formal-voting' ) : __( 'Not yet marked done', 'formal-voting' );
		}
		return 'adjourned' === $m->status ? __( 'Not decided', 'formal-voting' ) : __( 'Not yet dealt with', 'formal-voting' );
	}

	private static function recent( $last_n ) {
		global $wpdb;
		FV_Admin::get_form_open( array( 'view' => 'overview', 'tab' => 'recent' ), 'class="fv-noprint fv-overview-filter"' );
		echo '<label>' . esc_html__( 'Show each committee\'s', 'formal-voting' ) . ' <select name="last" onchange="this.form.submit()">';
		foreach ( array( 1 => __( 'latest meeting', 'formal-voting' ), 2 => __( 'last 2 meetings', 'formal-voting' ), 3 => __( 'last 3 meetings', 'formal-voting' ) ) as $k => $l ) {
			echo '<option value="' . (int) $k . '"' . selected( $last_n, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></form>';
		$any = false;
		foreach ( FV_Perm::overview_committees() as $c ) {
			$held = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'meetings' ) . " WHERE committee_id = %d AND status <> 'scheduled' ORDER BY starts_at DESC, id DESC LIMIT %d", $c->id, $last_n ) );
			$next = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'meetings' ) . " WHERE committee_id = %d AND status = 'scheduled' AND starts_at >= %s ORDER BY starts_at ASC LIMIT 1", $c->id, gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ) ) );
			$any  = true;
			echo '<section class="fv-recent-committee"><h2><a href="' . esc_url( FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) ) ) . '">' . esc_html( FV_Committees::name( $c, FV_I18n::screen_lang() ) ) . '</a></h2>';
			if ( ! $held ) {
				echo '<p class="description">' . esc_html__( 'No meetings held yet.', 'formal-voting' ) . '</p>';
			}
			foreach ( $held as $m ) {
				$pres = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(present) pr, COUNT(*) tot FROM ' . FV_DB::t( 'voters' ) . " WHERE meeting_id = %d AND kind = 'member' AND email <> %s", $m->id, FV_Preview::TEST_EMAIL ) );
				$status = 'adjourned' === $m->status ? __( 'Adjourned', 'formal-voting' ) : __( 'In progress', 'formal-voting' );
				echo '<div class="fv-recent-meeting"><h3><a href="' . esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ) . '">' . esc_html( FV_I18n::meeting_title( $m, FV_I18n::screen_lang() ) ) . '</a></h3>';
				/* translators: 1: date, 2: status, 3: present, 4: on the list */
				echo '<p class="fv-recent-meta">' . esc_html( sprintf( __( '%1$s · %2$s · %3$d of %4$d members present · minutes %5$s', 'formal-voting' ), FV_DB::local( $m->starts_at, get_option( 'date_format' ) ), $status, (int) $pres->pr, (int) $pres->tot, 'approved' === $m->minutes_status ? __( 'approved', 'formal-voting' ) : __( 'draft', 'formal-voting' ) ) . ( null !== FV_Durations::minutes( $m ) ? ' · ' . sprintf( __( 'length %s', 'formal-voting' ), FV_Durations::fmt( FV_Durations::minutes( $m ) ) ) : '' ) ) . '</p>';
				$agenda  = FV_DB::agenda( $m->id );
				$numbers = FV_Items::numbers( $agenda );
				echo '<table class="widefat fv-recent-items"><tbody>';
				foreach ( $agenda as $b ) {
					if ( 'adjourn' === ( $b->special ?? '' ) ) {
						continue;
					}
					$line = self::item_line( $b, $m );
					echo '<tr><td class="fv-ri-num">' . esc_html( $numbers[ $b->id ] ?? '' ) . '</td><td class="fv-ri-title">' . esc_html( FV_I18n::ballot_title( $b, FV_I18n::screen_lang() ) ) . '</td><td class="fv-ri-out">' . esc_html( $line ) . '</td></tr>';
					foreach ( FV_Items::children( $b ) as $ch ) {
						echo '<tr class="fv-ri-child"><td class="fv-ri-num">' . esc_html( $numbers[ $ch->id ] ?? '' ) . '</td><td class="fv-ri-title">' . esc_html( FV_Items::type_label( $ch, FV_I18n::screen_lang() ) ) . '</td><td class="fv-ri-out">' . esc_html( self::item_line( $ch, $m ) ) . '</td></tr>';
					}
				}
				echo '</tbody></table></div>';
			}
			echo '<p class="fv-recent-next"><strong>' . esc_html__( 'Next meeting:', 'formal-voting' ) . '</strong> ' . esc_html( $next ? FV_I18n::meeting_title( $next, FV_I18n::screen_lang() ) . ' — ' . FV_DB::local( $next->starts_at ) : __( 'not scheduled', 'formal-voting' ) ) . '</p></section>';
		}
		if ( ! $any ) {
			echo '<p>' . esc_html__( 'No committees yet.', 'formal-voting' ) . '</p>';
		}
	}
}
