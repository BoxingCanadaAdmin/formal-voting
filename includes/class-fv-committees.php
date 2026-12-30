<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Committees, their members, meeting attendance and minutes publication.
 *
 * - A committee is open (everything public) or closed (public sees only the terms of reference
 *   and approved minutes).
 * - Members have a role: chair, secretary, member, nonvoting. Chairs and secretaries can manage
 *   the committee's meetings and items (with a WordPress account: email + password).
 * - Each meeting has a roster (the fv_voters table): one row per committee member plus any
 *   guests. Guests and non-voting members never vote; when "presence required" is on, only
 *   voting members marked present can vote.
 */
class FV_Committees {

	public static function roles() {
		return array(
			'chair'     => array( 'en' => 'Chair', 'fr' => 'Présidence' ),
			'secretary' => array( 'en' => 'Secretary', 'fr' => 'Secrétaire' ),
			'member'    => array( 'en' => 'Member', 'fr' => 'Membre' ),
			'nonvoting' => array( 'en' => 'Non-voting member', 'fr' => 'Membre sans droit de vote' ),
			'guest'     => array( 'en' => 'Guest', 'fr' => 'Invité' ),
		);
	}

	public static function role_label( $role, $lang = null ) {
		$lang = $lang ? $lang : FV_I18n::screen_lang();
		$r = self::roles();
		return isset( $r[ $role ][ $lang ] ) ? $r[ $role ][ $lang ] : $role;
	}

	public static function name( $c, $lang = null ) {
		return FV_I18n::pick( $c->name, $c->name_fr, $lang );
	}

