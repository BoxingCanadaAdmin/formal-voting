<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email-based voter verification.
 *
 * 1. Voter enters their email (or clicks an invitation link sent by an admin).
 * 2. If the email is on the meeting's voter roll, a magic link is emailed.
 * 3. Clicking the link creates a short-lived voting session (HttpOnly cookie).
 *
 * Only SHA-256 hashes of tokens are stored. Links stay valid until expiry rather than
 * being single-use, because corporate email security scanners often pre-open links
 * and would otherwise burn them before the voter clicks.
 */
class FV_Auth {

	const LINK_TTL_REQUEST = 1800;      // 30 minutes for self-requested links.
	const LINK_TTL_INVITE  = 259200;    // 72 hours for admin-sent invitations.
	const SESSION_TTL      = 14400;     // 4 hours voting session.

	public static function cookie_name( $meeting_id ) {
		return 'fv_s_' . (int) $meeting_id;
	}

	private static function new_token() {
		return bin2hex( random_bytes( 32 ) );
	}

	public static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	public static function store( $voter_id, $kind, $ttl ) {
		global $wpdb;
		$token = self::new_token();
		$wpdb->insert( FV_DB::t( 'auth' ), array(
			'token_hash' => self::hash( $token ),
			'voter_id'   => $voter_id,
			'kind'       => $kind,
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + $ttl ),
			'created_at' => FV_DB::now(),
		) );
		return $token;
	}

	private static function lookup( $token, $kind ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . FV_DB::t( 'auth' ) . ' WHERE token_hash = %s AND kind = %s AND expires_at > %s',
			self::hash( $token ),
			$kind,
			FV_DB::now()
		) );
	}

	/**
	 * Self-service link request. Always behaves the same whether or not the email is on the
	 * roll, so the form can't be used to discover who is eligible.
	 */
	public static function request_link( $meeting, $email, $return_url ) {
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'fv_email', __( 'Please enter a valid email address.', 'formal-voting' ) );
		}

		// Rate limits: 3 per email per 15 min, 20 per IP per 15 min.
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$k_mail = 'fv_rl_e_' . md5( $meeting->id . '|' . $email );
		$k_ip   = 'fv_rl_i_' . md5( $ip );
		$n_mail = (int) get_transient( $k_mail );
		$n_ip   = (int) get_transient( $k_ip );
		if ( $n_mail >= 3 || $n_ip >= 20 ) {
			return new WP_Error( 'fv_rate', __( 'Too many requests. Please wait a few minutes and try again.', 'formal-voting' ) );
		}
		set_transient( $k_mail, $n_mail + 1, 15 * MINUTE_IN_SECONDS );
		set_transient( $k_ip, $n_ip + 1, 15 * MINUTE_IN_SECONDS );

		$voter = FV_DB::voter_by_email( $meeting->id, $email );
		if ( $voter ) {
			self::send_link( $voter, $meeting, $return_url, self::LINK_TTL_REQUEST, false );
		}
		return true;
	}

	/* ------------------------------------------------------------------ one link per meeting + emailed code */

	const CODE_TTL = 900; // 15 minutes.

	private static function code_hash( $meeting_id, $email, $code ) {
		return hash( 'sha256', 'fv-code|' . (int) $meeting_id . '|' . strtolower( $email ) . '|' . $code . '|' . wp_salt( 'auth' ) );
	}

	/** Cookie holding the email between the two steps (never put in the address bar). */
	public static function join_cookie( $meeting_id ) {
		return 'fv_join_' . (int) $meeting_id;
	}

	/**
	 * Step 1 of joining from the meeting's shared link: email a 6-digit code to the address if it is on the
	 * meeting's list (members, non-voting members, guests). Behaves the same whether or not it is, so the
	 * form can't be used to find out who is on the list.
	 */
	public static function request_code( $meeting, $email ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'fv_email', 'email' );
		}
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$k_mail = 'fv_rl_e_' . md5( $meeting->id . '|' . $email );
		$k_ip   = 'fv_rl_i_' . md5( $ip );
		if ( (int) get_transient( $k_mail ) >= 3 || (int) get_transient( $k_ip ) >= 20 ) {
			return new WP_Error( 'fv_rate', 'rate' );
		}
		set_transient( $k_mail, (int) get_transient( $k_mail ) + 1, 15 * MINUTE_IN_SECONDS );
		set_transient( $k_ip, (int) get_transient( $k_ip ) + 1, 15 * MINUTE_IN_SECONDS );
		self::set_cookie( self::join_cookie( $meeting->id ), $email, time() + self::CODE_TTL );

		FV_Committees::sync_roster( $meeting );
		$voter = FV_DB::voter_by_email( $meeting->id, $email );
		if ( ! $voter ) {
			return true;
		}
		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		// One live code per person: a new request replaces the previous one.
		$wpdb->delete( FV_DB::t( 'auth' ), array( 'voter_id' => $voter->id, 'kind' => 'code' ) );
		$wpdb->insert( FV_DB::t( 'auth' ), array(
			'token_hash' => self::code_hash( $meeting->id, $email, $code ),
			'voter_id'   => $voter->id,
			'kind'       => 'code',
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::CODE_TTL ),
			'created_at' => FV_DB::now(),
		) );
		delete_transient( 'fv_code_try_' . md5( $meeting->id . '|' . $email ) );
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$first = FV_I18n::lang();
		$order = 'fr' === $first ? array( 'fr', 'en' ) : array( 'en', 'fr' );
		$body  = '';
		foreach ( $order as $k => $l ) {
			$body .= ( $k ? "\n----------------------------------------\n\n" : '' )
				. ( $voter->name ? FV_I18n::in( $l, 'mail_hello', $voter->name ) : FV_I18n::in( $l, 'mail_hello0' ) ) . "\n\n"
				. FV_I18n::in( $l, 'code_mail_use', FV_I18n::meeting_title( $meeting, $l ) ) . "\n\n"
				. '    ' . substr( $code, 0, 3 ) . ' ' . substr( $code, 3 ) . "\n\n"
				. FV_I18n::in( $l, 'code_mail_expires' ) . "\n\n"
				. FV_I18n::in( $l, 'mail_ignore' ) . "\n";
		}
		wp_mail( $voter->email, sprintf( '[%s] %s %s / %s', $site, $code, FV_I18n::in( $order[0], 'code_mail_subject' ), FV_I18n::in( $order[1], 'code_mail_subject' ) ), $body );
		return true;
	}

	/** Step 2: the code. On success the person is signed in to the meeting (4-hour session). */
	public static function verify_code( $meeting, $email, $code ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		$code  = preg_replace( '/\D/', '', (string) $code );
		$k_try = 'fv_code_try_' . md5( $meeting->id . '|' . $email );
		$tries = (int) get_transient( $k_try );
		if ( $tries >= 5 ) {
			return new WP_Error( 'fv_rate', 'rate' );
		}
		set_transient( $k_try, $tries + 1, 15 * MINUTE_IN_SECONDS );
		$voter = is_email( $email ) && 6 === strlen( $code ) ? FV_DB::voter_by_email( $meeting->id, $email ) : null;
		$row   = $voter ? $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . FV_DB::t( 'auth' ) . ' WHERE token_hash = %s AND kind = %s AND voter_id = %d AND expires_at > %s',
			self::code_hash( $meeting->id, $email, $code ),
			'code',
			$voter->id,
			FV_DB::now()
		) ) : null;
		if ( ! $row ) {
			return new WP_Error( 'fv_code', 'code' );
		}
		$wpdb->delete( FV_DB::t( 'auth' ), array( 'id' => $row->id ) ); // One use.
		delete_transient( $k_try );
		$session = self::store( $voter->id, 'session', self::SESSION_TTL );
		if ( ! empty( $voter->member_id ) ) {
			FV_Committees::record_link_signin( (int) $voter->member_id );
		}
		self::set_cookie( self::cookie_name( $meeting->id ), $session, time() + self::SESSION_TTL );
		self::set_cookie( self::join_cookie( $meeting->id ), '', time() - 3600 );
		return $voter;
	}

	/** A personal sign-in link (as in the sign-in-link email) to put in another email. */
	public static function personal_url( $voter, $meeting, $return_url, $ttl ) {
		return add_query_arg( array( 'fv_token' => self::store( $voter->id, 'link', $ttl ), 'fv_m' => $meeting->id ), $return_url );
	}

	public static function send_link( $voter, $meeting, $return_url, $ttl, $is_invite ) {
		$token = self::store( $voter->id, 'link', $ttl );
		$url   = add_query_arg( array( 'fv_token' => $token, 'fv_m' => $meeting->id ), $return_url );
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$hours = round( $ttl / 3600, 1 );

		// Bilingual email: the voter's current page language first, then the other.
		$first = FV_I18n::lang();
		$order = 'fr' === $first ? array( 'fr', 'en' ) : array( 'en', 'fr' );
		$subject = sprintf( '[%s] %s / %s', $site,
			FV_I18n::in( $order[0], 'mail_subject', FV_I18n::meeting_title( $meeting, $order[0] ) ),
			FV_I18n::in( $order[1], 'mail_subject', FV_I18n::meeting_title( $meeting, $order[1] ) ) );
		$body = '';
		foreach ( $order as $k => $l ) {
			if ( $k ) {
				$body .= "\n----------------------------------------\n\n";
			}
			$body .= ( $voter->name ? FV_I18n::in( $l, 'mail_hello', $voter->name ) : FV_I18n::in( $l, 'mail_hello0' ) ) . "\n\n"
				. FV_I18n::in( $l, 'mail_use', FV_I18n::meeting_title( $meeting, $l ) ) . "\n\n"
				. add_query_arg( 'fv_lang', $l, $url ) . "\n\n"
				. FV_I18n::in( $l, 'mail_expires', FV_I18n::num( $hours, $l ) ) . "\n\n"
				. FV_I18n::in( $l, 'mail_ignore' ) . "\n";
		}

		$body = apply_filters( 'fv_link_email_body', $body, $voter, $meeting, $url, $is_invite );
		$sent = wp_mail( $voter->email, $subject, $body );

		if ( $sent ) { // Shown as "Last link sent" on the voter list.
			global $wpdb;
			$wpdb->update( FV_DB::t( 'voters' ), array( 'invited_at' => FV_DB::now() ), array( 'id' => $voter->id ) );
		}
		return $sent;
	}

	/** Exchange a magic-link token for a session cookie. Returns voter or null. */
	public static function consume_link( $token, $meeting_id ) {
		$row = self::lookup( $token, 'link' );
		if ( ! $row ) {
			return null;
		}
		$voter = FV_DB::voter( $row->voter_id );
		if ( ! $voter || (int) $voter->meeting_id !== (int) $meeting_id ) {
			return null;
		}
		$session = self::store( $voter->id, 'session', self::SESSION_TTL );
		if ( ! empty( $voter->member_id ) ) {
			FV_Committees::record_link_signin( (int) $voter->member_id );
		}
		self::set_cookie( self::cookie_name( $meeting_id ), $session, time() + self::SESSION_TTL );
		$_COOKIE[ self::cookie_name( $meeting_id ) ] = $session;
		return $voter;
	}

	/**
	 * The roster entry of the person viewing a meeting: a per-meeting email-link session (guests,
	 * or a member's emailed meeting link), otherwise the committee member signed in by WordPress
	 * account or committee email link.
	 */
	public static function current_voter( $meeting_id ) {
		if ( FV_Preview::active( $meeting_id ) ) {
			return FV_Preview::voter( $meeting_id );
		}
		if ( FV_Preview::test_active( $meeting_id ) ) {
			return FV_Preview::test_voter( $meeting_id );
		}
		$name = self::cookie_name( $meeting_id );
		if ( ! empty( $_COOKIE[ $name ] ) ) {
			$row = self::lookup( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ), 'session' );
			if ( $row ) {
				$voter = FV_DB::voter( $row->voter_id );
				if ( $voter && (int) $voter->meeting_id === (int) $meeting_id ) {
					return $voter;
				}
			}
		}
		$m = FV_DB::meeting( $meeting_id );
		if ( ! $m || ! $m->committee_id ) {
			return null;
		}
		$member = FV_Perm::viewer_member( $m->committee_id );
		if ( ! $member ) {
			return null;
		}
		$voter = FV_DB::voter_by_member( $meeting_id, $member->id );
		if ( ! $voter && 'adjourned' !== $m->status ) {
			FV_Committees::sync_roster( $m );
			$voter = FV_DB::voter_by_member( $meeting_id, $member->id );
		}
		return $voter;
	}

	/* ---------- Committee-level email links (members without a password) ---------- */

	public static function committee_cookie( $cid ) {
		return 'fv_c_' . (int) $cid;
	}

	/** Member signed in to the committee by email link, or null. */
	public static function current_member( $cid ) {
		$name = self::committee_cookie( $cid );
		if ( empty( $_COOKIE[ $name ] ) ) {
			return null;
		}
		$row = self::lookup( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ), 'csession' );
		if ( ! $row ) {
			return null;
		}
		$mem = FV_Committees::member( $row->voter_id );
		return ( $mem && (int) $mem->committee_id === (int) $cid ) ? $mem : null;
	}

	/** Email a committee sign-in link. Same reply whether or not the address belongs to a member. */
	public static function request_committee_link( $c, $email, $return_url ) {
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'fv_email', 'invalid' );
		}
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$k_mail = 'fv_rl_ce_' . md5( $c->id . '|' . $email );
		$k_ip   = 'fv_rl_i_' . md5( $ip );
		if ( (int) get_transient( $k_mail ) >= 3 || (int) get_transient( $k_ip ) >= 20 ) {
			return new WP_Error( 'fv_rate', 'rate' );
		}
		set_transient( $k_mail, (int) get_transient( $k_mail ) + 1, 15 * MINUTE_IN_SECONDS );
		set_transient( $k_ip, (int) get_transient( $k_ip ) + 1, 15 * MINUTE_IN_SECONDS );
		$mem = FV_Committees::member_by_email( $c->id, $email );
		if ( ! $mem ) {
			return true;
		}
		$token = self::store( $mem->id, 'clink', self::LINK_TTL_REQUEST );
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$body  = '';
		foreach ( array( FV_I18n::lang(), 'fr' === FV_I18n::lang() ? 'en' : 'fr' ) as $k => $l ) {
			$url   = add_query_arg( array( 'fv_ctoken' => $token, 'fv_c' => $c->id, 'fv_lang' => $l ), $return_url );
			$body .= ( $k ? "\n----------------------------------------\n\n" : '' )
				. ( $mem->name ? FV_I18n::in( $l, 'mail_hello', $mem->name ) : FV_I18n::in( $l, 'mail_hello0' ) ) . "\n\n"
				. FV_I18n::in( $l, 'mail_csignin', FV_Committees::name( $c, $l ) ) . "\n\n" . $url . "\n\n"
				. FV_I18n::in( $l, 'mail_expires', FV_I18n::num( round( self::LINK_TTL_REQUEST / 3600, 1 ), $l ) ) . "\n\n"
				. FV_I18n::in( $l, 'mail_ignore' ) . "\n";
		}
		wp_mail( $mem->email, sprintf( '[%s] %s / %s', $site, FV_Committees::name( $c, 'en' ), FV_Committees::name( $c, 'fr' ) ), $body );
		return true;
	}

	public static function consume_committee_link( $token, $cid ) {
		$row = self::lookup( $token, 'clink' );
		if ( ! $row ) {
			return null;
		}
		$mem = FV_Committees::member( $row->voter_id );
		if ( ! $mem || (int) $mem->committee_id !== (int) $cid ) {
			return null;
		}
		$session = self::store( $mem->id, 'csession', self::SESSION_TTL );
		FV_Committees::record_link_signin( (int) $mem->id );
		self::set_cookie( self::committee_cookie( $cid ), $session, time() + self::SESSION_TTL );
		$_COOKIE[ self::committee_cookie( $cid ) ] = $session;
		return $mem;
	}

	/** Sign a committee member in to the committee page (same as following an emailed link). */
	public static function start_committee_session( $mem ) {
		$session = self::store( $mem->id, 'csession', self::SESSION_TTL );
		FV_Committees::record_link_signin( (int) $mem->id );
		self::set_cookie( self::committee_cookie( $mem->committee_id ), $session, time() + self::SESSION_TTL );
	}

	/** Sign a person on a meeting's list in to that meeting (4-hour session). */
	public static function start_meeting_session( $voter, $meeting ) {
		$session = self::store( $voter->id, 'session', self::SESSION_TTL );
		self::set_cookie( self::cookie_name( $meeting->id ), $session, time() + self::SESSION_TTL );
	}

	public static function committee_logout( $cid ) {
		global $wpdb;
		$name = self::committee_cookie( $cid );
		if ( ! empty( $_COOKIE[ $name ] ) ) {
			$wpdb->delete( FV_DB::t( 'auth' ), array( 'token_hash' => self::hash( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) ), 'kind' => 'csession' ) );
		}
		self::set_cookie( $name, '', time() - 3600 );
		unset( $_COOKIE[ $name ] );
	}

	public static function logout( $meeting_id ) {
		global $wpdb;
		$name = self::cookie_name( $meeting_id );
		if ( ! empty( $_COOKIE[ $name ] ) ) {
			$wpdb->delete( FV_DB::t( 'auth' ), array(
				'token_hash' => self::hash( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) ),
				'kind'       => 'session',
			) );
		}
		self::set_cookie( $name, '', time() - 3600 );
		unset( $_COOKIE[ $name ] );
	}

	private static function set_cookie( $name, $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie( $name, $value, array(
			'expires'  => $expires,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		) );
	}

	public static function purge_expired() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . FV_DB::t( 'auth' ) . ' WHERE expires_at < %s', FV_DB::now() ) );
	}

	public static function revoke_voter( $voter_id ) {
		global $wpdb;
		$wpdb->delete( FV_DB::t( 'auth' ), array( 'voter_id' => $voter_id ) );
	}
}
