<?php
/**
 * Password sign-in helpers for committee members:
 * - keep committee rows linked to the WordPress account with the same email;
 * - sign members in right after they set or reset a password, and send them to their committee page;
 * - steer members who only need to reach a meeting to the email sign-in link instead of "Lost your password?";
 * - tell people that only the newest reset email works (each request cancels the earlier links).
 */
defined( 'ABSPATH' ) || exit;

class FV_Account {

	public static function init() {
		add_action( 'user_register', array( __CLASS__, 'on_user_saved' ) );
		add_action( 'profile_update', array( __CLASS__, 'on_user_saved' ) );
		// After WordPress's own "Password changed" notice (priority 10) and our tracking.
		add_action( 'after_password_reset', array( __CLASS__, 'sign_in_after_reset' ), 100 );
		add_filter( 'lostpassword_url', array( __CLASS__, 'lostpassword_url' ) );
		add_filter( 'login_message', array( __CLASS__, 'login_message' ) );
		add_filter( 'retrieve_password_message', array( __CLASS__, 'reset_email_note' ), 20 );
		add_filter( 'retrieve_password_title', array( __CLASS__, 'reset_email_title' ), 20 );
	}

	/* ---------------- account links ---------------- */

	/** Link every committee row with this email to the account. */
	public static function link_user( $user ) {
		global $wpdb;
		$user = $user instanceof WP_User ? $user : get_user_by( 'id', (int) $user );
		if ( ! $user || ! $user->user_email ) {
			return;
		}
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . FV_DB::t( 'members' ) . ' SET user_id = %d WHERE email = %s AND ( user_id IS NULL OR user_id <> %d )',
			$user->ID,
			strtolower( $user->user_email ),
			$user->ID
		) );
	}

	public static function on_user_saved( $user_id ) {
		self::link_user( $user_id );
	}

	/** One-time repair (DB v16): link rows whose account was created from another committee. */
	public static function link_all() {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . FV_DB::t( 'members' ) . " m JOIN {$wpdb->users} u ON LOWER(u.user_email) = m.email SET m.user_id = u.ID WHERE m.user_id IS NULL OR m.user_id = 0 OR m.user_id <> u.ID" ); // phpcs:ignore
	}

	/* ---------------- after a password is set ---------------- */

	/** Committee page to land on: the committee they manage, else the one with the next meeting. */
	public static function home_for( WP_User $user ) {
		global $wpdb;
		$prev = get_current_user_id();
		wp_set_current_user( $user->ID );
		$front = FV_Admin::front_home();
		wp_set_current_user( $prev );
		if ( $front ) {
			return $front;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT c.id, c.page_id, ( SELECT MIN( g.starts_at ) FROM ' . FV_DB::t( 'meetings' ) . " g WHERE g.committee_id = c.id AND g.status <> 'adjourned' AND g.starts_at >= %s ) AS next_at
			FROM " . FV_DB::t( 'committees' ) . ' c JOIN ' . FV_DB::t( 'members' ) . ' m ON m.committee_id = c.id
			WHERE ( m.user_id = %d OR m.email = %s ) AND c.page_id > 0 GROUP BY c.id, c.page_id ORDER BY next_at IS NULL, next_at ASC, c.id ASC',
			gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			$user->ID,
			strtolower( $user->user_email )
		) );
		foreach ( (array) $rows as $r ) {
			if ( get_post_status( $r->page_id ) ) {
				return get_permalink( $r->page_id );
			}
		}
		return '';
	}

	/**
	 * WordPress shows "Your password has been reset. Log in" and leaves the person signed out, which sends
	 * members round the "Lost your password?" loop. Committee members are signed in and taken to their page.
	 */
	public static function sign_in_after_reset( $user ) {
		if ( ! $user instanceof WP_User || 'wp-login.php' !== basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : '';
		if ( ! in_array( $action, array( 'resetpass', 'rp' ), true ) ) {
			return;
		}
		$to = self::home_for( $user );
		if ( ! $to ) {
			return; // Not a committee member: leave WordPress's normal screen alone.
		}
		// Clear the reset cookie, as wp-login.php would have done after this hook.
		$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		setcookie( 'wp-resetpass-' . COOKIEHASH, ' ', time() - YEAR_IN_SECONDS, $path ? $path : '/', COOKIE_DOMAIN, is_ssl(), true );
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user );
		wp_safe_redirect( add_query_arg( 'fv_msg', 'pwset', $to ) . '#fv' );
		exit;
	}

	/* ---------------- "Lost your password?" from a committee page ---------------- */

	/** Committee whose page a URL points to, or null. */
	private static function committee_for_url( $url ) {
		$url = (string) $url;
		if ( '' === $url || ! wp_validate_redirect( $url, false ) ) {
			return null;
		}
		$pid = url_to_postid( $url );
		return $pid ? FV_Committees::by_page( $pid ) : null;
	}

	/** On the sign-in screen reached from a committee page, remember that page in the "Lost your password?" link. */
	public static function lostpassword_url( $url ) {
		if ( 'wp-login.php' !== basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) || empty( $_REQUEST['redirect_to'] ) ) {
			return $url;
		}
		$c = self::committee_for_url( wp_unslash( $_REQUEST['redirect_to'] ) ); // phpcs:ignore
		return $c ? add_query_arg( 'fv_c', (int) $c->id, $url ) : $url;
	}

	public static function login_message( $message ) {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : '';
		if ( ! in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) || empty( $_GET['fv_c'] ) ) {
			return $message;
		}
		$c = FV_Committees::get( absint( $_GET['fv_c'] ) );
		if ( ! $c || ! $c->page_id || ! get_post_status( $c->page_id ) ) {
			return $message;
		}
		$link = add_query_arg( 'fv_signin', 1, get_permalink( $c->page_id ) ) . '#fv-signin';
		return $message . '<p class="message">' . esc_html( FV_I18n::t( 'lost_meeting_hint' ) ) . ' <a href="' . esc_url( $link ) . '">' . esc_html( FV_I18n::t( 'lost_meeting_link' ) ) . '</a></p>';
	}

	/** Reset emails: only the newest link works. */
	public static function reset_email_note( $message ) {
		$message = rtrim( (string) $message );
		if ( preg_match( '#https?://\S*action=rp\S*#', $message, $m ) && false === strpos( $message, 'mot de passe' ) ) {
			// WordPress writes this email in the website's language only: add the French.
			return $message . "\r\n\r\n" . 'If you asked more than once, only the link in the most recent email works.'
				. "\r\n\r\n—\r\n\r\n" . "Quelqu’un a demandé un nouveau mot de passe pour votre compte. Pour le choisir, ouvrez ce lien :\r\n\r\n" . $m[0]
				. "\r\n\r\nSi ce n’est pas vous, ignorez ce courriel : votre mot de passe ne change pas.\r\nSi vous avez fait plusieurs demandes, seul le lien du courriel le plus récent fonctionne.\r\n";
		}
		return $message . "\r\n\r\n"
			. 'If you asked more than once, only the link in the most recent email works.' . "\r\n"
			. "Si vous avez fait plusieurs demandes, seul le lien du courriel le plus récent fonctionne.\r\n";
	}

	public static function reset_email_title( $title ) {
		return false === strpos( (string) $title, 'mot de passe' ) ? $title . ' / Réinitialisation du mot de passe' : $title;
	}

	/** wp_new_user_notification(), in English and French. */
	public static function welcome( $uid ) {
		add_filter( 'wp_new_user_notification_email', array( __CLASS__, 'welcome_email' ), 20, 2 );
		wp_new_user_notification( $uid, null, 'user' );
		remove_filter( 'wp_new_user_notification_email', array( __CLASS__, 'welcome_email' ), 20 );
	}

	/** The email with the link to choose a password, in English and French (WordPress writes it in the website's language only). */
	public static function welcome_email( $mail, $user ) {
		if ( ! preg_match( '#https?://\S*action=rp\S*#', (string) $mail['message'], $m ) ) {
			return $mail;
		}
		$link            = $m[0];
		$en              = "Hello {$user->display_name},\n\nAn account was created for you in Boxing Canada Committees.\n\nUsername: {$user->user_login} (or your email address)\n\nChoose your password here:\n{$link}";
		$fr              = "Bonjour {$user->display_name},\n\nUn compte a été créé pour vous dans les Comités de Boxe Canada.\n\nNom d’utilisateur : {$user->user_login} (ou votre adresse courriel)\n\nChoisissez votre mot de passe ici :\n{$link}";
		$mail['subject'] = 'Boxing Canada Committees: choose your password / Comités de Boxe Canada : choisissez votre mot de passe';
		$mail['message'] = $en . "\n\n—\n\n" . $fr . "\n";
		return $mail;
	}
}
