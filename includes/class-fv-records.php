<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Builds the official PDF record of a finalized ballot. */
class FV_Records {

	public static function build_pdf( $ballot ) {
		global $wpdb;
		$meeting = FV_DB::meeting( $ballot->meeting_id );
		$results = $ballot->results ? $ballot->results : FV_Voting::tally( $ballot );
		$voters  = FV_DB::voters( $meeting->id );
		$types   = FV_DB::meeting_types();
		$org     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$weighted = 'weighted' === $ballot->weighting;

		$pdf = new FV_PDF(
			$ballot->title,
			sprintf( '%s — %s — generated %s', $org, $meeting->title, FV_DB::local( FV_DB::now() ) )
		);
		$pdf->add_page();
		$pdf->font( false, 10 );
		$pdf->paragraph( strtoupper( $org ) );
		$pdf->heading( 'secret' === $ballot->secrecy ? 'Official Record — Secret Ballot Result' : 'Official Record of Vote', 16 );
		$pdf->space( 4 );
		$pdf->rule();

		$pdf->definition_list( array(
			'Meeting'      => $meeting->title,
			'Meeting type' => isset( $types[ $meeting->meeting_type ] ) ? $types[ $meeting->meeting_type ] : $meeting->meeting_type,
			'Meeting date' => $meeting->meeting_date ? mysql2date( get_option( 'date_format' ), $meeting->meeting_date ) : '—',
			'Ballot'       => $ballot->title,
			'Ballot type'  => 'election' === $ballot->ballot_type ? sprintf( 'Election (select up to %d)', $ballot->max_choices ) : 'Motion / question',
			'Weighting'    => $weighted ? ( $meeting->weight_split ? 'Weighted by provincial membership (split among delegates)' : 'Weighted by provincial membership (full weight per delegate)' ) : 'Equal — one vote per voter',
			'Vote type'    => 'secret' === $ballot->secrecy ? 'Secret ballot' : 'Recorded vote',
			'Opened'       => FV_DB::local( $ballot->opened_at ),
			'Closed'       => FV_DB::local( $ballot->closed_at ),
			'Finalized'    => FV_DB::local( $ballot->finalized_at ),
		) );

		if ( $ballot->description ) {
			$pdf->space( 6 );
			$pdf->font( true, 10 );
			$pdf->paragraph( 'Text of the motion / ballot' );
			$pdf->font( false, 10 );
			$pdf->paragraph( wp_strip_all_tags( $ballot->description ) );
		}

		// Results.
		$pdf->space( 10 );
		$pdf->heading( 'Results', 13 );
		$base = $weighted ? (float) $results['weight_cast'] : (float) $results['ballots'];
		$rows = array();
		foreach ( $results['options'] as $o ) {
			$val    = $weighted ? (float) $o['weight'] : (float) $o['count'];
			$row    = array( $o['label'], number_format( $o['count'] ) );
			if ( $weighted ) {
				$row[] = FV_Weights::fmt( $o['weight'] );
			}
			$row[]  = $base > 0 ? number_format( 100 * $val / $base, 2 ) . '%' : '—';
			$rows[] = $row;
		}
		if ( $weighted ) {
			$pdf->table( array( 'Option', 'Ballots', 'Weighted votes', '% of weight cast' ), $rows, array( 0.46, 0.14, 0.2, 0.2 ), array( 'L', 'R', 'R', 'R' ) );
		} else {
			$pdf->table( array( 'Option', 'Votes', '% of ballots cast' ), $rows, array( 0.6, 0.2, 0.2 ), array( 'L', 'R', 'R' ) );
		}

		$eligible_w = FV_Weights::eligible_total( $ballot, $meeting );
		$summary    = array(
			'Ballots cast'    => sprintf( '%d of %d eligible voters (%s%%)', $results['ballots'], count( $voters ), count( $voters ) ? number_format( 100 * $results['ballots'] / count( $voters ), 1 ) : '0' ),
		);
		if ( $weighted ) {
			$summary['Weight cast'] = sprintf( '%s of %s eligible (%s%%)', FV_Weights::fmt( $results['weight_cast'] ), FV_Weights::fmt( $eligible_w ), $eligible_w > 0 ? number_format( 100 * $results['weight_cast'] / $eligible_w, 1 ) : '0' );
		}
		if ( 'election' === $ballot->ballot_type && $ballot->max_choices > 1 ) {
			$summary['Note'] = 'Voters could select more than one option, so percentages may total more than 100%.';
		}
		if ( isset( $results['integrity_ok'] ) ) {
			$summary['Integrity check'] = $results['integrity_ok']
				? sprintf( 'Passed — %d ballots match %d participation records.', $results['ballots'], $results['participation'] )
				: sprintf( 'WARNING — %d ballots vs %d participation records.', $results['ballots'], $results['participation'] );
		}
		$pdf->definition_list( $summary );

		// Per-voter section.
		$voted = $wpdb->get_results( $wpdb->prepare( 'SELECT voter_id, weight, voted_at FROM ' . FV_DB::t( 'participation' ) . ' WHERE ballot_id = %d', $ballot->id ), OBJECT_K );

		if ( 'secret' === $ballot->secrecy ) {
			$pdf->space( 10 );
			$pdf->heading( 'Ballot secrecy and destruction', 13 );
			$pdf->paragraph( sprintf(
				'This was a secret ballot. Individual ballots were stored without any link to the voter and were permanently deleted on %s after the results above were tallied (%d ballots destroyed). Only the aggregate results and the list of who participated are retained.',
				FV_DB::local( isset( $results['destroyed_at'] ) ? $results['destroyed_at'] : $ballot->finalized_at ),
				isset( $results['destroyed'] ) ? $results['destroyed'] : 0
			) );
			$pdf->space( 8 );
			$pdf->heading( 'Participation (who voted — not how)', 12 );
			$rows = array();
			foreach ( $voters as $v ) {
				$rows[] = array( $v->name ? $v->name : $v->email, $v->province, isset( $voted[ $v->id ] ) ? 'Voted' : 'Did not vote' );
			}
			$pdf->table( array( 'Voter', 'Province', 'Status' ), $rows, array( 0.55, 0.15, 0.3 ) );
		} else {
			$votes = $wpdb->get_results( $wpdb->prepare( 'SELECT voter_id, choices, weight, cast_at FROM ' . FV_DB::t( 'votes' ) . ' WHERE ballot_id = %d', $ballot->id ), OBJECT_K );
			$pdf->space( 10 );
			$pdf->heading( 'Individual votes', 13 );
			$rows = array();
			foreach ( $voters as $v ) {
				if ( isset( $votes[ $v->id ] ) ) {
					$labels = array();
					foreach ( (array) json_decode( $votes[ $v->id ]->choices, true ) as $c ) {
						$labels[] = isset( $ballot->options[ $c ] ) ? $ballot->options[ $c ] : '#' . $c;
					}
					$row = array( $v->name ? $v->name : '—', $v->email, $v->province, implode( '; ', $labels ), FV_DB::local( $votes[ $v->id ]->cast_at, 'Y-m-d H:i' ) );
					if ( $weighted ) {
						array_splice( $row, 3, 0, FV_Weights::fmt( $votes[ $v->id ]->weight ) );
					}
				} else {
					$row = array( $v->name ? $v->name : '—', $v->email, $v->province, 'Did not vote', '' );
					if ( $weighted ) {
						array_splice( $row, 3, 0, '' );
					}
				}
				$rows[] = $row;
			}
			if ( $weighted ) {
				$pdf->table( array( 'Name', 'Email', 'Prov.', 'Weight', 'Vote', 'Time' ), $rows, array( 0.18, 0.25, 0.07, 0.1, 0.25, 0.15 ), array( 'L', 'L', 'L', 'R', 'L', 'L' ), 8 );
			} else {
				$pdf->table( array( 'Name', 'Email', 'Prov.', 'Vote', 'Time' ), $rows, array( 0.2, 0.3, 0.08, 0.27, 0.15 ), array(), 8 );
			}
		}

		$pdf->space( 14 );
		$pdf->font( false, 8 );
		$pdf->paragraph( 'Voters were verified by a private link sent to their registered email address. This record was generated automatically by the Formal Voting system; its SHA-256 fingerprint is stored in the system so later copies can be checked against the original.' );
		$pdf->space( 24 );
		$pdf->font( false, 10 );
		$pdf->paragraph( 'Certified by: ____________________________      Date: ________________' );
		$pdf->paragraph( '(Secretary / Chief Returning Officer)' );

		return $pdf->output();
	}

	/** Generate and store the PDF on finalization. */
	public static function generate( $ballot ) {
		FV_Install::create_records_dir();
		$bytes = self::build_pdf( $ballot );
		$name  = sprintf( 'ballot-%d-%s-%s.pdf', $ballot->id, gmdate( 'Ymd-His' ), wp_generate_password( 8, false ) );
		$path  = FV_Install::records_dir() . '/' . $name;
		if ( false === file_put_contents( $path, $bytes ) ) {
			return new WP_Error( 'fv_write', 'Could not write PDF record.' );
		}
		return array( 'file' => $name, 'hash' => hash( 'sha256', $bytes ) );
	}

	public static function filename( $ballot ) {
		return sanitize_file_name( 'vote-record-' . $ballot->id . '-' . sanitize_title( $ballot->title ) . '.pdf' );
	}
}
