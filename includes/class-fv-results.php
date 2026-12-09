<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interprets a ballot's tally: when results may be shown, the outcome (carried / defeated /
 * elected / tie) and a bilingual formal declaration, plus the bar chart used on the voter page
 * and in the admin.
 */
class FV_Results {

	/** Every eligible voting unit (person, or Branch for block votes) has voted. */
	public static function complete( $ballot, $meeting ) {
		$units = FV_Weights::eligible_units( $ballot, $meeting );
		return $units > 0 && FV_Voting::participation_count( $ballot->id ) >= $units;
	}

	/** Results are shown once voting is closed, or as soon as every eligible vote is in. */
	public static function available( $ballot, $meeting ) {
		if ( in_array( $ballot->status, array( 'closed', 'finalized' ), true ) ) {
			return true;
		}
		// Asynchronous meetings: votes can still change, so results stay hidden until the meeting closes.
		return 'open' === $ballot->status && ! FV_Async::is_async( $meeting ) && self::complete( $ballot, $meeting );
	}

	/** Structured outcome, language-neutral. */
	public static function analyse( $ballot, $meeting ) {
		$r        = FV_Voting::tally( $ballot );
		$weighted = FV_Weights::is_block( $ballot );
		$val      = function ( $o ) use ( $weighted ) {
			return $weighted ? (float) $o['weight'] : (float) $o['count'];
		};
		$out = array(
			'tally'      => $r,
			'weighted'   => $weighted,
			'type'       => $ballot->ballot_type,
			'bars'       => array(),
			'abstain'    => 0.0,
			'outcome'    => '',
			'names'      => array(),
			'tied'       => array(),
			'units_cast' => (int) $r['ballots'],
			'units'      => FV_Weights::eligible_units( $ballot, $meeting ),
			'votes_cast' => (float) $r['weight_cast'],
			'votes_all'  => FV_Weights::eligible_total( $ballot, $meeting ),
		);

		// Asynchronous meetings: too few voting members took part for the vote to decide anything.
		$q = FV_Async::quorum( $meeting );
		if ( $q ) {
			$out['quorum']        = $q;
			$out['quorum_voters'] = FV_Async::voters_in( $ballot );
		}
		if ( FV_Items::is_motion_vote( $ballot ) ) {
			$for     = isset( $r['options'][0] ) ? $val( $r['options'][0] ) : 0;
			$against = isset( $r['options'][1] ) ? $val( $r['options'][1] ) : 0;
			$abst    = isset( $r['options'][2] ) ? $val( $r['options'][2] ) : 0;
			$cast    = $for + $against;
			$out['for']     = $for;
			$out['against'] = $against;
			$out['abstain'] = $abst;
			$out['cast']    = $cast;
			$out['rule']    = 'two_thirds' === $ballot->pass_rule ? 'two_thirds' : 'majority';
			$out['bars']    = array(
				array( 'i' => 0, 'value' => $for, 'pct' => $cast > 0 ? 100 * $for / $cast : 0 ),
				array( 'i' => 1, 'value' => $against, 'pct' => $cast > 0 ? 100 * $against / $cast : 0 ),
			);
			if ( $q && $out['quorum_voters'] < $q ) {
				$out['outcome'] = 'no_quorum';
			} elseif ( $cast <= 0 ) {
				$out['outcome'] = 'no_votes';
			} elseif ( 'two_thirds' === $out['rule'] ) {
				// Compare with integers-scaled values to avoid floating point edge cases at exactly 2/3.
				$out['outcome'] = ( 3 * $for >= 2 * $cast ) ? 'carried' : 'defeated';
			} else {
				$out['outcome'] = ( 2 * $for > $cast ) ? 'carried' : ( $for == $against ? 'tie_defeated' : 'defeated' );
			}
			return $out;
		}

		// Elections and questions.
		$base = (float) ( $weighted ? $r['weight_cast'] : $r['ballots'] );
		foreach ( $r['options'] as $i => $o ) {
			$out['bars'][] = array( 'i' => $i, 'value' => $val( $o ), 'pct' => $base > 0 ? 100 * $val( $o ) / $base : 0 );
		}
		$out['abstain'] = isset( $r['abstentions'] ) ? (float) ( $weighted ? $r['abstentions']['weight'] : $r['abstentions']['count'] ) : 0;

		$sorted = $out['bars'];
		usort( $sorted, function ( $a, $b ) {
			return $b['value'] <=> $a['value'];
		} );
		$seats = 'election' === $ballot->ballot_type ? max( 1, (int) $ballot->max_choices ) : 1;
		if ( $q && $out['quorum_voters'] < $q ) {
			$out['outcome'] = 'no_quorum';
			return $out;
		}
		if ( ! $sorted || $sorted[0]['value'] <= 0 ) {
			$out['outcome'] = 'election' === $ballot->ballot_type ? 'elec_none' : 'no_votes';
			return $out;
		}
		$cut       = isset( $sorted[ $seats - 1 ] ) ? $sorted[ $seats - 1 ]['value'] : 0;
		$above     = array_values( array_filter( $sorted, function ( $b ) use ( $cut ) { return $b['value'] > $cut; } ) );
		$at        = array_values( array_filter( $sorted, function ( $b ) use ( $cut ) { return $b['value'] == $cut && $cut > 0; } ) );
		$remaining = $seats - count( $above );
		if ( count( $at ) <= $remaining ) {
			$winners      = array_merge( $above, $at );
			$out['names'] = wp_list_pluck( $winners, 'i' );
			$out['outcome'] = 'election' === $ballot->ballot_type ? 'elected' : 'question_win';
		} else {
			$out['names'] = wp_list_pluck( $above, 'i' );
			$out['tied']  = wp_list_pluck( $at, 'i' );
			$out['outcome'] = 'election' === $ballot->ballot_type ? 'elec_tie' : 'question_tie';
		}
		return $out;
	}

