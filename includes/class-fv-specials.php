<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two standing items at the end of every agenda:
 *  - "Schedule next meeting" (second to last): the chair enters the date, time and place and the
 *    next meeting is created in the same committee — with the same settings, the members as
 *    attendees, an "Approval of minutes" item for this meeting, and its own two standing items.
 *  - "Adjournment" (last): the motion to adjourn. When it carries, the meeting is adjourned.
 * They always stay in those positions, cannot be deleted or duplicated, and are added to every
 * new meeting (and to existing meetings that have not been adjourned).
 */
class FV_Specials {

	public static function init() {
		foreach ( array( 'next_create', 'next_tbd', 'next_reset', 'meeting_end' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	public static function is_special( $b ) {
		return $b && ! empty( $b->special );
	}

	/** Agenda order: ordinary items, then "Schedule next meeting", then "Adjournment". */
	public static function order( $top ) {
		$rank = function ( $b ) {
			return 'adjourn' === ( $b->special ?? '' ) ? 2 : ( 'next' === ( $b->special ?? '' ) ? 1 : 0 );
		};
		$i = 0;
		foreach ( $top as $t ) {
			$t->_pos = $i++;
		}
		usort( $top, function ( $a, $b ) use ( $rank ) {
			return array( $rank( $a ), $a->_pos ) <=> array( $rank( $b ), $b->_pos );
		} );
		return $top;
	}

	private static function base_row( $mid, $sort ) {
		return array(
			'meeting_id'  => $mid,
			'status'      => 'draft',
			'sort_order'  => $sort,
			'description' => '',
			'description_fr' => '',
			'options'     => '[]',
			'options_fr'  => '[]',
			'max_choices' => 1,
			'pass_rule'   => 'majority',
			'weighting'   => 'equal',
			'secrecy'     => 'recorded',
		);
	}

	/** Add the two standing items to a meeting if they are missing. */
	public static function ensure( $mid ) {
		global $wpdb;
		$have = $wpdb->get_col( $wpdb->prepare( 'SELECT special FROM ' . FV_DB::t( 'ballots' ) . " WHERE meeting_id = %d AND special <> ''", $mid ) );
		if ( ! in_array( 'next', $have, true ) ) {
			$wpdb->insert( FV_DB::t( 'ballots' ), self::base_row( $mid, 99990 ) + array(
				'ballot_type' => 'discussion',
				'special'     => 'next',
				'title'       => 'Schedule next meeting',
				'title_fr'    => 'Date de la prochaine réunion',
				'description' => 'The date, time and place of the next meeting are set.',
				'description_fr' => 'La date, l’heure et le lieu de la prochaine réunion sont fixés.',
			) );
		}
		if ( ! in_array( 'adjourn', $have, true ) ) {
			$wpdb->insert( FV_DB::t( 'ballots' ), self::base_row( $mid, 99999 ) + array(
				'ballot_type'    => 'motion',
				'special'        => 'adjourn',
				'has_motion'     => 1,
				'title'          => 'Adjournment',
				'title_fr'       => 'Levée de la réunion',
				'motion_text'    => 'THAT the meeting be adjourned.',
				'motion_text_fr' => 'QUE la réunion soit levée.',
			) );
		}
	}

	/** v11: standing items for every meeting not yet adjourned. */
	public static function migrate() {
		global $wpdb;
		foreach ( $wpdb->get_col( 'SELECT id FROM ' . FV_DB::t( 'meetings' ) . " WHERE status <> 'adjourned'" ) as $mid ) { // phpcs:ignore
			self::ensure( (int) $mid );
		}
	}

	/* ------------------------------------------------------------ outcomes */

	public static function data( $b ) {
		$d = json_decode( (string) ( $b->special_data ?? '' ), true );
		return is_array( $d ) ? $d : array();
	}

	/** One-line outcome of "Schedule next meeting" in a language, or ''. */
	public static function next_line( $b, $lang ) {
		$d = self::data( $b );
		$n = $b->next_meeting_id ? FV_DB::meeting( (int) $b->next_meeting_id ) : null;
		if ( $n ) {
			$when = $n->starts_at ? FV_I18n::datetime( $n->starts_at, $lang ) : ( 'fr' === $lang ? 'date à confirmer' : 'date to be confirmed' );
			$where = $n->location ? ( 'fr' === $lang ? ' — lieu : ' : ' — location: ' ) . $n->location : '';
			return ( 'fr' === $lang ? 'Prochaine réunion : ' : 'Next meeting: ' ) . FV_I18n::meeting_title( $n, $lang ) . ', ' . $when . $where . '.';
		}
		if ( ! empty( $d['test'] ) ) {
			$when = ! empty( $d['starts_at'] ) ? FV_I18n::datetime( $d['starts_at'], $lang ) : '';
			return ( 'fr' === $lang ? 'Prochaine réunion fixée au ' : 'Next meeting set for ' ) . $when . ( 'fr' === $lang ? ' (mode essai : la réunion n’a pas été créée).' : ' (test mode: the meeting was not created).' );
		}
		if ( ! empty( $d['tbd'] ) ) {
			return 'fr' === $lang ? 'La date de la prochaine réunion sera fixée ultérieurement.' : 'The date of the next meeting is to be determined.';
		}
		return '';
	}

	/** When the motion to adjourn carries, the meeting is adjourned (unless a vote is still open). */
	public static function on_carried( $b ) {
		global $wpdb;
		if ( 'adjourn' !== ( $b->special ?? '' ) ) {
			return;
		}
		if ( FV_Admin::roll_locked( $b->meeting_id ) ) {
			FV_DB::audit( 'adjourn_deferred_open_vote', '', $b->meeting_id, $b->id );
			return;
		}
		$wpdb->update( FV_DB::t( 'meetings' ), array( 'status' => 'adjourned', 'current_item_id' => null ), array( 'id' => $b->meeting_id ) );
		FV_DB::audit( 'meeting_adjourned', 'motion to adjourn carried', $b->meeting_id, $b->id );
	}

	/* ------------------------------------------------------- ending without a motion */

	public static function adjourn_item( $mid ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'ballots' ) . " WHERE meeting_id = %d AND special = 'adjourn' LIMIT 1", $mid ) );
	}

