<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Meeting minutes PDF, built from the agenda, in English or French. */
class FV_Minutes {

	private static function l( $lang, $key, ...$args ) {
		$s = array(
			'minutes'      => array( 'Minutes', 'Procès-verbal' ),
			'date'         => array( 'Date', 'Date' ),
			'type'         => array( 'Meeting type', 'Type d’assemblée' ),
			'attendance'   => array( 'Attendance', 'Présences' ),
			'registered'   => array( '%d voters registered; %d took part in at least one vote.', '%d votants inscrits; %d ont participé à au moins un vote.' ),
			'branches'     => array( 'Branches that voted: %s.', 'Sections ayant voté : %s.' ),
			'moved'        => array( 'Moved by %1$s, seconded by %2$s:', 'Proposé par %1$s, appuyé par %2$s :' ),
			'moved_only'   => array( 'Moved by %s:', 'Proposé par %s :' ),
			'motion'       => array( 'Motion:', 'Proposition :' ),
			'orig'         => array( 'Original motion', 'Proposition originale' ),
			'as_amended'   => array( 'Motion as amended:', 'Proposition telle que modifiée :' ),
			'change'       => array( 'Proposed change:', 'Modification proposée :' ),
			'secret'       => array( 'Vote by secret ballot.', 'Vote par scrutin secret.' ),
			'recorded'     => array( 'Recorded vote.', 'Vote consigné.' ),
			'weighted'     => array( 'Votes weighted by Member class (Branch block votes).', 'Voix pondérées selon la catégorie de membre (votes en bloc des sections).' ),
			'results'      => array( 'Results: %s.', 'Résultats : %s.' ),
			'abst'         => array( '%s abstentions', '%s abstentions' ),
			'abst1'        => array( '1 abstention', '1 abstention' ),
			'in_progress'  => array( 'Under consideration when these minutes were produced.', 'En cours d’examen au moment de la production du procès-verbal.' ),
			'discussed'    => array( 'The item was discussed.', 'Le point a fait l’objet d’une discussion.' ),
			'presented'    => array( 'The report was presented.', 'Le rapport a été présenté.' ),
			'not_reached'  => array( 'Not considered.', 'Non traité.' ),
			'voting_open'  => array( 'Vote in progress when these minutes were produced.', 'Vote en cours au moment de la production du procès-verbal.' ),
			'notes'        => array( 'Notes:', 'Notes :' ),
			'general'      => array( 'General notes', 'Notes générales' ),
			'attachments'  => array( 'Attachments:', 'Pièces jointes :' ),
			'document'     => array( 'document', 'document' ),
			'chair'        => array( 'Chair', 'Présidence' ),
			'secretary'    => array( 'Secretary', 'Secrétaire' ),
			'generated'    => array( 'Generated %s.', 'Produit le %s.' ),
			'draft'        => array( 'DRAFT — not yet approved.', 'ÉBAUCHE — non encore approuvé.' ),
			'approved'     => array( 'Approved on %s.', 'Approuvé le %s.' ),
			'committee'    => array( 'Committee', 'Comité' ),
			'location'     => array( 'Location', 'Lieu' ),
			'started'      => array( 'Time started', 'Heure de début' ),
			'format'       => array( 'Format', 'Format' ),
			'async_format' => array( 'Held online over several days (asynchronous): members read, commented and voted while the meeting was open', 'Tenue en ligne sur plusieurs jours (asynchrone) : les membres ont lu, commenté et voté pendant que la réunion était ouverte' ),
			'quorum'       => array( 'Quorum', 'Quorum' ),
			'quorum_val'   => array( '%d voting members voting on a motion', '%d membres votants se prononçant sur une proposition' ),
			'finished'     => array( 'Time finished', 'Heure de fin' ),
			'length'       => array( 'length %s', 'durée %s' ),
			'not_finished' => array( 'Meeting still in progress', 'Réunion en cours' ),
			'present'      => array( 'Present: %s.', 'Présents : %s.' ),
			'absent'       => array( 'Absent: %s.', 'Absents : %s.' ),
			'att_present'  => array( 'Present (%1$d of %2$d)', 'Présents (%1$d sur %2$d)' ),
			'att_absent'   => array( 'Invited — did not attend (%d)', 'Convoqués — absents (%d)' ),
			'att_guests'   => array( 'Guests (%d)', 'Personnes invitées (%d)' ),
			'att_none'     => array( 'Nobody was recorded as present.', 'Personne n’a été inscrit comme présent.' ),
			'guests'       => array( 'Guests: %s.', 'Personnes invitées : %s.' ),
			'status'       => array( 'Status', 'Statut' ),
			'approval_of'  => array( 'Minutes of the meeting of %s.', 'Procès-verbal de la réunion du %s.' ),
			'signature'    => array( 'Signature: ____________________________   Date: ______________', 'Signature : ____________________________   Date : ______________' ),
		);
		$str = isset( $s[ $key ] ) ? $s[ $key ][ 'fr' === $lang ? 1 : 0 ] : $key;
		return $args ? vsprintf( $str, $args ) : $str;
	}