	private static function votes_label( $n, $lang ) {
		return 1 == $n ? FV_I18n::in( $lang, 'one_vote' ) : FV_I18n::in( $lang, 'n_votes', FV_I18n::num( $n, $lang ) );
	}

	/**
	 * Formal declaration lines in one language.
	 * Returns array( 'headline' => string, 'lines' => string[], 'success' => bool|null ).
	 */
	public static function declaration( $ballot, $a, $lang ) {
		$opt   = function ( $i ) use ( $ballot, $lang ) {
			return FV_I18n::option( $ballot, $i, $lang );
		};
		$list  = function ( $ids ) use ( $opt, $lang ) {
			$names = array_map( $opt, $ids );
			if ( count( $names ) < 2 ) {
				return implode( '', $names );
			}
			$last = array_pop( $names );
			return implode( ', ', $names ) . ( 'fr' === $lang ? ' et ' : ' and ' ) . $last;
		};
		$out = array( 'headline' => '', 'names' => array(), 'lines' => array(), 'success' => null );

		switch ( $a['outcome'] ) {
			case 'carried':
			case 'defeated':
			case 'tie_defeated':
				$ok   = 'carried' === $a['outcome'];
				$base = $ok ? 'carried' : 'defeated';
				if ( 'amendment' === $ballot->ballot_type ) {
					$base = ( 'substitute' === $ballot->amend_kind ? 'subst_' : 'amend_' ) . ( $ok ? 'carried' : 'defeated' );
				} elseif ( FV_Items::was_amended( $ballot ) ) {
					$base .= '_amd';
				}
				$out['headline'] = FV_I18n::in( $lang, $base );
				$out['success']  = 'carried' === $a['outcome'];
				$out['lines'][]  = FV_I18n::in( $lang, 'motion_detail',
					self::votes_label( $a['for'], $lang ), FV_I18n::pct( $a['cast'] > 0 ? 100 * $a['for'] / $a['cast'] : 0, $lang ),
					self::votes_label( $a['against'], $lang ), FV_I18n::pct( $a['cast'] > 0 ? 100 * $a['against'] / $a['cast'] : 0, $lang ),
					FV_I18n::num( $a['cast'], $lang ) );
				if ( 'tie_defeated' === $a['outcome'] ) {
					$out['lines'][] = FV_I18n::in( $lang, 'tie_defeated' );
				}
				$out['lines'][] = FV_I18n::in( $lang, 'two_thirds' === $a['rule'] ? 'rule_twothirds' : 'rule_majority' );
				break;
			case 'no_quorum':
				$out['headline'] = FV_I18n::in( $lang, 'no_quorum' );
				$out['success']  = false;
				$out['lines'][]  = FV_I18n::in( $lang, 'no_quorum_detail', (int) $a['quorum_voters'], (int) $a['quorum'] );
				break;
			case 'no_votes':
				$out['headline'] = FV_Items::is_motion_vote( $ballot ) ? FV_I18n::in( $lang, 'defeated' ) : FV_I18n::in( $lang, 'no_votes' );
				$out['success']  = false;
				if ( FV_Items::is_motion_vote( $ballot ) ) {
					$out['lines'][] = FV_I18n::in( $lang, 'no_votes' );
				}
				break;
			case 'elected':
				$out['headline'] = FV_I18n::in( $lang, count( $a['names'] ) > 1 ? 'elected_many' : 'elected_one' );
				$out['success']  = true;
				$out['names']    = array_map( $opt, $a['names'] );
				break;
			case 'elec_tie':
				if ( $a['names'] ) {
					$out['headline'] = FV_I18n::in( $lang, count( $a['names'] ) > 1 ? 'elected_many' : 'elected_one' );
					$out['names']    = array_map( $opt, $a['names'] );
					$out['lines'][]  = FV_I18n::in( $lang, 'elec_tie', $list( $a['tied'] ) );
				} else {
					$out['headline'] = FV_I18n::in( $lang, 'elec_tie', $list( $a['tied'] ) );
				}
				break;
			case 'elec_none':
				$out['headline'] = FV_I18n::in( $lang, 'elec_none' );
				$out['success']  = false;
				break;
			case 'question_win':
				$out['headline'] = FV_I18n::in( $lang, 'question_win', $opt( $a['names'][0] ) );
				$out['success']  = true;
				break;
			case 'question_tie':
				$out['headline'] = FV_I18n::in( $lang, 'question_tie', $list( $a['tied'] ) );
				break;
		}
		return $out;
	}

