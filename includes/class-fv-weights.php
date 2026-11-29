<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vote weighting.
 *
 * Equal:    one vote per registered voter.
 *
 * Weighted (Members' class votes, per the by-laws):
 *   Each Provincial/Territorial Branch is assigned a class from its paid registered
 *   Registrants as of December 31 of the preceding year:
 *     Class A  1,500 or more Registrants        5 votes
 *     Class B  300 to 1,499 Registrants         3 votes
 *     Class C  fewer than 300 Registrants       1 vote
 *   A Branch's votes are cast as a single block: the first of its registered delegates to
 *   vote casts all of them, and no other delegate of that Branch can vote on that ballot.
 *
 * The class table can be changed with the 'fv_member_classes' filter.
 */
class FV_Weights {

	public static function classes() {
		return apply_filters( 'fv_member_classes', array(
			array( 'class' => 'A', 'min' => 1500, 'votes' => 5 ),
			array( 'class' => 'B', 'min' => 300, 'votes' => 3 ),
			array( 'class' => 'C', 'min' => 0, 'votes' => 1 ),
		) );
	}

	/** Class row (class, min, votes) for a registrant count. */
	public static function class_for( $registrants ) {
		$registrants = (int) $registrants;
		$rows        = self::classes();
		usort( $rows, function ( $a, $b ) {
			return $b['min'] - $a['min'];
		} );
		foreach ( $rows as $row ) {
			if ( $registrants >= $row['min'] ) {
				return $row;
			}
		}
		return end( $rows );
	}

	public static function is_block( $ballot ) {
		return 'weighted' === $ballot->weighting;
	}

	/** The unit that may vote once: the Branch for weighted ballots, the person otherwise. */
	public static function block_key( $voter, $ballot ) {
		return self::is_block( $ballot ) ? 'P:' . $voter->province : 'V:' . (int) $voter->id;
	}

	/** Returns the province row for a voter, or null if they don't represent a known Branch. */
	public static function branch( $voter, $meeting_id ) {
		if ( empty( $voter->province ) ) {
			return null;
		}
		$provinces = FV_DB::provinces( $meeting_id );
		return isset( $provinces[ $voter->province ] ) ? $provinces[ $voter->province ] : null;
	}

	public static function for_voter( $voter, $ballot, $meeting ) {
		if ( ! self::is_block( $ballot ) ) {
			return 1.0;
		}
		$branch = self::branch( $voter, $meeting->id );
		if ( ! $branch ) {
			return 0.0;
		}
		$c = self::class_for( $branch->members );
		return (float) $c['votes'];
	}

	/** Branches that can vote on a weighted ballot: known provinces with at least one registered delegate. */
	public static function voting_branches( $meeting_id ) {
		$provinces = FV_DB::provinces( $meeting_id );
		$out       = array();
		foreach ( FV_DB::eligible_voters( $meeting_id ) as $v ) {
			if ( $v->province && isset( $provinces[ $v->province ] ) ) {
				$out[ $v->province ] = $provinces[ $v->province ];
			}
		}
		ksort( $out );
		return $out;
	}

	/** Total weight that could be cast on a ballot. */
	public static function eligible_total( $ballot, $meeting ) {
		if ( ! self::is_block( $ballot ) ) {
			return (float) count( FV_DB::eligible_voters( $meeting->id ) );
		}
		$total = 0.0;
		foreach ( self::voting_branches( $meeting->id ) as $p ) {
			$c      = self::class_for( $p->members );
			$total += $c['votes'];
		}
		return $total;
	}

	/** Number of voting units (Branches or people). */
	public static function eligible_units( $ballot, $meeting ) {
		return self::is_block( $ballot ) ? count( self::voting_branches( $meeting->id ) ) : count( FV_DB::eligible_voters( $meeting->id ) );
	}

	/** Make sure a Branch code used by a member exists in the meeting's Branch table. */
	public static function ensure_branch( $meeting_id, $code ) {
		global $wpdb;
		if ( ! $code || isset( FV_DB::provinces( $meeting_id )[ $code ] ) ) {
			return;
		}
		$names = FV_DB::default_provinces();
		$wpdb->insert( FV_DB::t( 'provinces' ), array( 'meeting_id' => $meeting_id, 'code' => $code, 'name' => $names[ $code ] ?? $code, 'members' => 0 ) );
	}

	public static function fmt( $w ) {
		$w = (float) $w;
		return ( floor( $w ) == $w ) ? number_format_i18n( $w ) : number_format_i18n( $w, 2 );
	}
}
