<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calendar invitations (iCalendar, .ics).
 *
 * "Send calendar invitation" emails everyone on a meeting's attendance list an invitation with an
 * .ics attachment (METHOD:REQUEST), one email per person, so Outlook, Gmail and Apple Calendar
 * offer to add it. Each meeting keeps one calendar UID and a sequence number: after a change of
 * date, time or place, "Send updated invitation" moves the existing event in people's calendars.
 * Deleting a meeting whose invitations were sent can email a cancellation (METHOD:CANCEL).
 * The meeting page also offers "Add to my calendar (.ics)" to anyone who can see the agenda.
 */
class FV_Ics {

	public static function init() {
		add_action( 'admin_post_fv_ics_send', array( __CLASS__, 'do_send' ) );
	}

	/** Public download: ?fv_ics=<meeting id>. Hooked on template_redirect. */
	public static function maybe_serve() {
		if ( empty( $_GET['fv_ics'] ) ) {
			return;
		}
		$m = FV_DB::meeting( absint( $_GET['fv_ics'] ) );
		if ( ! $m || ! $m->starts_at || ! FV_Perm::can_view_agenda( $m ) ) {
			status_header( 404 );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( sanitize_title( $m->title ) . '.ics' ) . '"' );
		echo self::build( $m, 'PUBLISH' ); // phpcs:ignore -- iCalendar text, escaped by build().
		exit;
	}

	public static function download_url( $m ) {
		return add_query_arg( 'fv_ics', (int) $m->id, home_url( '/' ) );
	}

	/* ------------------------------------------------------------ building */

	private static function esc( $s ) {
		$s = str_replace( array( '\\', ';', ',', "\r\n", "\r", "\n" ), array( '\\\\', '\\;', '\\,', '\n', '\n', '\n' ), (string) $s );
		return $s;
	}

	/** Fold lines longer than 75 octets (RFC 5545), without splitting UTF-8 characters. */
	private static function fold( $line ) {
		$out   = '';
		$limit = 75; // First line 75 octets; continuation lines 74 + the leading space.
		while ( strlen( $line ) > $limit ) {
			$cut = $limit;
			while ( $cut > 0 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) {
				$cut--;
			}
			$out  .= substr( $line, 0, $cut ) . "\r\n ";
			$line  = substr( $line, $cut );
			$limit = 74;
		}
		return $out . $line . "\r\n";
	}

	/** A quoted parameter value (CN="…"): no double quotes or control characters allowed inside. */
	private static function param( $s ) {
		return '"' . trim( preg_replace( '/[\x00-\x1F\x7F"]+/', ' ', (string) $s ) ) . '"';
	}

	private static function stamp( $utc ) {
		return gmdate( 'Ymd\THis\Z', strtotime( $utc . ' UTC' ) );
	}

	public static function uid( $m ) {
		return 'fv-meeting-' . (int) $m->id . '@' . wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private static function end_utc( $m ) {
		if ( ! empty( $m->ends_at ) && $m->ends_at > $m->starts_at ) {
			return $m->ends_at;
		}
		$mins = class_exists( 'FV_Calendar' ) ? max( 15, (int) FV_Calendar::settings()['duration'] ) : 120;
		return gmdate( 'Y-m-d H:i:s', strtotime( $m->starts_at . ' UTC' ) + $mins * MINUTE_IN_SECONDS );
	}

	private static function organizer() {
		$from = (string) apply_filters( 'wp_mail_from', get_option( 'admin_email' ) );
		$name = (string) apply_filters( 'wp_mail_from_name', get_bloginfo( 'name' ) );
		return array( $name, $from );
	}

	/** The iCalendar text for a meeting. $method: PUBLISH (download), REQUEST (invitation), CANCEL. */
	public static function build( $m, $method = 'PUBLISH', $attendee = null ) {
		$c     = FV_Committees::for_meeting( $m );
		$title = trim( $m->title ) . ( $m->title_fr && trim( $m->title_fr ) !== trim( $m->title ) ? ' / ' . trim( $m->title_fr ) : '' );
		$url   = FV_Committees::meeting_url( $m );
		$desc  = ( $c ? $c->name . ( ! empty( $c->name_fr ) && $c->name_fr !== $c->name ? ' / ' . $c->name_fr : '' ) . "\n\n" : '' )
			. "Meeting page and agenda / Page de la réunion et ordre du jour :\n" . $url . "\n\n"
			. "To get in: open the link, enter your email address and type the 6-digit code we email you.\n"
			. "Pour entrer : ouvrez le lien, saisissez votre adresse courriel et le code à 6 chiffres que nous vous enverrons.";
		list( $org_name, $org_email ) = self::organizer();
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Boxing Canada//Committees//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:' . $method,
			'BEGIN:VEVENT',
			'UID:' . self::uid( $m ),
			'SEQUENCE:' . (int) $m->ics_sequence,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . self::stamp( $m->starts_at ),
			'DTEND:' . self::stamp( self::end_utc( $m ) ),
			'SUMMARY:' . self::esc( ( 'CANCEL' === $method ? 'CANCELLED / ANNULÉE: ' : '' ) . $title ),
			'DESCRIPTION:' . self::esc( $desc ),
			'URL:' . self::esc( $url ),
		);
		if ( $m->location ) {
			$lines[] = 'LOCATION:' . self::esc( $m->location );
		}
		if ( 'PUBLISH' !== $method ) {
			$lines[] = 'ORGANIZER;CN=' . self::param( $org_name ) . ':mailto:' . $org_email;
			if ( $attendee ) {
				$lines[] = 'ATTENDEE;CN=' . self::param( $attendee['name'] ) . ';ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=FALSE:mailto:' . $attendee['email'];
			}
		}
		$lines[] = 'STATUS:' . ( 'CANCEL' === $method ? 'CANCELLED' : 'CONFIRMED' );
		$lines[] = 'TRANSP:OPAQUE';
		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';
		return implode( '', array_map( array( __CLASS__, 'fold' ), $lines ) );
	}

