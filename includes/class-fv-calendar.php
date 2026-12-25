<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Puts scheduled meetings on The Events Calendar (by The Events Calendar / StellarWP).
 *
 * Two ways to connect:
 *  - "This website": The Events Calendar runs on the same WordPress site; events are created directly.
 *  - "Another website": events are created on another site (e.g. the main website) through The Events
 *    Calendar's REST API, signed in with a WordPress Application Password created on that site.
 *
 * Each meeting has a "Show on the Events Calendar" tickbox. Saving the meeting creates or updates its
 * event (title, date and time, location, link to the meeting page); unticking it or deleting the
 * meeting removes the event (moved to the bin on the calendar site).
 */
class FV_Calendar {

	const OPT = 'fv_calendar';

	public static function init() {
		foreach ( array( 'save_calendar', 'calendar_sync', 'calendar_sync_all', 'calendar_test' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	public static function settings() {
		return wp_parse_args( (array) get_option( self::OPT, array() ), array(
			'mode'        => '',
			'site'        => '',
			'user'        => '',
			'app_pass'    => '',
			'category'    => '',
			'status'      => 'publish',
			'duration'    => 120,
			'open_on'     => 1,
			'closed_on'   => 0,
		) );
	}

	public static function enabled() {
		$s = self::settings();
		if ( 'local' === $s['mode'] ) {
			return function_exists( 'tribe_create_event' );
		}
		return 'remote' === $s['mode'] && $s['site'] && $s['user'] && $s['app_pass'];
	}

	/**
	 * The Boxing Canada Calendar plugin on this website. It reads committee meetings from here by itself, so nothing is
	 * sent; the connection to The Events Calendar below stays for websites that still use it.
	 */
	public static function bc() {
		return function_exists( 'bccal_url' );
	}

	/** Address of the Boxing Canada Calendar, or of one meeting on it. */
	public static function bc_url( $m = null ) {
		return self::bc() ? bccal_url( $m ? array( 'event' => 'meeting-' . (int) $m->id ) : array() ) : '';
	}

	/** Whether saving this meeting has something to send to The Events Calendar. */
	public static function to_send( $m ) {
		return ( (int) $m->calendar || $m->calendar_event_id ) && ( self::enabled() || ! self::bc() );
	}

	public static function local_available() {
		return function_exists( 'tribe_create_event' );
	}

	/** Default for the tickbox on a new meeting of this committee. */
	public static function default_on( $c ) {
		$s = self::settings();
		return $c && 'open' === $c->visibility ? (int) $s['open_on'] : (int) $s['closed_on'];
	}

	/* ------------------------------------------------------------ content */

	private static function end_utc( $m ) {
		if ( ! empty( $m->ends_at ) && $m->ends_at > $m->starts_at ) {
			return $m->ends_at;
		}
		$mins = max( 15, (int) self::settings()['duration'] );
		return gmdate( 'Y-m-d H:i:s', strtotime( $m->starts_at . ' UTC' ) + $mins * MINUTE_IN_SECONDS );
	}

	private static function title( $m ) {
		$t = trim( $m->title );
		return ( $m->title_fr && trim( $m->title_fr ) !== $t ) ? $t . ' / ' . trim( $m->title_fr ) : $t;
	}

	private static function description( $m ) {
		$c    = FV_Committees::for_meeting( $m );
		$html = '';
		if ( $c ) {
			$html .= '<p><strong>' . esc_html( $c->name ) . '</strong>' . ( ! empty( $c->name_fr ) && $c->name_fr !== $c->name ? ' / ' . esc_html( $c->name_fr ) : '' ) . '</p>';
		}
		$html .= '<p>' . esc_html( $m->title ) . ( $m->title_fr ? '<br><span lang="fr">' . esc_html( $m->title_fr ) . '</span>' : '' ) . '</p>';
		if ( $m->location ) {
			$html .= '<p>' . esc_html__( 'Location / Lieu :', 'formal-voting' ) . ' ' . FV_Text::links( $m->location ) . '</p>';
		}
		$url   = FV_Committees::meeting_url( $m );
		$html .= '<p><a href="' . esc_url( $url ) . '">' . esc_html( $c && 'closed' === $c->visibility ? 'Meeting page (agenda for members) / Page de la réunion (ordre du jour réservé aux membres)' : 'Meeting page and agenda / Page de la réunion et ordre du jour' ) . '</a></p>';
		return $html;
	}

	/* ------------------------------------------------------------ remote */

	private static function api( $method, $path, $body = null ) {
		$s    = self::settings();
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( $s['user'] . ':' . preg_replace( '/\s+/', '', $s['app_pass'] ) ), // phpcs:ignore -- HTTP Basic auth.
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res  = wp_remote_request( untrailingslashit( $s['site'] ) . '/wp-json' . $path, $args );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		return array( $code, $data, is_wp_error( $res ) ? $res->get_error_message() : '' );
	}

	private static function api_error( $code, $data, $err ) {
		if ( ! $code ) {
			/* translators: %s error */
			return sprintf( __( 'Could not reach the calendar website: %s', 'formal-voting' ), $err );
		}
		$msg = is_array( $data ) ? ( $data['message'] ?? '' ) : '';
		if ( 401 === $code ) {
			return __( 'The calendar website refused the username or Application Password.', 'formal-voting' ) . ( $msg ? ' (' . wp_strip_all_tags( $msg ) . ')' : '' );
		}
		if ( 403 === $code ) {
			return __( 'That account is not allowed to create events on the calendar website (it needs to be an Editor or Administrator there).', 'formal-voting' );
		}
		if ( 404 === $code ) {
			return __( 'The Events Calendar was not found at that address.', 'formal-voting' );
		}
		/* translators: %d HTTP code */
		return sprintf( __( 'The calendar website returned an error (%d).', 'formal-voting' ), $code ) . ( $msg ? ' ' . wp_strip_all_tags( $msg ) : '' );
	}

	/* ------------------------------------------------------------- sync */

	private static function set_state( $m, $event_id, $url, $status ) {
		global $wpdb;
		$wpdb->update( FV_DB::t( 'meetings' ), array( 'calendar_event_id' => $event_id ? $event_id : null, 'calendar_url' => (string) $url, 'calendar_status' => mb_substr( (string) $status, 0, 250 ) ), array( 'id' => $m->id ) );
	}

	/** Create, update or remove the meeting's event to match its tickbox and details. Returns true or WP_Error. */
	public static function sync( $m ) {
		$m = FV_DB::meeting( $m->id );
		if ( ! $m ) {
			return true;
		}
		if ( ! (int) $m->calendar ) {
			return self::remove( $m );
		}
		if ( ! self::enabled() ) {
			self::set_state( $m, $m->calendar_event_id, $m->calendar_url, __( 'Not sent: the Events Calendar connection is not set up.', 'formal-voting' ) );
			return new WP_Error( 'fv_cal_off', __( 'The Events Calendar connection is not set up yet.', 'formal-voting' ) );
		}
		if ( ! $m->starts_at ) {
			self::set_state( $m, $m->calendar_event_id, $m->calendar_url, __( 'Not sent: the meeting has no date and time yet.', 'formal-voting' ) );
			return new WP_Error( 'fv_cal_nodate', __( 'Give the meeting a date and time to put it on the Events Calendar.', 'formal-voting' ) );
		}
		$s     = self::settings();
		$tz    = wp_timezone_string();
		$start = get_date_from_gmt( $m->starts_at, 'Y-m-d H:i:s' );
		$end   = get_date_from_gmt( self::end_utc( $m ), 'Y-m-d H:i:s' );
		$now   = FV_DB::local( FV_DB::now() );

		if ( 'local' === $s['mode'] ) {
			$args = array(
				'post_title'       => self::title( $m ),
				'post_content'     => self::description( $m ),
				'post_status'      => 'draft' === $s['status'] ? 'draft' : 'publish',
				'EventStartDate'   => substr( $start, 0, 10 ),
				'EventEndDate'     => substr( $end, 0, 10 ),
				'EventStartHour'   => substr( $start, 11, 2 ),
				'EventStartMinute' => substr( $start, 14, 2 ),
				'EventEndHour'     => substr( $end, 11, 2 ),
				'EventEndMinute'   => substr( $end, 14, 2 ),
				'EventTimezone'    => $tz,
				'EventURL'         => FV_Committees::meeting_url( $m ),
			);
			if ( $s['category'] ) {
				$args['tax_input'] = array( 'tribe_events_cat' => array_map( 'intval', explode( ',', $s['category'] ) ) );
			}
			$id = ( $m->calendar_event_id && get_post( (int) $m->calendar_event_id ) && 'trash' !== get_post_status( (int) $m->calendar_event_id ) )
				? tribe_update_event( (int) $m->calendar_event_id, $args )
				: tribe_create_event( $args );
			if ( ! $id || is_wp_error( $id ) ) {
				self::set_state( $m, $m->calendar_event_id, $m->calendar_url, __( 'Could not save the event.', 'formal-voting' ) );
				return new WP_Error( 'fv_cal_local', __( 'The Events Calendar could not save the event.', 'formal-voting' ) );
			}
			/* translators: %s date */
			self::set_state( $m, (int) $id, get_permalink( (int) $id ), sprintf( __( 'On the calendar (updated %s).', 'formal-voting' ), $now ) );
			return true;
		}

		$body = array(
			'title'       => self::title( $m ),
			'description' => self::description( $m ),
			'start_date'  => $start,
			'end_date'    => $end,
			'timezone'    => $tz,
			'website'     => FV_Committees::meeting_url( $m ),
			'status'      => 'draft' === $s['status'] ? 'draft' : 'publish',
		);
		if ( $s['category'] ) {
			$body['categories'] = array_map( 'intval', explode( ',', $s['category'] ) );
		}
		$id = (int) $m->calendar_event_id;
		list( $code, $data, $err ) = $id ? self::api( 'POST', '/tribe/events/v1/events/' . $id, $body ) : array( 404, null, '' );
		if ( $id && in_array( $code, array( 404, 410 ), true ) ) {
			$id = 0; // Deleted on the calendar site: create it again.
		}
		if ( ! $id ) {
			list( $code, $data, $err ) = self::api( 'POST', '/tribe/events/v1/events', $body );
		}
		if ( ! in_array( $code, array( 200, 201 ), true ) || empty( $data['id'] ) ) {
			$e = self::api_error( $code, $data, $err );
			self::set_state( $m, $m->calendar_event_id, $m->calendar_url, $e );
			return new WP_Error( 'fv_cal_remote', $e );
		}
		/* translators: %s date */
		self::set_state( $m, (int) $data['id'], (string) ( $data['url'] ?? '' ), sprintf( __( 'On the calendar (updated %s).', 'formal-voting' ), $now ) );
		return true;
	}

	/** Remove the meeting's event from the calendar (moved to the bin there). */
	public static function remove( $m ) {
		if ( ! $m->calendar_event_id ) {
			self::set_state( $m, null, '', '' );
			return true;
		}
		$s = self::settings();
		if ( 'local' === $s['mode'] && self::local_available() ) {
			wp_trash_post( (int) $m->calendar_event_id );
		} elseif ( 'remote' === $s['mode'] && self::enabled() ) {
			list( $code, $data, $err ) = self::api( 'DELETE', '/tribe/events/v1/events/' . (int) $m->calendar_event_id );
			if ( ! in_array( $code, array( 200, 404, 410 ), true ) ) {
				$e = self::api_error( $code, $data, $err );
				self::set_state( $m, $m->calendar_event_id, $m->calendar_url, $e );
				return new WP_Error( 'fv_cal_remote', $e );
			}
		}
		self::set_state( $m, null, '', '' );
		return true;
	}

	/* --------------------------------------------------------------- UI */

	/** Tickbox in the meeting form. */
	public static function form_row( $m, $c ) {
		if ( ! self::bc() && ! self::enabled() && ! ( $m && $m->calendar_event_id ) ) {
			return;
		}
		$on = $m ? (int) $m->calendar : self::default_on( $c );
		if ( self::bc() ) {
			$open = $c && 'open' === $c->visibility;
			$note = $open ? __( 'Without it, the public sees the meeting once its agenda is published. The committee always sees it.', 'formal-voting' ) : __( 'The public then sees its name, date and time. Without it, only the committee sees the meeting there.', 'formal-voting' );
			if ( self::enabled() ) {
				$note .= ' ' . __( 'It also goes to the connected Events Calendar.', 'formal-voting' );
			}
			printf( '<tr><th>%s</th><td><label><input type="checkbox" name="calendar" value="1" %s> %s</label><p class="description">%s</p></td></tr>', esc_html__( 'Calendar', 'formal-voting' ), checked( $on, 1, false ), esc_html__( 'Show this meeting to everyone on the Boxing Canada Calendar', 'formal-voting' ), esc_html( $note ) );
			return;
		}
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="calendar" value="1" %s> %s</label></td></tr>', esc_html__( 'Events Calendar', 'formal-voting' ), checked( $on, 1, false ), esc_html__( 'Show this meeting on the Events Calendar (kept up to date when the meeting is saved)', 'formal-voting' ) );
	}

	/** Status line and "Update now" on the meeting screen. */
	public static function meeting_line( $m ) {
		if ( self::bc() && $m->starts_at ) {
			echo '<p class="description fv-cal-line"><a href="' . esc_url( self::bc_url( $m ) ) . '">' . esc_html__( 'See it on the Boxing Canada Calendar', 'formal-voting' ) . '</a></p>';
		}
		if ( ( ! (int) $m->calendar && ! $m->calendar_event_id ) || ( self::bc() && ! self::enabled() ) ) {
			return;
		}
		echo '<p class="description fv-cal-line">' . esc_html__( 'Events Calendar:', 'formal-voting' ) . ' ';
		if ( $m->calendar_url ) {
			echo '<a href="' . esc_url( $m->calendar_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'view event', 'formal-voting' ) . '</a> · ';
		}
		echo esc_html( $m->calendar_status ? $m->calendar_status : __( 'not sent yet.', 'formal-voting' ) ) . ' ';
		FV_Admin::form_open( 'calendar_sync', array( 'meeting_id' => $m->id ), 'class="fv-inline"' );
		echo '<button class="button button-small">' . esc_html__( 'Update now', 'formal-voting' ) . '</button></form></p>';
	}

	private static function masked( $v ) {
		return $v ? str_repeat( '•', 8 ) . substr( preg_replace( '/\s+/', '', $v ), -4 ) : '';
	}

	public static function view_settings() {
		$s = self::settings();
		FV_Admin::back_link( esc_url( FV_Admin::url() ), esc_html__( 'All committees', 'formal-voting' ) );
		echo '<h1>' . esc_html__( 'Events Calendar', 'formal-voting' ) . '</h1>';
		if ( self::bc() ) {
			echo '<div class="fv-panel" style="max-width:820px"><p>' . esc_html__( 'Committee meetings show on the Boxing Canada Calendar by themselves. Nothing needs to be set up here.', 'formal-voting' ) . '</p><p><a class="button button-primary" href="' . esc_url( self::bc_url() ) . '">' . esc_html__( 'Open the Boxing Canada Calendar', 'formal-voting' ) . '</a></p></div>';
			echo '<h2>' . esc_html__( 'Connection to The Events Calendar', 'formal-voting' ) . '</h2><p class="description" style="max-width:820px">' . esc_html__( 'Only for a website that still uses The Events Calendar plugin.', 'formal-voting' ) . '</p>';
		}
		echo '<p class="description" style="max-width:820px">' . esc_html__( 'Puts scheduled meetings on The Events Calendar. Each meeting has a "Show on the Events Calendar" tickbox; saving the meeting creates or updates its event (title in English and French, date and time, location and a link to the meeting page). Unticking it or deleting the meeting removes the event.', 'formal-voting' ) . '</p>';
		FV_Admin::form_open( 'save_calendar', array(), 'class="fv-panel" style="max-width:820px"' );
		echo '<table class="form-table"><tr><th>' . esc_html__( 'Connection', 'formal-voting' ) . '</th><td>';
		$modes = array(
			''       => __( 'Off', 'formal-voting' ),
			'remote' => __( 'The Events Calendar on another website (e.g. the main website)', 'formal-voting' ),
			'local'  => __( 'The Events Calendar on this website', 'formal-voting' ) . ( self::local_available() ? '' : ' — ' . __( 'not installed here', 'formal-voting' ) ),
		);
		foreach ( $modes as $k => $label ) {
			echo '<label style="display:block;margin:4px 0"><input type="radio" name="mode" value="' . esc_attr( $k ) . '" ' . checked( $s['mode'], $k, false ) . ( 'local' === $k && ! self::local_available() ? ' disabled' : '' ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</td></tr>';
		echo '<tr class="fv-cal-remote"><th><label for="fv-cal-site">' . esc_html__( 'Calendar website', 'formal-voting' ) . '</label></th><td><input type="url" id="fv-cal-site" name="site" class="regular-text" placeholder="https://boxingcanada.org" value="' . esc_attr( $s['site'] ) . '"></td></tr>';
		echo '<tr class="fv-cal-remote"><th><label for="fv-cal-user">' . esc_html__( 'Username there', 'formal-voting' ) . '</label></th><td><input type="text" id="fv-cal-user" name="user" class="regular-text" autocomplete="off" value="' . esc_attr( $s['user'] ) . '"><p class="description">' . esc_html__( 'A user on the calendar website who can publish events (Editor or Administrator).', 'formal-voting' ) . '</p></td></tr>';
		echo '<tr class="fv-cal-remote"><th><label for="fv-cal-pass">' . esc_html__( 'Application Password', 'formal-voting' ) . '</label></th><td><input type="password" id="fv-cal-pass" name="app_pass" class="regular-text" autocomplete="new-password" placeholder="' . esc_attr( $s['app_pass'] ? self::masked( $s['app_pass'] ) : 'xxxx xxxx xxxx xxxx xxxx xxxx' ) . '"><p class="description">' . esc_html__( 'Not the account\'s normal password: on the calendar website go to Users › Profile › Application Passwords, enter a name such as "Committees" and click "Add New Application Password". Leave blank to keep the saved one.', 'formal-voting' ) . '</p></td></tr>';
		echo '<tr><th><label for="fv-cal-cat">' . esc_html__( 'Event category ID', 'formal-voting' ) . '</label></th><td><input type="text" id="fv-cal-cat" name="category" class="small-text" value="' . esc_attr( $s['category'] ) . '"><p class="description">' . esc_html__( 'Optional: the ID of an Events Calendar category (e.g. "Meetings") on the calendar website; several IDs separated by commas.', 'formal-voting' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Publish events as', 'formal-voting' ) . '</th><td><select name="status"><option value="publish"' . selected( $s['status'], 'publish', false ) . '>' . esc_html__( 'Published', 'formal-voting' ) . '</option><option value="draft"' . selected( $s['status'], 'draft', false ) . '>' . esc_html__( 'Drafts (reviewed on the calendar site before publishing)', 'formal-voting' ) . '</option></select></td></tr>';
		echo '<tr><th><label for="fv-cal-dur">' . esc_html__( 'Default length', 'formal-voting' ) . '</label></th><td><input type="number" min="15" step="15" id="fv-cal-dur" name="duration" class="small-text" value="' . (int) $s['duration'] . '"> ' . esc_html__( 'minutes (used when a meeting has no end time)', 'formal-voting' ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'New meetings', 'formal-voting' ) . '</th><td><label style="display:block"><input type="checkbox" name="open_on" value="1" ' . checked( $s['open_on'], 1, false ) . '> ' . esc_html__( 'Tick "Show on the Events Calendar" by default for open committees', 'formal-voting' ) . '</label><label style="display:block"><input type="checkbox" name="closed_on" value="1" ' . checked( $s['closed_on'], 1, false ) . '> ' . esc_html__( 'Tick it by default for closed committees', 'formal-voting' ) . '</label></td></tr>';
		echo '</table><p><button class="button button-primary">' . esc_html__( 'Save', 'formal-voting' ) . '</button></p></form>';
		if ( self::enabled() ) {
			echo '<div class="fv-panel" style="max-width:820px"><h2>' . esc_html__( 'Check and catch up', 'formal-voting' ) . '</h2><p>';
			FV_Admin::form_open( 'calendar_test', array(), 'class="fv-inline"' );
			echo '<button class="button">' . esc_html__( 'Test the connection', 'formal-voting' ) . '</button></form> ';
			FV_Admin::form_open( 'calendar_sync_all', array(), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Send every upcoming meeting that has "Show on the Events Calendar" ticked?', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button">' . esc_html__( 'Send all upcoming meetings now', 'formal-voting' ) . '</button></form></p></div>';
		}
	}

	/* ------------------------------------------------------------ handlers */

	private static function admin_only( $action ) {
		check_admin_referer( 'fv_' . $action );
		if ( ! FV_Perm::is_admin() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'formal-voting' ), '', array( 'response' => 403 ) );
		}
	}

	public static function do_save_calendar() {
		self::admin_only( 'save_calendar' );
		$s          = self::settings();
		$mode       = sanitize_key( $_POST['mode'] ?? '' );
		$s['mode']  = in_array( $mode, array( 'remote', 'local' ), true ) ? $mode : '';
		$s['site']  = esc_url_raw( untrailingslashit( trim( (string) wp_unslash( $_POST['site'] ?? '' ) ) ) );
		$s['user']  = sanitize_user( wp_unslash( $_POST['user'] ?? '' ) );
		$pass       = trim( (string) wp_unslash( $_POST['app_pass'] ?? '' ) );
		if ( '' !== $pass ) {
			$s['app_pass'] = preg_replace( '/[^A-Za-z0-9 ]/', '', $pass );
		}
		$s['category']  = preg_replace( '/[^0-9,]/', '', (string) wp_unslash( $_POST['category'] ?? '' ) );
		$s['status']    = 'draft' === ( $_POST['status'] ?? '' ) ? 'draft' : 'publish';
		$s['duration']  = max( 15, absint( $_POST['duration'] ?? 120 ) );
		$s['open_on']   = empty( $_POST['open_on'] ) ? 0 : 1;
		$s['closed_on'] = empty( $_POST['closed_on'] ) ? 0 : 1;
		if ( 'remote' === $s['mode'] && $s['site'] && 0 !== strpos( $s['site'], 'https://' ) ) {
			FV_Admin::back( array( 'view' => 'calendar' ), __( 'The calendar website address must start with https:// (Application Passwords only work over a secure connection).', 'formal-voting' ), 'error' );
		}
		update_option( self::OPT, $s, false );
		FV_DB::audit( 'calendar_settings', $s['mode'] );
		$ok = self::enabled() || '' === $s['mode'];
		FV_Admin::back( array( 'view' => 'calendar' ), $ok ? __( 'Events Calendar settings saved.', 'formal-voting' ) : __( 'Saved, but the connection needs the website, username and Application Password.', 'formal-voting' ), $ok ? 'success' : 'error' );
	}

	public static function do_calendar_test() {
		self::admin_only( 'calendar_test' );
		$s = self::settings();
		if ( 'local' === $s['mode'] ) {
			FV_Admin::back( array( 'view' => 'calendar' ), self::local_available() ? __( 'The Events Calendar is active on this website.', 'formal-voting' ) : __( 'The Events Calendar is not active on this website.', 'formal-voting' ), self::local_available() ? 'success' : 'error' );
		}
		list( $code, $data, $err ) = self::api( 'GET', '/tribe/events/v1/events?per_page=1' );
		if ( 200 !== $code ) {
			FV_Admin::back( array( 'view' => 'calendar' ), self::api_error( $code, $data, $err ), 'error' );
		}
		list( $code, $data, $err ) = self::api( 'GET', '/wp/v2/users/me?context=edit' );
		if ( 200 !== $code ) {
			FV_Admin::back( array( 'view' => 'calendar' ), self::api_error( $code, $data, $err ), 'error' );
		}
		$caps = (array) ( $data['capabilities'] ?? array() );
		$can  = ! empty( $caps['publish_tribe_events'] ) || ! empty( $caps['edit_tribe_events'] ) || ! empty( $caps['administrator'] ) || ! empty( $caps['editor'] );
		/* translators: 1 name 2 site */
		$msg = sprintf( __( 'Connected to %2$s as %1$s.', 'formal-voting' ), $data['name'] ?? $s['user'], wp_parse_url( $s['site'], PHP_URL_HOST ) );
		FV_Admin::back( array( 'view' => 'calendar' ), $msg . ( $can ? ' ' . __( 'This account can publish events.', 'formal-voting' ) : ' ' . __( 'Warning: this account may not be allowed to publish events.', 'formal-voting' ) ), $can ? 'success' : 'error' );
	}

	public static function do_calendar_sync() {
		FV_Admin::guard( 'calendar_sync' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		$r = self::sync( $m );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), is_wp_error( $r ) ? $r->get_error_message() : __( 'Events Calendar updated.', 'formal-voting' ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_calendar_sync_all() {
		global $wpdb;
		self::admin_only( 'calendar_sync_all' );
		$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'meetings' ) . " WHERE calendar = 1 AND starts_at >= %s AND status <> 'adjourned'", FV_DB::now() ) );
		$ok   = 0;
		$fail = array();
		foreach ( $ids as $id ) {
			$m = FV_DB::meeting( (int) $id );
			$r = self::sync( $m );
			if ( is_wp_error( $r ) ) {
				$fail[] = $m->title . ': ' . $r->get_error_message();
			} else {
				$ok++;
			}
		}
		/* translators: %d count */
		$msg = sprintf( _n( '%d meeting sent to the Events Calendar.', '%d meetings sent to the Events Calendar.', $ok, 'formal-voting' ), $ok ) . ( $fail ? ' ' . __( 'Problems:', 'formal-voting' ) . ' ' . implode( ' · ', $fail ) : '' );
		FV_Admin::back( array( 'view' => 'calendar' ), $msg, $fail ? 'error' : 'success' );
	}
}