	public static function turnout_line( $a, $lang ) {
		if ( $a['weighted'] ) {
			return FV_I18n::in( $lang, 'turnout_w', FV_I18n::num( $a['units_cast'], $lang ), FV_I18n::num( $a['units'], $lang ), FV_I18n::num( $a['votes_cast'], $lang ), FV_I18n::num( $a['votes_all'], $lang ) );
		}
		return FV_I18n::in( $lang, 'turnout_e', FV_I18n::num( $a['units_cast'], $lang ), FV_I18n::num( $a['units'], $lang ) );
	}

	/** Chart + declaration HTML. $langs: one or more languages to show the declaration in. */
	public static function render( $ballot, $meeting, $langs = null ) {
		$langs = $langs ? (array) $langs : array( FV_I18n::lang() );
		$lang  = $langs[0];
		$a     = self::analyse( $ballot, $meeting );
		$max   = 0;
		foreach ( $a['bars'] as $b ) {
			$max = max( $max, $b['value'] );
		}
		$winners = array_merge( $a['names'], $a['tied'] );
		if ( FV_Items::is_motion_vote( $ballot ) ) {
			$winners = 'carried' === $a['outcome'] ? array( 0 ) : ( in_array( $a['outcome'], array( 'defeated', 'tie_defeated' ), true ) ? array( 1 ) : array() );
		}
		$d0 = self::declaration( $ballot, $a, $lang );

		ob_start();
		$state = null === $d0['success'] ? 'neutral' : ( $d0['success'] ? 'success' : 'fail' );
		echo '<div class="fv-res fv-res-' . esc_attr( $state ) . '">';
		echo '<div class="fv-res-head">' . esc_html( FV_I18n::in( $lang, 'results' ) );
		if ( 'open' === $ballot->status ) {
			echo ' <span class="fv-res-sub">' . esc_html( FV_I18n::in( $lang, 'all_received' ) ) . '</span>';
		}
		echo '</div>';

		echo '<div class="fv-chart" role="img" aria-label="' . esc_attr( FV_I18n::ballot_title( $ballot, $lang ) . ' — ' . FV_I18n::in( $lang, 'results' ) ) . '">';
		foreach ( $a['bars'] as $b ) {
			$w   = $max > 0 ? 100 * $b['value'] / $max : 0;
			$win = in_array( $b['i'], $winners, true );
			$cls = 'fv-bar-row' . ( $win ? ' fv-bar-win' : '' ) . ( FV_Items::is_motion_vote( $ballot ) ? ( 0 === $b['i'] ? ' fv-bar-for' : ' fv-bar-against' ) : '' );
			printf(
				'<div class="%1$s"><div class="fv-bar-label">%2$s</div><div class="fv-bar-track"><div class="fv-bar-fill" style="width:%3$.2f%%"></div></div><div class="fv-bar-val"><strong>%4$s</strong> <span>%5$s</span></div></div>',
				esc_attr( $cls ),
				esc_html( FV_I18n::option( $ballot, $b['i'], $lang ) ),
				$w,
				esc_html( FV_I18n::num( $b['value'], $lang ) ),
				esc_html( FV_I18n::pct( $b['pct'], $lang ) )
			);
		}
		echo '</div>';
		if ( $a['abstain'] > 0 ) {
			echo '<p class="fv-res-note">' . esc_html( FV_I18n::in( $lang, 'abstentions', FV_I18n::num( $a['abstain'], $lang ) ) ) . '</p>';
		}
		echo '<p class="fv-res-note">' . esc_html( self::turnout_line( $a, $lang ) ) . '</p>';

		foreach ( $langs as $l ) {
			$d = $l === $lang ? $d0 : self::declaration( $ballot, $a, $l );
			echo '<div class="fv-declare" lang="' . esc_attr( $l ) . '">';
			echo '<p class="fv-declare-head">' . esc_html( $d['headline'] ) . '</p>';
			if ( $d['names'] ) {
				echo '<ul>';
				foreach ( $d['names'] as $n ) {
					echo '<li>' . esc_html( $n ) . '</li>';
				}
				echo '</ul>';
			}
			foreach ( $d['lines'] as $line ) {
				echo '<p>' . esc_html( $line ) . '</p>';
			}
			echo '</div>';
		}
		if ( 'open' === $ballot->status ) {
			echo '<p class="fv-res-note"><em>' . esc_html( FV_I18n::in( $lang, 'still_open' ) ) . '</em></p>';
		}
		echo '</div>';
		return ob_get_clean();
	}

