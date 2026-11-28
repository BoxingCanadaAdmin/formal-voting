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

	private static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	private static function store( $voter_id, $kind, $ttl ) {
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

	public static function send_link( $voter, $meeting, $return_url, $ttl, $is_invite ) {
		$token = self::store( $voter->id, 'link', $ttl );
		$url   = add_query_arg( array( 'fv_token' => $token, 'fv_m' => $meeting->id ), $return_url );
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$hours = round( $ttl / 3600, 1 );

		$subject = $is_invite
			/* translators: 1: site name 2: meeting title */
			? sprintf( __( '[%1$s] Your voting link for %2$s', 'formal-voting' ), $site, $meeting->title )
			/* translators: 1: site name 2: meeting title */
			: sprintf( __( '[%1$s] Your sign-in link to vote: %2$s', 'formal-voting' ), $site, $meeting->title );

		$greeting = $voter->name ? sprintf( __( 'Hello %s,', 'formal-voting' ), $voter->name ) : __( 'Hello,', 'formal-voting' );
		$body     = $greeting . "\n\n"
			/* translators: %s: meeting title */
			. sprintf( __( 'Use the private link below to verify your email and vote in: %s', 'formal-voting' ), $meeting->title ) . "\n\n"
			. $url . "\n\n"
			/* translators: %s: hours */
			. sprintf( __( 'This link expires in %s hours. Do not forward it — anyone with this link can vote as you.', 'formal-voting' ), $hours ) . "\n\n"
			. __( 'If you did not request this, you can ignore this email.', 'formal-voting' ) . "\n";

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
		self::set_cookie( self::cookie_name( $meeting_id ), $session, time() + self::SESSION_TTL );
		$_COOKIE[ self::cookie_name( $meeting_id ) ] = $session;
		return $voter;
	}

	public static function current_voter( $meeting_id ) {
		$name = self::cookie_name( $meeting_id );
		if ( empty( $_COOKIE[ $name ] ) ) {
			return null;
		}
		$row = self::lookup( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ), 'session' );
		if ( ! $row ) {
			return null;
		}
		$voter = FV_DB::voter( $row->voter_id );
		if ( ! $voter || (int) $voter->meeting_id !== (int) $meeting_id ) {
			return null;
		}
		return $voter;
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
