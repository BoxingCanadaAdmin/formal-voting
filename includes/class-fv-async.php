<?php
/**
 * Asynchronous meetings: a meeting that is open over several days instead of being held at one time.
 *
 * - The chair/secretary sets the meeting's format to "Asynchronous", with when it opens (the meeting's date and
 *   time), when it closes, and a quorum (how many voting members must vote on a motion for it to be decided).
 * - Motions are moved and seconded beforehand: the mover and seconder are entered on each motion.
 * - At the opening time the meeting starts by itself: every motion that is moved and seconded (and every other
 *   vote that is ready) opens for voting until the closing time, and everyone on the meeting list is emailed a
 *   personal link that works until the meeting closes.
 * - While it is open, members read the documents, comment on each agenda item (comments only — no amendments)
 *   and vote. They can change their vote as often as they like until the meeting closes. Results stay hidden.
 * - A reminder is emailed to voting members who still have votes outstanding: at the halfway point, or 24 hours
 *   before the close for a longer meeting.
 * - At the closing time the meeting closes by itself: every vote is counted and finalized, a motion with fewer
 *   voters than the quorum is recorded as "Not decided — no quorum", items without a vote are recorded as
 *   considered, the meeting is marked adjourned, comments close, and the chair and secretary are emailed that the
 *   draft minutes are ready for review. The chair/secretary can also open early, extend, or close early.
 *
 * Runs from the plugin's five-minute schedule and, as a back-up, whenever the meeting's pages are viewed.
 */
defined( 'ABSPATH' ) || exit;

