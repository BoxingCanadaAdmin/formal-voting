<?php
/**
 * Provincial committees.
 *
 * - Each committee has a province ('' = national, Boxing Canada).
 * - Provincial administrators (WordPress role "Provincial administrator" + the provinces they look after, user meta
 *   fv_admin_provinces) can create committees for their province(s) and administer every committee of those
 *   provinces as fully as a chair or secretary — members, meetings, agendas, votes, minutes, projects, documents.
 *   They don't get the site-wide settings (calendar, cards, translation) or other provinces' committees.
 *   Site administrators assign them on the "Provincial administrators" screen.
 * - People search: type a few letters of a name or email and pick the person — from the people already on any
 *   committee, the site's user accounts and (when the portal plugin is active) the Boxing Canada membership
 *   records. Committee members don't have to be from the committee's province.
 */
defined( 'ABSPATH' ) || exit;

class FV_Provinces {

	const META = 'fv_admin_provinces';
	const ROLE = 'fv_provincial_admin';

	public static function init() {
		add_action( 'admin_post_fv_save_provadmin', array( __CLASS__, 'do_save' ) );
		add_action( 'admin_post_fv_remove_provadmin', array( __CLASS__, 'do_remove' ) );
		add_action( 'wp_ajax_fv_people_search', array( __CLASS__, 'ajax_search' ) );
	}

	/* ------------------------------------------------------------------ helpers */

	public static function name( $code, $lang = null ) {
		$lang = $lang ? $lang : FV_I18n::screen_lang();
		if ( '' === (string) $code ) {
			return 'fr' === $lang ? 'National (Boxe Canada)' : 'National (Boxing Canada)';
		}
		$fr = FV_I18n::province_fr();
		$en = FV_DB::default_provinces();
		return 'fr' === $lang ? ( $fr[ $code ] ?? $code ) : ( $en[ $code ] ?? $code );
	}

