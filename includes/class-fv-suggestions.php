<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agenda item suggestions from committee members.
 *
 * When the committee allows it ("Members can suggest agenda items", on by default), every member of
 * the committee — voting or non-voting — who is signed in on a meeting's page can suggest an item:
 * a title, an explanation, the kind of item and, for a motion, the proposed wording. The chair and
 * secretary are emailed, and the suggestion appears on the meeting's admin screen, where it can be
 * edited (English and French) and added to the agenda as a draft item, or declined with a reply.
 * The member sees what became of the suggestion on the meeting page.
 */
class FV_Suggestions {

	public static function init() {
		foreach ( array( 'sugg_accept', 'sugg_decline', 'sugg_reopen', 'sugg_delete' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	public static function kinds() {
		return array(
			'discussion' => array( 'en' => 'Discussion', 'fr' => 'Discussion' ),
			'motion'     => array( 'en' => 'Motion', 'fr' => 'Proposition' ),
			'report'     => array( 'en' => 'Report', 'fr' => 'Rapport' ),
		);
	}

	/* ---------------------------------------------------------------- data */

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'item_suggestions' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	public static function for_meeting( $mid ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'item_suggestions' ) . " WHERE meeting_id = %d ORDER BY FIELD(status,'pending','accepted','declined'), id", $mid ) ); // phpcs:ignore
	}