	/** "The meeting ended at 9:14 pm without a formal motion to adjourn." (+ note), or ''. */
	public static function ended_line( $b, $lang ) {
		if ( 'adjourn' !== ( $b->special ?? '' ) ) {
			return '';
		}
		$d = self::data( $b );
		if ( empty( $d['ended'] ) ) {
			return '';
		}
		$time = ! empty( $d['ended_at'] ) ? FV_I18n::datetime( $d['ended_at'], $lang ) : '';
		if ( ! empty( $d['async'] ) ) {
			$s = 'fr' === $lang ? 'La réunion s’est terminée' . ( $time ? ' le ' . $time : '' ) . ', à la fin de sa période en ligne.' : 'The meeting closed' . ( $time ? ' on ' . $time : '' ) . ', at the end of its online period.';
		} elseif ( 'fr' === $lang ) {
			$s = 'La réunion a pris fin' . ( $time ? ' le ' . $time : '' ) . ' sans motion formelle de levée.';
		} else {
			$s = 'The meeting ended' . ( $time ? ' on ' . $time : '' ) . ' without a formal motion to adjourn.';
		}
		$note = trim( (string) ( $d['note'] ?? '' ) );
		return $s . ( '' !== $note ? ' ' . $note : '' );
	}

	/** Best guess at when a meeting that was left open actually ended: its last recorded activity. */
	public static function last_activity( $m ) {
		global $wpdb;
		if ( ! $m->starts_at ) {
			return FV_DB::now();
		}
		// Only what happened during the meeting itself (the 10 hours after it started), not later admin work.
		$until = gmdate( 'Y-m-d H:i:s', strtotime( $m->starts_at . ' UTC' ) + 10 * HOUR_IN_SECONDS );
		$t     = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(created_at) FROM ' . FV_DB::t( 'audit' ) . " WHERE meeting_id = %d AND created_at BETWEEN %s AND %s AND action NOT LIKE 'meeting\\_%%' AND action NOT LIKE 'download%%' AND action NOT LIKE 'test\\_%%' AND action NOT LIKE 'preview%%'", $m->id, $m->starts_at, $until ) );
		return $t ? $t : $m->starts_at;
	}