	/* ------------------------------------------------------------- sending */

	/**
	 * Email the invitation (or cancellation) to the attendance list.
	 * $who: 'all' or 'new' (only people not yet invited). Returns array( sent, failed ) or WP_Error.
	 */
	public static function send( $m, $who = 'all', $method = 'REQUEST' ) {
		global $wpdb;
		if ( ! $m->starts_at ) {
			return new WP_Error( 'fv_ics_date', __( 'Give the meeting a date and time first.', 'formal-voting' ) );
		}
		$voters = array_filter( FV_DB::voters( $m->id ), function ( $v ) use ( $who ) {
			return is_email( $v->email ) && ( 'new' !== $who || ! (int) $v->ics_sent ) && ( 'invited' !== $who || (int) $v->ics_sent );
		} );
		if ( ! $voters ) {
			return new WP_Error( 'fv_ics_none', 'new' === $who ? __( 'Everyone on the attendance list has already been sent the invitation.', 'formal-voting' ) : __( 'Nobody on the attendance list has an email address.', 'formal-voting' ) );
		}
		$dir = FV_Install::records_dir() . '/tmp';
		wp_mkdir_p( $dir );
		$when_en = FV_I18n::datetime( $m->starts_at, 'en' );
		$when_fr = FV_I18n::datetime( $m->starts_at, 'fr' );
		$url     = FV_Committees::meeting_url( $m );
		$title_fr = FV_I18n::meeting_title( $m, 'fr' );
		if ( 'CANCEL' === $method ) {
			$subject = sprintf( 'Cancelled: %s / Annulée : %s', $m->title, $title_fr );
			$intro   = sprintf( "The meeting \"%s\" scheduled for %s has been cancelled.\n\nLa réunion « %s » prévue le %s est annulée.\n", $m->title, $when_en, $title_fr, $when_fr );
		} else {
			$updated = (int) $m->ics_sequence > 0;
			$subject = sprintf( '%s%s — %s / %s', $updated ? 'Updated / Mise à jour : ' : 'Invitation: ', $m->title, $when_en, $title_fr );
			$intro   = sprintf(
				"%s\n\n%s\n%s%s\n\n%s\n\n—\n\n%s\n\n%s\n%s%s\n\n%s\n",
				$updated ? 'The meeting details have changed. The attached invitation updates it in your calendar.' : 'You are invited to the following meeting. Open the attachment to add it to your calendar.',
				$m->title,
				$when_en,
				$m->location ? "\nLocation: " . $m->location : '',
				'Meeting page and agenda: ' . $url,
				$updated ? 'Les détails de la réunion ont changé. L’invitation jointe la met à jour dans votre calendrier.' : 'Vous êtes invité(e) à la réunion suivante. Ouvrez la pièce jointe pour l’ajouter à votre calendrier.',
				$title_fr,
				$when_fr,
				$m->location ? "\nLieu : " . $m->location : '',
				'Page de la réunion et ordre du jour : ' . $url
			);
		}
		$sent   = 0;
		$failed = 0;
		foreach ( $voters as $v ) {
			$file = $dir . '/' . ( 'CANCEL' === $method ? 'cancel' : 'invite' ) . '-' . (int) $m->id . '-' . (int) $v->id . '.ics';
			file_put_contents( $file, self::build( $m, $method, array( 'name' => $v->name ? $v->name : $v->email, 'email' => $v->email ) ) ); // phpcs:ignore
			$ok = wp_mail( $v->email, $subject, $intro, array(), array( $file ) );
			wp_delete_file( $file );
			if ( $ok ) {
				$sent++;
				if ( 'CANCEL' !== $method ) {
					$wpdb->update( FV_DB::t( 'voters' ), array( 'ics_sent' => 1 ), array( 'id' => $v->id ) );
				}
			} else {
				$failed++;
			}
		}
		if ( 'CANCEL' !== $method && $sent ) {
			$wpdb->update( FV_DB::t( 'meetings' ), array( 'ics_sent_at' => FV_DB::now(), 'ics_sent_key' => self::key( $m ) ), array( 'id' => $m->id ) );
		}
		FV_DB::audit( 'ics_' . strtolower( $method ), $sent . ' sent, ' . $failed . ' failed', $m->id );
		return array( $sent, $failed );
	}

