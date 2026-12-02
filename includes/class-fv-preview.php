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
