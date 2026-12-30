<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Small data-access helper. All datetimes are stored in UTC. */
class FV_DB {

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'fv_' . $name;
	}

	public static function now() {
		return current_time( 'mysql', true );
	}

	/** Format a stored UTC datetime in the site's timezone. */
	public static function local( $utc, $format = '' ) {
		if ( empty( $utc ) ) {
			return '—';
		}
		if ( ( ! $format || get_option( 'date_format' ) === $format || get_option( 'time_format' ) === $format ) && FV_I18n::screens_in_french() ) {
			return ! $format ? FV_I18n::datetime( $utc, 'fr' ) : ( get_option( 'time_format' ) === $format ? get_date_from_gmt( $utc, 'G \\h i' ) : FV_I18n::date( $utc, 'fr' ) );
		}
		$format = $format ? $format : get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		return get_date_from_gmt( $utc, $format );
	}

	public static function meeting( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'meetings' ) . ' WHERE id = %d', $id ) );
	}

	public static function meetings() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::t( 'meetings' ) . ' ORDER BY meeting_date DESC, id DESC' );
	}

	public static function ballot( $id ) {
		global $wpdb;
		$b = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'ballots' ) . ' WHERE id = %d', $id ) );
		return $b ? self::hydrate_ballot( $b ) : null;
	}

	/**
	 * All items of a meeting in agenda order (each amendment directly after its main item).
	 * Optionally only those with a given vote status.
	 */
	public static function ballots( $meeting_id, $status = null ) {
		$out = array();
		foreach ( self::agenda( $meeting_id ) as $item ) {
			$kids = $item->children;
			unset( $item->children );
			$out[] = $item;
			foreach ( $kids as $c ) {
				$out[] = $c;
			}
		}
		if ( $status ) {
			$out = array_values( array_filter( $out, function ( $b ) use ( $status ) {
				return $b->status === $status;
			} ) );
		}
		return $out;
	}

	/** Top-level agenda items in order, each with ->children (amendments, oldest first). */
	public static function agenda( $meeting_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'ballots' ) . ' WHERE meeting_id = %d ORDER BY sort_order ASC, id ASC', $meeting_id ) );
		$rows = array_map( array( __CLASS__, 'hydrate_ballot' ), $rows );
		$top  = array();
		$kids = array();
		foreach ( $rows as $r ) {
			if ( $r->parent_id ) {
				$kids[ (int) $r->parent_id ][] = $r;
			} else {
				$top[] = $r;
			}
		}
		foreach ( $top as $t ) {
			$t->children = isset( $kids[ (int) $t->id ] ) ? $kids[ (int) $t->id ] : array();
			usort( $t->children, function ( $a, $b ) {
				return (int) $a->id - (int) $b->id;
			} );
		}
		return FV_Specials::order( $top );
	}

	public static function children( $id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'ballots' ) . ' WHERE parent_id = %d ORDER BY id ASC', $id ) );
		return array_map( array( __CLASS__, 'hydrate_ballot' ), $rows );
	}

	public static function hydrate_ballot( $b ) {
		$b->options = json_decode( $b->options, true );
		if ( ! is_array( $b->options ) ) {
			$b->options = array();
		}
		$b->options_fr = isset( $b->options_fr ) && $b->options_fr ? json_decode( $b->options_fr, true ) : array();
		if ( ! is_array( $b->options_fr ) ) {
			$b->options_fr = array();
		}
		foreach ( array( 'motion_text', 'motion_text_fr', 'motion_text_orig', 'motion_text_fr_orig', 'amended_text', 'amended_text_fr', 'mover_name', 'seconder_name', 'motion_state', 'disposition_note', 'notes', 'notes_fr', 'amend_kind', 'description_fr', 'title_fr', 'special', 'special_data', 'carry' ) as $f ) {
			if ( ! isset( $b->$f ) ) {
				$b->$f = '';
			}
		}
		if ( FV_Items::is_motion_vote( $b ) ) {
			// Motion votes always offer In favour / Opposed / Abstain (bilingual labels are built in).
			$b->options     = array( 'In favour', 'Opposed', 'Abstain' );
			$b->options_fr  = array( 'Pour', 'Contre', 'Abstention' );
			$b->max_choices = 1;
		}
		$b->results     = $b->results ? json_decode( $b->results, true ) : null;
		$b->max_choices = max( 1, (int) $b->max_choices );
		return $b;
	}

	public static function voter( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'voters' ) . ' WHERE id = %d', $id ) );
	}

	public static function voter_by_email( $meeting_id, $email ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'voters' ) . ' WHERE meeting_id = %d AND email = %s',
			$meeting_id,
			strtolower( trim( $email ) )
		) );
	}

	public static function voters( $meeting_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'voters' ) . ' WHERE meeting_id = %d ORDER BY province ASC, name ASC, email ASC',
			$meeting_id
		) );
	}

	/** Roster entries who may vote at the meeting (voting members; present ones if presence is required). */
	public static function eligible_voters( $meeting_id ) {
		$m = self::meeting( $meeting_id );
		return array_values( array_filter( self::voters( $meeting_id ), function ( $v ) use ( $m ) {
			return $m && FV_Committees::can_vote( $v, $m );
		} ) );
	}

	public static function voter_by_member( $meeting_id, $member_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'voters' ) . ' WHERE meeting_id = %d AND member_id = %d', $meeting_id, $member_id ) );
	}

	public static function provinces( $meeting_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'provinces' ) . ' WHERE meeting_id = %d ORDER BY code ASC',
			$meeting_id
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[ $r->code ] = $r;
		}
		return $out;
	}

	public static function has_voted( $ballot_id, $voter_id ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			'SELECT 1 FROM ' . self::t( 'participation' ) . ' WHERE ballot_id = %d AND voter_id = %d',
			$ballot_id,
			$voter_id
		) );
	}

	/** Participation row for a voting unit (person or Branch block), or null. */
	public static function block_cast( $ballot_id, $block_key ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'participation' ) . ' WHERE ballot_id = %d AND block_key = %s',
			$ballot_id,
			$block_key
		) );
	}

	public static function audit( $action, $detail = '', $meeting_id = null, $ballot_id = null ) {
		global $wpdb;
		$wpdb->insert( self::t( 'audit' ), array(
			'meeting_id' => $meeting_id,
			'ballot_id'  => $ballot_id,
			'user_id'    => get_current_user_id() ? get_current_user_id() : null,
			'action'     => $action,
			'detail'     => $detail,
			'created_at' => self::now(),
		) );
	}

	/** IDs of pages chosen as voting pages in any meeting. */
	public static function vote_page_ids() {
		static $ids = null;
		if ( null === $ids ) {
			global $wpdb;
			$ids = array_values( array_unique( array_filter( array_map( 'intval', array_merge(
				(array) $wpdb->get_col( 'SELECT DISTINCT vote_page_id FROM ' . self::t( 'meetings' ) . ' WHERE vote_page_id IS NOT NULL' ),
				(array) $wpdb->get_col( 'SELECT DISTINCT page_id FROM ' . self::t( 'committees' ) . ' WHERE page_id IS NOT NULL' )
			) ) ) ) );
		}
		return $ids;
	}

	/** Meeting whose voting page is $page_id (most recent first), or null. */
	public static function meeting_for_page( $page_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'meetings' ) . ' WHERE vote_page_id = %d ORDER BY id DESC LIMIT 1', $page_id ) );
	}

	public static function meeting_types() {
		return array(
			'agm'       => __( 'Annual General Meeting', 'formal-voting' ),
			'board'     => __( 'Board Meeting', 'formal-voting' ),
			'committee' => __( 'Committee Meeting', 'formal-voting' ),
			'special'   => __( 'Special Meeting', 'formal-voting' ),
		);
	}

	/** The title (meeting, item) in the language of the screen; the other language when that one is empty. */
	public static function title( $o ) {
		return 'fr' === FV_I18n::screen_lang() && '' !== trim( (string) ( $o->title_fr ?? '' ) ) ? $o->title_fr : (string) $o->title;
	}

	/** The same title in the other language, as a small span shown under the main one ('' when there is no French title). */
	public static function other_title( $en, $fr ) {
		if ( '' === trim( (string) $fr ) ) {
			return '';
		}
		return 'fr' === FV_I18n::screen_lang() ? '<span lang="en">' . esc_html( $en ) . '</span>' : '<span lang="fr">' . esc_html( $fr ) . '</span>';
	}

	public static function default_provinces() {
		return array(
			'AB' => 'Alberta',
			'BC' => 'British Columbia',
			'MB' => 'Manitoba',
			'NB' => 'New Brunswick',
			'NL' => 'Newfoundland and Labrador',
			'NS' => 'Nova Scotia',
			'NT' => 'Northwest Territories',
			'NU' => 'Nunavut',
			'ON' => 'Ontario',
			'PE' => 'Prince Edward Island',
			'QC' => 'Québec',
			'SK' => 'Saskatchewan',
			'YT' => 'Yukon',
		);
	}
}
