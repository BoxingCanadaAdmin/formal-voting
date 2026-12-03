<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Test mode: rehearse a meeting, then erase everything as if it never happened.
 *
 * Turning test mode on takes a complete snapshot of the meeting: its status and current item,
 * every agenda item (text, mover/seconder, outcomes, notes…), attachments, attendance and guests,
 * contributions to the minutes, and any votes already recorded. "Reset" puts every one of those
 * back exactly as it was, deletes anything created during the test (amendments, items, guests,
 * PDF records, uploaded documents) and discards every vote cast during the test. It can be used
 * as many times as needed. While in test mode an "Approval of minutes" item never really approves
 * another meeting's minutes, and documents removed during the test are kept on disk so a reset
 * can bring them back.
 */
class FV_Test_Mode {

	/** Rows (SELECT *) of these tables are captured and restored. */
	const VOTE_TABLES = array( 'participation', 'votes', 'secret_votes' );

	public static function init() {
		foreach ( array( 'test_on', 'test_reset', 'test_off' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	public static function is_on( $m ) {
		return $m && ! empty( $m->test_mode );
	}

	/** Is this item part of a meeting in test mode? */
	public static function item_in_test( $ballot_id ) {
		$b = $ballot_id ? FV_DB::ballot( $ballot_id ) : null;
		return $b && self::is_on( FV_DB::meeting( $b->meeting_id ) );
	}

	/* ------------------------------------------------------------ snapshot */

	private static function rows( $table, $where_col, $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		return (array) $wpdb->get_results( 'SELECT * FROM ' . FV_DB::t( $table ) . ' WHERE ' . $where_col . ' IN (' . implode( ',', $ids ) . ')', ARRAY_A ); // phpcs:ignore -- ints only.
	}

	private static function ballot_ids( $mid ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'ballots' ) . ' WHERE meeting_id = %d', $mid ) ) );
	}

	private static function take( $m ) {
		$bids = self::ballot_ids( $m->id );
		$snap = array(
			'taken_at'     => FV_DB::now(),
			'meeting'      => array( 'status' => $m->status, 'current_item_id' => $m->current_item_id, 'agenda_published' => $m->agenda_published ),
			'ballots'      => self::rows( 'ballots', 'meeting_id', array( $m->id ) ),
			'attachments'  => self::rows( 'attachments', 'ballot_id', $bids ),
			'voters'       => self::rows( 'voters', 'meeting_id', array( $m->id ) ),
			'minute_notes' => self::rows( 'minute_notes', 'meeting_id', array( $m->id ) ),
			'item_suggestions' => self::rows( 'item_suggestions', 'meeting_id', array( $m->id ) ),
		);
		foreach ( self::VOTE_TABLES as $t ) {
			$snap[ $t ] = self::rows( $t, 'ballot_id', $bids );
		}
		return $snap;
	}

	public static function enable( $m ) {
		global $wpdb;
		if ( self::is_on( $m ) ) {
			return new WP_Error( 'fv_on', __( 'Test mode is already on.', 'formal-voting' ) );
		}
		$wpdb->update( FV_DB::t( 'meetings' ), array(
			'test_mode'       => 1,
			'test_started_at' => FV_DB::now(),
			'test_snapshot'   => wp_json_encode( self::take( $m ) ),
		), array( 'id' => $m->id ) );
		FV_DB::audit( 'test_mode_on', '', $m->id );
		return true;
	}

	/* --------------------------------------------------------------- reset */

	private static function unlink_record( $name ) {
		if ( $name ) {
			$p = FV_Install::records_dir() . '/' . basename( $name );
			if ( file_exists( $p ) ) {
				wp_delete_file( $p );
			}
		}
	}

	private static function unlink_document( $name ) {
		if ( $name ) {
			$p = FV_Attachments::dir() . '/' . basename( $name );
			if ( file_exists( $p ) ) {
				wp_delete_file( $p );
			}
		}
	}

	/** Put the meeting back exactly as it was when test mode was turned on. */
	public static function reset( $m ) {
		global $wpdb;
		$snap = json_decode( (string) $m->test_snapshot, true );
		if ( ! self::is_on( $m ) || ! is_array( $snap ) ) {
			return new WP_Error( 'fv_off', __( 'This meeting is not in test mode.', 'formal-voting' ) );
		}
		$snap_bids = array_map( 'intval', wp_list_pluck( $snap['ballots'], 'id' ) );
		$now_bids  = self::ballot_ids( $m->id );
		$all_bids  = array_values( array_unique( array_merge( $snap_bids, $now_bids ) ) );

		// Votes: discard everything, then restore what existed before the test.
		foreach ( self::VOTE_TABLES as $t ) {
			if ( $all_bids ) {
				$wpdb->query( 'DELETE FROM ' . FV_DB::t( $t ) . ' WHERE ballot_id IN (' . implode( ',', $all_bids ) . ')' ); // phpcs:ignore -- ints only.
			}
			foreach ( (array) ( $snap[ $t ] ?? array() ) as $row ) {
				$wpdb->replace( FV_DB::t( $t ), $row );
			}
		}

		// PDF records created during the test.
		$keep_records = array_filter( wp_list_pluck( $snap['ballots'], 'record_file' ) );
		foreach ( self::rows( 'ballots', 'meeting_id', array( $m->id ) ) as $row ) {
			if ( ! empty( $row['record_file'] ) && ! in_array( $row['record_file'], $keep_records, true ) ) {
				self::unlink_record( $row['record_file'] );
			}
		}

		// Attachments: remove those added during the test, bring back those removed.
		$snap_att  = array();
		$keep_docs = array();
		foreach ( (array) $snap['attachments'] as $row ) {
			$snap_att[ (int) $row['id'] ] = $row;
			if ( 'file' === $row['kind'] && $row['file'] ) {
				$keep_docs[] = $row['file'];
			}
		}
		foreach ( self::rows( 'attachments', 'ballot_id', $all_bids ) as $row ) {
			if ( ! isset( $snap_att[ (int) $row['id'] ] ) ) {
				if ( 'file' === $row['kind'] && ! in_array( $row['file'], $keep_docs, true ) ) {
					self::unlink_document( $row['file'] );
				}
				$wpdb->delete( FV_DB::t( 'attachments' ), array( 'id' => $row['id'] ) );
			}
		}
		foreach ( $snap_att as $row ) {
			if ( 'file' === $row['kind'] && ! file_exists( FV_Attachments::dir() . '/' . basename( $row['file'] ) ) ) {
				continue; // Document no longer on disk: cannot be restored.
			}
			$wpdb->replace( FV_DB::t( 'attachments' ), $row );
		}

		// Agenda items: delete those created during the test, restore every original row.
		foreach ( array_diff( $now_bids, $snap_bids ) as $gone ) {
			$wpdb->delete( FV_DB::t( 'ballots' ), array( 'id' => $gone ) );
		}
		foreach ( (array) $snap['ballots'] as $row ) {
			$wpdb->replace( FV_DB::t( 'ballots' ), $row );
		}

		// Attendance and guests.
		$snap_vids = array_map( 'intval', wp_list_pluck( $snap['voters'], 'id' ) );
		foreach ( self::rows( 'voters', 'meeting_id', array( $m->id ) ) as $row ) {
			if ( ! in_array( (int) $row['id'], $snap_vids, true ) ) {
				FV_Auth::revoke_voter( (int) $row['id'] );
				$wpdb->delete( FV_DB::t( 'voters' ), array( 'id' => $row['id'] ) );
			}
		}
		foreach ( (array) $snap['voters'] as $row ) {
			$wpdb->replace( FV_DB::t( 'voters' ), $row );
		}

		// Contributions to the minutes.
		$wpdb->delete( FV_DB::t( 'minute_notes' ), array( 'meeting_id' => $m->id ) );
		foreach ( (array) $snap['minute_notes'] as $row ) {
			$wpdb->replace( FV_DB::t( 'minute_notes' ), $row );
		}

		// Agenda suggestions.
		$wpdb->delete( FV_DB::t( 'item_suggestions' ), array( 'meeting_id' => $m->id ) );
		foreach ( (array) ( $snap['item_suggestions'] ?? array() ) as $row ) {
			$wpdb->replace( FV_DB::t( 'item_suggestions' ), $row );
		}

		// The meeting itself.
		$wpdb->update( FV_DB::t( 'meetings' ), array(
			'status'           => $snap['meeting']['status'],
			'current_item_id'  => $snap['meeting']['current_item_id'],
			'agenda_published' => $snap['meeting']['agenda_published'],
		), array( 'id' => $m->id ) );

		FV_DB::audit( 'test_mode_reset', 'restored to ' . $snap['taken_at'], $m->id );
		return true;
	}

	/** Leave test mode, either erasing the test ($reset) or keeping what happened as real. */
	public static function disable( $m, $reset ) {
		global $wpdb;
		if ( ! self::is_on( $m ) ) {
			return new WP_Error( 'fv_off', __( 'This meeting is not in test mode.', 'formal-voting' ) );
		}
		if ( ! $reset && ! FV_Preview::remove_test_voter( $m->id, true ) ) {
			return new WP_Error( 'fv_testvoter', __( 'The test voter has voted in this meeting, so what happened cannot be kept as the real record. Use "Reset and end test mode", or cancel the test voter\'s votes first.', 'formal-voting' ) );
		}
		if ( $reset ) {
			$r = self::reset( $m );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			FV_Preview::remove_test_voter( $m->id, false );
		} else {
			// Keeping the results: documents removed during the test can now really go.
			$snap = json_decode( (string) $m->test_snapshot, true );
			$now  = wp_list_pluck( self::rows( 'attachments', 'ballot_id', self::ballot_ids( $m->id ) ), 'file' );
			foreach ( (array) ( $snap['attachments'] ?? array() ) as $row ) {
				if ( 'file' === $row['kind'] && ! in_array( $row['file'], $now, true ) ) {
					self::unlink_document( $row['file'] );
				}
			}
		}
		$wpdb->update( FV_DB::t( 'meetings' ), array( 'test_mode' => 0, 'test_snapshot' => null, 'test_started_at' => null ), array( 'id' => $m->id ) );
		FV_DB::audit( $reset ? 'test_mode_off_reset' : 'test_mode_off_kept', '', $m->id );
		return true;
	}

	/* ------------------------------------------------------------------ UI */

	/** Banner and controls on the meeting screen. */
	public static function admin_meeting_box( $m ) {
		if ( ! self::is_on( $m ) ) {
			FV_Admin::form_open( 'test_on', array( 'meeting_id' => $m->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( "Turn on test mode?\n\nA snapshot of the meeting is taken now. You can then rehearse — open votes, record outcomes, add amendments, notes, guests — and Reset puts everything back exactly as it is now.\n\nThe meeting page shows a TEST MODE banner while it is on.", 'formal-voting' ) ) . '\');"' );
			echo '<button class="button fv-test-btn" title="' . esc_attr__( 'Rehearse this meeting: everything done from now on can be erased with Reset.', 'formal-voting' ) . '">&#129514; ' . esc_html__( 'Turn on test mode', 'formal-voting' ) . '</button></form> ';
			return;
		}
		echo '<div class="fv-test-banner"><p><strong>' . esc_html__( 'TEST MODE', 'formal-voting' ) . '</strong> — ';
		/* translators: %s date/time */
		echo esc_html( sprintf( __( 'snapshot taken %s. Everything done in this meeting since then — votes, outcomes, amendments and items added, edits to the agenda, notes, contributions to the minutes, attendance and guests — can be erased.', 'formal-voting' ), FV_DB::local( $m->test_started_at ) ) ) . '</p><p>';
		FV_Admin::form_open( 'test_reset', array( 'meeting_id' => $m->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Reset the meeting to the snapshot? Every vote, outcome, note and change made since test mode was turned on will be permanently erased. Test mode stays on.', 'formal-voting' ) ) . '\');"' );
		echo '<button class="button button-primary">' . esc_html__( 'Reset meeting to before the test', 'formal-voting' ) . '</button></form> ';
		if ( '' !== ( $tv = FV_Preview::test_url( $m ) ) ) {
			printf( '<a class="button fv-testvoter-btn" href="%s" target="_blank" rel="noopener" title="%s">&#128499; %s</a> ', esc_url( $tv ), esc_attr__( 'Opens the meeting page in a new tab as a test voting member who is present. Votes, movers and notes made there really count in the test, and Reset erases them.', 'formal-voting' ), esc_html__( 'Vote as the test voter', 'formal-voting' ) );
		}
		FV_Admin::form_open( 'test_off', array( 'meeting_id' => $m->id, 'reset' => 1 ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Reset the meeting to the snapshot AND turn test mode off? The meeting will be ready to run for real, as if the test never happened.', 'formal-voting' ) ) . '\');"' );
		echo '<button class="button">' . esc_html__( 'Reset and end test mode', 'formal-voting' ) . '</button></form> ';
		FV_Admin::form_open( 'test_off', array( 'meeting_id' => $m->id, 'reset' => 0 ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'End test mode and KEEP everything that happened as the real record of the meeting? It can no longer be reset.', 'formal-voting' ) ) . '\');"' );
		echo '<button class="button-link">' . esc_html__( 'End test mode and keep what happened', 'formal-voting' ) . '</button></form>';
		echo '</p></div>';
	}

	/** Short banner on item screens. */
	public static function admin_item_banner( $m ) {
		if ( self::is_on( $m ) ) {
			echo '<div class="fv-test-banner fv-test-banner-small"><p><strong>' . esc_html__( 'TEST MODE', 'formal-voting' ) . '</strong> — ' . esc_html__( 'everything here can be erased with Reset on the meeting screen.', 'formal-voting' ) . ' <a href="' . esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ) . '">' . esc_html__( 'Meeting screen', 'formal-voting' ) . '</a></p></div>';
		}
	}

	/* ------------------------------------------------------------ handlers */

	private static function load( $action ) {
		FV_Admin::guard( $action );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		return $m;
	}

	public static function do_test_on() {
		$m = self::load( 'test_on' );
		$r = self::enable( $m );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), is_wp_error( $r ) ? $r->get_error_message() : __( 'Test mode is on. Rehearse freely: Reset puts the meeting back as it is now.', 'formal-voting' ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_test_reset() {
		$m = self::load( 'test_reset' );
		$r = self::reset( $m );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), is_wp_error( $r ) ? $r->get_error_message() : __( 'Meeting reset: everything since test mode was turned on has been erased. Test mode is still on.', 'formal-voting' ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_test_off() {
		$m     = self::load( 'test_off' );
		$reset = ! empty( $_POST['reset'] );
		$r     = self::disable( $m, $reset );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), is_wp_error( $r ) ? $r->get_error_message() : ( $reset ? __( 'Meeting reset and test mode ended. The meeting is ready to run for real.', 'formal-voting' ) : __( 'Test mode ended. What happened during the test is now the record of the meeting.', 'formal-voting' ) ), is_wp_error( $r ) ? 'error' : 'success' );
	}
}
