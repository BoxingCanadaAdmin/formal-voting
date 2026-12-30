<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agenda items and motions (core of a simplified Robert's Rules of Order).
 *
 * Item types: motion, election, question, discussion, report — plus "amendment", which only
 * exists as a child of an item that carries a motion (kind: amend or substitute).
 *
 * Rules applied:
 *  - Motion items always carry a motion; reports, discussions and questions may; elections never.
 *  - A motion must be moved and seconded before a vote can open. Without a seconder it dies.
 *  - Only one question at a time: pending amendments are decided before the main motion.
 *  - Every motion ends one of these ways: carried, defeated, withdrawn, died (no seconder),
 *    tabled, referred to committee, postponed to a definite time, postponed indefinitely.
 *  - Amendments and substitutes need a seconder and pass by majority. A carried amendment
 *    replaces the main motion's wording ("as amended"); the original is kept for the minutes.
 */
class FV_Items {

	public static function types() {
		return array(
			'motion'     => array( 'en' => 'Motion', 'fr' => 'Proposition' ),
			'election'   => array( 'en' => 'Election', 'fr' => 'Élection' ),
			'question'   => array( 'en' => 'Question', 'fr' => 'Question' ),
			'discussion' => array( 'en' => 'Discussion', 'fr' => 'Discussion' ),
			'report'     => array( 'en' => 'Report', 'fr' => 'Rapport' ),
			'minutes'    => array( 'en' => 'Approval of minutes', 'fr' => 'Adoption du procès-verbal' ),
			'amendment'  => array( 'en' => 'Amendment', 'fr' => 'Amendement' ),
		);
	}

	public static function type_label( $b, $lang = null ) {
		$lang = $lang ? $lang : FV_I18n::screen_lang();
		if ( 'next' === ( $b->special ?? '' ) ) {
			return 'fr' === $lang ? 'Prochaine réunion' : 'Next meeting';
		}
		if ( 'adjourn' === ( $b->special ?? '' ) ) {
			return 'fr' === $lang ? 'Levée' : 'Adjournment';
		}
		if ( 'amendment' === $b->ballot_type ) {
			return 'substitute' === $b->amend_kind ? ( 'fr' === $lang ? 'Proposition de remplacement' : 'Substitute motion' ) : ( 'fr' === $lang ? 'Amendement' : 'Amendment' );
		}
		$t = self::types();
		return isset( $t[ $b->ballot_type ][ $lang ] ) ? $t[ $b->ballot_type ][ $lang ] : $b->ballot_type;
	}

	/** Does this item carry a motion? */
	public static function has_motion( $b ) {
		if ( in_array( $b->ballot_type, array( 'motion', 'amendment', 'minutes' ), true ) ) {
			return true;
		}
		if ( 'election' === $b->ballot_type ) {
			return false;
		}
		return ! empty( $b->has_motion );
	}

	/**
	 * What kind of vote the item takes: 'motion' (In favour / Opposed / Abstain), 'election',
	 * 'question', or '' (no vote — a discussion or report without a motion).
	 */
	public static function vote_kind( $b ) {
		switch ( $b->ballot_type ) {
			case 'motion':
			case 'amendment':
			case 'minutes':
				return 'motion';
			case 'election':
				return 'election';
			case 'question':
				return 'question';
			default:
				return self::has_motion( $b ) ? 'motion' : '';
		}
	}

	public static function is_votable( $b ) {
		return '' !== self::vote_kind( $b );
	}

	public static function is_motion_vote( $b ) {
		return 'motion' === self::vote_kind( $b );
	}

	/** Final motion states (the motion is disposed of). */
	public static function final_states() {
		return array( 'carried', 'consent', 'defeated', 'decided', 'withdrawn', 'died', 'tabled', 'referred', 'postponed', 'postponed_indef', 'no_quorum' );
	}

	/** States the chair can record without a vote (decided by the meeting or the mover). */
	public static function chair_dispositions() {
		return array( 'consent', 'withdrawn', 'died', 'tabled', 'referred', 'postponed', 'postponed_indef' );
	}

	public static function state_label( $state, $lang = null ) {
		$lang = $lang ? $lang : FV_I18n::screen_lang();
		$l = array(
			'pending'         => array( 'Awaiting a mover', 'En attente d’une personne qui propose' ),
			'moved'           => array( 'Moved — awaiting a seconder', 'Proposée — en attente d’appui' ),
			'seconded'        => array( 'On the floor', 'En délibération' ),
			'carried'         => array( 'Carried', 'Adoptée' ),
			'consent'         => array( 'Carried by unanimous consent', 'Adoptée par consentement unanime' ),
			'defeated'        => array( 'Defeated', 'Rejetée' ),
			'decided'         => array( 'Decided', 'Tranchée' ),
			'withdrawn'       => array( 'Withdrawn', 'Retirée' ),
			'died'            => array( 'Died for lack of a seconder', 'Morte faute d’appui' ),
			'tabled'          => array( 'Tabled', 'Déposée (mise de côté)' ),
			'referred'        => array( 'Referred to committee', 'Renvoyée à un comité' ),
			'postponed'       => array( 'Postponed', 'Reportée' ),
			'postponed_indef' => array( 'Postponed indefinitely', 'Reportée indéfiniment' ),
			'no_quorum'       => array( 'Not decided — no quorum', 'Non tranchée — quorum non atteint' ),
		);
		if ( ! isset( $l[ $state ] ) ) {
			return $state;
		}
		return 'fr' === $lang ? $l[ $state ][1] : $l[ $state ][0];
	}

	/** Motion state derived from mover/seconder unless the motion has been disposed of. */
	public static function motion_state( $b ) {
		if ( ! self::has_motion( $b ) ) {
			return '';
		}
		if ( in_array( $b->motion_state, self::final_states(), true ) ) {
			return $b->motion_state;
		}
		if ( ! self::has_person( $b, 'mover' ) ) {
			return 'pending';
		}
		return self::has_person( $b, 'seconder' ) ? 'seconded' : 'moved';
	}

	public static function is_disposed( $b ) {
		return in_array( self::motion_state( $b ), self::final_states(), true );
	}

	public static function has_person( $b, $role ) {
		return ! empty( $b->{$role . '_voter_id'} ) || '' !== trim( (string) $b->{$role . '_name'} );
	}

	/** "Alice Ont (ON)" or the typed name. */
	public static function person( $b, $role, $lang = 'en' ) {
		$vid = (int) $b->{$role . '_voter_id'};
		if ( $vid ) {
			$v = FV_DB::voter( $vid );
			if ( $v ) {
				return ( $v->name ? $v->name : $v->email ) . ( $v->province ? ' (' . $v->province . ')' : '' );
			}
		}
		return trim( (string) $b->{$role . '_name'} );
	}

	public static function motion_text( $b, $lang = null ) {
		return FV_I18n::pick( (string) $b->motion_text, (string) $b->motion_text_fr, $lang );
	}

	public static function children( $b ) {
		return isset( $b->children ) ? $b->children : FV_DB::children( $b->id );
	}

	/** Amendments not yet decided or disposed of. */
	public static function pending_amendments( $b ) {
		return array_values( array_filter( self::children( $b ), function ( $c ) {
			return ! self::is_disposed( $c ) && 'finalized' !== $c->status;
		} ) );
	}

	public static function was_amended( $b ) {
		foreach ( self::children( $b ) as $c ) {
			if ( in_array( $c->motion_state, array( 'carried', 'consent' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Can the vote on this item be opened now? true or WP_Error with the reason. */
	public static function can_open( $b ) {
		if ( ! self::is_votable( $b ) ) {
			return new WP_Error( 'fv_novote', __( 'This item does not take a vote.', 'formal-voting' ) );
		}
		if ( 'election' === $b->ballot_type ) {
			if ( in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true ) ) {
				return new WP_Error( 'fv_declared', __( 'The result of this election has already been declared.', 'formal-voting' ) );
			}
			$n = count( $b->options );
			if ( $n <= (int) $b->max_choices ) {
				return new WP_Error( 'fv_fewcands', 0 === $n
					? __( 'There are no candidates. Add candidates (Edit item), or record that the position is unfilled.', 'formal-voting' )
					: __( 'There are not more candidates than seats, so no vote is needed. Add candidates (Edit item), or declare the candidates elected by acclamation.', 'formal-voting' ) );
			}
		}
		if ( self::has_motion( $b ) ) {
			$state = self::motion_state( $b );
			if ( 'pending' === $state ) {
				return new WP_Error( 'fv_nomover', __( 'Record who moved the motion before opening the vote.', 'formal-voting' ) );
			}
			if ( 'moved' === $state ) {
				return new WP_Error( 'fv_nosecond', __( 'A motion needs a seconder before it can be considered. Record the seconder, or record that the motion died for lack of a seconder.', 'formal-voting' ) );
			}
			if ( self::is_disposed( $b ) && ! in_array( $state, array( 'carried', 'defeated', 'decided' ), true ) ) {
				/* translators: %s: state */
				return new WP_Error( 'fv_disposed', sprintf( __( 'This motion has already been disposed of (%s).', 'formal-voting' ), self::state_label( $state ) ) );
			}
			if ( 'amendment' !== $b->ballot_type && self::pending_amendments( $b ) ) {
				return new WP_Error( 'fv_pendingamend', __( 'Decide the pending amendment(s) first — only one question can be before the meeting at a time.', 'formal-voting' ) );
			}
		}
		if ( 'amendment' === $b->ballot_type && $b->parent_id ) {
			$p = FV_DB::ballot( $b->parent_id );
			if ( $p && 'draft' !== $p->status ) {
				return new WP_Error( 'fv_parentvoting', __( 'The main motion is already being voted on; amendments must be decided before the main motion vote opens.', 'formal-voting' ) );
			}
		}
		return true;
	}

	/** Record a disposition made without a vote (withdrawn, died, tabled, referred, postponed…). */
	public static function dispose( $b, $state, $note = '' ) {
		global $wpdb;
		if ( ! self::has_motion( $b ) || ! in_array( $state, self::chair_dispositions(), true ) ) {
			return new WP_Error( 'fv_state', __( 'That outcome does not apply to this item.', 'formal-voting' ) );
		}
		if ( 'open' === $b->status ) {
			return new WP_Error( 'fv_open', __( 'Close the vote first.', 'formal-voting' ) );
		}
		if ( in_array( $b->status, array( 'closed', 'finalized' ), true ) ) {
			return new WP_Error( 'fv_voted', __( 'This motion has already been voted on.', 'formal-voting' ) );
		}
		foreach ( self::children( $b ) as $c ) {
			if ( 'open' === $c->status || 'closed' === $c->status ) {
				return new WP_Error( 'fv_amendvote', __( 'An amendment to this motion is being voted on. Finish (finalize) that vote first.', 'formal-voting' ) );
			}
		}
		if ( 'consent' === $state && 'pending' === self::motion_state( $b ) ) {
			return new WP_Error( 'fv_nomover', __( 'Record who moved the motion first.', 'formal-voting' ) );
		}
		if ( 'consent' === $state && 'amendment' !== $b->ballot_type && self::pending_amendments( $b ) ) {
			return new WP_Error( 'fv_pendingamend', __( 'Decide the pending amendment(s) first.', 'formal-voting' ) );
		}
		if ( 'died' === $state && self::has_person( $b, 'seconder' ) ) {
			return new WP_Error( 'fv_seconded', __( 'The motion was seconded, so it cannot die for lack of a seconder.', 'formal-voting' ) );
		}
		$wpdb->update( FV_DB::t( 'ballots' ), array(
			'motion_state'     => $state,
			'disposition_note' => sanitize_text_field( $note ),
			'completed'        => 1,
		), array( 'id' => $b->id ) );
		if ( 'consent' === $state ) {
			self::on_carried( FV_DB::ballot( $b->id ) );
		}
		// A main motion that is disposed of takes its pending amendments with it.
		foreach ( 'consent' === $state ? array() : self::pending_amendments( $b ) as $c ) {
			$wpdb->update( FV_DB::t( 'ballots' ), array( 'motion_state' => 'withdrawn' === $state ? 'withdrawn' : $state, 'completed' => 1, 'disposition_note' => 'Disposed of with the main motion.' ), array( 'id' => $c->id ) );
		}
		FV_DB::audit( 'motion_' . $state, $note, $b->meeting_id, $b->id );
		return true;
	}

	/** Undo a disposition recorded by mistake (only for dispositions made without a vote). */
	public static function reinstate( $b ) {
		global $wpdb;
		$election_declared = 'election' === $b->ballot_type && in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true );
		if ( ! $election_declared && ( ! in_array( $b->motion_state, self::chair_dispositions(), true ) || 'consent' === $b->motion_state ) ) {
			return new WP_Error( 'fv_state', __( 'Only an outcome recorded by the chair without carrying the motion can be undone.', 'formal-voting' ) );
		}
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'motion_state' => '', 'disposition_note' => '', 'completed' => 0 ), array( 'id' => $b->id ) );
		FV_DB::audit( 'motion_reinstated', '', $b->meeting_id, $b->id );
		return true;
	}

	/**
	 * Elections without a contest: declare the candidates elected by acclamation (when there are
	 * no more candidates than seats; any remaining seats stay unfilled), or record that the
	 * position is unfilled (no candidates).
	 */
	public static function declare_election( $b, $kind ) {
		global $wpdb;
		if ( 'election' !== $b->ballot_type || 'draft' !== $b->status || in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true ) ) {
			return new WP_Error( 'fv_state', __( 'This election cannot be declared this way.', 'formal-voting' ) );
		}
		$n     = count( $b->options );
		$seats = max( 1, (int) $b->max_choices );
		if ( 'acclaimed' === $kind && ( $n < 1 || $n > $seats ) ) {
			return new WP_Error( 'fv_state', __( 'Acclamation applies when there is at least one candidate and no more candidates than seats.', 'formal-voting' ) );
		}
		if ( 'unfilled' === $kind && $n > 0 ) {
			return new WP_Error( 'fv_state', __( 'There are candidates; declare them elected by acclamation or hold a vote.', 'formal-voting' ) );
		}
		if ( ! in_array( $kind, array( 'acclaimed', 'unfilled' ), true ) ) {
			return new WP_Error( 'fv_state', __( 'Unknown outcome.', 'formal-voting' ) );
		}
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'motion_state' => $kind, 'completed' => 1, 'disposition_note' => '' ), array( 'id' => $b->id ) );
		FV_DB::audit( 'election_' . $kind, implode( ', ', $b->options ), $b->meeting_id, $b->id );
		return true;
	}

	/** Declaration lines for an uncontested election, in one language: array( headline, names[], lines[] ). */
	public static function election_declaration( $b, $lang ) {
		$seats = max( 1, (int) $b->max_choices );
		$names = array();
		foreach ( array_keys( $b->options ) as $i ) {
			$names[] = FV_I18n::option( $b, $i, $lang );
		}
		$out = array( 'headline' => '', 'names' => array(), 'lines' => array() );
		if ( 'acclaimed' === $b->motion_state ) {
			$out['headline'] = FV_I18n::in( $lang, count( $names ) > 1 ? 'acclaimed_many' : 'acclaimed_one' );
			$out['names']    = $names;
			$left            = $seats - count( $names );
			if ( $left > 0 ) {
				$out['lines'][] = FV_I18n::in( $lang, 1 === $left ? 'seats_unfilled_one' : 'seats_unfilled', $left );
			}
		} elseif ( 'unfilled' === $b->motion_state ) {
			$out['headline'] = FV_I18n::in( $lang, 1 === $seats ? 'position_unfilled' : 'positions_unfilled', $seats );
		}
		return $out;
	}

	/** After a vote is finalized: set carried/defeated and, for a carried amendment, re-word the main motion. */
	public static function after_finalize( $b ) {
		global $wpdb;
		if ( ! self::has_motion( $b ) ) {
			$wpdb->update( FV_DB::t( 'ballots' ), array( 'completed' => 1 ), array( 'id' => $b->id ) );
			return;
		}
		$state = 'decided';
		if ( self::is_motion_vote( $b ) ) {
			$a     = FV_Results::analyse( $b, FV_DB::meeting( $b->meeting_id ) );
			$state = 'carried' === $a['outcome'] ? 'carried' : ( 'no_quorum' === $a['outcome'] ? 'no_quorum' : 'defeated' );
		}
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'motion_state' => $state, 'completed' => 1 ), array( 'id' => $b->id ) );
		if ( 'carried' === $state ) {
			self::on_carried( FV_DB::ballot( $b->id ) );
		}
	}

	/** Effects of a motion carrying (by vote or unanimous consent). */
	public static function on_carried( $b ) {
		global $wpdb;
		FV_Specials::on_carried( $b );
		if ( 'minutes' === $b->ballot_type && $b->approves_meeting_id ) {
			FV_Committees::approve_minutes( FV_DB::meeting( $b->approves_meeting_id ), (int) $b->id );
		}
		if ( 'amendment' === $b->ballot_type && $b->parent_id ) {
			$p = FV_DB::ballot( $b->parent_id );
			if ( $p ) {
				$data = array();
				if ( '' === (string) $p->motion_text_orig && '' === (string) $p->motion_text_fr_orig ) {
					$data['motion_text_orig']    = (string) $p->motion_text;
					$data['motion_text_fr_orig'] = (string) $p->motion_text_fr;
				}
				if ( '' !== trim( (string) $b->amended_text ) ) {
					$data['motion_text'] = $b->amended_text;
				}
				if ( '' !== trim( (string) $b->amended_text_fr ) ) {
					$data['motion_text_fr'] = $b->amended_text_fr;
				}
				if ( $data ) {
					$wpdb->update( FV_DB::t( 'ballots' ), $data, array( 'id' => $p->id ) );
					FV_DB::audit( 'motion_amended', 'by item ' . $b->id, $p->meeting_id, $p->id );
				}
			}
		}
	}

	/**
	 * Duplicate an agenda item into a meeting (the same one, placed right after the original,
	 * or another meeting of the same committee, placed last). The copy is a fresh draft: same
	 * title, text, type, motion wording (as amended), vote settings and attachments; no mover,
	 * seconder, amendments, votes, outcome, notes or schedule. Returns the new id or WP_Error.
	 */
	/** Label for an item's carry-forward setting, in a language ('' when none). */
	public static function carry_label( $b, $lang = 'en' ) {
		if ( 'recurring' === ( $b->carry ?? '' ) ) {
			return 'fr' === $lang ? 'Récurrent' : 'Recurring';
		}
		if ( 'next' === ( $b->carry ?? '' ) ) {
			return 'fr' === $lang ? 'À la prochaine réunion' : 'Add to next meeting';
		}
		return '';
	}

	/** Items carried forward by the last carry_forward() call. */
	public static $carried = 0;

	/**
	 * Copy the items marked "Recurring" or "Add to the next meeting" from meeting $src_id onto the
	 * new meeting $target (as fresh items: no mover, seconder, votes or notes; attachments copied).
	 * Recurring items stay recurring; "next meeting" items arrive unmarked. A carried "Approval of
	 * minutes" item approves the minutes of the meeting it came from.
	 */
	public static function carry_forward( $src_id, $target ) {
		global $wpdb;
		self::$carried = 0;
		$src = $src_id ? FV_DB::meeting( (int) $src_id ) : null;
		if ( ! $src || ! $target || (int) $src->id === (int) $target->id ) {
			return 0;
		}
		foreach ( FV_DB::agenda( $src->id ) as $b ) {
			if ( FV_Specials::is_special( $b ) || '' === (string) $b->carry ) {
				continue;
			}
			$new = self::duplicate( $b, $target );
			if ( is_wp_error( $new ) ) {
				continue;
			}
			$nid  = is_array( $new ) ? (int) ( $new['id'] ?? 0 ) : (int) $new;
			$nid  = $nid ? $nid : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM ' . FV_DB::t( 'ballots' ) . ' WHERE meeting_id = %d', $target->id ) );
			$data = array( 'carry' => 'recurring' === $b->carry ? 'recurring' : '' );
			if ( 'minutes' === $b->ballot_type ) {
				$data['approves_meeting_id'] = 'approved' !== $src->minutes_status ? (int) $src->id : null;
			}
			$wpdb->update( FV_DB::t( 'ballots' ), $data, array( 'id' => $nid ) );
			self::$carried++;
		}
		if ( self::$carried ) {
			FV_DB::audit( 'items_carried_forward', self::$carried . ' from meeting ' . $src->id, $target->id );
		}
		return self::$carried;
	}

	public static function duplicate( $b, $target ) {
		global $wpdb;
		if ( $b->parent_id ) {
			return new WP_Error( 'fv_dup', __( 'Amendments cannot be duplicated.', 'formal-voting' ) );
		}
		$src = FV_DB::meeting( $b->meeting_id );
		if ( ! $target || ! $src || (int) $target->committee_id !== (int) $src->committee_id ) {
			return new WP_Error( 'fv_dup', __( 'Items can only be copied to meetings of the same committee.', 'formal-voting' ) );
		}
		if ( 'adjourned' === $target->status ) {
			return new WP_Error( 'fv_dup', __( 'That meeting has been adjourned.', 'formal-voting' ) );
		}
		$t     = FV_DB::t( 'ballots' );
		$same  = (int) $target->id === (int) $b->meeting_id;
		$order = $same ? (int) $b->sort_order + 1 : 10 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(sort_order) FROM {$t} WHERE meeting_id = %d", $target->id ) );
		if ( $same ) {
			// Make room directly after the original.
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET sort_order = sort_order + 10 WHERE meeting_id = %d AND parent_id IS NULL AND sort_order > %d", $target->id, (int) $b->sort_order ) );
			$order = (int) $b->sort_order + 5;
		}
		$raw = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $b->id ), ARRAY_A );
		$new = array();
		foreach ( array( 'title', 'title_fr', 'description', 'description_fr', 'ballot_type', 'pass_rule', 'options', 'options_fr', 'max_choices', 'weighting', 'secrecy', 'has_motion', 'motion_text', 'motion_text_fr' ) as $f ) {
			$new[ $f ] = $raw[ $f ];
		}
		if ( $same ) {
			$new['title']    = sprintf( __( '%s (copy)', 'formal-voting' ), $raw['title'] );
			$new['title_fr'] = '' !== (string) $raw['title_fr'] ? sprintf( '%s (copie)', $raw['title_fr'] ) : '';
		}
		// Approval of minutes: keep the target only if it still makes sense in the new meeting.
		$approves = (int) $raw['approves_meeting_id'];
		$am       = $approves ? FV_DB::meeting( $approves ) : null;
		$new['approves_meeting_id'] = ( $am && 'approved' !== $am->minutes_status && $approves !== (int) $target->id ) ? $approves : null;
		$new += array(
			'meeting_id' => $target->id,
			'status'     => 'draft',
			'sort_order' => $order,
		);
		$wpdb->insert( $t, $new );
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new WP_Error( 'fv_dup', __( 'The item could not be copied.', 'formal-voting' ) );
		}
		$failed = 0;
		foreach ( FV_Attachments::for_item( $b->id ) as $a ) {
			if ( ! FV_Attachments::copy_to_item( $a, $id ) ) {
				$failed++;
			}
		}
		if ( $same ) {
			FV_Admin::set_order( $target->id, wp_list_pluck( FV_DB::agenda( $target->id ), 'id' ) ); // Tidy positions to 10, 20, 30…
		}
		FV_DB::audit( 'item_duplicated', 'from item ' . $b->id . ( $failed ? " ($failed attachments not copied)" : '' ), $target->id, $id );
		return $id;
	}

	/** Item is finished (collapsed on the voter page). */
	public static function is_done( $b ) {
		if ( 'finalized' === $b->status || ! empty( $b->completed ) ) {
			return true;
		}
		return self::has_motion( $b ) && self::is_disposed( $b ) && 'open' !== $b->status;
	}

	/** Agenda numbering: 1, 2, 3… with amendments as 2.1, 2.2… */
	public static function numbers( $agenda ) {
		$n   = array();
		$pos = 0;
		foreach ( $agenda as $item ) {
			$pos++;
			$n[ $item->id ] = (string) $pos;
			foreach ( self::children( $item ) as $k => $c ) {
				$n[ $c->id ] = $pos . '.' . ( $k + 1 );
			}
		}
		return $n;
	}

	/** One-line outcome for an item, in a language (used in summaries and minutes). */
	public static function outcome_line( $b, $meeting, $lang ) {
		if ( '' !== ( $ended = FV_Specials::ended_line( $b, $lang ) ) ) {
			return $ended;
		}
		if ( 'next' === ( $b->special ?? '' ) ) {
			return FV_Specials::next_line( $b, $lang );
		}
		if ( 'election' === $b->ballot_type && in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true ) ) {
			$d = self::election_declaration( $b, $lang );
			return trim( $d['headline'] . ( $d['names'] ? ' ' . implode( ', ', $d['names'] ) : '' ) . ( $d['lines'] ? ' ' . implode( ' ', $d['lines'] ) : '' ) );
		}
		$state = self::motion_state( $b );
		if ( self::is_votable( $b ) && in_array( $b->status, array( 'closed', 'finalized' ), true ) && FV_Results::available( $b, $meeting ) ) {
			$d = FV_Results::declaration( $b, FV_Results::analyse( $b, $meeting ), $lang );
			return trim( $d['headline'] . ( $d['names'] ? ' ' . implode( ', ', $d['names'] ) : '' ) );
		}
		if ( $state && in_array( $state, self::chair_dispositions(), true ) ) {
			return self::state_label( $state, $lang ) . ( $b->disposition_note ? ' — ' . ( 'fr' === $lang ? ( 'Disposed of with the main motion.' === $b->disposition_note ? 'Réglé avec la motion principale.' : $b->disposition_note ) : $b->disposition_note ) : '' );
		}
		return '';
	}
}