	/** Fingerprint of the details that appear in the invitation. */
	public static function key( $m ) {
		return md5( $m->starts_at . '|' . $m->ends_at . '|' . $m->location . '|' . $m->title . '|' . $m->title_fr );
	}

	/** Invitations were sent and the date, time, place or title has changed since. */
	public static function outdated( $m ) {
		return $m->ics_sent_at && $m->ics_sent_key && self::key( $m ) !== $m->ics_sent_key;
	}

	/* ------------------------------------------------------------------ UI */

	/** Controls in the meeting's Attendance section. */
	public static function admin_controls( $m ) {
		if ( ! $m->starts_at ) {
			echo '<span class="description">' . esc_html__( 'Calendar invitation: give the meeting a date and time first.', 'formal-voting' ) . '</span>';
			return;
		}
		$outdated = self::outdated( $m );
		FV_Admin::form_open( 'ics_send', array( 'meeting_id' => $m->id ), 'class="fv-inline fv-ics-form"' );
		if ( $outdated ) {
			echo '<input type="hidden" name="update" value="1"><input type="hidden" name="who" value="all">';
			echo '<button class="button button-primary" onclick="return confirm(\'' . esc_js( __( 'Email everyone on the attendance list an UPDATED calendar invitation? It moves the existing event in their calendars.', 'formal-voting' ) ) . '\');">' . esc_html__( 'Send updated invitation', 'formal-voting' ) . '</button>';
		} elseif ( $m->ics_sent_at ) {
			echo '<select name="who"><option value="new">' . esc_html__( 'People not yet invited', 'formal-voting' ) . '</option><option value="all">' . esc_html__( 'Everyone (again)', 'formal-voting' ) . '</option></select> ';
			echo '<button class="button">' . esc_html__( 'Send calendar invitation', 'formal-voting' ) . '</button>';
		} else {
			echo '<input type="hidden" name="who" value="all"><button class="button" onclick="return confirm(\'' . esc_js( __( 'Email everyone on the attendance list a calendar invitation (.ics) for this meeting?', 'formal-voting' ) ) . '\');">' . esc_html__( 'Send calendar invitation', 'formal-voting' ) . '</button>';
		}
		echo '</form> <a class="button-link" href="' . esc_url( self::download_url( $m ) ) . '">' . esc_html__( 'Download .ics', 'formal-voting' ) . '</a>';
		if ( $outdated ) {
			echo '<p class="fv-ics-note"><strong>' . esc_html__( 'The date, time, place or title changed after the invitations were sent.', 'formal-voting' ) . '</strong></p>';
		} elseif ( $m->ics_sent_at ) {
			/* translators: %s date */
			echo '<p class="description fv-ics-note">' . esc_html( sprintf( __( 'Calendar invitations last sent %s.', 'formal-voting' ), FV_DB::local( $m->ics_sent_at ) ) ) . '</p>';
		}
	}

	public static function do_send() {
		global $wpdb;
		FV_Admin::guard( 'ics_send' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		if ( ! empty( $_POST['update'] ) || ( $m->ics_sent_at && 'all' === ( $_POST['who'] ?? '' ) && self::outdated( $m ) ) ) {
			$wpdb->update( FV_DB::t( 'meetings' ), array( 'ics_sequence' => (int) $m->ics_sequence + 1 ), array( 'id' => $m->id ) );
			$m = FV_DB::meeting( $m->id );
		}
		$r = self::send( $m, 'new' === ( $_POST['who'] ?? '' ) ? 'new' : 'all' );
		if ( is_wp_error( $r ) ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), $r->get_error_message(), 'error' );
		}
		list( $sent, $failed ) = $r;
		/* translators: %d count */
		$msg = sprintf( _n( 'Calendar invitation sent to %d person.', 'Calendar invitation sent to %d people.', $sent, 'formal-voting' ), $sent );
		if ( $failed ) {
			/* translators: %d count */
			$msg .= ' ' . sprintf( _n( '%d email could not be sent — check the site\'s email settings.', '%d emails could not be sent — check the site\'s email settings.', $failed, 'formal-voting' ), $failed );
		}
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), $msg, $failed ? 'error' : 'success' );
	}
}
