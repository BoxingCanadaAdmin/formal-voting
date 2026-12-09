<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FV_Voting {

	/* ------------------------------------------------------------------ */
	/* Casting                                                             */
	/* ------------------------------------------------------------------ */

	public static function is_accepting( $ballot ) {
		if ( 'open' !== $ballot->status ) {
			return false;
		}
		if ( $ballot->closes_at && $ballot->closes_at <= FV_DB::now() ) {
			return false;
		}
		return true;
	}

	/** Validate submitted option indexes. Returns sorted int array or WP_Error. */
	public static function validate_choices( $ballot, $raw, $abstain = false ) {
		// Elections offer an explicit "I abstain", stored as an empty choice list.
		if ( $abstain && 'election' === $ballot->ballot_type ) {
			return array();
		}
		$raw = is_array( $raw ) ? $raw : ( '' === $raw || null === $raw ? array() : array( $raw ) );
		$choices = array();
		foreach ( $raw as $c ) {
			if ( ! is_numeric( $c ) ) {
				return new WP_Error( 'fv_invalid', 'Invalid selection.' );
			}
			$c = (int) $c;
			if ( ! array_key_exists( $c, $ballot->options ) ) {
				return new WP_Error( 'fv_invalid', 'Invalid selection.' );
			}
			$choices[ $c ] = $c;
		}
		$choices = array_values( $choices );
		sort( $choices );
		if ( count( $choices ) < 1 ) {
			return new WP_Error( 'fv_choose', 'Please make a selection before submitting.' );
		}
		if ( count( $choices ) > $ballot->max_choices ) {
			return new WP_Error( 'fv_toomany', sprintf( 'You may select at most %d.', $ballot->max_choices ) );
		}
		return $choices;
	}

	public static function cast( $ballot, $voter, $meeting, $raw_choices, $abstain = false ) {
		global $wpdb;

		if ( (int) $ballot->meeting_id !== (int) $voter->meeting_id ) {
			return new WP_Error( 'fv_invalid', 'Not eligible for this ballot.' );
		}
		if ( ! self::is_accepting( $ballot ) ) {
			return new WP_Error( 'fv_closed', 'Ballot not open.' );
		}
		if ( $meeting->committee_id ) {
			FV_Committees::auto_present( $meeting, $voter );
			$voter = FV_DB::voter( $voter->id );
			if ( ! FV_Committees::can_vote( $voter, $meeting ) ) {
				return new WP_Error( 'guest' === $voter->kind || 'nonvoting' === $voter->role ? 'fv_nonvoting' : 'fv_notpresent', 'Not eligible to vote.' );
			}
		}
		$choices = self::validate_choices( $ballot, $raw_choices, $abstain );
		if ( is_wp_error( $choices ) ) {
			return $choices;
		}
		$weight = FV_Weights::for_voter( $voter, $ballot, $meeting );
		if ( $weight <= 0 ) {
			return new WP_Error( FV_Weights::is_block( $ballot ) ? 'fv_nobranch' : 'fv_noweight', 'No voting weight.' );
		}

		// Asynchronous meeting: a member can change their vote until the meeting closes.
		if ( FV_Async::can_revote( $meeting, $ballot ) ) {
			$prev = FV_DB::block_cast( $ballot->id, FV_Weights::block_key( $voter, $ballot ) );
			if ( $prev && (int) $prev->voter_id === (int) $voter->id ) {
				return FV_Async::change_vote( $ballot, $voter, $choices, $weight );
			}
		}

		$now = FV_DB::now();
		$wpdb->query( 'START TRANSACTION' );

		// Unique keys on (ballot_id, voter_id) and (ballot_id, block_key) make a second vote by the
		// same person — or by another delegate of a Branch that has already cast its block — fail atomically.
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->insert( FV_DB::t( 'participation' ), array(
			'ballot_id' => $ballot->id,
			'voter_id'  => $voter->id,
			'block_key' => FV_Weights::block_key( $voter, $ballot ),
			'weight'    => $weight,
			'voted_at'  => $now,
		) );
		$wpdb->suppress_errors( $suppress );

		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( FV_Weights::is_block( $ballot ) ? 'fv_dupe_block' : 'fv_dupe', 'Already voted.' );
		}

		if ( 'secret' === $ballot->secrecy ) {
			// No voter id, no timestamp, random key: the stored ballot cannot be linked back to the voter.
			$ok = $wpdb->insert( FV_DB::t( 'secret_votes' ), array(
				// Asynchronous meetings: a key only this site can work out, so the voter can replace the vote later.
				'id'        => FV_Async::is_open( $meeting ) ? FV_Async::secret_key( $ballot, $voter ) : bin2hex( random_bytes( 16 ) ),
				'ballot_id' => $ballot->id,
				'choices'   => wp_json_encode( $choices ),
				'weight'    => $weight,
			) );
		} else {
			$ok = $wpdb->insert( FV_DB::t( 'votes' ), array(
				'ballot_id' => $ballot->id,
				'voter_id'  => $voter->id,
				'choices'   => wp_json_encode( $choices ),
				'weight'    => $weight,
				'cast_at'   => $now,
			) );
		}

		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'fv_error', 'Vote could not be saved.' );
		}
		$wpdb->query( 'COMMIT' );

		do_action( 'fv_vote_cast', $ballot->id, $voter->id );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Tallying                                                            */
	/* ------------------------------------------------------------------ */

	public static function tally( $ballot ) {
		global $wpdb;
		if ( $ballot->results && 'finalized' === $ballot->status ) {
			return $ballot->results;
		}
		$table = 'secret' === $ballot->secrecy ? FV_DB::t( 'secret_votes' ) : FV_DB::t( 'votes' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT choices, weight FROM {$table} WHERE ballot_id = %d", $ballot->id ) );

		$opts = array();
		foreach ( $ballot->options as $i => $label ) {
			$opts[ $i ] = array( 'label' => $label, 'count' => 0, 'weight' => 0.0 );
		}
		$weight_cast = 0.0;
		$abst        = array( 'count' => 0, 'weight' => 0.0 );
		foreach ( $rows as $r ) {
			$w            = (float) $r->weight;
			$weight_cast += $w;
			$picked       = (array) json_decode( $r->choices, true );
			if ( ! $picked ) {
				$abst['count']++;
				$abst['weight'] += $w;
			}
			foreach ( $picked as $c ) {
				if ( isset( $opts[ $c ] ) ) {
					$opts[ $c ]['count']++;
					$opts[ $c ]['weight'] += $w;
				}
			}
		}
		return array(
			'options'     => array_values( $opts ),
			'ballots'     => count( $rows ),
			'weight_cast' => round( $weight_cast, 4 ),
			'abstentions' => $abst,
			'computed_at' => FV_DB::now(),
		);
	}

	public static function participation_count( $ballot_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'participation' ) . ' WHERE ballot_id = %d', $ballot_id ) );
	}

	/* ------------------------------------------------------------------ */
	/* Lifecycle                                                           */
	/* ------------------------------------------------------------------ */

	public static function open( $ballot ) {
		global $wpdb;
		if ( ! in_array( $ballot->status, array( 'draft', 'closed' ), true ) ) {
			return new WP_Error( 'fv_state', __( 'Only draft or closed ballots can be opened.', 'formal-voting' ) );
		}
		$ok = FV_Items::can_open( $ballot );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( count( $ballot->options ) < 2 ) {
			return new WP_Error( 'fv_opts', __( 'A ballot needs at least two options.', 'formal-voting' ) );
		}
		$data = array( 'status' => 'open', 'closed_at' => null );
		if ( ! $ballot->opened_at ) {
			$data['opened_at'] = FV_DB::now();
		}
		if ( $ballot->closes_at && $ballot->closes_at <= FV_DB::now() ) {
			$data['closes_at'] = null; // Re-opening manually clears a passed deadline.
		}
		$wpdb->update( FV_DB::t( 'ballots' ), $data, array( 'id' => $ballot->id ) );
		FV_DB::audit( 'ballot_opened', '', $ballot->meeting_id, $ballot->id );
		return true;
	}

	public static function close( $ballot ) {
		global $wpdb;
		if ( 'open' !== $ballot->status ) {
			return new WP_Error( 'fv_state', __( 'Only open ballots can be closed.', 'formal-voting' ) );
		}
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'status' => 'closed', 'closed_at' => FV_DB::now() ), array( 'id' => $ballot->id ) );
		FV_DB::audit( 'ballot_closed', '', $ballot->meeting_id, $ballot->id );
		return true;
	}

	/**
	 * Cancel a vote that has been opened but not finalized: every vote and participation record
	 * for it is discarded and the item goes back to its state before the vote (draft, editable,
	 * can be opened again). A scheduled opening time that has passed is cleared so the vote does
	 * not reopen on its own.
	 */
	public static function revert( $ballot ) {
		global $wpdb;
		if ( ! in_array( $ballot->status, array( 'open', 'closed' ), true ) ) {
			return new WP_Error( 'fv_state', __( 'Only a vote that is open or closed (not finalized) can be cancelled.', 'formal-voting' ) );
		}
		$n = self::participation_count( $ballot->id );
		foreach ( array( 'participation', 'votes', 'secret_votes' ) as $t ) {
			$wpdb->delete( FV_DB::t( $t ), array( 'ballot_id' => $ballot->id ) );
		}
		$data = array( 'status' => 'draft', 'opened_at' => null, 'closed_at' => null );
		if ( $ballot->opens_at && $ballot->opens_at <= FV_DB::now() ) {
			$data['opens_at'] = null;
		}
		if ( $ballot->closes_at && $ballot->closes_at <= FV_DB::now() ) {
			$data['closes_at'] = null;
		}
		$wpdb->update( FV_DB::t( 'ballots' ), $data, array( 'id' => $ballot->id ) );
		FV_DB::audit( 'ballot_reverted', sprintf( '%d vote(s) discarded', $n ), $ballot->meeting_id, $ballot->id );
		return $n;
	}

	/**
	 * Finalize: freeze results, generate the PDF record, and — for secret ballots —
	 * permanently delete every individual ballot.
	 */
	public static function finalize( $ballot ) {
		global $wpdb;
		if ( 'closed' !== $ballot->status ) {
			return new WP_Error( 'fv_state', __( 'Close the ballot before finalizing.', 'formal-voting' ) );
		}

		$results       = self::tally( $ballot );
		$participation = self::participation_count( $ballot->id );
		$results['participation'] = $participation;
		$results['integrity_ok']  = ( $participation === (int) $results['ballots'] );

		if ( ! $results['integrity_ok'] ) {
			FV_DB::audit( 'integrity_warning', sprintf( 'participation=%d ballots=%d', $participation, $results['ballots'] ), $ballot->meeting_id, $ballot->id );
		}

		if ( 'secret' === $ballot->secrecy ) {
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . FV_DB::t( 'secret_votes' ) . ' WHERE ballot_id = %d', $ballot->id ) );
			$results['destroyed']    = (int) $deleted;
			$results['destroyed_at'] = FV_DB::now();
			// Reclaim the space so deleted rows are not left in the table's free pages.
			$wpdb->query( 'OPTIMIZE TABLE ' . FV_DB::t( 'secret_votes' ) );
			FV_DB::audit( 'secret_ballots_destroyed', sprintf( '%d individual ballots destroyed', $deleted ), $ballot->meeting_id, $ballot->id );
		}

		$now = FV_DB::now();
		$wpdb->update( FV_DB::t( 'ballots' ), array(
			'status'       => 'finalized',
			'finalized_at' => $now,
			'results'      => wp_json_encode( $results ),
		), array( 'id' => $ballot->id ) );

		$ballot = FV_DB::ballot( $ballot->id );
		FV_Items::after_finalize( $ballot ); // carried/defeated; a carried amendment re-words the main motion.
		$ballot = FV_DB::ballot( $ballot->id );
		$record = FV_Records::generate( $ballot );
		if ( ! is_wp_error( $record ) ) {
			$wpdb->update( FV_DB::t( 'ballots' ), array(
				'record_file' => $record['file'],
				'record_hash' => $record['hash'],
			), array( 'id' => $ballot->id ) );
		}
		FV_DB::audit( 'ballot_finalized', '', $ballot->meeting_id, $ballot->id );
		return true;
	}

	/** Apply scheduled open/close times. Called lazily on page views and hourly by cron. */
	public static function apply_schedule( $meeting_id = null ) {
		global $wpdb;
		$t   = FV_DB::t( 'ballots' );
		$now = FV_DB::now();
		$scope = $meeting_id ? $wpdb->prepare( ' AND meeting_id = %d', $meeting_id ) : '';
		FV_Async::tick( $meeting_id ); // Asynchronous meetings open, remind and close (and count) on time.

		$to_open = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'draft' AND opens_at IS NOT NULL AND opens_at <= %s AND (closes_at IS NULL OR closes_at > %s)" . $scope, $now, $now ) );
		foreach ( $to_open as $id ) {
			self::open( FV_DB::ballot( $id ) );
		}
		$to_close = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'open' AND closes_at IS NOT NULL AND closes_at <= %s" . $scope, $now ) );
		foreach ( $to_close as $id ) {
			self::close( FV_DB::ballot( $id ) );
		}
	}

	public static function cron() {
		FV_Auth::purge_expired();
		self::apply_schedule();
	}

	public static function meeting_has_open_ballot( $meeting_id ) {
		return (bool) FV_DB::ballots( $meeting_id, 'open' );
	}
}
