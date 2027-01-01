<?php
/**
 * Notifications in the National Portal (the plugin on the same website): under the bell, and from there on the
 * phones of people who turned notifications on (the portal sends every new one itself).
 *
 * When a meeting's agenda is published, each committee member with a portal account is told, once per meeting.
 * Members are matched like everywhere else: by their website account, or its email.
 */
defined( 'ABSPATH' ) || exit;

class FV_Notify {

	/**
	 * The agenda of a meeting was just published. Returns [ members with the portal, members of the committee ],
	 * or null when nothing applies (no portal, a rehearsal, a meeting already over).
	 */
	public static function agenda_published( $meeting_id ) {
		$m = FV_DB::meeting( $meeting_id );
		$c = $m ? FV_Committees::for_meeting( $m ) : null;
		if ( ! $c || ! (int) $m->agenda_published || 'adjourned' === $m->status || FV_Test_Mode::is_on( $m )
			|| ! class_exists( 'BCP_Store' ) || ! class_exists( 'BCP_Accounts' ) ) {
			return null;
		}
		$url     = $c->page_id && 'publish' === get_post_status( $c->page_id ) ? FV_Committees::meeting_url( $m ) . '#fv' : '';
		$members = FV_Committees::members( $c->id );
		$told    = array();
		foreach ( $members as $mem ) {
			$user = $mem->user_id ? get_userdata( (int) $mem->user_id ) : false;
			$user = $user ? $user : get_user_by( 'email', $mem->email );
			$doc  = $user ? BCP_Accounts::portal_user_for_wp( $user->ID ) : null;
			if ( ! is_array( $doc ) || empty( $doc['id'] ) || 'approved' !== ( $doc['status'] ?? '' ) ) {
				continue;
			}
			$told[ $doc['id'] ] = true;
			// One per person and meeting: published again after a correction, only members added since are told.
			$id = BCP_Store::safe_id( 'nt-agenda-' . (int) $m->id . '-' . $doc['id'] );
			if ( BCP_Store::get( 's_notifications', $id ) ) {
				continue;
			}
			$note = array(
				'id'     => $id,
				'to'     => $doc['id'],
				'text'   => self::text( $c, $m, 'en' ),
				'textFr' => self::text( $c, $m, 'fr' ),
				'tab'    => 'COMMITTEES',
				'at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'readBy' => array(),
				'_o'     => -time(),
			);
			if ( $url ) {
				$note['url'] = $url;
			}
			BCP_Store::put( 's_notifications', $id, $note );
		}
		FV_DB::audit( 'agenda_notified', count( $told ) . ' of ' . count( $members ), $m->id );
		return array( count( $told ), count( $members ) );
	}

	/** "Technical Committee: the agenda of “March meeting” (March 10, 2027 at 7:00 pm) is published." */
	private static function text( $c, $m, $lang ) {
		$when = $m->starts_at ? FV_I18n::datetime( $m->starts_at, $lang ) : ( $m->meeting_date ? FV_Projects::fmt_date( $m->meeting_date, $lang ) : '' );
		return sprintf(
			'fr' === $lang ? '%1$s : l’ordre du jour de « %2$s »%3$s est publié.' : '%1$s: the agenda of “%2$s”%3$s is published.',
			FV_Committees::name( $c, $lang ),
			FV_I18n::meeting_title( $m, $lang ),
			$when ? ' (' . $when . ')' : ''
		);
	}
}
