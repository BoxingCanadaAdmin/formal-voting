<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vote weighting.
 *
 * Equal:    every voter = 1.
 * Weighted: a province carries its membership count as its total weight.
 *           - split mode (default): divided evenly among that province's registered voters,
 *             so a province's total weight never depends on how many delegates it registers.
 *           - full mode: every voter from the province carries the full membership count.
 *           A per-voter override (e.g. a proxy holder) replaces the computed weight.
 */
class FV_Weights {

	public static function for_voter( $voter, $ballot, $meeting ) {
		if ( 'weighted' !== $ballot->weighting ) {
			return 1.0;
		}
		if ( null !== $voter->weight_override && '' !== $voter->weight_override ) {
			return (float) $voter->weight_override;
		}
		$provinces = FV_DB::provinces( $meeting->id );
		if ( empty( $voter->province ) || ! isset( $provinces[ $voter->province ] ) ) {
			return 0.0;
		}
		$members = (float) $provinces[ $voter->province ]->members;
		if ( ! $meeting->weight_split ) {
			return $members;
		}
		$count = self::province_voter_count( $meeting->id, $voter->province );
		return $count > 0 ? round( $members / $count, 4 ) : 0.0;
	}

	public static function province_voter_count( $meeting_id, $province ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . FV_DB::t( 'voters' ) . ' WHERE meeting_id = %d AND province = %s AND weight_override IS NULL',
			$meeting_id,
			$province
		) );
	}

	/** Total weight that could be cast on a ballot (for turnout %). */
	public static function eligible_total( $ballot, $meeting ) {
		$total = 0.0;
		foreach ( FV_DB::voters( $meeting->id ) as $v ) {
			$total += self::for_voter( $v, $ballot, $meeting );
		}
		return $total;
	}

	public static function fmt( $w ) {
		$w = (float) $w;
		return ( floor( $w ) == $w ) ? number_format_i18n( $w ) : number_format_i18n( $w, 2 );
	}
}