	public static function pending_count( $mid ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'item_suggestions' ) . " WHERE meeting_id = %d AND status = 'pending'", $mid ) ); // phpcs:ignore
	}

	/** Is this roster entry a member of the committee who may suggest items for this meeting? */
	public static function can_suggest( $m, $voter ) {
		if ( ! $voter || (int) $voter->meeting_id !== (int) $m->id || empty( $voter->member_id ) || 'adjourned' === $m->status ) {
			return false;
		}
		$c = FV_Committees::for_meeting( $m );
		return $c && ! empty( $c->suggestions );
	}

	public static function add( $m, $voter, $post, $lang ) {
		global $wpdb;
		if ( ! self::can_suggest( $m, $voter ) ) {
			return new WP_Error( 'fv_closed', 'closed' );
		}
		$title = trim( sanitize_text_field( $post['fv_sg_title'] ?? '' ) );
		if ( '' === $title ) {
			return new WP_Error( 'fv_empty', 'empty' );
		}
		$kind = sanitize_key( $post['fv_sg_kind'] ?? 'discussion' );
		$kind = isset( self::kinds()[ $kind ] ) ? $kind : 'discussion';
		$url  = esc_url_raw( trim( (string) ( $post['fv_sg_url'] ?? '' ) ), array( 'http', 'https' ) );
		$now  = FV_DB::now();
		$wpdb->insert( FV_DB::t( 'item_suggestions' ), array(
			'meeting_id'   => $m->id,
			'voter_id'     => $voter->id,
			'author_name'  => (string) ( $voter->name ? $voter->name : $voter->email ),
			'author_email' => (string) $voter->email,
			'lang'         => 'fr' === $lang ? 'fr' : 'en',
			'kind'         => $kind,
			'title'        => mb_substr( $title, 0, 250 ),
			'body'         => mb_substr( trim( sanitize_textarea_field( $post['fv_sg_body'] ?? '' ) ), 0, 5000 ),
			'motion_text'  => 'motion' === $kind ? mb_substr( trim( sanitize_textarea_field( $post['fv_sg_motion'] ?? '' ) ), 0, 3000 ) : '',
			'url'          => $url,
			'status'       => 'pending',
			'created_at'   => $now,
			'updated_at'   => $now,
		) );
		$id = (int) $wpdb->insert_id;
		FV_DB::audit( 'item_suggested', $title, $m->id );
		self::notify( $m, self::get( $id ) );
		return $id;
	}

	/** Email the committee's chair(s) and secretary(ies). */
	private static function notify( $m, $s ) {
		$c = FV_Committees::for_meeting( $m );
		if ( ! $c ) {
			return;
		}
		$to = array();
		foreach ( FV_Committees::members( $c->id ) as $mem ) {
			if ( in_array( $mem->role, array( 'chair', 'secretary' ), true ) && is_email( $mem->email ) ) {
				$to[] = $mem->email;
			}
		}
		if ( ! $to ) {
			return;
		}
		$link = FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) . '#fv-sugg';
		/* translators: 1 meeting */
		$subject = sprintf( 'Agenda item suggested for %s / Point suggéré à l’ordre du jour', $m->title );
		$body    = sprintf( "%1\$s suggested an agenda item for %2\$s:\n\n%4\$s\n\n%5\$s\n\nReview it:\n%6\$s\n\n—\n\n%1\$s a suggéré un point à l’ordre du jour pour %3\$s :\n\n%4\$s\n\n%5\$s\n\nExaminez la suggestion :\n%7\$s\n", $s->author_name, FV_I18n::meeting_title( $m, 'en' ), FV_I18n::meeting_title( $m, 'fr' ), $s->title, $s->body, $link, add_query_arg( 'lang', 'fr', $link ) );
		wp_mail( array_unique( $to ), $subject, $body );
	}

	/* ------------------------------------------------------------ meeting page */

	public static function render_front( $m, $voter ) {
		if ( ! self::can_suggest( $m, $voter ) && ! $voter ) {
			return '';
		}
		global $wpdb;
		$mine = $voter ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'item_suggestions' ) . ' WHERE meeting_id = %d AND voter_id = %d ORDER BY id', $m->id, $voter->id ) ) : array(); // phpcs:ignore
		$can  = self::can_suggest( $m, $voter );
		if ( ! $mine && ! $can ) {
			return '';
		}
		$out = '<div class="fv-card fv-sugg" id="fv-sugg"><h3>' . esc_html( FV_I18n::t( 'sg_h' ) ) . '</h3>';
		foreach ( $mine as $s ) {
			$st   = array( 'pending' => 'sg_pending', 'accepted' => 'sg_accepted', 'declined' => 'sg_declined' )[ $s->status ] ?? 'sg_pending';
			$out .= '<div class="fv-minutes-mine"><span class="fv-badge">' . esc_html( FV_I18n::t( $st ) ) . '</span> <strong>' . esc_html( $s->title ) . '</strong>' . ( $s->reply ? '<p>' . esc_html( $s->reply ) . '</p>' : '' ) . '</div>';
		}
		if ( $can ) {
			$kinds = '';
			foreach ( self::kinds() as $k => $l ) {
				$kinds .= '<option value="' . esc_attr( $k ) . '">' . esc_html( $l[ FV_I18n::lang() ] ) . '</option>';
			}
			$out .= '<details class="fv-suggest"' . ( $mine ? '' : '' ) . '><summary><span class="fv-suggest-btn">+ ' . esc_html( FV_I18n::t( 'sg_btn_open' ) ) . '</span></summary>';
			$out .= '<form method="post" action="' . esc_url( remove_query_arg( array( 'fv_msg' ) ) ) . '#fv-sugg" class="fv-sugg-form">';
			$out .= '<input type="hidden" name="fv_action" value="suggest_item"><input type="hidden" name="fv_meeting" value="' . esc_attr( $m->id ) . '">' . wp_nonce_field( 'fv_suggest_item_' . $m->id, '_fv_nonce', true, false );
			$out .= '<label>' . esc_html( FV_I18n::t( 'sg_title' ) ) . '<input type="text" name="fv_sg_title" maxlength="250" required class="fv-hold-input"></label>';
			$out .= '<label>' . esc_html( FV_I18n::t( 'sg_kind' ) ) . ' <select name="fv_sg_kind">' . $kinds . '</select></label>';
			$out .= '<label>' . esc_html( FV_I18n::t( 'sg_body' ) ) . '<textarea class="fv-hold" name="fv_sg_body" rows="4" maxlength="5000"></textarea></label>';
			$out .= '<label class="fv-sg-motion" hidden>' . esc_html( FV_I18n::t( 'sg_motion' ) ) . '<textarea class="fv-hold" name="fv_sg_motion" rows="3" maxlength="3000" placeholder="' . esc_attr( FV_I18n::t( 'sg_motion_ph' ) ) . '"></textarea></label>';
			$out .= '<label>' . esc_html( FV_I18n::t( 'sg_url' ) ) . '<input type="url" name="fv_sg_url" placeholder="https://"></label>';
			$out .= '<p class="fv-meta">' . esc_html( FV_I18n::t( 'sg_help' ) ) . '</p><button type="submit" class="fv-btn fv-btn-small">' . esc_html( FV_I18n::t( 'sg_submit' ) ) . '</button></form></details>';
			$out .= "<script>(function(){var f=document.querySelector('.fv-sugg-form');if(!f){return;}var k=f.querySelector('[name=fv_sg_kind]'),m=f.querySelector('.fv-sg-motion');function s(){m.hidden=k.value!=='motion';}k.addEventListener('change',s);s();})();</script>";
		}
		return $out . '</div>';
	}

	/* ---------------------------------------------------------------- admin */

	public static function admin_panel( $m ) {
		$all = self::for_meeting( $m->id );
		$c   = FV_Committees::for_meeting( $m );
		$pending = count( array_filter( $all, function ( $s ) { return 'pending' === $s->status; } ) );
		echo '<div class="fv-panel fv-sugg-admin" id="fv-sugg"><h2>' . esc_html__( 'Suggested agenda items', 'formal-voting' ) . ( $pending ? ' <span class="fv-badge fv-badge-pending">' . esc_html( sprintf( _n( '%d to review', '%d to review', $pending, 'formal-voting' ), $pending ) ) . '</span>' : '' ) . '</h2>';
		if ( $c && empty( $c->suggestions ) ) {
			echo '<p class="description">' . esc_html__( 'Members cannot suggest agenda items for this committee (Committee settings › Agenda suggestions).', 'formal-voting' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Committee members can suggest items from the meeting page while it is not adjourned; chairs and secretaries are emailed. "Add to the agenda" creates a draft item (above the standing items) that you can then edit like any other.', 'formal-voting' ) . '</p>';
		}
		if ( ! $all ) {
			echo '<p><em>' . esc_html__( 'No suggestions yet.', 'formal-voting' ) . '</em></p></div>';
			return;
		}
		foreach ( $all as $s ) {
			$kind = self::kinds()[ $s->kind ][ FV_I18n::screens_in_french() ? 'fr' : 'en' ] ?? $s->kind;
			echo '<div class="fv-mnote fv-mnote-' . esc_attr( 'accepted' === $s->status ? 'approved' : $s->status ) . '">';
			/* translators: 1 author 2 date */
			echo '<p class="fv-mnote-meta"><span class="fv-badge fv-mnote-st-' . esc_attr( 'accepted' === $s->status ? 'approved' : $s->status ) . '">' . esc_html( array( 'pending' => __( 'To review', 'formal-voting' ), 'accepted' => __( 'Added to the agenda', 'formal-voting' ), 'declined' => __( 'Declined', 'formal-voting' ) )[ $s->status ] ?? $s->status ) . '</span> ' . esc_html( sprintf( __( 'From %1\$s · %2\$s', 'formal-voting' ), $s->author_name, FV_DB::local( $s->created_at ) ) ) . ' · ' . esc_html( $kind ) . '</p>';
			if ( 'accepted' === $s->status && $s->ballot_id && FV_DB::ballot( (int) $s->ballot_id ) ) {
				echo '<p><strong>' . esc_html( $s->title ) . '</strong> — <a href="' . esc_url( FV_Admin::url( array( 'view' => 'item', 'id' => (int) $s->ballot_id ) ) ) . '">' . esc_html__( 'open the agenda item', 'formal-voting' ) . '</a></p></div>';
				continue;
			}
			$fr_title = 'fr' === $s->lang ? $s->title : '';
			$en_title = 'fr' === $s->lang ? '' : $s->title;
			$fr_body  = 'fr' === $s->lang ? $s->body : '';
			$en_body  = 'fr' === $s->lang ? '' : $s->body;
			$fr_mot   = 'fr' === $s->lang ? $s->motion_text : '';
			$en_mot   = 'fr' === $s->lang ? '' : $s->motion_text;
			if ( 'declined' === $s->status ) {
				echo '<p><strong>' . esc_html( $s->title ) . '</strong>' . ( $s->reply ? '<br><span class="description">' . esc_html__( 'Reply:', 'formal-voting' ) . ' ' . esc_html( $s->reply ) . '</span>' : '' ) . '</p>';
				FV_Admin::form_open( 'sugg_reopen', array( 'sugg_id' => $s->id, 'meeting_id' => $m->id ), 'class="fv-inline"' );
				echo '<button class="button button-small">' . esc_html__( 'Reconsider', 'formal-voting' ) . '</button></form> ';
			} else {
				FV_Admin::form_open( 'sugg_accept', array( 'sugg_id' => $s->id, 'meeting_id' => $m->id ) );
				echo '<div class="fv-bi"><input type="text" name="title" value="' . esc_attr( $en_title ) . '" placeholder="' . esc_attr__( 'Title (English)', 'formal-voting' ) . '"><input type="text" name="title_fr" lang="fr" value="' . esc_attr( $fr_title ) . '" placeholder="Titre (français)"></div>';
				echo '<div class="fv-bi"><textarea class="fv-hold" name="description" rows="3" placeholder="' . esc_attr__( 'Explanation (English)', 'formal-voting' ) . '">' . esc_textarea( $en_body ) . '</textarea><textarea class="fv-hold" name="description_fr" lang="fr" rows="3" placeholder="Explication (français)">' . esc_textarea( $fr_body ) . '</textarea></div>';
				echo '<p><label>' . esc_html__( 'Item type', 'formal-voting' ) . ' <select name="kind">';
				foreach ( self::kinds() as $k => $l ) {
					echo '<option value="' . esc_attr( $k ) . '"' . selected( $s->kind, $k, false ) . '>' . esc_html( $l[ FV_I18n::screens_in_french() ? 'fr' : 'en' ] ) . '</option>';
				}
				echo '</select></label></p>';
				echo '<div class="fv-bi"><textarea class="fv-hold" name="motion_text" rows="2" placeholder="' . esc_attr__( 'Proposed motion (English) — for a motion', 'formal-voting' ) . '">' . esc_textarea( $en_mot ) . '</textarea><textarea class="fv-hold" name="motion_text_fr" lang="fr" rows="2" placeholder="Proposition (français)">' . esc_textarea( $fr_mot ) . '</textarea></div>';
				if ( $s->url ) {
					echo '<p class="description">' . esc_html__( 'Link provided:', 'formal-voting' ) . ' <a href="' . esc_url( $s->url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $s->url ) . '</a> ' . esc_html__( '(added to the item as an attachment)', 'formal-voting' ) . '</p>';
				}
				echo '<p><button class="button button-primary">' . esc_html__( 'Add to the agenda', 'formal-voting' ) . '</button></p></form>';
				FV_Admin::form_open( 'sugg_decline', array( 'sugg_id' => $s->id, 'meeting_id' => $m->id ), 'class="fv-sugg-decline"' );
				echo '<input type="text" name="reply" class="regular-text" placeholder="' . esc_attr__( 'Reply to the member (optional)', 'formal-voting' ) . '"> <button class="button">' . esc_html__( 'Decline', 'formal-voting' ) . '</button></form>';
			}
			FV_Admin::form_open( 'sugg_delete', array( 'sugg_id' => $s->id, 'meeting_id' => $m->id ), 'class="fv-inline fv-mnote-del" onsubmit="return confirm(\'' . esc_js( __( 'Delete this suggestion permanently?', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button-link button-link-delete">' . esc_html__( 'Delete', 'formal-voting' ) . '</button></form>';
			echo '</div>';
		}
		echo '</div>';
	}

	/* ------------------------------------------------------------ handlers */

	private static function load( $action ) {
		FV_Admin::guard( $action );
		$s = self::get( absint( $_POST['sugg_id'] ?? 0 ) );
		if ( ! $s || (int) $s->meeting_id !== absint( $_POST['meeting_id'] ?? 0 ) ) {
			FV_Admin::back( array(), __( 'Suggestion not found.', 'formal-voting' ), 'error' );
		}
		return $s;
	}

	private static function set( $s, $data ) {
		global $wpdb;
		$wpdb->update( FV_DB::t( 'item_suggestions' ), $data + array( 'updated_at' => FV_DB::now(), 'reviewed_by' => get_current_user_id() ), array( 'id' => $s->id ) );
	}

	public static function do_sugg_accept() {
		global $wpdb;
		$s    = self::load( 'sugg_accept' );
		$back = array( 'view' => 'meeting', 'id' => $s->meeting_id );
		$m    = FV_DB::meeting( $s->meeting_id );
		if ( 'adjourned' === $m->status ) {
			FV_Admin::back( $back, __( 'This meeting has been adjourned.', 'formal-voting' ), 'error' );
		}
		$tx    = function ( $f ) {
			return trim( sanitize_textarea_field( wp_unslash( $_POST[ $f ] ?? '' ) ) );
		};
		$title = trim( sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ) );
		$tfr   = trim( sanitize_text_field( wp_unslash( $_POST['title_fr'] ?? '' ) ) );
		if ( '' === $title && '' === $tfr ) {
			FV_Admin::back( $back, __( 'The item needs a title.', 'formal-voting' ), 'error' );
		}
		$kind = sanitize_key( $_POST['kind'] ?? 'discussion' );
		$kind = isset( self::kinds()[ $kind ] ) ? $kind : 'discussion';
		$mot  = $tx( 'motion_text' );
		$motf = $tx( 'motion_text_fr' );
		if ( 'motion' === $kind && '' === $mot && '' === $motf ) {
			FV_Admin::back( $back, __( 'A motion needs its proposed wording.', 'formal-voting' ), 'error' );
		}
		$max = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(sort_order) FROM ' . FV_DB::t( 'ballots' ) . " WHERE meeting_id = %d AND parent_id IS NULL AND special = ''", $m->id ) );
		$wpdb->insert( FV_DB::t( 'ballots' ), array(
			'meeting_id'     => $m->id,
			'ballot_type'    => $kind,
			'has_motion'     => 'motion' === $kind ? 1 : 0,
			'title'          => '' !== $title ? $title : $tfr,
			'title_fr'       => $tfr,
			'description'    => $tx( 'description' ),
			'description_fr' => $tx( 'description_fr' ),
			'motion_text'    => 'motion' === $kind ? ( '' !== $mot ? $mot : $motf ) : '',
			'motion_text_fr' => 'motion' === $kind ? $motf : '',
			'options'        => '[]',
			'options_fr'     => '[]',
			'max_choices'    => 1,
			'pass_rule'      => 'majority',
			'weighting'      => 'equal',
			'secrecy'        => 'recorded',
			'status'         => 'draft',
			'sort_order'     => $max + 10,
			/* translators: %s name */
			'notes'          => sprintf( 'Suggested by %s.', $s->author_name ),
		) );
		$bid = (int) $wpdb->insert_id;
		if ( $s->url ) {
			FV_Attachments::add_link( FV_DB::ballot( $bid ), $s->url, '', '', '' );
		}
		self::set( $s, array( 'status' => 'accepted', 'ballot_id' => $bid ) );
		FV_DB::audit( 'suggestion_accepted', $title, $m->id, $bid );
		FV_Admin::back( array( 'view' => 'item', 'id' => $bid ), __( 'Added to the agenda as a draft item. Edit it as needed (mover, seconder, vote settings…).', 'formal-voting' ) );
	}

	public static function do_sugg_decline() {
		$s = self::load( 'sugg_decline' );
		self::set( $s, array( 'status' => 'declined', 'reply' => mb_substr( sanitize_text_field( wp_unslash( $_POST['reply'] ?? '' ) ), 0, 500 ) ) );
		FV_DB::audit( 'suggestion_declined', $s->title, $s->meeting_id );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $s->meeting_id ), __( 'Suggestion declined. The member sees it as not added, with your reply.', 'formal-voting' ) );
	}

	public static function do_sugg_reopen() {
		$s = self::load( 'sugg_reopen' );
		self::set( $s, array( 'status' => 'pending', 'reply' => '' ) );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $s->meeting_id ), __( 'The suggestion is back to review.', 'formal-voting' ) );
	}

	public static function do_sugg_delete() {
		global $wpdb;
		$s = self::load( 'sugg_delete' );
		$wpdb->delete( FV_DB::t( 'item_suggestions' ), array( 'id' => $s->id ) );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $s->meeting_id ), __( 'Suggestion deleted.', 'formal-voting' ) );
	}
}
