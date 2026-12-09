<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contributions to the minutes.
 *
 * Anyone on a meeting's roster (voting and non-voting members, guests) can suggest text for the
 * minutes — on an agenda item or as a general note — from the meeting page. Suggestions are listed
 * on the meeting's admin screen, where the chair/secretary can edit them at any time and approve
 * or decline them. Approved contributions appear with the minutes on the meeting page and in the
 * minutes PDF, under the same visibility rules as the minutes themselves.
 */
class FV_Minute_Notes {

	public static function init() {
		foreach ( array( 'mnote_save', 'mnote_delete' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	/* ---------------------------------------------------------------- data */

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'minute_notes' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	/** All contributions of a meeting, oldest first, optionally of one status. */
	public static function for_meeting( $meeting_id, $status = null ) {
		global $wpdb;
		$sql = $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'minute_notes' ) . ' WHERE meeting_id = %d', $meeting_id ); // phpcs:ignore
		if ( $status ) {
			$sql .= $wpdb->prepare( ' AND status = %s', $status );
		}
		return (array) $wpdb->get_results( $sql . ' ORDER BY created_at, id' ); // phpcs:ignore
	}

	/** Approved contributions grouped by item id (0 = general notes). */
	public static function approved_by_item( $meeting_id ) {
		$out = array();
		foreach ( self::for_meeting( $meeting_id, 'approved' ) as $n ) {
			$out[ (int) $n->ballot_id ][] = $n;
		}
		return $out;
	}

	/** What the live meeting page shows: approved and awaiting-review contributions, by item id (0 = general). */
	public static function live_by_item( $meeting_id ) {
		$out = array();
		foreach ( self::for_meeting( $meeting_id ) as $n ) {
			if ( 'declined' !== $n->status ) {
				$out[ (int) $n->ballot_id ][] = $n;
			}
		}
		return $out;
	}

	/** "Name (ON)": who made a contribution. '' for the chair's or secretary's own notes. */
	public static function tag( $n ) {
		$name = trim( (string) $n->author_name );
		if ( '' === $name ) {
			return '';
		}
		$prov = trim( (string) ( $n->author_province ?? '' ) );
		return $prov ? $name . ' (' . $prov . ')' : $name;
	}

	/** Contributions awaiting review per item id (0 = general). */
	public static function pending_by_item( $meeting_id ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ballot_id, COUNT(*) n FROM ' . FV_DB::t( 'minute_notes' ) . " WHERE meeting_id = %d AND status = 'pending' GROUP BY ballot_id", $meeting_id ) ) as $r ) { // phpcs:ignore
			$out[ (int) $r->ballot_id ] = (int) $r->n;
		}
		return $out;
	}

