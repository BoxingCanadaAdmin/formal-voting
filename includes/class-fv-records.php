<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Builds the official PDF record of a finalized ballot. */
class FV_Records {

	public static function build_pdf( $ballot ) {
		$was = FV_I18n::$english_record;
		FV_I18n::$english_record = true;
		try {
			return self::build_english_pdf( $ballot );
		} finally {
			FV_I18n::$english_record = $was;
		}
	}

	private static function build_english_pdf( $ballot ) {
		global $wpdb;
		$meeting = FV_DB::meeting( $ballot->meeting_id );
		$results = $ballot->results ? $ballot->results : FV_Voting::tally( $ballot );
		$voters  = FV_DB::voters( $meeting->id );
		$types   = FV_DB::meeting_types();
		$org     = FV_I18n::org( 'en' );
		$weighted = 'weighted' === $ballot->weighting;

		$pdf = new FV_PDF(
			$ballot->title,
			sprintf( '%s — %s — generated %s', $org, $meeting->title, FV_DB::local( FV_DB::now() ) )
		);
		$pdf->add_page();
		$pdf->font( false, 10 );
		$pdf->paragraph( strtoupper( $org ) );
		$pdf->heading( 'secret' === $ballot->secrecy ? 'Official Record — Secret Ballot Result' : 'Official Record of Vote', 16 );
		if ( FV_Test_Mode::item_in_test( (int) $ballot->id ) ) {
			$pdf->font( true, 11 );
			$pdf->paragraph( 'TEST MODE — NOT AN OFFICIAL RECORD / MODE ESSAI — DOCUMENT NON OFFICIEL' );
			$pdf->font( false, 10 );
		}
		$pdf->space( 4 );
		$pdf->rule();

		$pdf->definition_list( array(
			'Meeting'      => $meeting->title,
			'Meeting type' => isset( $types[ $meeting->meeting_type ] ) ? $types[ $meeting->meeting_type ] : $meeting->meeting_type,
			'Meeting date' => $meeting->meeting_date ? mysql2date( get_option( 'date_format' ), $meeting->meeting_date ) : '—',
			'Ballot'       => $ballot->title . ( $ballot->title_fr ? "\n" . $ballot->title_fr : '' ),
			'Item type'    => FV_Items::type_label( $ballot, 'en' ) . ( FV_Items::has_motion( $ballot ) ? ' — moved by ' . ( FV_Items::person( $ballot, 'mover' ) ?: '—' ) . ', seconded by ' . ( FV_Items::person( $ballot, 'seconder' ) ?: '—' ) : '' ),
			'Vote'         => 'election' === $ballot->ballot_type ? sprintf( 'Election (%d seat(s))', $ballot->max_choices ) : ( FV_Items::is_motion_vote( $ballot ) ? ( 'two_thirds' === $ballot->pass_rule ? 'Motion — special resolution (two-thirds of votes cast required)' : 'Motion — ordinary resolution (majority of votes cast required)' ) : 'Question'),
			'Weighting'    => $weighted ? 'Weighted by Member class — each Provincial/Territorial Branch casts its votes as one block' : 'Equal — one vote per voter',
			'Vote type'    => 'secret' === $ballot->secrecy ? 'Secret ballot' : 'Recorded vote',
			'Opened'       => FV_DB::local( $ballot->opened_at ),
			'Closed'       => FV_DB::local( $ballot->closed_at ),
			'Finalized'    => FV_DB::local( $ballot->finalized_at ),
		) );

		$sections = array(
			array( 'description', 'amendment' === $ballot->ballot_type ? 'Proposed change' : 'Text' ),
			array( 'description_fr', 'amendment' === $ballot->ballot_type ? 'Modification proposée' : 'Texte' ),
		);
		if ( FV_Items::has_motion( $ballot ) && 'amendment' !== $ballot->ballot_type ) {
			$sections[] = array( 'motion_text', FV_Items::was_amended( $ballot ) ? 'Motion (as amended)' : 'Motion' );
			$sections[] = array( 'motion_text_fr', FV_Items::was_amended( $ballot ) ? 'Proposition (telle que modifiée)' : 'Proposition' );
		}
		if ( 'amendment' === $ballot->ballot_type ) {
			$sections[] = array( 'amended_text', 'If carried, the motion reads' );
			$sections[] = array( 'amended_text_fr', 'Si adopté, la proposition se lit' );
		}
		foreach ( $sections as $f ) {
			$text = isset( $ballot->{$f[0]} ) ? FV_Text::plain( (string) $ballot->{$f[0]} ) : '';
			if ( '' !== $text ) {
				$pdf->space( 6 );
				$pdf->font( true, 10 );
				$pdf->paragraph( $f[1] );
				$pdf->font( false, 10 );
				$pdf->paragraph( $text );
			}
		}

		// Results.
		$pdf->space( 10 );
		$pdf->heading( 'Results', 13 );
		$an   = FV_Results::analyse( $ballot, $meeting );
		$bil  = function ( $i ) use ( $ballot ) {
			$en = FV_I18n::option( $ballot, $i, 'en' );
			$fr = FV_I18n::option( $ballot, $i, 'fr' );
			return $en === $fr ? $en : $en . ' / ' . $fr;
		};
		$rows = array();
		foreach ( $an['bars'] as $bar ) {
			$o      = $results['options'][ $bar['i'] ];
			$row    = array( $bil( $bar['i'] ), number_format( $o['count'] ) );
			if ( $weighted ) {
				$row[] = FV_Weights::fmt( $o['weight'] );
			}
			$row[]  = number_format( $bar['pct'], 2 ) . '%';
			$rows[] = $row;
		}
		if ( FV_Items::is_motion_vote( $ballot ) ) {
			$o   = $results['options'][2];
			$row = array( $bil( 2 ) . ' (not counted / non comptées)', number_format( $o['count'] ) );
			if ( $weighted ) {
				$row[] = FV_Weights::fmt( $o['weight'] );
			}
			$row[]  = '—';
			$rows[] = $row;
		} elseif ( ! empty( $results['abstentions']['count'] ) ) {
			$row = array( 'Abstain / Abstention', number_format( $results['abstentions']['count'] ) );
			if ( $weighted ) {
				$row[] = FV_Weights::fmt( $results['abstentions']['weight'] );
			}
			$row[]  = '—';
			$rows[] = $row;
		}
		$pct_head = FV_Items::is_motion_vote( $ballot ) ? '% of votes cast' : ( $weighted ? '% of votes' : '% of ballots' );
		if ( $weighted ) {
			$pdf->table( array( 'Option', 'Branches', 'Votes', $pct_head ), $rows, array( 0.46, 0.14, 0.2, 0.2 ), array( 'L', 'R', 'R', 'R' ) );
		} else {
			$pdf->table( array( 'Option', 'Votes', $pct_head ), $rows, array( 0.6, 0.2, 0.2 ), array( 'L', 'R', 'R' ) );
		}

		// Formal declaration in both languages.
		$pdf->heading( 'Declaration of result / Déclaration du résultat', 12 );
		foreach ( array( 'en', 'fr' ) as $l ) {
			$d = FV_Results::declaration( $ballot, $an, $l );
			$pdf->font( true, 11 );
			$pdf->paragraph( $d['headline'] );
			$pdf->font( false, 10 );
			foreach ( $d['names'] as $n ) {
				$pdf->paragraph( '•  ' . $n, 12 );
			}
			foreach ( $d['lines'] as $line ) {
				$pdf->paragraph( $line );
			}
			$pdf->space( 6 );
		}

		$eligible_w = FV_Weights::eligible_total( $ballot, $meeting );
		$units      = FV_Weights::eligible_units( $ballot, $meeting );
		$summary    = array();
		if ( $weighted ) {
			$summary['Branches voting'] = sprintf( '%d of %d Branches with registered delegates', $results['ballots'], $units );
			$summary['Votes cast']      = sprintf( '%s of %s available (%s%%)', FV_Weights::fmt( $results['weight_cast'] ), FV_Weights::fmt( $eligible_w ), $eligible_w > 0 ? number_format( 100 * $results['weight_cast'] / $eligible_w, 1 ) : '0' );
		} else {
			$summary['Ballots cast'] = sprintf( '%d of %d eligible voters (%s%%)', $results['ballots'], $units, $units ? number_format( 100 * $results['ballots'] / $units, 1 ) : '0' );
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

		$voted  = $wpdb->get_results( $wpdb->prepare( 'SELECT voter_id, block_key, weight, voted_at FROM ' . FV_DB::t( 'participation' ) . ' WHERE ballot_id = %d', $ballot->id ), OBJECT_K );
		$blocks = array();
		foreach ( $voted as $row ) {
			$blocks[ $row->block_key ] = $row;
		}
		$by_id = array();
		foreach ( $voters as $v ) {
			$by_id[ $v->id ] = $v;
		}
		$who = function ( $voter_id ) use ( $by_id ) {
			$v = isset( $by_id[ $voter_id ] ) ? $by_id[ $voter_id ] : null;
			return $v ? ( $v->name ? $v->name . ' (' . $v->email . ')' : $v->email ) : 'Delegate #' . $voter_id;
		};
		$votes = 'secret' === $ballot->secrecy ? array() : $wpdb->get_results( $wpdb->prepare( 'SELECT voter_id, choices, weight, cast_at FROM ' . FV_DB::t( 'votes' ) . ' WHERE ballot_id = %d', $ballot->id ), OBJECT_K );
		$labels = function ( $json ) use ( $ballot ) {
			$out = array();
			foreach ( (array) json_decode( $json, true ) as $c ) {
				$out[] = FV_I18n::option( $ballot, $c, 'en' );
			}
			return $out ? implode( '; ', $out ) : 'Abstain';
		};

		if ( 'secret' === $ballot->secrecy ) {
			$pdf->space( 10 );
			$pdf->heading( 'Ballot secrecy and destruction', 13 );
			$pdf->paragraph( sprintf(
				'This was a secret ballot. Individual ballots were stored without any link to the voter and were permanently deleted on %s after the results above were tallied (%d ballots destroyed). Only the aggregate results and the list of who participated are retained.',
				FV_DB::local( isset( $results['destroyed_at'] ) ? $results['destroyed_at'] : $ballot->finalized_at ),
				isset( $results['destroyed'] ) ? $results['destroyed'] : 0
			) );
			$pdf->space( 8 );
			$pdf->heading( $weighted ? 'Participation by Branch (who voted — not how)' : 'Participation (who voted — not how)', 12 );
		} else {
			$pdf->space( 10 );
			$pdf->heading( $weighted ? 'Votes by Branch' : 'Individual votes', 13 );
		}

		if ( $weighted ) {
			$rows = array();
			foreach ( FV_Weights::voting_branches( $meeting->id ) as $code => $p ) {
				$cls  = FV_Weights::class_for( $p->members );
				$cast = isset( $blocks[ 'P:' . $code ] ) ? $blocks[ 'P:' . $code ] : null;
				$row  = array(
					$p->name . ' (' . $code . ')',
					$cls['class'],
					FV_Weights::fmt( $cast ? $cast->weight : $cls['votes'] ),
					$cast ? $who( $cast->voter_id ) : 'Did not vote',
				);
				if ( 'secret' !== $ballot->secrecy ) {
					$row[] = $cast && isset( $votes[ $cast->voter_id ] ) ? $labels( $votes[ $cast->voter_id ]->choices ) : '';
				}
				$row[]  = $cast ? FV_DB::local( $cast->voted_at, 'Y-m-d H:i' ) : '';
				$rows[] = $row;
			}
			if ( 'secret' === $ballot->secrecy ) {
				$pdf->table( array( 'Branch', 'Class', 'Votes', 'Cast by', 'Time' ), $rows, array( 0.3, 0.08, 0.09, 0.36, 0.17 ), array( 'L', 'L', 'R', 'L', 'L' ), 8 );
			} else {
				$pdf->table( array( 'Branch', 'Class', 'Votes', 'Cast by', 'Vote', 'Time' ), $rows, array( 0.22, 0.07, 0.08, 0.27, 0.22, 0.14 ), array( 'L', 'L', 'R', 'L', 'L', 'L' ), 8 );
			}
			$pdf->font( false, 8 );
			$pdf->paragraph( 'Member class is based on paid registered Registrants as of December 31 of the preceding year: ' . implode( '; ', array_map( function ( $c ) { return 'Class ' . $c['class'] . ' = ' . $c['votes'] . ( 1 === (int) $c['votes'] ? ' vote' : ' votes' ); }, FV_Weights::classes() ) ) . '. Each Branch\'s votes were cast as a single block by the first of its delegates to vote.' );
			$pdf->font( false, 10 );
		} elseif ( 'secret' === $ballot->secrecy ) {
			$rows = array();
			foreach ( $voters as $v ) {
				$rows[] = array( $v->name ? $v->name : $v->email, $v->province, isset( $voted[ $v->id ] ) ? 'Voted' : 'Did not vote' );
			}
			$pdf->table( array( 'Voter', 'Branch', 'Status' ), $rows, array( 0.55, 0.15, 0.3 ) );
		} else {
			$rows = array();
			foreach ( $voters as $v ) {
				$rows[] = isset( $votes[ $v->id ] )
					? array( $v->name ? $v->name : '—', $v->email, $v->province, $labels( $votes[ $v->id ]->choices ), FV_DB::local( $votes[ $v->id ]->cast_at, 'Y-m-d H:i' ) )
					: array( $v->name ? $v->name : '—', $v->email, $v->province, 'Did not vote', '' );
			}
			$pdf->table( array( 'Name', 'Email', 'Branch', 'Vote', 'Time' ), $rows, array( 0.2, 0.3, 0.08, 0.27, 0.15 ), array(), 8 );
		}

		$pdf->space( 14 );
		$pdf->font( false, 8 );
		$pdf->paragraph( 'Voters were verified by a private link sent to their registered email address. This record was generated automatically by the Boxing Canada Committees system; its SHA-256 fingerprint is stored in the system so later copies can be checked against the original.' );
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