	/* ---------------- data ---------------- */

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'committees' ) . ' WHERE id = %d', $id ) );
	}

	/* ---- Sign-in tracking ---- */

	public static function record_login( $login, $user ) {
		if ( $user instanceof WP_User ) {
			update_user_meta( $user->ID, 'fv_last_login', FV_DB::now() );
			update_user_meta( $user->ID, 'fv_password_set', 1 ); // Signing in with a password means they have one.
		}
	}

	public static function record_password_set( $user ) {
		if ( $user instanceof WP_User ) {
			update_user_meta( $user->ID, 'fv_password_set', 1 );
			update_user_meta( $user->ID, 'fv_password_set_at', FV_DB::now() );
		}
	}

	public static function record_link_signin( $member_id ) {
		global $wpdb;
		$wpdb->update( FV_DB::t( 'members' ), array( 'last_link_signin' => FV_DB::now() ), array( 'id' => $member_id ) );
	}

	/**
	 * Account status for the members table:
	 * array( 'account' => bool, 'password' => 'set'|'pending'|'expired'|'unknown', 'link_sent' => UTC|'',
	 *        'last_login' => UTC|'', 'last_link' => UTC|'' )
	 */
	public static function account_status( $mem ) {
		$out  = array( 'account' => false, 'password' => '', 'link_sent' => '', 'last_login' => '', 'last_link' => (string) ( $mem->last_link_signin ?? '' ) );
		$user = $mem->user_id ? get_user_by( 'id', (int) $mem->user_id ) : null;
		if ( ! $user ) {
			return $out;
		}
		$out['account']    = true;
		$out['last_login'] = (string) get_user_meta( $user->ID, 'fv_last_login', true );
		$key               = (string) $user->user_activation_key;
		if ( $key && false !== strpos( $key, ':' ) ) {
			$ts = (int) strtok( $key, ':' );
			if ( $ts > 0 ) {
				$out['link_sent'] = gmdate( 'Y-m-d H:i:s', $ts );
			}
		}
		$expiry = (int) apply_filters( 'password_reset_expiration', DAY_IN_SECONDS );
		if ( get_user_meta( $user->ID, 'fv_password_set', true ) ) {
			$out['password'] = 'set';
		} elseif ( $out['link_sent'] ) {
			$out['password'] = ( strtotime( $out['link_sent'] . ' UTC' ) + $expiry < time() ) ? 'expired' : 'pending';
		} else {
			$out['password'] = 'set'; // WordPress clears the setup link once a password has been chosen.
		}
		return $out;
	}

	public static function by_page( $page_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'committees' ) . ' WHERE page_id = %d LIMIT 1', $page_id ) ); // phpcs:ignore
	}

	public static function by_slug( $slug ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'committees' ) . ' WHERE slug = %s', $slug ) );
	}

	public static function all() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . FV_DB::t( 'committees' ) . ' ORDER BY name ASC' );
	}

	public static function for_meeting( $m ) {
		return $m && $m->committee_id ? self::get( $m->committee_id ) : null;
	}

	public static function members( $cid ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM " . FV_DB::t( 'members' ) . " WHERE committee_id = %d ORDER BY FIELD(role,'chair','secretary','member','nonvoting'), name ASC, email ASC",
			$cid
		) );
	}

	public static function member( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'members' ) . ' WHERE id = %d', $id ) );
	}

	public static function member_by_email( $cid, $email ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'members' ) . ' WHERE committee_id = %d AND email = %s', $cid, strtolower( trim( $email ) ) ) );
	}

	public static function meetings( $cid ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'meetings' ) . ' WHERE committee_id = %d ORDER BY starts_at DESC, id DESC', $cid ) );
	}

	/* ---------------- members ---------------- */

	/** Add or update a member. Returns member id or WP_Error. */
	/**
	 * Add or update a committee member. $extra may hold 'title' (text) and 'term_ends' ('Y-m-d', or '' for an
	 * indefinite term); keys left out are not changed.
	 */
	public static function save_member( $cid, $email, $name, $province, $role, $member_id = 0, $extra = array() ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'fv_email', __( 'Invalid email address.', 'formal-voting' ) );
		}
		$role     = array_key_exists( $role, self::roles() ) && 'guest' !== $role ? $role : 'member';
		$province = substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $province ) ), 0, 10 );
		$data     = array( 'email' => $email, 'name' => sanitize_text_field( $name ), 'province' => $province, 'role' => $role );
		if ( array_key_exists( 'title', $extra ) ) {
			$data['title'] = mb_substr( sanitize_text_field( (string) $extra['title'] ), 0, 190 );
		}
		if ( array_key_exists( 'term_ends', $extra ) ) {
			$data['term_ends'] = self::parse_date( $extra['term_ends'] );
		}
		$other    = self::member_by_email( $cid, $email );
		if ( $member_id ) {
			if ( $other && (int) $other->id !== (int) $member_id ) {
				return new WP_Error( 'fv_dupe', __( 'Another member of this committee already uses that email address.', 'formal-voting' ) );
			}
			$wpdb->update( FV_DB::t( 'members' ), $data, array( 'id' => $member_id, 'committee_id' => $cid ) );
			$id = (int) $member_id;
		} elseif ( $other ) {
			$wpdb->update( FV_DB::t( 'members' ), $data, array( 'id' => $other->id ) );
			$id = (int) $other->id;
		} else {
			$data['committee_id'] = $cid;
			$data['created_at']   = FV_DB::now();
			$wpdb->insert( FV_DB::t( 'members' ), $data );
			$id = (int) $wpdb->insert_id;
		}
		// Link an existing WordPress account with the same email.
		$user = get_user_by( 'email', $email );
		$wpdb->update( FV_DB::t( 'members' ), array( 'user_id' => $user ? $user->ID : null ), array( 'id' => $id ) );
		self::sync_committee_rosters( $cid );
		return $id;
	}

	/** 'Y-m-d' from a date typed or picked (2027-06-30, 30/06/2027, June 30 2027), or null when blank/unreadable. */
	public static function parse_date( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return null;
		}
		if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m ) ) {
			return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] ) : null;
		}
		if ( preg_match( '#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m ) ) { // Day/month/year (Canadian usage).
			return checkdate( (int) $m[2], (int) $m[1], (int) $m[3] ) ? sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] ) : null;
		}
		$t = strtotime( $v );
		return $t ? gmdate( 'Y-m-d', $t ) : null;
	}

	/** "Term ends June 30, 2027" / "Mandat jusqu’au 30 juin 2027" (with "ended" once past), or ''. */
	public static function term_line( $mem, $lang = 'en' ) {
		if ( empty( $mem->term_ends ) ) {
			return '';
		}
		$d    = FV_Projects::fmt_date( $mem->term_ends, $lang );
		$past = $mem->term_ends < wp_date( 'Y-m-d' );
		if ( 'fr' === $lang ) {
			return ( $past ? 'Mandat terminé le ' : 'Mandat jusqu’au ' ) . $d;
		}
		return ( $past ? 'Term ended ' : 'Term ends ' ) . $d;
	}

	/**
	 * Give a member an email + password sign-in (a WordPress account) and email them a link to set
	 * their password. Returns true, or WP_Error.
	 */
	public static function ensure_account( $member ) {
		global $wpdb;
		$user = get_user_by( 'email', $member->email );
		if ( ! $user ) {
			$base  = sanitize_user( strstr( $member->email, '@', true ), true );
			$login = $base ? $base : 'member';
			$n     = 1;
			while ( username_exists( $login ) ) {
				$login = $base . ( ++$n );
			}
			$parts = preg_split( '/\s+/', trim( (string) $member->name ), 2 );
			$uid   = wp_insert_user( array(
				'user_login'   => $login,
				'user_email'   => $member->email,
				'user_pass'    => wp_generate_password( 24 ),
				'display_name' => $member->name ? $member->name : $member->email,
				'first_name'   => $parts[0] ?? '',
				'last_name'    => $parts[1] ?? '',
				'role'         => get_role( 'fv_committee_member' ) ? 'fv_committee_member' : 'subscriber',
			) );
			if ( is_wp_error( $uid ) ) {
				return $uid;
			}
			wp_new_user_notification( $uid, null, 'user' ); // Email with a link to set the password.
			$user = get_user_by( 'id', $uid );
			FV_DB::audit( 'account_created', $member->email );
		}
		$wpdb->update( FV_DB::t( 'members' ), array( 'user_id' => $user->ID ), array( 'id' => $member->id ) );
		return true;
	}

	public static function remove_member( $member ) {
		global $wpdb;
		$wpdb->delete( FV_DB::t( 'members' ), array( 'id' => $member->id ) );
		self::sync_committee_rosters( $member->committee_id );
	}

	/* ---------------- meeting rosters ---------------- */

	public static function sync_committee_rosters( $cid ) {
		foreach ( self::meetings( $cid ) as $m ) {
			if ( 'adjourned' !== $m->status ) {
				self::sync_roster( $m );
			}
		}
	}

	/**
	 * Make the meeting's roster match the committee's members: add new members, update details,
	 * and drop removed members who have not taken part in a vote. Guests are left alone.
	 */
	public static function sync_roster( $m ) {
		global $wpdb;
		if ( ! $m || ! $m->committee_id ) {
			return;
		}
		$t       = FV_DB::t( 'voters' );
		$members = self::members( $m->committee_id );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE meeting_id = %d", $m->id ) );
		$by_mem  = array();
		$by_mail = array();
		foreach ( $rows as $r ) {
			if ( $r->member_id ) {
				$by_mem[ (int) $r->member_id ] = $r;
			}
			$by_mail[ $r->email ] = $r;
		}
		$keep = array();
		foreach ( $members as $mem ) {
			$data = array( 'email' => $mem->email, 'name' => $mem->name, 'province' => $mem->province, 'role' => $mem->role, 'kind' => 'member', 'member_id' => $mem->id );
			$row  = $by_mem[ (int) $mem->id ] ?? ( $by_mail[ $mem->email ] ?? null );
			if ( $row ) {
				$wpdb->update( $t, $data, array( 'id' => $row->id ) );
				$keep[] = (int) $row->id;
			} else {
				$wpdb->insert( $t, array_merge( $data, array( 'meeting_id' => $m->id ) ) );
				$keep[] = (int) $wpdb->insert_id;
				FV_Weights::ensure_branch( $m->id, $mem->province );
			}
		}
		foreach ( $rows as $r ) {
			if ( 'member' === $r->kind && ! in_array( (int) $r->id, $keep, true ) && FV_Preview::TEST_EMAIL !== $r->email ) {
				$voted = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . FV_DB::t( 'participation' ) . ' WHERE voter_id = %d LIMIT 1', $r->id ) );
				if ( ! $voted ) {
					FV_Auth::revoke_voter( $r->id );
					$wpdb->delete( $t, array( 'id' => $r->id ) );
				}
			}
		}
	}

	public static function add_guest( $m, $email, $name ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'fv_email', __( 'Invalid email address.', 'formal-voting' ) );
		}
		if ( FV_DB::voter_by_email( $m->id, $email ) ) {
			return new WP_Error( 'fv_dupe', __( 'That person is already on this meeting\'s list.', 'formal-voting' ) );
		}
		$wpdb->insert( FV_DB::t( 'voters' ), array( 'meeting_id' => $m->id, 'email' => $email, 'name' => sanitize_text_field( $name ), 'kind' => 'guest', 'role' => 'guest' ) );
		return (int) $wpdb->insert_id;
	}

	public static function set_present( $voter, $present ) {
		global $wpdb;
		$wpdb->update( FV_DB::t( 'voters' ), array( 'present' => $present ? 1 : 0, 'present_at' => $present ? FV_DB::now() : null ), array( 'id' => $voter->id ) );
	}

	/**
	 * How attendance is taken for a meeting:
	 * - auto:    opening the meeting page (signed in) while the meeting is in progress records you present;
	 * - confirm: you click "I'm here" on the meeting page (from 30 minutes before the start until it ends);
	 * - manual:  only the chair/secretary records attendance (or a membership-card check-in).
	 */
	public static function attendance_mode( $m ) {
		$mode = (string) ( $m->attendance_mode ?? 'auto' );
		return in_array( $mode, array( 'auto', 'confirm', 'manual' ), true ) ? $mode : 'auto';
	}

	/** Self check-in is open: the meeting is in progress, or starts within 30 minutes. */
	public static function check_in_open( $m ) {
		if ( 'manual' === self::attendance_mode( $m ) || 'adjourned' === $m->status ) {
			return false;
		}
		if ( 'in_progress' === $m->status ) {
			return true;
		}
		return 'scheduled' === $m->status && $m->starts_at && time() >= strtotime( $m->starts_at . ' UTC' ) - 30 * MINUTE_IN_SECONDS;
	}

	/** A member (or guest) records their own attendance. */
	public static function self_check_in( $m, $voter ) {
		if ( ! $voter || ! self::check_in_open( $m ) ) {
			return 'here_closed';
		}
		if ( ! (int) $voter->present ) {
			self::set_present( $voter, true );
			FV_DB::audit( 'self_present', $voter->email, $m->id );
		}
		return 'here';
	}

	/** Members who sign in while the meeting is in progress are marked present automatically (attendance "auto"). */
	public static function auto_present( $m, $voter ) {
		if ( 'auto' !== self::attendance_mode( $m ) ) {
			return;
		}
		if ( $voter && 'in_progress' === $m->status && ! (int) $voter->present ) {
			self::set_present( $voter, true );
			FV_DB::audit( 'auto_present', $voter->email, $m->id );
		}
	}

	/** Can this roster entry vote at this meeting? */
	public static function can_vote( $voter, $m ) {
		if ( ! $voter || 'member' !== $voter->kind || 'nonvoting' === $voter->role ) {
			return false;
		}
		return ! ( (int) $m->presence_required && ! (int) $voter->present );
	}

	/* ---------------- minutes ---------------- */

	/** Approve and publish a meeting's minutes: frozen PDFs in both languages. */
	public static function approve_minutes( $m, $by_item = 0 ) {
		global $wpdb;
		if ( ! $m || 'approved' === $m->minutes_status ) {
			return;
		}
		if ( $by_item && FV_Test_Mode::item_in_test( $by_item ) ) {
			FV_DB::audit( 'minutes_approval_skipped_test', 'item ' . $by_item, $m->id );
			return; // A rehearsal never publishes another meeting's minutes.
		}
		$wpdb->update( FV_DB::t( 'meetings' ), array( 'minutes_status' => 'approved', 'minutes_approved_at' => FV_DB::now(), 'minutes_approved_item' => $by_item ? $by_item : null ), array( 'id' => $m->id ) );
		$m = FV_DB::meeting( $m->id );
		FV_Install::create_records_dir();
		$files = array();
		foreach ( array( 'en', 'fr' ) as $l ) {
			$name = sprintf( 'minutes-%d-%s-%s.pdf', $m->id, $l, wp_generate_password( 8, false ) );
			if ( false !== file_put_contents( FV_Install::records_dir() . '/' . $name, FV_Minutes::build( $m, $l ) ) ) {
				$files[ 'minutes_file_' . $l ] = $name;
			}
		}
		if ( $files ) {
			$wpdb->update( FV_DB::t( 'meetings' ), $files, array( 'id' => $m->id ) );
		}
		FV_DB::audit( 'minutes_approved', 'item ' . $by_item, $m->id );
	}

	/**
	 * Create a meeting: Branch table copied from $copy_from (or the committee's previous meeting,
	 * or the provinces), members as attendees, and the standing end-of-agenda items.
	 */
	public static function create_meeting( $data, $copy_from = 0 ) {
		global $wpdb;
		$cid = (int) $data['committee_id'];
		$data['created_at'] = FV_DB::now();
		$data['status']     = 'scheduled';
		$wpdb->insert( FV_DB::t( 'meetings' ), $data );
		$id = (int) $wpdb->insert_id;
		// Branch table: copy from the committee's previous meeting, or start from the provinces.
		$prev = $copy_from ? $copy_from : $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'meetings' ) . ' WHERE committee_id = %d AND id <> %d ORDER BY id DESC LIMIT 1', $cid, $id ) );
		$rows = $prev ? FV_DB::provinces( (int) $prev ) : array();
		if ( $rows ) {
			foreach ( $rows as $p ) {
				$wpdb->insert( FV_DB::t( 'provinces' ), array( 'meeting_id' => $id, 'code' => $p->code, 'name' => $p->name, 'members' => $p->members ) );
			}
		} else {
			foreach ( FV_DB::default_provinces() as $code => $name ) {
				$wpdb->insert( FV_DB::t( 'provinces' ), array( 'meeting_id' => $id, 'code' => $code, 'name' => $name, 'members' => 0 ) );
			}
		}
		FV_Committees::sync_roster( FV_DB::meeting( $id ) );
		FV_Specials::ensure( $id );
		// Items marked "Recurring" / "Add to the next meeting" on the previous meeting.
		$src = $copy_from ? $copy_from : (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . FV_DB::t( 'meetings' ) . ' WHERE committee_id = %d AND id <> %d ORDER BY ( starts_at IS NULL ), ( starts_at > %s ), starts_at DESC, id DESC LIMIT 1',
			$cid, $id, $data['starts_at'] ? $data['starts_at'] : '9999-12-31'
		) );
		FV_Items::carry_forward( $src, FV_DB::meeting( $id ) );
		FV_DB::audit( 'meeting_created', $data['title'], $id );
		return $id;
	}

	/** Minutes download URL (public endpoint; access checked when served). */
	public static function minutes_url( $m, $lang ) {
		return add_query_arg( array( 'fv_minutes' => (int) $m->id, 'lang' => $lang ), home_url( '/' ) );
	}

	public static function meeting_url( $m ) {
		$c = self::for_meeting( $m );
		$base = $c && $c->page_id ? get_permalink( $c->page_id ) : ( $m->vote_page_id ? get_permalink( $m->vote_page_id ) : home_url( '/' ) );
		return add_query_arg( 'fv_meeting', (int) $m->id, $base );
	}
}