	private static function plain( $html ) {
		return FV_Text::plain( $html );
	}

	private static function attachment_lines( $pdf, $list, $lang, $indent ) {
		if ( ! $list ) {
			return;
		}
		$pdf->font( true, 9 );
		$pdf->paragraph( self::l( $lang, 'attachments' ), $indent );
		$pdf->font( false, 9 );
		foreach ( $list as $a ) {
			$pdf->paragraph( '•  ' . FV_Attachments::title( $a, $lang ) . ' — ' . ( 'file' === $a->kind ? self::l( $lang, 'document' ) . ' (' . $a->original_name . ')' : $a->url ), $indent );
		}
		$pdf->font( false, 10 );
	}

	private static function people_line( $b, $lang ) {
		$mv = FV_Items::person( $b, 'mover', $lang );
		$sc = FV_Items::person( $b, 'seconder', $lang );
		if ( '' === $mv ) {
			return self::l( $lang, 'motion' );
		}
		return '' === $sc ? self::l( $lang, 'moved_only', $mv ) : self::l( $lang, 'moved', $mv, $sc );
	}

	/** Vote facts and the formal declaration for a votable item. */
	private static function vote_block( $pdf, $b, $m, $lang ) {
		if ( 'draft' === $b->status ) {
			return false;
		}
		if ( 'open' === $b->status && ! FV_Results::available( $b, $m ) ) {
			$pdf->italics( true );
			$pdf->paragraph( self::l( $lang, 'voting_open' ), 14 );
			$pdf->italics( false );
			return true;
		}
		if ( ! FV_Results::available( $b, $m ) ) {
			return false;
		}
		$a     = FV_Results::analyse( $b, $m );
		$parts = array();
		foreach ( $a['bars'] as $bar ) {
			$parts[] = FV_I18n::option( $b, $bar['i'], $lang ) . ' ' . FV_I18n::num( $bar['value'], $lang );
		}
		if ( $a['abstain'] > 0 ) {
			$parts[] = 1 == $a['abstain'] ? self::l( $lang, 'abst1' ) : self::l( $lang, 'abst', FV_I18n::num( $a['abstain'], $lang ) );
		}
		$pdf->italics( true );
		$meta = array( self::l( $lang, 'secret' === $b->secrecy ? 'secret' : 'recorded' ) );
		if ( $a['weighted'] ) {
			$meta[] = self::l( $lang, 'weighted' );
		}
		$pdf->font( false, 9 );
		$pdf->paragraph( implode( ' ', $meta ) . ' ' . self::l( $lang, 'results', implode( '; ', $parts ) ) . ' ' . FV_Results::turnout_line( $a, $lang ), 14 );
		$d = FV_Results::declaration( $b, $a, $lang );
		$pdf->font( true, 10 );
		$pdf->paragraph( $d['headline'] . ( $d['names'] ? ' ' . implode( ', ', $d['names'] ) : '' ), 14 );
		$pdf->font( false, 10 );
		foreach ( $d['lines'] as $line ) {
			$pdf->paragraph( $line, 14 );
		}
		$pdf->italics( false );
		return true;
	}