	/** Change-detection signature for the 2-second poll: anything on the agenda a voter can see. */
	public static function signature( $meeting, $voter = null, $detail = false ) {
		// Meeting started/ended, and your own attendance: the page refreshes so check-in and the "I'm here" box update.
		$parts = array( 'cur:' . (int) $meeting->current_item_id, 'st:' . $meeting->status, 'me:' . ( $voter ? (int) $voter->present : '-' ) );
		foreach ( FV_Attachments::for_meeting( $meeting->id ) as $bid => $list ) {
			$parts[] = 'att' . $bid . ':' . md5( wp_json_encode( array_map( function ( $a ) {
				return array( $a->id, $a->scope, $a->title, $a->title_fr, $a->lang, $a->sort_order, $a->url );
			}, $list ) ) );
		}
		foreach ( FV_DB::ballots( $meeting->id ) as $b ) {
			$p = implode( ':', array(
				$b->id,
				(int) $b->parent_id,
				$b->status,
				FV_Items::motion_state( $b ),
				(int) $b->completed,
				md5( $b->title . '|' . $b->title_fr . '|' . $b->description . '|' . $b->description_fr . '|' . $b->motion_text . '|' . $b->motion_text_fr . '|' . FV_Items::person( $b, 'mover' ) . '|' . FV_Items::person( $b, 'seconder' ) . '|' . $b->disposition_note ),
				( FV_Items::is_votable( $b ) && self::available( $b, $meeting ) ) ? 'R' : '-',
			) );
			if ( $voter && FV_Items::is_votable( $b ) && 'draft' !== $b->status ) {
				$p .= ':' . ( FV_DB::block_cast( $b->id, FV_Weights::block_key( $voter, $b ) ) ? 'V' : '-' );
			}
			if ( $detail && 'draft' !== $b->status ) {
				$p .= ':' . FV_Voting::participation_count( $b->id );
			}
			$parts[] = $p;
		}
		$parts[] = FV_Minute_Notes::signature_part( $meeting, $voter, $detail );
		return md5( implode( '|', $parts ) . '|' . FV_VERSION );
	}
}
