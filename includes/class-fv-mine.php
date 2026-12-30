<?php
/**
 * One person's committees, for the "My Committees" tab of the National Portal (the plugin on the same website):
 * the committees they are a member of, each with its current projects, upcoming meetings and latest meetings, and
 * links to all of them here. Read only.
 *
 * It gives what the committee page shows the same person, no more: a meeting appears once its agenda is published
 * (or its minutes approved), and before that only to the people who manage the committee.
 */
defined( 'ABSPATH' ) || exit;

class FV_Mine {

	const UPCOMING = 5;
	const RECENT   = 3;

	/** The committees of a WordPress account, by name. Texts come in English and French ("...Fr"). */
	public static function committees( $user_id ) {
		global $wpdb;
		$user = $user_id ? get_userdata( (int) $user_id ) : null;
		if ( ! $user ) {
			return array();
		}
		// The same rule as FV_Perm::user_member(). An account without an email (it shares a parent's) goes by its id only.
		$email = strtolower( (string) $user->user_email );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . FV_DB::t( 'members' ) . " WHERE user_id = %d OR ( email = %s AND email <> '' ) ORDER BY FIELD(role,'chair','secretary','member','nonvoting'), id",
			$user->ID,
			$email
		) );
		$out = array();
		foreach ( $rows as $mem ) {
			$cid = (int) $mem->committee_id;
			$c   = isset( $out[ $cid ] ) ? null : FV_Committees::get( $cid );
			if ( $c ) {
				$out[ $cid ] = self::committee( $c, $mem, $user );
			}
		}
		usort( $out, function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		return $out;
	}

	private static function committee( $c, $mem, $user ) {
		$page     = $c->page_id && 'publish' === get_post_status( $c->page_id ) ? (string) get_permalink( $c->page_id ) : '';
		$manages  = in_array( $mem->role, array( 'chair', 'secretary' ), true ) || user_can( $user, 'fv_manage' ) || user_can( $user, 'manage_options' )
			|| ( '' !== (string) $c->province && in_array( $c->province, FV_Perm::prov_codes( $user->ID ), true ) );
		$projects = array();
		foreach ( FV_Projects::for_committee( $c->id ) as $p ) {
			if ( 'done' !== $p->status ) {
				$projects[] = array(
					'id'         => (int) $p->id,
					'title'      => (string) $p->title,
					'titleFr'    => FV_I18n::pick( (string) $p->title, (string) $p->title_fr, 'fr' ),
					'status'     => (string) $p->status,
					'label'      => FV_Projects::status_label( $p->status, 'en' ),
					'labelFr'    => FV_Projects::status_label( $p->status, 'fr' ),
					'timeline'   => FV_Projects::timeline( $p, 'en' ),
					'timelineFr' => FV_Projects::timeline( $p, 'fr' ),
					'url'        => $page ? $page . '#fv-project-' . (int) $p->id : '',
				);
			}
		}
		$upcoming = array();
		$recent   = array();
		foreach ( FV_Committees::meetings( $c->id ) as $m ) {
			if ( ! $manages && ! (int) $m->agenda_published && 'approved' !== $m->minutes_status ) {
				continue;
			}
			$at  = self::start( $m );
			$row = array(
				'id'       => (int) $m->id,
				'title'    => FV_I18n::meeting_title( $m, 'en' ),
				'titleFr'  => FV_I18n::meeting_title( $m, 'fr' ),
				'when'     => self::when( $m, 'en' ),
				'whenFr'   => self::when( $m, 'fr' ),
				// where people meet; the address of an online meeting stays on the meeting's own page
				'location' => trim( preg_replace( '#https?://\S+#i', '', (string) $m->location ), " \t\n\r,;:-–—()" ),
				'live'     => 'in_progress' === $m->status,
				'minutes'  => 'approved' === $m->minutes_status,
				'url'      => $page ? FV_Committees::meeting_url( $m ) . '#fv' : '',
				'at'       => $at,
			);
			if ( self::is_over( $m, $at ) ) {
				$recent[] = $row;
			} else {
				$upcoming[] = $row;
			}
		}
		usort( $upcoming, function ( $a, $b ) { // Under way, then the soonest; without a date last.
			return array( ! $a['live'], ! $a['at'], $a['at'], $a['id'] ) <=> array( ! $b['live'], ! $b['at'], $b['at'], $b['id'] );
		} );
		usort( $recent, function ( $a, $b ) {
			return array( $b['at'], $b['id'] ) <=> array( $a['at'], $a['id'] );
		} );
		return array(
			'id'       => (int) $c->id,
			'name'     => (string) $c->name,
			'nameFr'   => FV_I18n::pick( (string) $c->name, (string) $c->name_fr, 'fr' ),
			'role'     => FV_Committees::role_label( $mem->role, 'en' ),
			'roleFr'   => FV_Committees::role_label( $mem->role, 'fr' ),
			'title'    => (string) $mem->title,
			'term'     => FV_Committees::term_line( $mem, 'en' ),
			'termFr'   => FV_Committees::term_line( $mem, 'fr' ),
			'url'      => $page ? $page : '',
			'projects' => $projects,
			'upcoming' => array_slice( $upcoming, 0, self::UPCOMING ),
			'recent'   => array_slice( $recent, 0, self::RECENT ),
		);
	}

	/** When a meeting starts (Unix time), 0 when no date is set. A date without a time counts as that evening. */
	private static function start( $m ) {
		$at = $m->starts_at ? $m->starts_at . ' UTC' : ( $m->meeting_date ? get_gmt_from_date( $m->meeting_date . ' 18:00:00' ) . ' UTC' : '' );
		return $at ? (int) strtotime( $at ) : 0;
	}

	/** Adjourned, or its day has passed without anyone opening it here. */
	private static function is_over( $m, $at ) {
		if ( 'scheduled' !== $m->status ) {
			return 'adjourned' === $m->status;
		}
		$ts  = function ( $utc ) {
			return $utc ? (int) strtotime( $utc . ' UTC' ) : 0;
		};
		$end = max( $at, $ts( $m->ends_at ), FV_Async::is_async( $m ) ? $ts( $m->async_closes_at ) : 0 );
		return $at && $end < time() - DAY_IN_SECONDS;
	}

	private static function when( $m, $lang ) {
		if ( $m->starts_at ) {
			return FV_I18n::datetime( $m->starts_at, $lang );
		}
		return $m->meeting_date ? FV_Projects::fmt_date( $m->meeting_date, $lang ) : ( 'fr' === $lang ? 'Date à déterminer' : 'Date to be set' );
	}
}