	private static function motion_block( $pdf, $b, $m, $lang, $numbers ) {
		$amended = '' !== (string) $b->motion_text_orig || '' !== (string) $b->motion_text_fr_orig;
		$orig    = $amended ? FV_I18n::pick( $b->motion_text_orig, $b->motion_text_fr_orig, $lang ) : FV_Items::motion_text( $b, $lang );
		$pdf->font( false, 10 );
		if ( '' !== ( $pl = self::people_line( $b, $lang ) ) ) {
			$pdf->paragraph( $pl, 14 );
		}
		$pdf->motion( self::plain( $orig ), 22 );
		self::attachment_lines( $pdf, FV_Attachments::for_item( $b->id, 'motion' ), $lang, 28 );

		foreach ( FV_Items::children( $b ) as $c ) {
			$pdf->space( 3 );
			$pdf->font( true, 10 );
			$pdf->paragraph( $numbers[ $c->id ] . ' ' . FV_Items::type_label( $c, $lang ), 14 );
			$pdf->font( false, 10 );
			if ( '' !== ( $pl = self::people_line( $c, $lang ) ) ) {
				$pdf->paragraph( $pl, 28 );
			}
			$pdf->motion( self::plain( FV_Items::motion_text( $c, $lang ) ), 36 );
			self::attachment_lines( $pdf, FV_Attachments::for_item( $c->id ), $lang, 28 );
			if ( ! self::vote_block( $pdf, $c, $m, $lang ) ) {
				$line = FV_Items::outcome_line( $c, $m, $lang );
				$pdf->italics( true );
				$pdf->paragraph( '' !== $line ? $line : FV_Items::state_label( FV_Items::motion_state( $c ), $lang ), 28 );
				$pdf->italics( false );
			}
		}
		if ( $amended ) {
			$pdf->space( 3 );
			$pdf->font( true, 10 );
			$pdf->paragraph( self::l( $lang, 'as_amended' ), 14 );
			$pdf->motion( self::plain( FV_Items::motion_text( $b, $lang ) ), 22 );
		}
		if ( ! self::vote_block( $pdf, $b, $m, $lang ) ) {
			$state = FV_Items::motion_state( $b );
			$line  = FV_Items::outcome_line( $b, $m, $lang );
			$pdf->italics( true );
			$pdf->font( true, 10 );
			$pdf->paragraph( '' !== $line ? $line : FV_Items::state_label( $state, $lang ), 14 );
			$pdf->italics( false );
			$pdf->font( false, 10 );
		}
	}