	/** Panel on the meeting screen: end the meeting now, with or without a motion. */
	public static function end_panel( $m ) {
		$open  = array_filter( FV_DB::ballots( $m->id ), function ( $b ) { return 'open' === $b->status; } );
		$adj   = self::adjourn_item( $m->id );
		$fresh = $m->starts_at && ( time() - strtotime( $m->starts_at . ' UTC' ) ) < 8 * HOUR_IN_SECONDS;
		$guess = $fresh ? FV_DB::now() : self::last_activity( $m );
		echo '<details class="fv-panel fv-end-panel"' . ( $fresh ? '' : ' open' ) . '><summary><strong>' . esc_html__( 'End this meeting', 'formal-voting' ) . '</strong>';
		if ( ! $fresh ) {
			echo ' <span class="fv-badge fv-dash-flag-warn">' . esc_html__( 'this meeting is still open', 'formal-voting' ) . '</span>';
		}
		echo '</summary>';
		echo '<p class="description">' . esc_html__( 'Use this when the meeting is over but the motion to adjourn was never put — for example the chair simply closed the meeting, or it was left open by mistake. The meeting is marked adjourned and the minutes say it ended without a formal motion.', 'formal-voting' ) . '</p>';
		FV_Admin::form_open( 'meeting_end', array( 'meeting_id' => $m->id ), 'class="fv-end-form" onsubmit="return confirm(\'' . esc_js( __( 'End this meeting now?', 'formal-voting' ) ) . '\');"' );
		echo '<p><label><strong>' . esc_html__( 'The meeting ended at', 'formal-voting' ) . '</strong><br><input type="datetime-local" name="ended_at" required value="' . esc_attr( get_date_from_gmt( $guess, 'Y-m-d\TH:i' ) ) . '"></label>';
		if ( ! $fresh ) {
			echo '<br><span class="description">' . esc_html__( 'Filled in with the time of the last thing recorded in this meeting. Change it if you know the actual time.', 'formal-voting' ) . '</span>';
		}
		echo '</p><p><label><strong>' . esc_html__( 'Note for the minutes (optional)', 'formal-voting' ) . '</strong><br><input type="text" class="large-text" name="note" maxlength="300" placeholder="' . esc_attr__( 'e.g. The Chair declared the meeting closed.', 'formal-voting' ) . '"></label></p>';
		if ( $open ) {
			echo '<p class="fv-end-open"><label><input type="checkbox" name="close_open" value="1" required> ' . esc_html( sprintf( _n( 'Close the vote that is still open (%s) and keep the votes cast so far.', 'Close the %d votes that are still open and keep the votes cast so far.', count( $open ), 'formal-voting' ), 1 === count( $open ) ? FV_I18n::ballot_title( reset( $open ), 'en' ) : count( $open ) ) ) . '</label></p>';
		}
		if ( $adj && ( FV_Items::has_person( $adj, 'mover' ) || 'draft' !== $adj->status ) ) {
			echo '<p class="description">' . esc_html__( 'A motion to adjourn was started; it will be left as it is in the record.', 'formal-voting' ) . '</p>';
		}
		echo '<p><button class="button button-primary">' . esc_html__( 'End meeting', 'formal-voting' ) . '</button></p></form></details>';
	}

