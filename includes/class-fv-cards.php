<?php
/**
 * Boxing Canada membership cards (from the Boxing Canada Portal plugin).
 *
 * Chairs and secretaries can:
 *  - fill in a new committee member's name, email and Branch by scanning their membership card;
 *  - check people in at a meeting by scanning their cards, which marks them present.
 *
 * Cards are looked up in the portal:
 *  - on this website, when the Boxing Canada Portal plugin is active here (bcp_card_lookup());
 *  - on another website, with a connected-app key created in the portal
 *    (Tools › Boxing Canada Portal › Membership cards › Connected apps, scopes identity + contact),
 *    entered under Boxing Canada Committees › Membership cards.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FV_Cards {

	const OPT = 'fv_cards';

	public static function init() {
		add_action( 'wp_ajax_fv_card', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_fv_card_signin', array( __CLASS__, 'ajax_signin' ) );
		add_action( 'wp_ajax_nopriv_fv_card_signin', array( __CLASS__, 'ajax_signin' ) );
		add_action( 'admin_post_fv_save_cards', array( __CLASS__, 'do_save' ) );
	}

	public static function settings() {
		return wp_parse_args( (array) get_option( self::OPT, array() ), array( 'portal' => '', 'key' => '' ) );
	}

	/** 'local' (portal plugin on this website), 'remote' (portal on another website) or '' (not set up). */
	public static function mode() {
		$s    = self::settings();
		$mode = function_exists( 'bcp_card_lookup' ) ? 'local' : ( $s['portal'] && $s['key'] ? 'remote' : '' );
		return (string) apply_filters( 'fv_cards_mode', $mode, $s );
	}

	public static function available() {
		return '' !== self::mode();
	}

	/**
	 * Look up a scanned card.
	 *
	 * @return array|WP_Error current, status, membershipType, expiresOn, name, firstName, lastName, email, province, membershipId.
	 */
	public static function lookup( $code ) {
		$code = trim( (string) $code );
		if ( '' === $code ) {
			return new WP_Error( 'fv_card', __( 'Nothing was scanned.', 'formal-voting' ) );
		}
		if ( 'local' === self::mode() ) {
			$r = bcp_card_lookup( $code, array( 'identity', 'contact' ), 'Committees' );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		} elseif ( 'remote' === self::mode() ) {
			$s    = self::settings();
			$resp = wp_remote_post(
				$s['portal'] . '/wp-json/bcp/v1/cards/verify',
				array(
					'timeout' => 12,
					'headers' => array( 'Authorization' => 'Bearer ' . $s['key'], 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( array( 'code' => $code, 'scopes' => array( 'identity', 'contact' ) ) ),
				)
			);
			if ( is_wp_error( $resp ) ) {
				return new WP_Error( 'fv_card', __( 'The membership portal could not be reached. Try again, or enter the details by hand.', 'formal-voting' ) );
			}
			$r = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( 200 !== (int) wp_remote_retrieve_response_code( $resp ) || ! is_array( $r ) || empty( $r['member'] ) ) {
				return new WP_Error( is_array( $r ) && ! empty( $r['code'] ) ? $r['code'] : 'fv_card', is_array( $r ) && ! empty( $r['message'] ) ? $r['message'] : __( 'The membership portal did not accept this card.', 'formal-voting' ) );
			}
		} else {
			return new WP_Error( 'fv_card', __( 'Membership card scanning is not set up.', 'formal-voting' ) );
		}
		$m = $r['member'];
		if ( empty( $m['firstName'] ) && empty( $m['email'] ) ) {
			return new WP_Error( 'fv_card', __( 'The portal key does not include member details. In the portal, give this app the identity and contact details.', 'formal-voting' ) );
		}
		return array(
			'current'        => ! empty( $m['current'] ),
			'status'         => isset( $m['status'] ) ? $m['status'] : '',
			'membershipType' => isset( $m['membershipType'] ) ? $m['membershipType'] : '',
			'expiresOn'      => isset( $m['expiresOn'] ) ? $m['expiresOn'] : '',
			'firstName'      => isset( $m['firstName'] ) ? $m['firstName'] : '',
			'lastName'       => isset( $m['lastName'] ) ? $m['lastName'] : '',
			'name'           => trim( ( isset( $m['firstName'] ) ? $m['firstName'] : '' ) . ' ' . ( isset( $m['lastName'] ) ? $m['lastName'] : '' ) ),
			'email'          => isset( $m['email'] ) ? strtolower( $m['email'] ) : '',
			'province'       => isset( $m['province'] ) ? $m['province'] : '',
			'membershipId'   => isset( $m['membershipId'] ) ? $m['membershipId'] : '',
		);
	}

	/** Membership status in words, for the messages after a scan. */
	private static function status_text( $r ) {
		switch ( $r['status'] ) {
			case 'current':
				return sprintf( __( 'Current member (%s).', 'formal-voting' ), $r['membershipType'] );
			case 'expired':
				return __( 'Membership expired.', 'formal-voting' );
			case 'pending':
				return __( 'Membership pending approval.', 'formal-voting' );
			default:
				return __( 'Not an active member.', 'formal-voting' );
		}
	}

	/* ------------------------------------------------------------ screens */

	/** Scripts for the committee and meeting screens (backend and website "Manage" tab). */
	public static function enqueue() {
		if ( ! self::available() ) {
			return;
		}
		if ( 'local' === self::mode() ) {
			if ( ! wp_script_is( 'bcp-card-scanner', 'registered' ) && class_exists( 'BCP_Cards' ) ) {
				BCP_Cards::register_scripts();
			}
			$dep = 'bcp-card-scanner';
		} else {
			// The portal's scanner script, loaded from the portal website.
			$base = apply_filters( 'fv_card_scanner_base', self::settings()['portal'] . '/wp-content/plugins/boxing-canada-portal/assets/js/' );
			wp_enqueue_script( 'fv-jsqr', $base . 'vendor/jsQR.js', array(), '1.4.0', true );
			wp_enqueue_script( 'fv-card-scanner', $base . 'card-scanner.js', array( 'fv-jsqr' ), FV_VERSION, true );
			$dep = 'fv-card-scanner';
		}
		wp_enqueue_script( 'fv-cards', FV_URL . 'assets/cards.js', array( $dep ), FV_VERSION, true );
		wp_localize_script(
			'fv-cards',
			'FV_CARDS',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'fv_card' ),
				't'     => array(
					'title'    => __( 'Scan a membership card', 'formal-voting' ),
					'checking' => __( 'Checking the card…', 'formal-voting' ),
					'filled'   => __( 'Filled in from the membership card. Check the details, choose the role, then click Add.', 'formal-voting' ),
					'next'     => __( 'Scanning the next card… (Cancel to stop)', 'formal-voting' ),
					'stopped'  => __( 'Check-in by card stopped.', 'formal-voting' ),
					'failed'   => __( 'The card could not be checked. Reload the page and try again.', 'formal-voting' ),
				),
			)
		);
	}

	/** Button in the "Add a member" form. */
	public static function fill_button( $cid ) {
		if ( ! self::available() ) {
			return '';
		}
		return '<button type="button" class="button fv-card-fill" data-committee="' . (int) $cid . '">&#128247; ' . esc_html__( 'Scan membership card', 'formal-voting' ) . '</button> <span class="fv-card-note description" aria-live="polite"></span>';
	}

	/** Button and log above the attendance list. */
	public static function checkin_button( $m ) {
		if ( ! self::available() ) {
			return '';
		}
		return '<button type="button" class="button fv-card-checkin" data-meeting="' . (int) $m->id . '">&#128247; ' . esc_html__( 'Check in by membership card', 'formal-voting' ) . '</button>';
	}

	public static function checkin_log() {
		return self::available() ? '<ul class="fv-card-log" aria-live="polite"></ul>' : '';
	}

	/* ------------------------------------------------------------ sign in with a card (committee and meeting pages) */

	/** Is card sign-in offered for this committee? */
	public static function signin_on( $c ) {
		return self::available() && $c && ! empty( $c->card_signin );
	}

	/** Scripts for the "Sign in with my membership card" button on the website. */
	public static function enqueue_signin() {
		if ( ! self::available() ) {
			return;
		}
		if ( 'local' === self::mode() ) {
			if ( ! wp_script_is( 'bcp-card-scanner', 'registered' ) && class_exists( 'BCP_Cards' ) ) {
				BCP_Cards::register_scripts();
			}
			$dep = 'bcp-card-scanner';
		} else {
			$base = apply_filters( 'fv_card_scanner_base', self::settings()['portal'] . '/wp-content/plugins/boxing-canada-portal/assets/js/' );
			wp_enqueue_script( 'fv-jsqr', $base . 'vendor/jsQR.js', array(), '1.4.0', true );
			wp_enqueue_script( 'fv-card-scanner', $base . 'card-scanner.js', array( 'fv-jsqr' ), FV_VERSION, true );
			$dep = 'fv-card-scanner';
		}
		wp_enqueue_script( 'fv-card-signin', FV_URL . 'assets/card-signin.js', array( $dep ), FV_VERSION, true );
		wp_localize_script( 'fv-card-signin', 'FV_CARD_SIGNIN', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'fv_card_signin' ),
			't'     => array(
				'title'    => FV_I18n::t( 'card_scan_title' ),
				'checking' => FV_I18n::t( 'card_checking' ),
				'failed'   => FV_I18n::t( 'card_failed' ),
			),
		) );
	}

	/** The button (and its message line) for a committee page or a meeting's join box. */
	public static function signin_button( $c, $m = null ) {
		if ( ! self::signin_on( $c ) ) {
			return '';
		}
		self::enqueue_signin();
		return '<div class="fv-card-signin"><button type="button" class="fv-btn fv-btn-secondary fv-card-signin-btn" data-committee="' . (int) $c->id . '" data-meeting="' . ( $m ? (int) $m->id : 0 ) . '">&#128247; ' . esc_html( FV_I18n::t( 'card_signin' ) ) . '</button><p class="fv-card-signin-note fv-meta" aria-live="polite">' . esc_html( FV_I18n::t( 'card_signin_help' ) ) . '</p></div>';
	}

	/**
	 * Public endpoint: a scanned card signs its holder in to the committee page (and, given a meeting, to that
	 * meeting) when the card is a current membership whose email is on the committee's list / the meeting's list.
	 */
	public static function ajax_signin() {
		if ( ! check_ajax_referer( 'fv_card_signin', '_wpnonce', false ) ) {
			wp_send_json_error( FV_I18n::t( 'card_failed' ), 403 );
		}
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'fv_cardin_' . md5( $ip );
		if ( (int) get_transient( $key ) >= 20 ) {
			wp_send_json_error( FV_I18n::t( 'card_rate' ) );
		}
		set_transient( $key, (int) get_transient( $key ) + 1, 15 * MINUTE_IN_SECONDS );

		$c = FV_Committees::get( absint( $_POST['committee_id'] ?? 0 ) );
		$m = absint( $_POST['meeting_id'] ?? 0 ) ? FV_DB::meeting( absint( $_POST['meeting_id'] ) ) : null;
		if ( ! self::signin_on( $c ) || ( $m && (int) $m->committee_id !== (int) $c->id ) ) {
			wp_send_json_error( FV_I18n::t( 'card_off' ) );
		}
		$r = self::lookup( sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ) );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message() );
		}
		if ( empty( $r['current'] ) ) {
			FV_DB::audit( 'card_signin_refused', $r['email'] . ' (' . $r['status'] . ')', $m ? $m->id : null );
			wp_send_json_error( FV_I18n::t( 'card_not_current', $r['name'] ) );
		}
		$mem = $r['email'] ? FV_Committees::member_by_email( $c->id, $r['email'] ) : null;
		$v   = null;
		if ( $m ) {
			FV_Committees::sync_roster( $m );
			$v = $r['email'] ? FV_DB::voter_by_email( $m->id, $r['email'] ) : null;
		}
		if ( ! $mem && ! $v ) {
			FV_DB::audit( 'card_signin_refused', $r['email'] . ' (not on the list)', $m ? $m->id : null );
			wp_send_json_error( FV_I18n::t( 'card_not_listed', $r['name'] ) );
		}
		if ( $mem ) {
			FV_Auth::start_committee_session( $mem );
		}
		if ( $v ) {
			FV_Auth::start_meeting_session( $v, $m );
		}
		FV_DB::audit( 'card_signin', $r['email'], $m ? $m->id : null );
		wp_send_json_success( array( 'message' => FV_I18n::t( 'card_welcome', $mem && $mem->name ? $mem->name : ( $v && $v->name ? $v->name : $r['name'] ) ) ) );
	}

	/* ------------------------------------------------------------ AJAX */

	public static function ajax() {
		if ( ! check_ajax_referer( 'fv_card', '_wpnonce', false ) ) {
			wp_send_json_error( __( 'Your session expired. Reload the page and try again.', 'formal-voting' ), 403 );
		}
		$op   = sanitize_key( $_POST['op'] ?? '' );
		$code = sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) );
		if ( 'fill' === $op ) {
			$cid = absint( $_POST['committee_id'] ?? 0 );
			if ( ! FV_Perm::can_edit( $cid ) ) {
				wp_send_json_error( __( 'Permission denied.', 'formal-voting' ), 403 );
			}
			$r = self::lookup( $code );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( $r->get_error_message() );
			}
			$existing = $r['email'] ? FV_Committees::member_by_email( $cid, $r['email'] ) : null;
			FV_DB::audit( 'card_scanned', $r['email'] );
			wp_send_json_success( array_merge( $r, array(
				'message'  => $r['name'] . ': ' . self::status_text( $r ) . ( $existing ? ' ' . __( 'Already a member of this committee: adding again updates their details.', 'formal-voting' ) : '' ),
				'existing' => (bool) $existing,
			) ) );
		}
		if ( 'checkin' === $op ) {
			$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
			if ( ! $m || ! FV_Perm::can_edit( (int) $m->committee_id ) ) {
				wp_send_json_error( __( 'Permission denied.', 'formal-voting' ), 403 );
			}
			$r = self::lookup( $code );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( $r->get_error_message() );
			}
			$v = $r['email'] ? FV_DB::voter_by_email( $m->id, $r['email'] ) : null;
			if ( ! $v ) {
				wp_send_json_success( array(
					'ok'      => false,
					'tone'    => 'warn',
					'message' => sprintf( __( '%1$s (%2$s) is not on this meeting\'s list. %3$s Add them as a guest below, or to the committee, if they should attend.', 'formal-voting' ), $r['name'], $r['email'], self::status_text( $r ) ),
					'name'    => $r['name'],
					'email'   => $r['email'],
				) );
			}
			$already = (int) $v->present;
			if ( ! $already ) {
				FV_Committees::set_present( $v, true );
			}
			FV_DB::audit( 'card_checkin', $v->email, $m->id );
			wp_send_json_success( array(
				'ok'      => true,
				'tone'    => 'current' === $r['status'] ? 'ok' : 'warn',
				'voterId' => (int) $v->id,
				'message' => sprintf( $already ? __( '%1$s was already marked present. %2$s', 'formal-voting' ) : __( '%1$s checked in: marked present. %2$s', 'formal-voting' ), $v->name ? $v->name : $r['name'], self::status_text( $r ) ),
			) );
		}
		wp_send_json_error( __( 'Unknown request.', 'formal-voting' ), 400 );
	}

	/* ------------------------------------------------------------ settings */

	public static function view_settings() {
		$s = self::settings();
		echo '<p><a href="' . esc_url( FV_Admin::url() ) . '">&larr; ' . esc_html__( 'All committees', 'formal-voting' ) . '</a></p>';
		echo '<h1>' . esc_html__( 'Membership cards', 'formal-voting' ) . '</h1>';
		echo '<p class="description" style="max-width:820px">' . esc_html__( 'Chairs and secretaries can scan a Boxing Canada membership card to fill in a new committee member\'s name, email and Branch, and to check people in at a meeting (which marks them present). Cards are checked in the Boxing Canada Portal.', 'formal-voting' ) . '</p>';
		if ( 'local' === self::mode() ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The Boxing Canada Portal plugin is active on this website: card scanning works without any setting.', 'formal-voting' ) . '</p></div>';
			return;
		}
		FV_Admin::form_open( 'save_cards', array(), 'class="fv-panel" style="max-width:820px"' );
		echo '<table class="form-table">';
		echo '<tr><th><label for="fv-card-portal">' . esc_html__( 'Portal address', 'formal-voting' ) . '</label></th><td><input type="url" id="fv-card-portal" name="portal" class="regular-text" placeholder="https://portal.boxingcanada.org" value="' . esc_attr( $s['portal'] ) . '"></td></tr>';
		echo '<tr><th><label for="fv-card-key">' . esc_html__( 'Portal app key', 'formal-voting' ) . '</label></th><td><input type="password" id="fv-card-key" name="key" class="regular-text" autocomplete="new-password" placeholder="' . esc_attr( $s['key'] ? substr( $s['key'], 0, 10 ) . '…' : 'bcpk_…' ) . '"><p class="description">' . esc_html__( 'In the portal\'s WordPress dashboard: Tools › Boxing Canada Portal › Membership cards › Connected apps. Add an app named "Committees" with the identity and contact details, and paste its key here. Leave blank to keep the saved key.', 'formal-voting' ) . '</p></td></tr>';
		echo '</table><p><button class="button button-primary">' . esc_html__( 'Save', 'formal-voting' ) . '</button> <label style="margin-left:12px"><input type="checkbox" name="clear" value="1"> ' . esc_html__( 'Turn card scanning off (forget the key)', 'formal-voting' ) . '</label></p></form>';
		if ( self::available() ) {
			echo '<p>' . esc_html__( 'Card scanning is on.', 'formal-voting' ) . '</p>';
		}
	}

	public static function do_save() {
		check_admin_referer( 'fv_save_cards' );
		if ( ! FV_Perm::is_admin() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'formal-voting' ), '', array( 'response' => 403 ) );
		}
		if ( ! empty( $_POST['clear'] ) ) {
			delete_option( self::OPT );
			FV_Admin::back( array( 'view' => 'cards' ), __( 'Card scanning turned off.', 'formal-voting' ) );
		}
		$s           = self::settings();
		$s['portal'] = esc_url_raw( untrailingslashit( trim( (string) wp_unslash( $_POST['portal'] ?? '' ) ) ) );
		$key         = trim( (string) wp_unslash( $_POST['key'] ?? '' ) );
		if ( '' !== $key ) {
			$s['key'] = preg_replace( '/[^A-Za-z0-9_]/', '', $key );
		}
		if ( $s['portal'] && 0 !== strpos( $s['portal'], 'https://' ) ) {
			FV_Admin::back( array( 'view' => 'cards' ), __( 'The portal address must start with https://.', 'formal-voting' ), 'error' );
		}
		update_option( self::OPT, $s, false );
		FV_DB::audit( 'cards_settings', $s['portal'] );
		FV_Admin::back( array( 'view' => 'cards' ), __( 'Membership card settings saved.', 'formal-voting' ) );
	}
}