	/** <select name="province"> for a committee: national + all provinces (site admins) or the user's provinces. */
	public static function committee_select( $current ) {
		$all  = FV_DB::default_provinces();
		$opts = FV_Perm::is_admin() ? array_merge( array( '' => self::name( '' ) ), $all ) : array_intersect_key( $all, array_flip( FV_Perm::prov_codes() ) );
		if ( ! FV_Perm::is_admin() && '' === (string) $current ) {
			$current = (string) key( $opts );
		}
		// National is sent as "national" (an empty value would fail the browser's "required" check).
		$h = '<select name="province" required>';
		foreach ( $opts as $code => $label ) {
			$val = '' === (string) $code ? 'national' : $code;
			$label = '' === (string) $code ? $label : self::name( $code );
			$h  .= '<option value="' . esc_attr( $val ) . '"' . selected( (string) $current, (string) $code, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $h . '</select>';
	}

	/** Province the current user may give a committee (site admins: any, including national). */
	public static function allowed_province( $code ) {
		$code = strtoupper( sanitize_key( (string) $code ) );
		if ( 'NATIONAL' === $code ) {
			$code = '';
		}
		if ( FV_Perm::is_admin() ) {
			return isset( FV_DB::default_provinces()[ $code ] ) ? $code : '';
		}
		$mine = FV_Perm::prov_codes();
		return in_array( $code, $mine, true ) ? $code : ( $mine ? $mine[0] : null );
	}

	/** Users who are provincial administrators. */
	public static function admins() {
		return get_users( array( 'meta_key' => self::META, 'meta_compare' => 'EXISTS', 'orderby' => 'display_name' ) );
	}

	/* ------------------------------------------------------------------ screen */

	public static function view() {
		if ( ! FV_Perm::is_admin() ) {
			wp_die( esc_html__( 'Only site administrators can manage provincial administrators.', 'formal-voting' ), 403 );
		}
		FV_Admin::back_link( esc_url( FV_Admin::url( array() ) ), esc_html__( 'Committees', 'formal-voting' ) );
		echo '<h1>' . esc_html__( 'Provincial administrators', 'formal-voting' ) . '</h1>';
		echo '<p class="description" style="max-width:860px">' . esc_html__( 'A provincial administrator can create committees for their province and run every committee of that province — members, meetings, agendas, votes, minutes, projects and documents — on the website. They do not see other provinces\' or national committees, or the site-wide settings. Committee members can come from any province.', 'formal-voting' ) . '</p>';

		$list = self::admins();
		echo '<table class="widefat striped" style="max-width:980px"><thead><tr><th>' . esc_html__( 'Name', 'formal-voting' ) . '</th><th>' . esc_html__( 'Email', 'formal-voting' ) . '</th><th>' . esc_html__( 'Provinces', 'formal-voting' ) . '</th><th>' . esc_html__( 'Committees', 'formal-voting' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $list ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No provincial administrators yet.', 'formal-voting' ) . '</td></tr>';
		}
		global $wpdb;
		foreach ( $list as $u ) {
			$codes = FV_Perm::prov_codes( $u->ID );
			$n     = $codes ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'committees' ) . " WHERE province IN ('" . implode( "','", array_map( 'esc_sql', $codes ) ) . "')" ) : 0; // phpcs:ignore
			echo '<tr><td><strong>' . esc_html( $u->display_name ) . '</strong></td><td>' . esc_html( $u->user_email ) . '</td><td>';
			FV_Admin::form_open( 'save_provadmin', array( 'user_id' => $u->ID ), 'class="fv-prov-edit"' );
			echo self::province_boxes( $codes ); // phpcs:ignore -- escaped in province_boxes().
			echo ' <button class="button button-small">' . esc_html__( 'Save', 'formal-voting' ) . '</button></form></td><td>' . (int) $n . '</td><td>';
			FV_Admin::form_open( 'remove_provadmin', array( 'user_id' => $u->ID ), 'onsubmit="return confirm(\'' . esc_js( __( 'Remove this provincial administrator? Their account stays; they lose access to the province\'s committees.', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button button-small button-link-delete">' . esc_html__( 'Remove', 'formal-voting' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Add a provincial administrator', 'formal-voting' ) . '</h2>';
		FV_Admin::form_open( 'save_provadmin', array( 'user_id' => 0 ), 'class="fv-prov-add"' );
		echo '<p>' . self::search_input( __( 'Find a person — type a name or email', 'formal-voting' ) ) . '</p>'; // phpcs:ignore
		echo '<p><input name="name" placeholder="' . esc_attr__( 'Name', 'formal-voting' ) . '" required> <input type="email" name="email" placeholder="email" required></p>';
		echo '<p><strong>' . esc_html__( 'Provinces', 'formal-voting' ) . '</strong><br>' . self::province_boxes( array() ) . '</p>'; // phpcs:ignore
		echo '<p class="description">' . esc_html__( 'If the person has no account on this site, one is created and they are emailed a link to set their password.', 'formal-voting' ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Add provincial administrator', 'formal-voting' ) . '</button></p></form>';
	}

	private static function province_boxes( $checked ) {
		$h = '<span class="fv-prov-boxes">';
		foreach ( FV_DB::default_provinces() as $code => $label ) {
			$h .= '<label title="' . esc_attr( self::name( $code ) ) . '"><input type="checkbox" name="provinces[]" value="' . esc_attr( $code ) . '"' . checked( in_array( $code, $checked, true ), true, false ) . '> ' . esc_html( $code ) . '</label> ';
		}
		return $h . '</span>';
	}

	public static function do_save() {
		check_admin_referer( 'fv_save_provadmin' );
		if ( ! FV_Perm::is_admin() ) {
			wp_die( '', 403 );
		}
		$back  = array( 'view' => 'provadmins' );
		$codes = array_values( array_intersect( array_map( 'strtoupper', array_map( 'sanitize_key', (array) ( $_POST['provinces'] ?? array() ) ) ), array_keys( FV_DB::default_provinces() ) ) );
		if ( ! $codes ) {
			FV_Admin::back( $back, __( 'Choose at least one province.', 'formal-voting' ), 'error' );
		}
		$uid  = absint( $_POST['user_id'] ?? 0 );
		$user = $uid ? get_user_by( 'id', $uid ) : null;
		$msg  = __( 'Provincial administrator saved.', 'formal-voting' );
		if ( ! $user ) {
			$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
			$name  = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
			if ( ! is_email( $email ) ) {
				FV_Admin::back( $back, __( 'Enter a valid email address.', 'formal-voting' ), 'error' );
			}
			$user = get_user_by( 'email', $email );
			if ( ! $user ) {
				$login = sanitize_user( strtolower( strtok( $email, '@' ) ), true );
				$base  = $login ? $login : 'provadmin';
				for ( $i = 1; username_exists( $login ); $i++ ) {
					$login = $base . $i;
				}
				$uid = wp_insert_user( array(
					'user_login'   => $login,
					'user_email'   => $email,
					'user_pass'    => wp_generate_password( 32 ),
					'display_name' => $name ? $name : $email,
					'first_name'   => $name ? strtok( $name, ' ' ) : '',
					'role'         => self::ROLE,
				) );
				if ( is_wp_error( $uid ) ) {
					FV_Admin::back( $back, $uid->get_error_message(), 'error' );
				}
				$user = get_user_by( 'id', $uid );
				wp_new_user_notification( $uid, null, 'user' );
				/* translators: %s email */
				$msg .= ' ' . sprintf( __( 'An account was created; %s has been emailed a link to set their password.', 'formal-voting' ), $email );
			}
		}
		if ( ! in_array( self::ROLE, (array) $user->roles, true ) ) {
			$user->add_role( self::ROLE );
		}
		update_user_meta( $user->ID, self::META, $codes );
		FV_DB::audit( 'provincial_admin_saved', $user->user_email . ' — ' . implode( ', ', $codes ) );
		FV_Admin::back( $back, $msg );
	}

	public static function do_remove() {
		check_admin_referer( 'fv_remove_provadmin' );
		if ( ! FV_Perm::is_admin() ) {
			wp_die( '', 403 );
		}
		$user = get_user_by( 'id', absint( $_POST['user_id'] ?? 0 ) );
		if ( $user ) {
			delete_user_meta( $user->ID, self::META );
			$user->remove_role( self::ROLE );
			if ( ! $user->roles ) {
				$user->add_role( get_role( 'fv_committee_member' ) ? 'fv_committee_member' : 'subscriber' );
			}
			FV_DB::audit( 'provincial_admin_removed', $user->user_email );
		}
		FV_Admin::back( array( 'view' => 'provadmins' ), __( 'Provincial administrator removed.', 'formal-voting' ) );
	}

	/* ------------------------------------------------------------------ people search */

	/** Text box with a dropdown of matching people; picking one fills the form's name, email and branch fields. */
	public static function search_input( $placeholder = '' ) {
		self::enqueue();
		return '<span class="fv-people"><input type="search" class="fv-people-search" autocomplete="off" placeholder="' . esc_attr( $placeholder ? $placeholder : __( 'Find a person — type a name or email', 'formal-voting' ) ) . '" aria-autocomplete="list" role="combobox" aria-expanded="false"><span class="fv-people-list" role="listbox" hidden></span></span>';
	}

	public static function enqueue() {
		wp_enqueue_script( 'fv-people', FV_URL . 'assets/people-search.js', array(), FV_VERSION, true );
		wp_localize_script( 'fv-people', 'fvPeople', array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'fv_people' ),
			'none'  => __( 'No one found. Type the name and email below.', 'formal-voting' ),
		) );
	}

	/** Who may search: anyone who manages at least one committee, or could create one. */
	private static function can_search() {
		return FV_Perm::is_admin() || FV_Perm::is_prov_admin() || FV_Perm::editable_committees();
	}

	public static function ajax_search() {
		check_ajax_referer( 'fv_people', 'nonce' );
		if ( ! self::can_search() ) {
			wp_send_json_error( null, 403 );
		}
		$q = trim( sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ) );
		if ( mb_strlen( $q ) < 2 ) {
			wp_send_json_success( array() );
		}
		wp_send_json_success( self::search( $q ) );
	}

	/** For searches: capitals and accents never matter ("levesque" finds "Lévesque"). */
	private static function fold( $s ) {
		return mb_strtolower( remove_accents( (string) $s ) );
	}

	/**
	 * SQL for "this word may be somewhere in a portal record", ignoring accents: array( sql, args ). The records are JSON,
	 * which holds é as \u00e9, so a plain LIKE finds neither "levesque" nor "lévesque": every record with an accented letter
	 * is let through too. Check the words again after decoding.
	 */
	private static function word_sql( $w ) {
		global $wpdb;
		return array( '(data LIKE %s OR data LIKE %s)', array( '%' . $wpdb->esc_like( strtolower( remove_accents( (string) $w ) ) ) . '%', '%u0%' ) );
	}

	/** Up to 12 people matching every word of $q in their name or email. */
	public static function search( $q, $limit = 12 ) {
		global $wpdb;
		$words = array_slice( array_filter( preg_split( '/\s+/', self::fold( $q ) ) ), 0, 4 );
		$out   = array();
		$add   = function ( $name, $email, $prov, $source ) use ( &$out, $words ) {
			$prov  = strtoupper( (string) $prov );
			$prov  = isset( FV_DB::default_provinces()[ $prov ] ) ? $prov : '';
			$email = strtolower( trim( (string) $email ) );
			$name  = trim( (string) $name );
			if ( '' === $email && '' === $name ) {
				return;
			}
			$hay = self::fold( $name . ' ' . $email );
			foreach ( $words as $w ) {
				if ( false === mb_strpos( $hay, $w ) ) {
					return;
				}
			}
			$key = '' !== $email ? $email : 'n:' . mb_strtolower( $name );
			if ( isset( $out[ $key ] ) ) {
				// Keep the most complete details.
				$out[ $key ]['name']     = $out[ $key ]['name'] ? $out[ $key ]['name'] : $name;
				$out[ $key ]['province'] = $out[ $key ]['province'] ? $out[ $key ]['province'] : $prov;
				return;
			}
			$out[ $key ] = array( 'name' => $name, 'email' => $email, 'province' => $prov, 'source' => $source );
		};
		$like = '%' . $wpdb->esc_like( $words[0] ) . '%';

		// 1. People already on a committee.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT name, email, province FROM ' . FV_DB::t( 'members' ) . ' WHERE name LIKE %s OR email LIKE %s ORDER BY name LIMIT 60', $like, $like ) ) as $r ) {
			$add( $r->name, $r->email, $r->province, 'committee' );
		}
		// 2. Site accounts.
		foreach ( get_users( array( 'search' => '*' . $words[0] . '*', 'search_columns' => array( 'user_email', 'display_name', 'user_login' ), 'number' => 40, 'fields' => array( 'display_name', 'user_email' ) ) ) as $u ) {
			$add( $u->display_name, $u->user_email, '', 'account' );
		}
		// 3. Boxing Canada membership records (portal plugin).
		if ( class_exists( 'BCP_Store' ) ) {
			$t = BCP_Store::table();
			$sql  = '';
			$args = array();
			foreach ( $words as $w ) {
				list( $cond, $a ) = self::word_sql( $w );
				$sql             .= ' AND ' . $cond;
				$args             = array_merge( $args, $a );
			}
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT data FROM {$t} WHERE coll = 's_users' AND deleted = 0{$sql} LIMIT 8000", $args ) ) as $raw ) { // phpcs:ignore
				$d = json_decode( (string) $raw, true );
				if ( is_array( $d ) ) {
					$add( trim( ( $d['firstName'] ?? '' ) . ' ' . ( $d['lastName'] ?? '' ) ), $d['email'] ?? '', $d['province'] ?? '', 'membership' );
				}
			}
		}
		$out = array_values( $out );
		usort( $out, function ( $a, $b ) use ( $words ) {
			$sa = 0 === mb_strpos( self::fold( $a['name'] ), $words[0] ) ? 0 : 1;
			$sb = 0 === mb_strpos( self::fold( $b['name'] ), $words[0] ) ? 0 : 1;
			return $sa <=> $sb ?: strcasecmp( $a['name'], $b['name'] );
		} );
		return array_slice( $out, 0, $limit );
	}
}