	public static function do_meeting_end() {
		global $wpdb;
		FV_Admin::guard( 'meeting_end' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		$back = array( 'view' => 'meeting', 'id' => $m->id );
		if ( 'adjourned' === $m->status ) {
			FV_Admin::back( $back, __( 'This meeting has already ended.', 'formal-voting' ), 'error' );
		}
		$open = array_filter( FV_DB::ballots( $m->id ), function ( $b ) { return 'open' === $b->status; } );
		if ( $open && empty( $_POST['close_open'] ) ) {
			FV_Admin::back( $back, __( 'Some votes are still open. Tick the box to close them, or close them first.', 'formal-voting' ), 'error' );
		}
		foreach ( $open as $b ) {
			FV_Voting::close( $b );
		}
		$raw   = sanitize_text_field( wp_unslash( $_POST['ended_at'] ?? '' ) );
		$ended = preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $raw ) ? get_gmt_from_date( str_replace( 'T', ' ', $raw ) . ':00' ) : FV_DB::now();
		if ( $ended > FV_DB::now() ) {
			$ended = FV_DB::now();
		}
		$note = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );
		self::ensure( $m->id );
		$adj = self::adjourn_item( $m->id );
		if ( $adj ) {
			$d = array_merge( self::data( $adj ), array( 'ended' => 1, 'ended_at' => $ended, 'note' => $note, 'by' => get_current_user_id() ) );
			$wpdb->update( FV_DB::t( 'ballots' ), array( 'special_data' => wp_json_encode( $d ), 'completed' => 1 ), array( 'id' => $adj->id ) );
		}
		$wpdb->update( FV_DB::t( 'meetings' ), array( 'status' => 'adjourned', 'current_item_id' => null ), array( 'id' => $m->id ) );
		FV_DB::audit( 'meeting_ended_without_motion', trim( 'ended ' . $ended . ( $note ? ' — ' . $note : '' ) ), $m->id, $adj ? $adj->id : null );
		FV_Admin::back( $back, __( 'Meeting ended. The minutes record that it ended without a formal motion to adjourn.', 'formal-voting' ) );
	}

	/** Reopening a meeting that was ended this way takes the "ended" note off again. */
	public static function on_reopen( $mid ) {
		global $wpdb;
		$adj = self::adjourn_item( $mid );
		if ( ! $adj ) {
			return;
		}
		$d = self::data( $adj );
		if ( empty( $d['ended'] ) ) {
			return;
		}
		unset( $d['ended'], $d['ended_at'], $d['note'], $d['by'] );
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'special_data' => $d ? wp_json_encode( $d ) : '', 'completed' => 0 ), array( 'id' => $adj->id ) );
	}

	/* ------------------------------------------------------------------ UI */

	/** Panel on the "Schedule next meeting" item screen. */
	public static function next_panel( $b, $m ) {
		$n = $b->next_meeting_id ? FV_DB::meeting( (int) $b->next_meeting_id ) : null;
		echo '<div class="fv-panel fv-next-panel"><h2>' . esc_html__( 'Next meeting', 'formal-voting' ) . '</h2>';
		if ( $n ) {
			echo '<p><strong>' . esc_html( self::next_line( $b, 'en' ) ) . '</strong><br><span lang="fr">' . esc_html( self::next_line( $b, 'fr' ) ) . '</span></p>';
			echo '<p><a class="button button-primary" href="' . esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $n->id ) ) ) . '">' . esc_html__( 'Open the next meeting', 'formal-voting' ) . '</a> ';
			echo '<span class="description">' . esc_html__( 'To change its date, time or place, edit that meeting; this item always shows its current details.', 'formal-voting' ) . '</span></p>';
			echo '</div>';
			return;
		}
		$d = self::data( $b );
		if ( ! empty( $d['tbd'] ) || ! empty( $d['test'] ) ) {
			echo '<p><strong>' . esc_html( self::next_line( $b, 'en' ) ) . '</strong></p>';
			FV_Admin::form_open( 'next_reset', array( 'item_id' => $b->id ), 'class="fv-inline"' );
			echo '<button class="button">' . esc_html__( 'Change this', 'formal-voting' ) . '</button></form></div>';
			return;
		}
		$c    = FV_Committees::for_meeting( $m );
		$tomorrow = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
		echo '<p class="description">' . esc_html__( 'Enter when and where the next meeting will be held. "Create the next meeting" adds it to this committee with the same settings, the members as attendees, an "Approval of minutes" item for this meeting, and its own "Schedule next meeting" and "Adjournment" items.', 'formal-voting' ) . '</p>';
		FV_Admin::form_open( 'next_create', array( 'item_id' => $b->id ) );
		echo '<table class="form-table fv-ballot-form"><tbody>';
		echo '<tr><th></th><td class="fv-langhead"><span>English</span><span>Français</span></td></tr>';
		printf( '<tr><th>%s</th><td class="fv-bi"><input required name="title" value="%s"><input name="title_fr" lang="fr" value="%s"></td></tr>', esc_html__( 'Title', 'formal-voting' ), esc_attr( $m->title ), esc_attr( $m->title_fr ) );
		printf( '<tr><th>%s</th><td><input type="datetime-local" name="starts_at" required min="%s"> <span class="description">%s</span></td></tr>', esc_html__( 'Date and time', 'formal-voting' ), esc_attr( $tomorrow . 'T00:00' ), esc_html( wp_timezone_string() ) );
		printf( '<tr><th>%s</th><td><input type="time" name="ends_time" value="%s"> <span class="description">%s</span></td></tr>', esc_html__( 'Ends at', 'formal-voting' ), esc_attr( $m->ends_at ? get_date_from_gmt( $m->ends_at, 'H:i' ) : '' ), esc_html__( 'Optional', 'formal-voting' ) );
		printf( '<tr><th>%s</th><td><input class="regular-text" name="location" value="%s"></td></tr>', esc_html__( 'Location', 'formal-voting' ), esc_attr( $m->location ) );
		echo '</tbody></table>';
		echo '<p><button class="button button-primary">' . ( FV_Test_Mode::is_on( $m ) ? esc_html__( 'Record the next meeting (test mode: not created)', 'formal-voting' ) : esc_html__( 'Create the next meeting', 'formal-voting' ) ) . '</button></p></form>';
		FV_Admin::form_open( 'next_tbd', array( 'item_id' => $b->id ), 'class="fv-inline"' );
		echo '<button class="button-link">' . esc_html__( 'Date to be determined later', 'formal-voting' ) . '</button></form>';
		echo '</div>';
		unset( $c );
	}

	/* ------------------------------------------------------------ handlers */

	private static function load( $action ) {
		FV_Admin::guard( $action );
		$b = FV_DB::ballot( absint( $_POST['item_id'] ?? 0 ) );
		if ( ! $b || 'next' !== $b->special ) {
			FV_Admin::back( array(), __( 'Item not found.', 'formal-voting' ), 'error' );
		}
		return $b;
	}

	public static function do_next_create() {
		global $wpdb;
		$b    = self::load( 'next_create' );
		$m    = FV_DB::meeting( $b->meeting_id );
		$back = array( 'view' => 'item', 'id' => $b->id );
		if ( $b->next_meeting_id && FV_DB::meeting( (int) $b->next_meeting_id ) ) {
			FV_Admin::back( $back, __( 'The next meeting has already been created.', 'formal-voting' ), 'error' );
		}
		$starts = FV_Admin::to_utc( sanitize_text_field( wp_unslash( $_POST['starts_at'] ?? '' ) ) );
		$title  = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		if ( ! $starts || '' === $title ) {
			FV_Admin::back( $back, __( 'Enter the title and the date and time of the next meeting.', 'formal-voting' ), 'error' );
		}
		$end_time = preg_match( '/^\d{2}:\d{2}$/', (string) ( $_POST['ends_time'] ?? '' ) ) ? $_POST['ends_time'] : '';
		$data     = array(
			'committee_id'      => $m->committee_id,
			'title'             => $title,
			'title_fr'          => sanitize_text_field( wp_unslash( $_POST['title_fr'] ?? '' ) ),
			'meeting_type'      => $m->meeting_type,
			'starts_at'         => $starts,
			'ends_at'           => $end_time ? FV_Admin::to_utc( get_date_from_gmt( $starts, 'Y-m-d' ) . 'T' . $end_time ) : null,
			'meeting_date'      => get_date_from_gmt( $starts, 'Y-m-d' ),
			'location'          => sanitize_text_field( wp_unslash( $_POST['location'] ?? '' ) ),
			'presence_required' => (int) $m->presence_required,
			'calendar'          => (int) $m->calendar,
		);
		if ( FV_Test_Mode::is_on( $m ) ) {
			$wpdb->update( FV_DB::t( 'ballots' ), array( 'completed' => 1, 'special_data' => wp_json_encode( array( 'test' => 1, 'starts_at' => $starts ) ) ), array( 'id' => $b->id ) );
			FV_Admin::back( $back, __( 'Test mode: the next meeting was recorded but not created.', 'formal-voting' ) );
		}
		$nid = FV_Committees::create_meeting( $data, (int) $m->id );
		$carried = FV_Items::$carried;
		$has_approval = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'ballots' ) . " WHERE meeting_id = %d AND ballot_type = 'minutes' AND approves_meeting_id = %d", $nid, $m->id ) );
		// First item of the next meeting: approval of this meeting's minutes.
		$date_en = $m->starts_at ? FV_I18n::date( $m->starts_at, 'en' ) : '';
		$date_fr = $m->starts_at ? FV_I18n::date( $m->starts_at, 'fr' ) : '';
		if ( ! $has_approval ) $wpdb->insert( FV_DB::t( 'ballots' ), self::base_row( $nid, 1 ) + array(
			'ballot_type'         => 'minutes',
			'has_motion'          => 1,
			'approves_meeting_id' => $m->id,
			'title'               => 'Approval of the minutes of the previous meeting',
			'title_fr'            => 'Adoption du procès-verbal de la réunion précédente',
			'motion_text'         => 'THAT the minutes of the ' . $m->title . ( $date_en ? ' held on ' . $date_en : '' ) . ' be approved as circulated.',
			'motion_text_fr'      => 'QUE le procès-verbal de la réunion « ' . FV_I18n::meeting_title( $m, 'fr' ) . ' »' . ( $date_fr ? ' tenue le ' . $date_fr : '' ) . ' soit adopté tel que distribué.',
		) );
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'completed' => 1, 'next_meeting_id' => $nid, 'special_data' => '' ), array( 'id' => $b->id ) );
		FV_DB::audit( 'next_meeting_created', $title, $m->id, $b->id );
		$msg = __( 'The next meeting has been created.', 'formal-voting' );
		if ( $carried ) {
			/* translators: %d count */
			$msg .= ' ' . sprintf( _n( '%d item was carried forward to it.', '%d items were carried forward to it.', $carried, 'formal-voting' ), $carried );
		}
		$n   = FV_DB::meeting( $nid );
		if ( FV_Calendar::to_send( $n ) ) {
			$r    = FV_Calendar::sync( $n );
			$msg .= ' ' . ( is_wp_error( $r ) ? __( 'Events Calendar not updated:', 'formal-voting' ) . ' ' . $r->get_error_message() : __( 'It is on the Events Calendar.', 'formal-voting' ) );
		}
		FV_Admin::back( $back, $msg );
	}

	public static function do_next_tbd() {
		global $wpdb;
		$b = self::load( 'next_tbd' );
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'completed' => 1, 'special_data' => wp_json_encode( array( 'tbd' => 1 ) ) ), array( 'id' => $b->id ) );
		FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), __( 'Recorded: the date of the next meeting is to be determined.', 'formal-voting' ) );
	}

	public static function do_next_reset() {
		global $wpdb;
		$b = self::load( 'next_reset' );
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'completed' => 0, 'special_data' => '' ), array( 'id' => $b->id ) );
		FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), __( 'You can now schedule the next meeting.', 'formal-voting' ) );
	}
}