class FV_Async {

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'fv_async_cron', array( __CLASS__, 'tick' ) );
		add_action( 'init', array( __CLASS__, 'ensure_cron' ) );
		add_action( 'admin_post_fv_async', array( __CLASS__, 'do_action' ) );
	}

	public static function schedules( $s ) {
		$s['fv_five_minutes'] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'Every five minutes (Boxing Canada Committees)' );
		return $s;
	}

	public static function ensure_cron() {
		if ( ! wp_next_scheduled( 'fv_async_cron' ) ) {
			wp_schedule_event( time() + 60, 'fv_five_minutes', 'fv_async_cron' );
		}
	}

	/* ------------------------------------------------------------------ state */

	public static function is_async( $m ) {
		return $m && ! empty( $m->is_async );
	}

	/** Open for comments and votes right now. */
	public static function is_open( $m ) {
		return self::is_async( $m ) && 'in_progress' === $m->status;
	}

	/** Votes can be changed until the meeting closes. */
	public static function can_revote( $m, $ballot ) {
		return self::is_open( $m ) && $ballot && 'open' === $ballot->status;
	}

	/** Quorum for a motion: voting members who must vote on it (0 = no quorum rule). */
	public static function quorum( $m ) {
		return self::is_async( $m ) ? max( 0, (int) ( $m->quorum ?? 0 ) ) : 0;
	}

	/* ------------------------------------------------------------------ scheduler */

	/** Start, remind and close asynchronous meetings that are due (all of them, or one). */
	public static function tick( $meeting_id = null ) {
		global $wpdb;
		$t     = FV_DB::t( 'meetings' );
		$now   = FV_DB::now();
		$scope = $meeting_id ? $wpdb->prepare( ' AND id = %d', $meeting_id ) : '';
		$due   = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE is_async = 1 AND ( ( status = 'scheduled' AND starts_at IS NOT NULL AND starts_at <= %s ) OR ( status = 'in_progress' AND ( async_closes_at <= %s OR async_reminded_at IS NULL ) ) )" . $scope, // phpcs:ignore
			$now,
			$now
		) );
		foreach ( $due as $m ) {
			if ( 'scheduled' === $m->status ) {
				self::start( $m );
			} elseif ( $m->async_closes_at && $m->async_closes_at <= $now ) {
				self::close( $m );
			} elseif ( self::reminder_due( $m ) ) {
				self::remind( $m );
			}
		}
	}

	/** One request at a time per meeting (two page views at the same moment must not start or close twice). */
	private static function lock( $m, $what ) {
		$key = 'fv_async_lock_' . $what . '_' . (int) $m->id;
		$at  = (int) get_option( $key );
		if ( $at && $at > time() - 300 ) {
			return false;
		}
		if ( $at ) {
			delete_option( $key );
		}
		return add_option( $key, time(), '', false );
	}

	private static function unlock( $m, $what ) {
		delete_option( 'fv_async_lock_' . $what . '_' . (int) $m->id );
	}

	/** Motions and other votes that would not open at the start, with the reason (for the checklist). */
	public static function not_ready( $m ) {
		$out = array();
		foreach ( FV_DB::ballots( $m->id ) as $b ) {
			if ( ! FV_Items::is_votable( $b ) || 'draft' !== $b->status || 'amendment' === $b->ballot_type || FV_Items::is_disposed( $b ) || 'adjourn' === ( $b->special ?? '' ) ) {
				continue;
			}
			$ok = FV_Items::can_open( $b );
			if ( is_wp_error( $ok ) ) {
				$out[] = array( $b, $ok->get_error_message() );
			} elseif ( count( (array) $b->options ) < 2 ) {
				$out[] = array( $b, __( 'A vote needs at least two options.', 'formal-voting' ) );
			}
		}
		return $out;
	}

	public static function start( $m, $manual = false ) {
		global $wpdb;
		if ( ! self::lock( $m, 'start' ) ) {
			return 0;
		}
		$t = FV_DB::t( 'meetings' );
		// Atomic: only the request that moves the meeting from scheduled to in progress does the rest.
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'in_progress', agenda_published = 1, current_item_id = NULL WHERE id = %d AND status = 'scheduled'", $m->id ) ); // phpcs:ignore
		if ( ! $n ) {
			self::unlock( $m, 'start' );
			return 0;
		}
		if ( $manual ) {
			$wpdb->update( $t, array( 'starts_at' => FV_DB::now(), 'meeting_date' => wp_date( 'Y-m-d' ) ), array( 'id' => $m->id ) );
		}
		FV_DB::audit( 'meeting_in_progress', 'asynchronous meeting opened' . ( $manual ? ' early' : '' ), $m->id );
		$m      = FV_DB::meeting( $m->id );
		$opened = 0;
		foreach ( FV_DB::ballots( $m->id ) as $b ) {
			if ( ! FV_Items::is_votable( $b ) || 'draft' !== $b->status || 'amendment' === $b->ballot_type || FV_Items::is_disposed( $b ) || 'adjourn' === ( $b->special ?? '' ) ) {
				continue; // The meeting closes itself: no motion to adjourn.
			}
			$wpdb->update( FV_DB::t( 'ballots' ), array( 'closes_at' => $m->async_closes_at, 'opens_at' => null ), array( 'id' => $b->id ) );
			$r = FV_Voting::open( FV_DB::ballot( $b->id ) );
			if ( is_wp_error( $r ) ) {
				FV_DB::audit( 'async_vote_not_opened', $r->get_error_message(), $m->id, $b->id );
			} else {
				$opened++;
			}
		}
		$sent = self::email_all( $m, 'open' );
		FV_Notify::agenda_published( $m->id ); // Opening publishes the agenda: whoever wasn't told yet.
		FV_DB::audit( 'async_opened', sprintf( '%d vote(s) opened, %d email(s) sent', $opened, $sent ), $m->id );
		self::unlock( $m, 'start' );
		return $opened;
	}

	/** Halfway through, or 24 hours before the close when the meeting runs longer than two days. */
	public static function reminder_at( $m ) {
		if ( ! $m->starts_at || ! $m->async_closes_at ) {
			return null;
		}
		$s = strtotime( $m->starts_at . ' UTC' );
		$e = strtotime( $m->async_closes_at . ' UTC' );
		return ( $e - $s ) > 2 * DAY_IN_SECONDS ? $e - DAY_IN_SECONDS : (int) ( $s + ( $e - $s ) / 2 );
	}

	private static function reminder_due( $m ) {
		$at = self::reminder_at( $m );
		return 'in_progress' === $m->status && empty( $m->async_reminded_at ) && $at && time() >= $at;
	}

	/** Voting members who still have at least one open vote to cast. */
	public static function outstanding( $m ) {
		$open = array_filter( FV_DB::ballots( $m->id ), function ( $b ) { return 'open' === $b->status && FV_Items::is_votable( $b ); } );
		$out  = array();
		if ( ! $open ) {
			return $out;
		}
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			if ( 'member' !== $v->kind || 'nonvoting' === $v->role || FV_Preview::TEST_EMAIL === $v->email ) {
				continue;
			}
			$left = 0;
			foreach ( $open as $b ) {
				if ( ! FV_DB::block_cast( $b->id, FV_Weights::block_key( $v, $b ) ) ) {
					$left++;
				}
			}
			if ( $left ) {
				$out[] = array( $v, $left );
			}
		}
		return $out;
	}

	public static function remind( $m ) {
		global $wpdb;
		if ( ! self::lock( $m, 'remind' ) ) {
			return 0;
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . FV_DB::t( 'meetings' ) . ' SET async_reminded_at = %s WHERE id = %d AND async_reminded_at IS NULL', FV_DB::now(), $m->id ) ); // phpcs:ignore
		if ( ! $n ) {
			self::unlock( $m, 'remind' );
			return 0;
		}
		$sent = 0;
		foreach ( self::outstanding( $m ) as $row ) {
			$sent += self::email( $m, $row[0], 'remind', $row[1] ) ? 1 : 0;
		}
		FV_DB::audit( 'async_reminded', sprintf( '%d reminder(s) sent', $sent ), $m->id );
		self::unlock( $m, 'remind' );
		return $sent;
	}

	public static function close( $m, $manual = false ) {
		global $wpdb;
		if ( ! self::lock( $m, 'close' ) ) {
			return false;
		}
		$m = FV_DB::meeting( $m->id );
		if ( 'in_progress' !== $m->status ) {
			self::unlock( $m, 'close' );
			return false;
		}
		$now = FV_DB::now();
		if ( $manual ) {
			$wpdb->update( FV_DB::t( 'meetings' ), array( 'async_closes_at' => $now ), array( 'id' => $m->id ) );
		}
		$counted = 0;
		foreach ( FV_DB::ballots( $m->id ) as $b ) {
			if ( 'open' === $b->status ) {
				FV_Voting::close( $b );
				$b = FV_DB::ballot( $b->id );
			}
			if ( 'closed' === $b->status ) {
				$r = FV_Voting::finalize( $b );
				$counted += is_wp_error( $r ) ? 0 : 1;
			}
		}
		// Items without a vote (reports, discussion, information) were before the members for the whole meeting.
		foreach ( FV_DB::ballots( $m->id ) as $b ) {
			if ( ! FV_Items::is_votable( $b ) && ! FV_Items::has_motion( $b ) && ! (int) $b->completed && ! (int) $b->parent_id ) {
				$wpdb->update( FV_DB::t( 'ballots' ), array( 'completed' => 1 ), array( 'id' => $b->id ) );
			}
		}
		$adj = FV_Specials::adjourn_item( $m->id );
		if ( $adj && 'draft' === $adj->status && ! FV_Items::is_disposed( $adj ) ) {
			$d = array_merge( FV_Specials::data( $adj ), array( 'ended' => 1, 'async' => 1, 'ended_at' => FV_DB::meeting( $m->id )->async_closes_at ) );
			$wpdb->update( FV_DB::t( 'ballots' ), array( 'special_data' => wp_json_encode( $d ), 'completed' => 1 ), array( 'id' => $adj->id ) );
		}
		$wpdb->update( FV_DB::t( 'meetings' ), array( 'status' => 'adjourned', 'current_item_id' => null ), array( 'id' => $m->id ) );
		FV_DB::audit( 'meeting_adjourned', 'asynchronous meeting closed' . ( $manual ? ' early' : '' ), $m->id );
		FV_DB::audit( 'async_closed', sprintf( '%d vote(s) counted', $counted ), $m->id );
		self::email_officers( FV_DB::meeting( $m->id ), $counted );
		self::unlock( $m, 'close' );
		return true;
	}

	/* ------------------------------------------------------------------ voting */

	/** Secret ballots in an asynchronous meeting get a key only this site can work out, so a vote can be replaced. */
	public static function secret_key( $ballot, $voter ) {
		return substr( hash_hmac( 'sha256', 'fv-async|' . (int) $ballot->id . '|' . (int) $voter->id, wp_salt( 'auth' ) ), 0, 32 );
	}

	/** The voter's current choices on a ballot (to show them and pre-select them when changing), or null. */
	public static function my_choices( $ballot, $voter ) {
		global $wpdb;
		if ( 'secret' === $ballot->secrecy ) {
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT choices FROM ' . FV_DB::t( 'secret_votes' ) . ' WHERE id = %s', self::secret_key( $ballot, $voter ) ) );
		} else {
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT choices FROM ' . FV_DB::t( 'votes' ) . ' WHERE ballot_id = %d AND voter_id = %d', $ballot->id, $voter->id ) );
		}
		return null === $raw ? null : array_map( 'intval', (array) json_decode( $raw, true ) );
	}

	/** Replace a vote already cast (asynchronous meeting, vote still open). */
	public static function change_vote( $ballot, $voter, $choices, $weight ) {
		global $wpdb;
		$now = FV_DB::now();
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->update( FV_DB::t( 'participation' ), array( 'weight' => $weight, 'voted_at' => $now ), array( 'ballot_id' => $ballot->id, 'voter_id' => $voter->id ) );
		if ( 'secret' === $ballot->secrecy ) {
			$key = self::secret_key( $ballot, $voter );
			$wpdb->delete( FV_DB::t( 'secret_votes' ), array( 'id' => $key ) );
			$ok = $wpdb->insert( FV_DB::t( 'secret_votes' ), array( 'id' => $key, 'ballot_id' => $ballot->id, 'choices' => wp_json_encode( $choices ), 'weight' => $weight ) );
		} else {
			$ok = false !== $wpdb->update( FV_DB::t( 'votes' ), array( 'choices' => wp_json_encode( $choices ), 'weight' => $weight, 'cast_at' => $now ), array( 'ballot_id' => $ballot->id, 'voter_id' => $voter->id ) );
		}
		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'fv_error', 'Vote could not be changed.' );
		}
		$wpdb->query( 'COMMIT' );
		FV_DB::audit( 'vote_changed', '', $ballot->meeting_id, $ballot->id );
		do_action( 'fv_vote_cast', $ballot->id, $voter->id );
		return true;
	}

	/** Voting members who took part in a vote (quorum counts people, not weighted votes). */
	public static function voters_in( $ballot ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'participation' ) . ' WHERE ballot_id = %d', $ballot->id ) );
	}

	/* ------------------------------------------------------------------ emails */

	private static function window( $m, $lang ) {
		return array(
			FV_I18n::datetime( $m->starts_at, $lang ),
			FV_I18n::datetime( $m->async_closes_at, $lang ),
		);
	}

	private static function email_all( $m, $kind ) {
		$sent = 0;
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			if ( FV_Preview::TEST_EMAIL === $v->email ) {
				continue;
			}
			$sent += self::email( $m, $v, $kind ) ? 1 : 0;
		}
		return $sent;
	}

	/** Opening email and reminder: bilingual, with a personal sign-in link that works until the meeting closes. */
	private static function email( $m, $v, $kind, $left = 0 ) {
		$page = FV_Committees::meeting_url( $m );
		if ( ! $page ) {
			return false;
		}
		$ttl  = max( HOUR_IN_SECONDS, min( 21 * DAY_IN_SECONDS, strtotime( $m->async_closes_at . ' UTC' ) - time() + HOUR_IN_SECONDS ) );
		$url  = FV_Auth::personal_url( $v, $m, $page, $ttl );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$t    = array(
			'en' => array(
				'open'   => array( 'Meeting now open: %s', "The meeting is now open online, from %1\$s until %2\$s.\n\nRead the documents, comment on any agenda item and vote, whenever suits you before it closes. You can change your vote until the meeting closes; results are shown once it closes." ),
				'remind' => array( 'Reminder — %s closes soon', "The meeting closes %2\$s. You still have %3\$d vote(s) to cast.\n\nYou can still read, comment and vote, and change a vote, until then." ),
				'link'   => 'Your personal link (signs you in; please do not forward it):',
			),
			'fr' => array(
				'open'   => array( 'Réunion ouverte : %s', "La réunion est maintenant ouverte en ligne, du %1\$s au %2\$s.\n\nLisez les documents, commentez les points à l’ordre du jour et votez quand cela vous convient avant la clôture. Vous pouvez modifier votre vote jusqu’à la clôture; les résultats seront affichés à la clôture." ),
				'remind' => array( 'Rappel — %s se termine bientôt', "La réunion se termine le %2\$s. Il vous reste %3\$d vote(s) à exprimer.\n\nVous pouvez encore lire, commenter et voter, et modifier un vote, d’ici là." ),
				'link'   => 'Votre lien personnel (il vous connecte; merci de ne pas le transférer) :',
			),
		);
		$body = '';
		foreach ( array( 'en', 'fr' ) as $i => $l ) {
			list( $from, $to ) = self::window( $m, $l );
			$body .= ( $i ? "\n----------------------------------------\n\n" : '' )
				. FV_I18n::meeting_title( $m, $l ) . "\n\n"
				. sprintf( $t[ $l ][ $kind ][1], $from, $to, $left ) . "\n\n"
				. $t[ $l ]['link'] . "\n" . add_query_arg( 'fv_lang', $l, $url ) . "\n";
		}
		$subject = sprintf( '[%s] %s / %s', $site, sprintf( $t['en'][ $kind ][0], FV_I18n::meeting_title( $m, 'en' ) ), sprintf( $t['fr'][ $kind ][0], FV_I18n::meeting_title( $m, 'fr' ) ) );
		$ok      = wp_mail( $v->email, $subject, $body );
		if ( $ok ) {
			global $wpdb;
			$wpdb->update( FV_DB::t( 'voters' ), array( 'invited_at' => FV_DB::now() ), array( 'id' => $v->id ) );
		}
		return $ok;
	}

	/** Tell the chair and secretary the meeting has closed and the minutes are ready to review. */
	private static function email_officers( $m, $counted ) {
		$c = FV_Committees::for_meeting( $m );
		if ( ! $c ) {
			return;
		}
		$to = array();
		foreach ( FV_Committees::members( $c->id ) as $mem ) {
			if ( in_array( $mem->role, array( 'chair', 'secretary' ), true ) && is_email( $mem->email ) ) {
				$to[] = $mem->email;
			}
		}
		if ( ! $to ) {
			return;
		}
		$pending = class_exists( 'FV_Minute_Notes' ) ? count( array_filter( FV_Minute_Notes::for_meeting( $m->id ), function ( $n ) { return 'pending' === $n->status; } ) ) : 0;
		$manage  = add_query_arg( array( 'fv_manage' => 1, 'view' => 'meeting', 'id' => $m->id ), get_permalink( $c->page_id ) );
		$body    = FV_I18n::meeting_title( $m, 'en' ) . "\n\n"
			. sprintf( "The asynchronous meeting closed on %s. %d vote(s) were counted and the results are now shown on the meeting page.\n\n", FV_I18n::datetime( $m->async_closes_at, 'en' ), $counted )
			. ( $pending ? sprintf( "%d member comment(s) are awaiting your review before they become part of the minutes.\n\n", $pending ) : '' )
			. "Review the comments and the draft minutes here:\n" . $manage . "\n\nThe minutes are approved as usual at a later meeting.\n";
		$body   .= "\n—\n\n" . FV_I18n::meeting_title( $m, 'fr' ) . "\n\n"
			. sprintf( "La réunion asynchrone s’est terminée le %s. %d vote(s) ont été comptés et les résultats sont maintenant affichés sur la page de la réunion.\n\n", FV_I18n::datetime( $m->async_closes_at, 'fr' ), $counted )
			. ( $pending ? sprintf( "%d commentaire(s) de membres attendent votre examen avant d’être intégrés au procès-verbal.\n\n", $pending ) : '' )
			. "Examinez les commentaires et l’ébauche du procès-verbal ici :\n" . add_query_arg( 'lang', 'fr', $manage ) . "\n\nLe procès-verbal est adopté comme d’habitude à une réunion ultérieure.\n";
		wp_mail( $to, sprintf( '[%s] %s — closed; minutes ready for review / %s — terminée; procès-verbal à examiner', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), FV_I18n::meeting_title( $m, 'en' ), FV_I18n::meeting_title( $m, 'fr' ) ), $body );
	}

	/* ------------------------------------------------------------------ admin */

	/** The asynchronous meeting panel on the meeting screen: timing, checklist, and open/extend/close. */
	public static function admin_panel( $m ) {
		if ( ! self::is_async( $m ) ) {
			return;
		}
		$from = $m->starts_at ? FV_DB::local( $m->starts_at ) : '—';
		$to   = $m->async_closes_at ? FV_DB::local( $m->async_closes_at ) : '—';
		$q    = self::quorum( $m );
		echo '<div class="fv-async-panel"><h2>&#128344; ' . esc_html__( 'Asynchronous meeting', 'formal-voting' ) . '</h2>';
		/* translators: 1: opening, 2: closing */
		echo '<p><strong>' . esc_html( sprintf( __( 'Open from %1$s to %2$s.', 'formal-voting' ), $from, $to ) ) . '</strong> ';
		echo esc_html( $q ? sprintf( _n( 'Quorum: %d voting member must vote on a motion for it to be decided.', 'Quorum: %d voting members must vote on a motion for it to be decided.', $q, 'formal-voting' ), $q ) : __( 'No quorum rule.', 'formal-voting' ) ) . '</p>';
		if ( 'scheduled' === $m->status ) {
			echo '<p>' . esc_html__( 'At the opening time the meeting opens by itself: every motion that is moved and seconded opens for voting until the close, and everyone on the meeting list is emailed a personal link. Enter the mover and seconder on each motion before then.', 'formal-voting' ) . '</p>';
			$bad = self::not_ready( $m );
			if ( $bad ) {
				echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'These votes will not open until fixed:', 'formal-voting' ) . '</strong></p><ul>';
				foreach ( $bad as $x ) {
					echo '<li>' . esc_html( FV_I18n::ballot_title( $x[0], FV_I18n::screen_lang() ) ) . ' — ' . esc_html( $x[1] ) . '</li>';
				}
				echo '</ul></div>';
			} else {
				echo '<p class="fv-ok">&#10003; ' . esc_html__( 'Every motion is moved and seconded and ready to open.', 'formal-voting' ) . '</p>';
			}
			if ( ! (int) $m->agenda_published ) {
				echo '<p class="description">' . esc_html__( 'Tip: publish the agenda so members can read it before the meeting opens.', 'formal-voting' ) . '</p>';
			}
			FV_Admin::form_open( 'async', array( 'meeting_id' => $m->id, 'do' => 'open' ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Open this meeting now? Votes open and everyone is emailed.', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button">' . esc_html__( 'Open now', 'formal-voting' ) . '</button></form>';
		} elseif ( 'in_progress' === $m->status ) {
			$out = self::outstanding( $m );
			$rem = self::reminder_at( $m );
			echo '<p>' . esc_html( sprintf( _n( '%d voting member still has votes to cast.', '%d voting members still have votes to cast.', count( $out ), 'formal-voting' ), count( $out ) ) );
			if ( $m->async_reminded_at ) {
				echo ' ' . esc_html( sprintf( __( 'Reminder sent %s.', 'formal-voting' ), FV_DB::local( $m->async_reminded_at ) ) );
			} elseif ( $rem ) {
				echo ' ' . esc_html( sprintf( __( 'A reminder goes to them automatically on %s.', 'formal-voting' ), FV_DB::local( gmdate( 'Y-m-d H:i:s', $rem ) ) ) );
			}
			echo '</p><p>';
			FV_Admin::form_open( 'async', array( 'meeting_id' => $m->id, 'do' => 'extend' ), 'class="fv-inline"' );
			echo '<label>' . esc_html__( 'Close at', 'formal-voting' ) . ' <input type="datetime-local" name="closes_at" value="' . esc_attr( FV_Admin::in_local( $m->async_closes_at ) ) . '" required></label> <button class="button">' . esc_html__( 'Change closing time', 'formal-voting' ) . '</button></form> ';
			FV_Admin::form_open( 'async', array( 'meeting_id' => $m->id, 'do' => 'remind' ), 'class="fv-inline"' );
			echo '<button class="button"' . ( $out ? '' : ' disabled' ) . '>' . esc_html__( 'Send a reminder now', 'formal-voting' ) . '</button></form> ';
			FV_Admin::form_open( 'async', array( 'meeting_id' => $m->id, 'do' => 'close' ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Close the meeting now? Voting ends, votes are counted and the results are shown.', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button button-primary">' . esc_html__( 'Close now and count the votes', 'formal-voting' ) . '</button></form></p>';
		} else {
			echo '<p>' . esc_html__( 'This meeting has closed. The votes have been counted; review member comments and the minutes below.', 'formal-voting' ) . '</p>';
		}
		echo '</div>';
	}

	public static function do_action() {
		FV_Admin::guard( 'async' );
		$m  = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		$do = sanitize_key( $_POST['do'] ?? '' );
		if ( ! $m || ! self::is_async( $m ) ) {
			FV_Admin::back( array(), __( 'Not an asynchronous meeting.', 'formal-voting' ), 'error' );
		}
		$back = array( 'view' => 'meeting', 'id' => $m->id );
		switch ( $do ) {
			case 'open':
				if ( ! $m->async_closes_at || $m->async_closes_at <= FV_DB::now() ) {
					FV_Admin::back( $back, __( 'Set a closing time in the future first (Meeting settings).', 'formal-voting' ), 'error' );
				}
				$n = self::start( $m, true );
				/* translators: %d votes */
				FV_Admin::back( $back, sprintf( __( 'Meeting opened: %d vote(s) are open, and everyone has been emailed.', 'formal-voting' ), $n ) );
				break;
			case 'extend':
				$new = FV_Admin::to_utc( sanitize_text_field( wp_unslash( $_POST['closes_at'] ?? '' ) ) );
				if ( ! $new || $new <= FV_DB::now() ) {
					FV_Admin::back( $back, __( 'Choose a closing time in the future.', 'formal-voting' ), 'error' );
				}
				global $wpdb;
				$wpdb->update( FV_DB::t( 'meetings' ), array( 'async_closes_at' => $new ), array( 'id' => $m->id ) );
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . FV_DB::t( 'ballots' ) . " SET closes_at = %s WHERE meeting_id = %d AND status IN ('draft','open')", $new, $m->id ) ); // phpcs:ignore
				FV_DB::audit( 'async_extended', $new, $m->id );
				FV_Admin::back( $back, sprintf( __( 'The meeting now closes %s.', 'formal-voting' ), FV_DB::local( $new ) ) );
				break;
			case 'remind':
				global $wpdb;
				$wpdb->update( FV_DB::t( 'meetings' ), array( 'async_reminded_at' => null ), array( 'id' => $m->id ) );
				$n = self::remind( FV_DB::meeting( $m->id ) );
				FV_Admin::back( $back, sprintf( _n( 'Reminder sent to %d member.', 'Reminder sent to %d members.', $n, 'formal-voting' ), $n ) );
				break;
			case 'close':
				self::close( $m, true );
				FV_Admin::back( $back, __( 'Meeting closed. The votes have been counted.', 'formal-voting' ) );
				break;
		}
		FV_Admin::back( $back, __( 'Unknown action.', 'formal-voting' ), 'error' );
	}

	/* ------------------------------------------------------------------ member page */

	/** Banner at the top of the meeting page. */
	public static function banner( $m ) {
		if ( ! self::is_async( $m ) || ! $m->async_closes_at ) {
			return '';
		}
		$lang = FV_I18n::lang();
		list( $from, $to ) = self::window( $m, $lang );
		$fr = 'fr' === $lang;
		if ( 'scheduled' === $m->status ) {
			$h = $fr ? 'Réunion en ligne sur plusieurs jours' : 'Online meeting over several days';
			$t = $fr ? sprintf( 'Elle sera ouverte du %1$s au %2$s. Vous pourrez alors lire les documents, commenter et voter quand cela vous convient.', $from, $to ) : sprintf( 'It opens %1$s and closes %2$s. You can then read the documents, comment and vote whenever suits you.', $from, $to );
		} elseif ( 'in_progress' === $m->status ) {
			$h = $fr ? sprintf( 'Réunion ouverte jusqu’au %s', $to ) : sprintf( 'This meeting is open until %s', $to );
			$t = $fr ? 'Lisez les documents, ajoutez vos commentaires sous chaque point et votez. Vous pouvez modifier votre vote jusqu’à la clôture. Les résultats seront affichés à la clôture.' : 'Read the documents, add your comments under each item, and vote. You can change your vote until the meeting closes. Results are shown when it closes.';
		} else {
			$h = $fr ? 'Réunion terminée' : 'This meeting has closed';
			$t = $fr ? sprintf( 'Elle s’est tenue en ligne du %1$s au %2$s. Les résultats sont présentés ci-dessous.', $from, $to ) : sprintf( 'It was held online from %1$s to %2$s. The results are below.', $from, $to );
		}
		return '<div class="fv-async-banner is-' . esc_attr( $m->status ) . '"><strong>&#128344; ' . esc_html( $h ) . '</strong><br>' . esc_html( $t ) . '</div>';
	}
}
