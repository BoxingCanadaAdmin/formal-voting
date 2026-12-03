<?php
/**
 * "View as a voting member": the meeting page as a typical voting member who is present sees it, for chairs,
 * secretaries and administrators (?fv_preview=1, opened in a new tab from the meeting screen).
 * Nothing can be done from a preview: every button is disabled and the page's actions are refused.
 */
defined( 'ABSPATH' ) || exit;

class FV_Preview {

	/** Is this request a member preview of this meeting by someone who manages it? */
	public static function active( $meeting_id ) {
		if ( empty( $_GET['fv_preview'] ) || ! is_user_logged_in() ) { // phpcs:ignore
			return false;
		}
		$m = FV_DB::meeting( (int) $meeting_id );
		return $m && $m->committee_id && FV_Perm::can_edit( (int) $m->committee_id );
	}

	/** A stand-in voting member, present, belonging to no province. Never saved. */
	public static function voter( $meeting_id ) {
		return (object) array(
			'id'              => 0,
			'meeting_id'      => (int) $meeting_id,
			'email'           => '',
			'name'            => FV_I18n::t( 'pv_name' ),
			'province'        => '',
			'weight_override' => null,
			'invited_at'      => null,
			'member_id'       => 0,
			'kind'            => 'member',
			'role'            => 'member',
			'present'         => 1,
			'present_at'      => current_time( 'mysql' ),
			'ics_sent'        => 0,
			'fv_preview'      => true,
		);
	}

	/* ------------------------------------------------------------------ test voter */

	const TEST_EMAIL = 'test-voter@fv-test.invalid';

	/** Acting as the test voter (?fv_test=1) in a meeting that is in test mode, by someone who manages it. */
	public static function test_active( $meeting_id ) {
		if ( empty( $_GET['fv_test'] ) || ! is_user_logged_in() ) { // phpcs:ignore
			return false;
		}
		$m = FV_DB::meeting( (int) $meeting_id );
		return $m && $m->committee_id && FV_Test_Mode::is_on( $m ) && FV_Perm::can_edit( (int) $m->committee_id );
	}

	/** The meeting's test voter: a real voting member row, present, that exists only while test mode is on. */
	public static function test_voter( $meeting_id ) {
		global $wpdb;
		$t   = FV_DB::t( 'voters' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE meeting_id = %d AND email = %s", $meeting_id, self::TEST_EMAIL ) ); // phpcs:ignore
		if ( ! $row ) {
			$wpdb->insert( $t, array(
				'meeting_id' => (int) $meeting_id,
				'email'      => self::TEST_EMAIL,
				'name'       => FV_I18n::t( 'tv_name' ),
				'province'   => '',
				'kind'       => 'member',
				'role'       => 'member',
				'present'    => 1,
				'present_at' => current_time( 'mysql' ),
			) );
			$row = FV_DB::voter( (int) $wpdb->insert_id );
		} elseif ( ! (int) $row->present ) {
			$wpdb->update( $t, array( 'present' => 1, 'present_at' => current_time( 'mysql' ) ), array( 'id' => $row->id ) );
			$row = FV_DB::voter( (int) $row->id );
		}
		return $row;
	}

	public static function is_test_voter( $voter ) {
		return $voter && self::TEST_EMAIL === $voter->email;
	}

	/** Remove the test voter when test mode ends. Refuses (returns false) if it voted and the results are being kept. */
	public static function remove_test_voter( $meeting_id, $keeping ) {
		global $wpdb;
		$t   = FV_DB::t( 'voters' );
		$vid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE meeting_id = %d AND email = %s", $meeting_id, self::TEST_EMAIL ) ); // phpcs:ignore
		if ( ! $vid ) {
			return true;
		}
		$voted = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . FV_DB::t( 'participation' ) . ' WHERE voter_id = %d LIMIT 1', $vid ) );
		if ( $voted && $keeping ) {
			return false;
		}
		FV_Auth::revoke_voter( $vid );
		$wpdb->delete( $t, array( 'id' => $vid ) );
		return true;
	}

	/** Link that opens the meeting page as the test voter, or ''. */
	public static function test_url( $m ) {
		$u = self::url( $m );
		return '' === $u ? '' : str_replace( 'fv_preview=1', 'fv_test=1', $u );
	}

	/** Banner on the meeting page while acting as the test voter. */
	public static function test_banner() {
		$close = remove_query_arg( array( 'fv_test', 'fv_msg' ) );
		echo '<div class="fv-preview-banner fv-testvoter-banner" role="note"><strong>' . esc_html( FV_I18n::t( 'tv_title' ) ) . '</strong> ' . esc_html( FV_I18n::t( 'tv_text' ) ) . ' <a href="' . esc_url( $close ) . '">' . esc_html( FV_I18n::t( 'tv_close' ) ) . '</a></div>';
	}

	public static function is_preview_voter( $voter ) {
		return $voter && ! empty( $voter->fv_preview );
	}

	/** Link to open the preview of a meeting (its committee page), or '' when the committee has no page. */
	public static function url( $m ) {
		$c = $m->committee_id ? FV_Committees::get( (int) $m->committee_id ) : null;
		if ( ! $c || ! $c->page_id || ! get_post_status( $c->page_id ) ) {
			return '';
		}
		return add_query_arg( array( 'fv_meeting' => (int) $m->id, 'fv_preview' => 1 ), get_permalink( $c->page_id ) ) . '#fv';
	}

	/** Banner at the top of the previewed meeting, and the script that disables every control in it. */
	public static function banner() {
		$close = remove_query_arg( array( 'fv_preview', 'fv_msg' ) );
		echo '<div class="fv-preview-banner" role="note"><strong>' . esc_html( FV_I18n::t( 'pv_title' ) ) . '</strong> ' . esc_html( FV_I18n::t( 'pv_text' ) ) . ' <a href="' . esc_url( $close ) . '">' . esc_html( FV_I18n::t( 'pv_close' ) ) . '</a></div>';
		echo '<script>document.addEventListener("DOMContentLoaded",function(){var r=document.getElementById("fv");if(!r){return;}r.classList.add("fv-previewing");r.querySelectorAll(".fv-ballot form button,.fv-ballot form input,.fv-ballot form textarea,.fv-ballot form select,form.fv-mover-form button,.fv-suggest button,.fv-add-min").forEach(function(e){e.setAttribute("disabled","disabled");e.setAttribute("aria-disabled","true");e.setAttribute("tabindex","-1");});r.addEventListener("submit",function(e){if(e.target.closest(".fv-ballot,.fv-suggest,.fv-minutes-box")||e.target.querySelector("input[name=fv_action]")){e.preventDefault();}},true);});</script>';
	}
}