	public static function build( $m, $lang ) {
		global $wpdb;
		$contrib = FV_Minute_Notes::approved_by_item( $m->id );
		$org     = FV_I18n::org( $lang );
		$types   = array(
			'agm'       => array( 'Annual General Meeting', 'Assemblée générale annuelle' ),
			'board'     => array( 'Board Meeting', 'Réunion du conseil d’administration' ),
			'committee' => array( 'Committee Meeting', 'Réunion de comité' ),
			'special'   => array( 'Special Meeting', 'Assemblée extraordinaire' ),
		);
		$title   = FV_I18n::meeting_title( $m, $lang );
		$agenda  = FV_DB::agenda( $m->id );
		$numbers = FV_Items::numbers( $agenda );
		$voters  = FV_DB::voters( $m->id );
		$attach  = FV_Attachments::for_meeting( $m->id );

		$pdf = new FV_PDF( self::l( $lang, 'minutes' ) . ' — ' . $title, $org . ' — ' . $title . ' — ' . self::l( $lang, 'minutes' ) );
		$pdf->add_page();
		$pdf->spacing( 1.5, 5 ); // Roomier lines and space between paragraphs for easier reading.
		$pdf->font( false, 10 );
		$pdf->paragraph( strtoupper( $org ) );
		$pdf->heading( self::l( $lang, 'minutes' ) . ' — ' . $title, 16 );
		if ( FV_Test_Mode::is_on( $m ) ) {
			$pdf->font( true, 11 );
			$pdf->paragraph( 'fr' === $lang ? 'MODE ESSAI — CE DOCUMENT N’EST PAS UN PROCÈS-VERBAL OFFICIEL' : 'TEST MODE — NOT AN OFFICIAL RECORD' );
			$pdf->font( false, 10 );
		}
		$pdf->rule();
		$c    = FV_Committees::for_meeting( $m );
		$info = array();
		if ( $c ) {
			$info[ self::l( $lang, 'committee' ) ] = FV_Committees::name( $c, $lang );
		}
		$info[ self::l( $lang, 'type' ) ] = isset( $types[ $m->meeting_type ] ) ? $types[ $m->meeting_type ][ 'fr' === $lang ? 1 : 0 ] : $m->meeting_type;
		$info[ self::l( $lang, 'date' ) ] = $m->starts_at ? FV_I18n::datetime( $m->starts_at, $lang ) : ( $m->meeting_date ? wp_date( 'fr' === $lang ? 'j/m/Y' : 'F j, Y', strtotime( $m->meeting_date . ' 12:00:00' ) ) : '—' );
		// Actual times, from when the meeting was started and adjourned in the system.
		$tm  = FV_Durations::times( $m );
		$len = FV_Durations::minutes( $m );
		$tf  = function ( $utc ) use ( $lang, $m ) {
			$same = $m->starts_at && get_date_from_gmt( $utc, 'Y-m-d' ) === get_date_from_gmt( $m->starts_at, 'Y-m-d' );
			return $same ? get_date_from_gmt( $utc, 'fr' === $lang ? 'G \h i' : 'g:i a' ) : FV_I18n::datetime( $utc, $lang );
		};
		if ( FV_Async::is_async( $m ) ) {
			$info[ self::l( $lang, 'format' ) ] = self::l( $lang, 'async_format' );
			if ( FV_Async::quorum( $m ) ) {
				$info[ self::l( $lang, 'quorum' ) ] = self::l( $lang, 'quorum_val', FV_Async::quorum( $m ) );
			}
		}
		$info[ self::l( $lang, 'started' ) ]  = $tm['start'] ? $tf( $tm['start'] ) : '—';
		$info[ self::l( $lang, 'finished' ) ] = $tm['end'] ? $tf( $tm['end'] ) . ( null !== $len ? ' (' . self::l( $lang, 'length', FV_Durations::short( $len, $lang ) ) . ')' : '' ) : ( 'adjourned' === $m->status ? '—' : self::l( $lang, 'not_finished' ) );
		if ( $m->location ) {
			$info[ self::l( $lang, 'location' ) ] = $m->location;
		}
		$info[ self::l( $lang, 'status' ) ] = 'approved' === $m->minutes_status ? self::l( $lang, 'approved', FV_I18n::datetime( $m->minutes_approved_at, $lang ) ) : self::l( $lang, 'draft' );
		$pdf->definition_list( $info, 130 );

		// Attendance from participation.
		$ids = $agenda ? implode( ',', array_map( 'intval', wp_list_pluck( FV_DB::ballots( $m->id ), 'id' ) ) ) : '0';
		$took_part = $wpdb->get_col( 'SELECT DISTINCT voter_id FROM ' . FV_DB::t( 'participation' ) . " WHERE ballot_id IN ($ids)" ); // phpcs:ignore -- ints only.
		$branches  = array();
		foreach ( $voters as $v ) {
			if ( $v->province && in_array( (string) $v->id, array_map( 'strval', $took_part ), true ) ) {
				$branches[ $v->province ] = $v->province;
			}
		}
		ksort( $branches );
		$pdf->space( 14 );
		$pdf->begin_box( 90 );
		$pdf->box_title( self::l( $lang, 'attendance' ) );
		if ( $m->committee_id ) {
			// Separate lists — present, invited but absent, guests — each in columns, sorted by name.
			$fmt  = function ( $v ) use ( $lang ) {
				$tag = array();
				if ( in_array( $v->role, array( 'chair', 'secretary', 'nonvoting' ), true ) ) {
					$tag[] = 'nonvoting' === $v->role ? ( 'fr' === $lang ? 'sans droit de vote' : 'non-voting' ) : FV_Committees::role_label( $v->role, $lang );
				}
				if ( $v->province ) {
					array_unshift( $tag, $v->province );
				}
				return ( $v->name ? $v->name : $v->email ) . ( $tag ? ' (' . implode( ', ', $tag ) . ')' : '' );
			};
			$pick = function ( $kind, $present ) use ( $voters, $fmt ) {
				$l = array_filter( $voters, function ( $v ) use ( $kind, $present ) { return $kind === $v->kind && (bool) (int) $v->present === $present; } );
				usort( $l, function ( $a, $b ) { return strcasecmp( $a->name ? $a->name : $a->email, $b->name ? $b->name : $b->email ); } );
				return array_map( $fmt, $l );
			};
			$present = $pick( 'member', true );
			$absent  = $pick( 'member', false );
			$guests  = $pick( 'guest', true );
			$sub     = function ( $label ) use ( $pdf ) {
				$pdf->font( true, 10.5 );
				$pdf->paragraph( $label );
				$pdf->rule();
				$pdf->space( 4 );
				$pdf->font( false, 9.5 );
			};
			$sub( self::l( $lang, 'att_present', count( $present ), count( $present ) + count( $absent ) ) );
			if ( $present ) {
				$pdf->columns( $present, 2 );
			} else {
				$pdf->paragraph( self::l( $lang, 'att_none' ) );
			}
			if ( $absent ) {
				$pdf->space( 10 );
				$sub( self::l( $lang, 'att_absent', count( $absent ) ) );
				$pdf->columns( $absent, 2 );
			}
			if ( $guests ) {
				$pdf->space( 10 );
				$sub( self::l( $lang, 'att_guests', count( $guests ) ) );
				$pdf->columns( $guests, 2 );
			}
			$pdf->font( false, 10 );
		} else {
			$pdf->paragraph( self::l( $lang, 'registered', count( $voters ), count( $took_part ) ) . ( $branches ? ' ' . self::l( $lang, 'branches', implode( ', ', $branches ) ) : '' ) );
		}
		$pdf->end_box();

		$pdf->space( 8 );
		foreach ( $agenda as $b ) {
			// Each agenda item in its own box, with a shaded title band, so items read as separate blocks.
			$pdf->space( 14 );
			$pdf->begin_box( 90 );
			$pdf->box_title( $numbers[ $b->id ] . '.  ' . FV_I18n::ballot_title( $b, $lang ), FV_Items::type_label( $b, $lang ) );
			$text = self::plain( FV_I18n::ballot_desc( $b, $lang ) );
			if ( '' !== $text ) {
				$pdf->paragraph( $text);
				$pdf->space( 4 );
			}
			self::attachment_lines( $pdf, FV_Attachments::scoped( $attach[ (int) $b->id ] ?? array(), 'item' ), $lang, 14 );
			$said = false;
			if ( FV_Items::has_motion( $b ) ) {
				if ( FV_Items::has_person( $b, 'mover' ) || FV_Items::is_disposed( $b ) || 'draft' !== $b->status ) {
					self::motion_block( $pdf, $b, $m, $lang, $numbers );
					$said = true;
				}
			} elseif ( 'election' === $b->ballot_type && in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true ) ) {
				$d = FV_Items::election_declaration( $b, $lang );
				$pdf->italics( true );
				$pdf->font( true, 10 );
				$pdf->paragraph( $d['headline'], 14 );
				$pdf->font( false, 10 );
				foreach ( $d['names'] as $n ) {
					$pdf->paragraph( '•  ' . $n, 28 );
				}
				foreach ( $d['lines'] as $line ) {
					$pdf->paragraph( $line, 14 );
				}
				$pdf->italics( false );
				$said = true;
			} elseif ( FV_Items::is_votable( $b ) ) {
				$said = self::vote_block( $pdf, $b, $m, $lang );
			}
			$pdf->italics( true ); // Outcome lines from here on are in italics.
			if ( '' !== ( $el = FV_Specials::ended_line( $b, $lang ) ) ) {
				$pdf->font( true, 10 );
				$pdf->paragraph( $el );
				$pdf->font( false, 10 );
				$said = true;
			}
			if ( ! $said && 'next' === $b->special && '' !== ( $nl = FV_Specials::next_line( $b, $lang ) ) ) {
				$pdf->paragraph( $nl );
				$said = true;
			}
			if ( ! $said ) {
				if ( $b->completed && 'discussion' === $b->ballot_type ) {
					$pdf->paragraph( self::l( $lang, 'discussed' ) );
				} elseif ( $b->completed && 'report' === $b->ballot_type ) {
					$pdf->paragraph( self::l( $lang, 'presented' ) );
				} elseif ( ! $b->completed ) {
					$pdf->paragraph( self::l( $lang, (int) $m->current_item_id === (int) $b->id ? 'in_progress' : 'not_reached' ) );
				}
			}
			$pdf->italics( false );
			$paras = array();
			$notes = self::plain( FV_Minute_Notes::item_notes( $b, $lang ) );
			if ( '' !== trim( $notes ) ) {
				$paras[] = $notes;
			}
			foreach ( $contrib[ (int) $b->id ] ?? array() as $n ) {
				$t = self::plain( FV_Minute_Notes::text( $n, $lang ) );
				if ( '' !== trim( $t ) ) {
					$paras[] = $t . ( FV_Minute_Notes::tag( $n ) ? ' — ' . FV_Minute_Notes::tag( $n ) : '' );
				}
			}
			if ( $paras ) {
				$pdf->space( 6 );
				$pdf->font( true, 9 );
				$pdf->paragraph( self::l( $lang, 'notes' ) );
				$pdf->font( false, 9.5 );
				foreach ( $paras as $p ) {
					$pdf->paragraph( $p, 10 );
					$pdf->space( 3 );
				}
				$pdf->font( false, 10 );
			}
			$pdf->end_box();
		}

		$general = array_filter( array_map( function ( $n ) use ( $lang ) { $t = self::plain( FV_Minute_Notes::text( $n, $lang ) ); return '' === trim( $t ) ? '' : $t . ( FV_Minute_Notes::tag( $n ) ? ' — ' . FV_Minute_Notes::tag( $n ) : '' ); }, $contrib[0] ?? array() ) );
		if ( $general ) {
			$pdf->space( 14 );
			$pdf->begin_box( 70 );
			$pdf->box_title( self::l( $lang, 'general' ) );
			foreach ( $general as $p ) {
				$pdf->paragraph( $p);
				$pdf->space( 3 );
			}
			$pdf->end_box();
		}

		$pdf->space( 24 );
		foreach ( array( 'chair', 'secretary' ) as $who ) {
			$pdf->font( true, 10 );
			$pdf->paragraph( self::l( $lang, $who ) );
			$pdf->font( false, 10 );
			$pdf->paragraph( self::l( $lang, 'signature' ) );
			$pdf->space( 14 );
		}
		$pdf->font( false, 8 );
		$pdf->paragraph( self::l( $lang, 'generated', FV_I18n::datetime( FV_DB::now(), $lang ) ) );
		return $pdf->output();
	}
}