/** Who may see and do what. */
class FV_Perm {

	public static function is_admin() {
		return current_user_can( 'fv_manage' ) || current_user_can( 'manage_options' );
	}

	/** Provinces (codes) the signed-in user administers as a provincial administrator. */
	public static function prov_codes( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return array();
		}
		$codes = get_user_meta( $user_id, 'fv_admin_provinces', true );
		return is_array( $codes ) ? array_values( array_intersect( array_map( 'strtoupper', $codes ), array_keys( FV_DB::default_provinces() ) ) ) : array();
	}

	public static function is_prov_admin() {
		return (bool) self::prov_codes();
	}

	/** Site administrators, or the provincial administrator of the committee's province. */
	public static function can_admin_committee( $c ) {
		if ( self::is_admin() ) {
			return true;
		}
		if ( ! is_object( $c ) ) {
			$c = $c ? FV_Committees::get( (int) $c ) : null;
		}
		return $c && '' !== (string) ( $c->province ?? '' ) && in_array( $c->province, self::prov_codes(), true );
	}

	/** Who may create committees: site administrators, and provincial administrators (for their provinces). */
	public static function can_create_committee() {
		return self::is_admin() || self::is_prov_admin();
	}

	/** Committees in the all-committees dashboard: every one for site administrators, the province's for a provincial administrator. */
	public static function overview_committees() {
		if ( self::is_admin() ) {
			return FV_Committees::all();
		}
		$codes = self::prov_codes();
		if ( ! $codes ) {
			return array();
		}
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . FV_DB::t( 'committees' ) . " WHERE province IN ('" . implode( "','", array_map( 'esc_sql', $codes ) ) . "') ORDER BY name ASC" ); // phpcs:ignore
	}

	/** Committee membership of the signed-in WordPress user, or null. */
	public static function user_member( $cid ) {
		if ( ! is_user_logged_in() ) {
			return null;
		}
		global $wpdb;
		$u = wp_get_current_user();
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . FV_DB::t( 'members' ) . ' WHERE committee_id = %d AND (user_id = %d OR email = %s) LIMIT 1',
			$cid,
			$u->ID,
			strtolower( $u->user_email )
		) );
	}

	public static function can_edit( $cid ) {
		if ( self::is_admin() ) {
			return true;
		}
		if ( $cid && self::is_prov_admin() && self::can_admin_committee( (int) $cid ) ) {
			return true;
		}
		$mem = $cid ? self::user_member( $cid ) : null;
		return $mem && in_array( $mem->role, array( 'chair', 'secretary' ), true );
	}

	/** Committees the current user may manage. */
	public static function editable_committees() {
		if ( self::is_admin() ) {
			return FV_Committees::all();
		}
		if ( ! is_user_logged_in() ) {
			return array();
		}
		global $wpdb;
		$u     = wp_get_current_user();
		$codes = self::prov_codes();
		$prov  = $codes ? " OR c.province IN ('" . implode( "','", array_map( 'esc_sql', $codes ) ) . "')" : '';
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT c.* FROM " . FV_DB::t( 'committees' ) . " c LEFT JOIN " . FV_DB::t( 'members' ) . " m ON m.committee_id = c.id AND (m.user_id = %d OR m.email = %s) AND m.role IN ('chair','secretary') WHERE m.id IS NOT NULL{$prov} GROUP BY c.id ORDER BY c.name", // phpcs:ignore
			$u->ID,
			strtolower( $u->user_email )
		) );
	}

	/** Member of the committee viewing the site: WordPress sign-in or email-link session. */
	public static function viewer_member( $cid ) {
		$m = self::user_member( $cid );
		return $m ? $m : FV_Auth::current_member( $cid );
	}

	/** Is the viewer a member (or editor) of the committee? */
	public static function is_insider( $c ) {
		return self::can_edit( $c->id ) || (bool) self::viewer_member( $c->id );
	}

	/**
	 * Chairs/secretaries always see the agenda. Everyone else only once it is published: anyone
	 * for an open committee; members and the meeting's invited guests for a closed one.
	 */
	public static function can_view_agenda( $m ) {
		$c = FV_Committees::for_meeting( $m );
		if ( ! $c ) {
			return true; // Legacy meeting without a committee: page behaves as before.
		}
		if ( self::can_edit( $c->id ) ) {
			return true;
		}
		if ( ! (int) $m->agenda_published ) {
			return false;
		}
		return 'open' === $c->visibility || self::viewer_member( $c->id ) || FV_Auth::current_voter( $m->id );
	}

	public static function can_view_minutes( $m ) {
		$c = FV_Committees::for_meeting( $m );
		if ( ! $c || self::is_insider( $c ) ) {
			return true;
		}
		if ( 'approved' === $m->minutes_status ) {
			return true;
		}
		// The meeting's own attendees (members, non-voting members, invited guests) see the draft
		// minutes alongside the agenda they can already see.
		if ( (int) $m->agenda_published && FV_Auth::current_voter( $m->id ) ) {
			return true;
		}
		return 'open' === $c->visibility && (int) $m->agenda_published;
	}

	/** Committee that an admin request acts on (from its posted/queried ids). */
	public static function committee_from_request( $action = '' ) {
		$r = array_merge( $_GET, $_POST ); // phpcs:ignore -- ids only, cast below.
		if ( ! empty( $r['committee_id'] ) ) {
			return (int) $r['committee_id'];
		}
		$meeting_id = 0;
		if ( ! empty( $r['meeting_id'] ) ) {
			$meeting_id = (int) $r['meeting_id'];
		} elseif ( ! empty( $r['id'] ) && in_array( $action, array( 'save_meeting', 'delete_meeting' ), true ) ) {
			$meeting_id = (int) $r['id'];
		} elseif ( ! empty( $r['ballot_id'] ) || ! empty( $r['item_id'] ) ) {
			$b          = FV_DB::ballot( (int) ( $r['ballot_id'] ?? $r['item_id'] ) );
			$meeting_id = $b ? (int) $b->meeting_id : 0;
		} elseif ( ! empty( $r['voter_id'] ) ) {
			$v          = FV_DB::voter( (int) $r['voter_id'] );
			$meeting_id = $v ? (int) $v->meeting_id : 0;
		} elseif ( ! empty( $r['member_id'] ) ) {
			$mem = FV_Committees::member( (int) $r['member_id'] );
			return $mem ? (int) $mem->committee_id : 0;
		} elseif ( ! empty( $r['attachment_id'] ) ) {
			$a = FV_Attachments::get( (int) $r['attachment_id'] );
			if ( $a && $a->committee_id ) {
				return (int) $a->committee_id;
			}
			$b          = $a ? FV_DB::ballot( $a->ballot_id ) : null;
			$meeting_id = $b ? (int) $b->meeting_id : 0;
		}
		$m = $meeting_id ? FV_DB::meeting( $meeting_id ) : null;
		return $m ? (int) $m->committee_id : 0;
	}
}
