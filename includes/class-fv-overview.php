<?php
/**
 * All committees at a glance (WordPress dashboard, site administrators):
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
		return array(
			'members'   => count( FV_Committees::members( $c->id ) ),
			'held'      => (int) $q( "SELECT COUNT(*) FROM {$mt} m WHERE {$held}" ),
			'decisions' => (int) $q( "SELECT COUNT(*) FROM {$b} b JOIN {$mt} m ON m.id = b.meeting_id WHERE {$held} AND ( b.status = 'finalized' OR b.motion_state IN ({$final}) OR b.motion_state IN ('acclaimed','unfilled') )" ),
			'votes'     => (int) $q( "SELECT COUNT(*) FROM {$p} pa JOIN {$b} b ON b.id = pa.ballot_id JOIN {$mt} m ON m.id = b.meeting_id WHERE {$held}" ),
			'moved'     => (int) $q( "SELECT COUNT(*) FROM {$b} b JOIN {$mt} m ON m.id = b.meeting_id WHERE {$held} AND ( b.mover_voter_id > 0 OR b.mover_name <> '' )" ),
			'attend'    => $pct ? round( array_sum( $pct ) / count( $pct ) ) : null,
			'last'      => $q( "SELECT MAX(m.starts_at) FROM {$mt} m WHERE {$held}" ),
			'next'      => $wpdb->get_var( $wpdb->prepare( "SELECT MIN(starts_at) FROM {$mt} WHERE committee_id = %d AND status = 'scheduled' AND starts_at >= %s", $c->id, gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ) ) ), // phpcs:ignore
		);
	}

	public static function view() {
		if ( ! FV_Perm::is_admin() || FV_Admin::$front ) {
			wp_die( esc_html__( 'Only site administrators can see the committees overview.', 'formal-voting' ), 403 );
		}
		$tab    = isset( $_GET['tab'] ) && 'recent' === $_GET['tab'] ? 'recent' : 'compare'; // phpcs:ignore
		$period = isset( $_GET['period'] ) ? sanitize_key( $_GET['period'] ) : 'all'; // phpcs:ignore
		$last_n = max( 1, min( 3, absint( $_GET['last'] ?? 1 ) ) ); // phpcs:ignore
		echo '<p class="fv-noprint"><a href="' . esc_url( FV_Admin::url( array() ) ) . '">&larr; ' . esc_html__( 'Committees', 'formal-voting' ) . '</a></p>';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'All committees', 'formal-voting' ) . '</h1> <button type="button" class="page-title-action fv-noprint" onclick="window.print()">' . esc_html__( 'Print / save as PDF', 'formal-voting' ) . '</button><hr class="wp-header-end">';
		echo '<nav class="nav-tab-wrapper fv-noprint">';
		foreach ( array( 'compare' => __( 'Compare committees', 'formal-voting' ), 'recent' => __( 'Recent work', 'formal-voting' ) ) as $k => $label ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( FV_Admin::url( array( 'view' => 'overview', 'tab' => $k, 'period' => $period, 'last' => $last_n ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'recent' === $tab ) {
			self::recent( $last_n );
		} else {
			self::compare( $period );
		}
		echo '<p class="description fv-overview-stamp">' . esc_html( sprintf( __( 'Prepared %s.', 'formal-voting' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) ) . '</p>';
	}

	private static function compare( $period ) {
		$periods = array( 'all' => __( 'All time', 'formal-voting' ), '12m' => __( 'Last 12 months', 'formal-voting' ), 'year' => __( 'This calendar year', 'formal-voting' ), '90d' => __( 'Last 90 days', 'formal-voting' ) );
		$period  = isset( $periods[ $period ] ) ? $period : 'all';
		echo '<form method="get" class="fv-noprint fv-overview-filter"><input type="hidden" name="page" value="fv"><input type="hidden" name="view" value="overview"><input type="hidden" name="tab" value="compare"><label>' . esc_html__( 'Period:', 'formal-voting' ) . ' <select name="period" onchange="this.form.submit()">';
		foreach ( $periods as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $period, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></form>';
		echo '<p class="fv-print-only"><strong>' . esc_html( $periods[ $period ] ) . '</strong></p>';
		$since = self::since( $period );
		$rows  = array();
		foreach ( FV_Committees::all() as $c ) {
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
		);
		// Most / fewest lines.
		echo '<div class="fv-overview-ranks">';
		foreach ( array( 'held' => array( __( 'Met the most', 'formal-voting' ), __( 'Met the fewest', 'formal-voting' ) ), 'votes' => array( __( 'Most votes cast', 'formal-voting' ), __( 'Fewest votes cast', 'formal-voting' ) ), 'decisions' => array( __( 'Most decisions', 'formal-voting' ), __( 'Fewest decisions', 'formal-voting' ) ), 'attend' => array( __( 'Best attendance', 'formal-voting' ), __( 'Lowest attendance', 'formal-voting' ) ) ) as $k => $labels ) {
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
			$fmt = function ( $n ) use ( $k ) { return 'attend' === $k ? $n . '%' : number_format_i18n( $n ); };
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
			echo '<tr><td data-v="' . esc_attr( strtolower( $c->name ) ) . '"><a href="' . esc_url( FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) ) ) . '"><strong>' . esc_html( $c->name ) . '</strong></a></td><td data-v="' . (int) $s['members'] . '">' . (int) $s['members'] . '</td>';
			foreach ( $cols as $k => $l ) {
				$n   = $s[ $k ];
				$cls = ( null !== $n && null !== $ext[ $k ][0] && $ext[ $k ][0] != $ext[ $k ][1] ) ? ( $n == $ext[ $k ][0] ? ' class="fv-hi"' : ( $n == $ext[ $k ][1] ? ' class="fv-lo"' : '' ) ) : ''; // phpcs:ignore
				echo '<td data-v="' . esc_attr( null === $n ? -1 : $n ) . '"' . $cls . '>' . esc_html( null === $n ? '—' : ( 'attend' === $k ? $n . '%' : number_format_i18n( $n ) ) ) . '</td>'; // phpcs:ignore
			}
			echo '<td data-v="' . esc_attr( $s['last'] ? strtotime( $s['last'] ) : 0 ) . '">' . esc_html( $s['last'] ? FV_DB::local( $s['last'], get_option( 'date_format' ) ) : '—' ) . '</td>';
			echo '<td data-v="' . esc_attr( $s['next'] ? strtotime( $s['next'] ) : 9999999999 ) . '">' . esc_html( $s['next'] ? FV_DB::local( $s['next'], get_option( 'date_format' ) ) : '—' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Green = highest, amber = lowest in that column. Click a heading to sort. Meetings held = meetings started or adjourned in the period. Decisions = items finalized, carried, defeated or otherwise disposed of (including acclamations). Votes cast = ballots cast by members, whatever their weight. Average attendance = members present as a share of the meeting list.', 'formal-voting' ) . '</p>';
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
	private static function item_line( $b, $m ) {
		$out = FV_Items::outcome_line( $b, $m, 'en' );
		if ( '' !== $out ) {
			return $out;
		}
		if ( FV_Items::is_done( $b ) ) {
			return FV_Items::has_motion( $b ) ? FV_Items::state_label( FV_Items::motion_state( $b ), 'en' ) : __( 'Dealt with', 'formal-voting' );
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
		echo '<form method="get" class="fv-noprint fv-overview-filter"><input type="hidden" name="page" value="fv"><input type="hidden" name="view" value="overview"><input type="hidden" name="tab" value="recent"><label>' . esc_html__( 'Show each committee\'s', 'formal-voting' ) . ' <select name="last" onchange="this.form.submit()">';
		foreach ( array( 1 => __( 'latest meeting', 'formal-voting' ), 2 => __( 'last 2 meetings', 'formal-voting' ), 3 => __( 'last 3 meetings', 'formal-voting' ) ) as $k => $l ) {
			echo '<option value="' . (int) $k . '"' . selected( $last_n, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></form>';
		$any = false;
		foreach ( FV_Committees::all() as $c ) {
			$held = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'meetings' ) . " WHERE committee_id = %d AND status <> 'scheduled' ORDER BY starts_at DESC, id DESC LIMIT %d", $c->id, $last_n ) );
			$next = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'meetings' ) . " WHERE committee_id = %d AND status = 'scheduled' AND starts_at >= %s ORDER BY starts_at ASC LIMIT 1", $c->id, gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ) ) );
			$any  = true;
			echo '<section class="fv-recent-committee"><h2><a href="' . esc_url( FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) ) ) . '">' . esc_html( $c->name ) . '</a></h2>';
			if ( ! $held ) {
				echo '<p class="description">' . esc_html__( 'No meetings held yet.', 'formal-voting' ) . '</p>';
			}
			foreach ( $held as $m ) {
				$pres = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(present) pr, COUNT(*) tot FROM ' . FV_DB::t( 'voters' ) . " WHERE meeting_id = %d AND kind = 'member' AND email <> %s", $m->id, FV_Preview::TEST_EMAIL ) );
				$status = 'adjourned' === $m->status ? __( 'Adjourned', 'formal-voting' ) : __( 'In progress', 'formal-voting' );
				echo '<div class="fv-recent-meeting"><h3><a href="' . esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ) . '">' . esc_html( FV_I18n::meeting_title( $m, 'en' ) ) . '</a></h3>';
				/* translators: 1: date, 2: status, 3: present, 4: on the list */
				echo '<p class="fv-recent-meta">' . esc_html( sprintf( __( '%1$s · %2$s · %3$d of %4$d members present · minutes %5$s', 'formal-voting' ), FV_DB::local( $m->starts_at, get_option( 'date_format' ) ), $status, (int) $pres->pr, (int) $pres->tot, 'approved' === $m->minutes_status ? __( 'approved', 'formal-voting' ) : __( 'draft', 'formal-voting' ) ) ) . '</p>';
				$agenda  = FV_DB::agenda( $m->id );
				$numbers = FV_Items::numbers( $agenda );
				echo '<table class="widefat fv-recent-items"><tbody>';
				foreach ( $agenda as $b ) {
					if ( 'adjourn' === ( $b->special ?? '' ) ) {
						continue;
					}
					$line = self::item_line( $b, $m );
					echo '<tr><td class="fv-ri-num">' . esc_html( $numbers[ $b->id ] ?? '' ) . '</td><td class="fv-ri-title">' . esc_html( FV_I18n::ballot_title( $b, 'en' ) ) . '</td><td class="fv-ri-out">' . esc_html( $line ) . '</td></tr>';
					foreach ( FV_Items::children( $b ) as $ch ) {
						echo '<tr class="fv-ri-child"><td class="fv-ri-num">' . esc_html( $numbers[ $ch->id ] ?? '' ) . '</td><td class="fv-ri-title">' . esc_html( FV_Items::type_label( $ch, 'en' ) ) . '</td><td class="fv-ri-out">' . esc_html( self::item_line( $ch, $m ) ) . '</td></tr>';
					}
				}
				echo '</tbody></table></div>';
			}
			echo '<p class="fv-recent-next"><strong>' . esc_html__( 'Next meeting:', 'formal-voting' ) . '</strong> ' . esc_html( $next ? FV_I18n::meeting_title( $next, 'en' ) . ' — ' . FV_DB::local( $next->starts_at ) : __( 'not scheduled', 'formal-voting' ) ) . '</p></section>';
		}
		if ( ! $any ) {
			echo '<p>' . esc_html__( 'No committees yet.', 'formal-voting' ) . '</p>';
		}
	}
}