	public static function pending_count( $meeting_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'minute_notes' ) . " WHERE meeting_id = %d AND status = 'pending'", $meeting_id ) ); // phpcs:ignore
	}

	/** Text in the wanted language, falling back to the other one. */
	public static function text( $n, $lang ) {
		$want = 'fr' === $lang ? $n->body_fr : $n->body;
		$alt  = 'fr' === $lang ? $n->body : $n->body_fr;
		return '' !== trim( (string) $want ) ? (string) $want : (string) $alt;
	}

	/** Item notes typed by the secretary, in the wanted language with fallback. */
	public static function item_notes( $b, $lang ) {
		$want = 'fr' === $lang ? (string) $b->notes_fr : (string) $b->notes;
		$alt  = 'fr' === $lang ? (string) $b->notes : (string) $b->notes_fr;
		return '' !== trim( $want ) ? $want : $alt;
	}

	/** Can this roster entry still suggest additions? (Not once the minutes are approved and frozen.) */
	public static function can_contribute( $meeting, $voter ) {
		if ( FV_Async::is_async( $meeting ) && 'in_progress' !== $meeting->status ) {
			return false; // Asynchronous meeting: comments are taken while it is open.
		}
		return $voter && (int) $voter->meeting_id === (int) $meeting->id && 'approved' !== $meeting->minutes_status;
	}

	public static function add( $meeting, $voter, $ballot_id, $text, $lang ) {
		global $wpdb;
		$text = trim( sanitize_textarea_field( $text ) );
		if ( '' === $text ) {
			return new WP_Error( 'fv_empty', 'empty' );
		}
		if ( ! self::can_contribute( $meeting, $voter ) ) {
			return new WP_Error( 'fv_closed', 'closed' );
		}
		if ( $ballot_id ) {
			$b = FV_DB::ballot( $ballot_id );
			if ( ! $b || (int) $b->meeting_id !== (int) $meeting->id ) {
				return new WP_Error( 'fv_item', 'item' );
			}
		}
		$text = mb_substr( $text, 0, 5000 );
		$now  = FV_DB::now();
		$wpdb->insert( FV_DB::t( 'minute_notes' ), array(
			'meeting_id'   => $meeting->id,
			'ballot_id'    => (int) $ballot_id,
			'voter_id'     => $voter->id,
			'author_name'  => (string) ( $voter->name ? $voter->name : $voter->email ),
			'author_email' => (string) $voter->email,
			'author_province' => strtoupper( (string) $voter->province ),
			'lang'         => 'fr' === $lang ? 'fr' : 'en',
			'body'         => 'fr' === $lang ? '' : $text,
			'body_fr'      => 'fr' === $lang ? $text : '',
			'status'       => 'pending',
			'created_at'   => $now,
			'updated_at'   => $now,
		) );
		FV_DB::audit( 'minutes_suggested', mb_substr( $text, 0, 120 ), $meeting->id, (int) $ballot_id );
		return (int) $wpdb->insert_id;
	}

	/** Part of the 2-second poll signature: what the meeting page shows of the minutes. */
	public static function signature_part( $meeting, $voter, $detail ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, ballot_id, status, updated_at, voter_id FROM ' . FV_DB::t( 'minute_notes' ) . ' WHERE meeting_id = %d ORDER BY id', $meeting->id ) ); // phpcs:ignore
		$keep = array();
		foreach ( (array) $rows as $r ) {
			if ( $detail || 'declined' !== $r->status || ( $voter && (int) $r->voter_id === (int) $voter->id ) ) {
				$keep[] = $r->id . ':' . $r->ballot_id . ':' . $r->status . ':' . $r->updated_at;
			}
		}
		$notes = $wpdb->get_col( $wpdb->prepare( 'SELECT MD5(CONCAT(IFNULL(notes,""),"|",IFNULL(notes_fr,""))) FROM ' . FV_DB::t( 'ballots' ) . ' WHERE meeting_id = %d ORDER BY id', $meeting->id ) ); // phpcs:ignore
		return 'mn:' . md5( implode( ',', $keep ) . '|' . implode( ',', (array) $notes ) . '|' . $meeting->minutes_status );
	}

	/* ------------------------------------------------------------ meeting page */

	/**
	 * Minutes block for one agenda item ($b) or the general notes ($b = null) on the meeting page:
	 * saved minutes (if the viewer may see minutes), the viewer's own suggestions awaiting
	 * approval, and the suggestion form for roster members.
	 */
	public static function render_front( $meeting, $b, $voter, $approved, $mine ) {
		$lang      = FV_I18n::lang();
		$bid       = $b ? (int) $b->id : 0;
		$can_see   = FV_Perm::can_view_minutes( $meeting );
		$paras     = array();
		$contribs  = array();
		if ( $can_see ) {
			if ( $b ) {
				$t = trim( self::item_notes( $b, $lang ) );
				if ( '' !== $t ) {
					$paras[] = $t;
				}
			}
			// Contributions go into the live meeting at once (marked while awaiting review), tagged with who made them.
			foreach ( $approved[ $bid ] ?? array() as $n ) {
				if ( '' !== trim( self::text( $n, $lang ) ) ) {
					$contribs[] = $n;
				}
			}
		}
		$shown  = array_map( function ( $n ) { return (int) $n->id; }, $contribs );
		$own    = array_filter( $mine, function ( $n ) use ( $bid, $shown ) { return (int) $n->ballot_id === $bid && 'approved' !== $n->status && ! in_array( (int) $n->id, $shown, true ); } );
		$suggest = self::can_contribute( $meeting, $voter );
		if ( ! $paras && ! $contribs && ! $own && ! $suggest ) {
			return '';
		}
		$out = '<div class="fv-minutes' . ( $b ? '' : ' fv-card fv-minutes-general' ) . '">';
		if ( $paras || $contribs || ( ! $b && $own ) ) {
			$out .= '<h4>' . esc_html( FV_I18n::t( FV_Async::is_open( $meeting ) && $b ? 'cm_h' : ( $b ? 'min_h' : 'min_general' ) ) ) . ( ( $paras || $contribs ) && 'approved' !== $meeting->minutes_status ? ' <span class="fv-badge fv-badge-draft">' . esc_html( FV_I18n::t( 'min_draft' ) ) . '</span>' : '' ) . '</h4>';
		}
		foreach ( $paras as $p ) {
			$out .= '<div class="fv-minutes-text fv-fmt">' . FV_Text::html( $p ) . '</div>';
		}
		foreach ( $contribs as $n ) {
			$pending = 'pending' === $n->status;
			$mine_n  = $voter && (int) $n->voter_id === (int) $voter->id;
			$tag     = self::tag( $n );
			$out    .= '<div class="fv-minutes-text fv-fmt fv-contrib' . ( $pending ? ' is-pending' : '' ) . '">' . FV_Text::html( self::text( $n, $lang ) )
				. '<p class="fv-contrib-meta">' . ( $tag ? '— ' . esc_html( $tag ) . ( $mine_n ? ' (' . esc_html( FV_I18n::t( 'min_you' ) ) . ')' : '' ) : '' )
				. ( $pending ? ' <span class="fv-badge fv-badge-review">' . esc_html( FV_I18n::t( 'min_review' ) ) . '</span>' : '' ) . '</p></div>';
		}
		foreach ( $own as $n ) {
			$out .= '<div class="fv-minutes-mine"><span class="fv-badge">' . esc_html( FV_I18n::t( 'declined' === $n->status ? 'min_declined' : 'min_awaiting' ) ) . '</span>' . FV_Text::html( self::text( $n, $lang ) ) . '</div>';
		}
		if ( $suggest ) {
			$async = FV_Async::is_async( $meeting );
			$out  .= '<details class="fv-suggest" id="fv-sg-' . $bid . '"><summary><span class="fv-suggest-btn">' . ( $async ? '&#128172; ' : '&#9998; ' ) . esc_html( FV_I18n::t( $async ? ( $b ? 'cm_add' : 'cm_general' ) : ( $b ? 'suggest_item' : 'suggest_general' ) ) ) . '</span></summary>';
			$out .= '<form method="post" action="' . esc_url( remove_query_arg( array( 'fv_msg' ) ) ) . '#fv-mn-' . $bid . '" id="fv-mn-' . $bid . '">';
			$out .= '<input type="hidden" name="fv_action" value="suggest"><input type="hidden" name="fv_meeting" value="' . esc_attr( $meeting->id ) . '">';
			if ( $b ) {
				$out .= '<input type="hidden" name="fv_item" value="' . esc_attr( $bid ) . '">';
			} else {
				// From the bottom of the page: say which agenda item the addition belongs to.
				$out .= '<label class="fv-suggest-pick" for="fv-pick">' . esc_html( FV_I18n::t( 'choose_item' ) ) . '</label> <select id="fv-pick" name="fv_item" required><option value="">' . esc_html( FV_I18n::t( 'choose_item_ph' ) ) . '</option>';
				$agenda  = FV_DB::agenda( $meeting->id );
				$numbers = FV_Items::numbers( $agenda );
				foreach ( $agenda as $it ) {
					$out .= '<option value="' . (int) $it->id . '">' . esc_html( $numbers[ $it->id ] . '. ' . FV_I18n::ballot_title( $it ) ) . '</option>';
				}
				$out .= '<option value="g">' . esc_html( FV_I18n::t( 'general_opt' ) ) . '</option></select>';
			}
			$out .= wp_nonce_field( 'fv_suggest_' . $meeting->id, '_fv_nonce', true, false );
			$out .= '<label class="screen-reader-text" for="fv-note-' . $bid . '">' . esc_html( FV_I18n::t( 'suggest_item' ) ) . '</label>';
			$out .= '<textarea class="fv-hold" id="fv-note-' . $bid . '" name="fv_note" rows="3" maxlength="5000" required></textarea>';
			$out .= '<p class="fv-meta">' . esc_html( FV_I18n::t( $async ? 'cm_help' : 'suggest_help' ) ) . '</p>';
			$out .= '<button type="submit" class="fv-btn fv-btn-small">' . esc_html( FV_I18n::t( $async ? 'cm_btn' : 'suggest_btn' ) ) . '</button></form></details>';
		}
		return $out . '</div>';
	}

	/** The viewer's own contributions (to show "awaiting approval" back to them). */
	public static function mine( $meeting_id, $voter ) {
		if ( ! $voter ) {
			return array();
		}
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'minute_notes' ) . ' WHERE meeting_id = %d AND voter_id = %d ORDER BY id', $meeting_id, $voter->id ) ); // phpcs:ignore
	}

	/* ---------------------------------------------------------------- admin */

	private static function status_label( $s ) {
		$l = array( 'pending' => __( 'Awaiting review', 'formal-voting' ), 'approved' => __( 'Approved', 'formal-voting' ), 'declined' => __( 'Declined', 'formal-voting' ) );
		return $l[ $s ] ?? $s;
	}

	/**
	 * Review panel on the meeting screen (all contributions) or an item screen ($item set).
	 * Every contribution can be edited (English and French), moved to another item, approved,
	 * declined or deleted — before or after approval.
	 */
	public static function admin_panel( $m, $item = null ) {
		$all = self::for_meeting( $m->id );
		if ( $item ) {
			$all = array_values( array_filter( $all, function ( $n ) use ( $item ) { return (int) $n->ballot_id === (int) $item->id; } ) );
		}
		usort( $all, function ( $a, $b ) {
			$rank = array( 'pending' => 0, 'approved' => 1, 'declined' => 2 );
			return array( $rank[ $a->status ] ?? 3, $a->id ) <=> array( $rank[ $b->status ] ?? 3, $b->id );
		} );
		$pending = count( array_filter( $all, function ( $n ) { return 'pending' === $n->status; } ) );
		echo '<div class="fv-panel fv-mnotes" id="fv-mnotes"><h2>' . esc_html__( 'Contributions to the minutes', 'formal-voting' ) . ( $pending ? ' <span class="fv-badge fv-badge-pending">' . esc_html( sprintf( _n( '%d awaiting review', '%d awaiting review', $pending, 'formal-voting' ), $pending ) ) . '</span>' : '' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Members and guests can suggest additions to the minutes from the meeting page. Approved contributions appear with the minutes on the meeting page and in the minutes PDF (closed committees: members only until the minutes are approved). You can edit any contribution, before or after approving it.', 'formal-voting' ) . '</p>';
		if ( ! $all ) {
			echo '<p><em>' . esc_html__( 'No contributions yet.', 'formal-voting' ) . '</em></p></div>';
			return;
		}
		$agenda  = FV_DB::agenda( $m->id );
		$numbers = FV_Items::numbers( $agenda );
		$items   = array();
		foreach ( $agenda as $a ) {
			$items[ $a->id ] = $numbers[ $a->id ] . ' ' . $a->title;
		}
		$back = $item ? 'item' : 'meeting';
		if ( ! $item ) {
			// Group by agenda item, in agenda order; general notes last.
			$order = array_flip( array_keys( $items ) );
			usort( $all, function ( $a, $b ) use ( $order ) {
				$ka = isset( $order[ (int) $a->ballot_id ] ) ? $order[ (int) $a->ballot_id ] : PHP_INT_MAX;
				$kb = isset( $order[ (int) $b->ballot_id ] ) ? $order[ (int) $b->ballot_id ] : PHP_INT_MAX;
				$rank = array( 'pending' => 0, 'approved' => 1, 'declined' => 2 );
				return array( $ka, $rank[ $a->status ] ?? 3, $a->id ) <=> array( $kb, $rank[ $b->status ] ?? 3, $b->id );
			} );
		}
		$group = null;
		foreach ( $all as $n ) {
			if ( ! $item && $group !== (int) $n->ballot_id ) {
				$group = (int) $n->ballot_id;
				$label = isset( $items[ $group ] ) ? $items[ $group ] : __( 'General notes (not tied to an item)', 'formal-voting' );
				echo '<h3 class="fv-mnote-group">' . ( isset( $items[ $group ] ) ? '<a href="' . esc_url( FV_Admin::url( array( 'view' => 'item', 'id' => $group ) ) ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . '</h3>';
			}
			echo '<div class="fv-mnote fv-mnote-' . esc_attr( $n->status ) . '" id="fv-mnote-' . (int) $n->id . '">';
			echo '<p class="fv-mnote-meta"><span class="fv-badge fv-mnote-st-' . esc_attr( $n->status ) . '">' . esc_html( self::status_label( $n->status ) ) . '</span> ';
			/* translators: 1 author 2 date */
			echo esc_html( sprintf( __( 'From %1$s · %2$s', 'formal-voting' ), self::tag( $n ) ? self::tag( $n ) : __( 'administrator', 'formal-voting' ), FV_DB::local( $n->created_at ) ) );
			if ( $n->updated_at !== $n->created_at && $n->reviewed_by ) {
				$u = get_userdata( (int) $n->reviewed_by );
				/* translators: 1 user 2 date */
				echo ' · ' . esc_html( sprintf( __( 'last changed by %1$s, %2$s', 'formal-voting' ), $u ? $u->display_name : '?', FV_DB::local( $n->updated_at ) ) );
			}
			echo '</p>';
			FV_Admin::form_open( 'mnote_save', array( 'note_id' => $n->id, 'meeting_id' => $m->id, 'back' => $back, 'back_id' => $item ? $item->id : $m->id ) );
			echo '<p><label>' . esc_html__( 'Agenda item', 'formal-voting' ) . ' <select name="ballot_id"><option value="0">' . esc_html__( 'General notes (not tied to an item)', 'formal-voting' ) . '</option>';
			foreach ( $items as $iid => $label ) {
				echo '<option value="' . (int) $iid . '"' . selected( (int) $n->ballot_id, (int) $iid, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label></p>';
			echo '<div class="fv-bi"><textarea class="fv-hold" name="body" rows="3" placeholder="' . esc_attr__( 'English', 'formal-voting' ) . '">' . esc_textarea( $n->body ) . '</textarea><textarea class="fv-hold" name="body_fr" lang="fr" rows="3" placeholder="Français">' . esc_textarea( $n->body_fr ) . '</textarea></div>';
			echo '<p class="fv-mnote-actions">';
			if ( 'approved' !== $n->status ) {
				echo '<button class="button button-primary" name="do" value="approve">' . esc_html__( 'Save and approve', 'formal-voting' ) . '</button> ';
			}
			echo '<button class="button" name="do" value="save">' . esc_html__( 'Save changes', 'formal-voting' ) . '</button> ';
			if ( 'approved' === $n->status ) {
				echo '<button class="button" name="do" value="pending">' . esc_html__( 'Withdraw approval', 'formal-voting' ) . '</button> ';
			}
			if ( 'declined' !== $n->status ) {
				echo '<button class="button" name="do" value="decline">' . esc_html__( 'Decline', 'formal-voting' ) . '</button> ';
			}
			echo '</p></form>';
			FV_Admin::form_open( 'mnote_delete', array( 'note_id' => $n->id, 'meeting_id' => $m->id, 'back' => $back, 'back_id' => $item ? $item->id : $m->id ), 'class="fv-inline fv-mnote-del" onsubmit="return confirm(\'' . esc_js( __( 'Delete this contribution permanently?', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button-link button-link-delete">' . esc_html__( 'Delete', 'formal-voting' ) . '</button></form>';
			echo '</div>';
		}
		echo '</div>';
	}

	/** Load a contribution for an admin action, checking it belongs to the meeting the permission check used. */
	private static function load( $action ) {
		FV_Admin::guard( $action );
		$n = self::get( absint( $_POST['note_id'] ?? 0 ) );
		if ( ! $n || (int) $n->meeting_id !== absint( $_POST['meeting_id'] ?? 0 ) ) {
			FV_Admin::back( array(), __( 'Contribution not found.', 'formal-voting' ), 'error' );
		}
		return $n;
	}

	private static function back_args( $n ) {
		$view = 'item' === ( $_POST['back'] ?? '' ) ? 'item' : 'meeting';
		$id   = 'item' === $view ? absint( $_POST['back_id'] ?? 0 ) : (int) $n->meeting_id;
		return array( 'view' => $view, 'id' => $id ? $id : (int) $n->meeting_id );
	}

	public static function do_mnote_save() {
		global $wpdb;
		$n    = self::load( 'mnote_save' );
		$back = self::back_args( $n );
		$body = trim( sanitize_textarea_field( wp_unslash( $_POST['body'] ?? '' ) ) );
		$fr   = trim( sanitize_textarea_field( wp_unslash( $_POST['body_fr'] ?? '' ) ) );
		if ( '' === $body && '' === $fr ) {
			FV_Admin::back( $back, __( 'A contribution needs text in English or French. To remove it, use Delete.', 'formal-voting' ), 'error' );
		}
		$bid = absint( $_POST['ballot_id'] ?? 0 );
		if ( $bid ) {
			$b = FV_DB::ballot( $bid );
			if ( ! $b || (int) $b->meeting_id !== (int) $n->meeting_id ) {
				$bid = (int) $n->ballot_id;
			}
		}
		$do     = sanitize_key( $_POST['do'] ?? 'save' );
		$status = array( 'approve' => 'approved', 'decline' => 'declined', 'pending' => 'pending' )[ $do ] ?? $n->status;
		$wpdb->update( FV_DB::t( 'minute_notes' ), array(
			'body'        => $body,
			'body_fr'     => $fr,
			'ballot_id'   => $bid,
			'status'      => $status,
			'updated_at'  => FV_DB::now(),
			'reviewed_by' => get_current_user_id(),
		), array( 'id' => $n->id ) );
		FV_DB::audit( 'minutes_note_' . $do, '#' . $n->id, (int) $n->meeting_id, $bid );
		$msgs = array(
			'approve' => __( 'Contribution approved. It now appears with the minutes.', 'formal-voting' ),
			'decline' => __( 'Contribution declined.', 'formal-voting' ),
			'pending' => __( 'Approval withdrawn. The contribution is awaiting review again.', 'formal-voting' ),
		);
		FV_Admin::back( $back, $msgs[ $do ] ?? __( 'Contribution saved.', 'formal-voting' ) );
	}

	public static function do_mnote_delete() {
		global $wpdb;
		$n = self::load( 'mnote_delete' );
		$wpdb->delete( FV_DB::t( 'minute_notes' ), array( 'id' => $n->id ) );
		FV_DB::audit( 'minutes_note_delete', '#' . $n->id, (int) $n->meeting_id, (int) $n->ballot_id );
		FV_Admin::back( self::back_args( $n ), __( 'Contribution deleted.', 'formal-voting' ) );
	}
}
