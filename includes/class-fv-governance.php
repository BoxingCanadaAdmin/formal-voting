<?php
/**
 * [bc_governance]: the Governance section of the website (home page card and /governance/). It shows two links,
 * Boxing Canada (national) committees and Provinces and territories (all of them, alphabetically, each with the
 * committees it hosts here); ?fv_gov=national|provinces shows that list in place. Plus a sign-in that takes members
 * straight to their committee (or, once signed in, their committees).
 */
defined( 'ABSPATH' ) || exit;

class FV_Governance {

	public static function init() {
		add_shortcode( 'bc_governance', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'go' ), 0 );
	}

	/** The home page's language when the Ring plugin sets it (?lang= / btm_lang), else ours. */
	private static function lang() {
		if ( function_exists( 'btm_request_lang' ) && ( isset( $_GET['lang'] ) || isset( $_COOKIE['btm_lang'] ) ) ) { // phpcs:ignore
			return 'fr' === btm_request_lang() ? 'fr' : 'en';
		}
		return FV_I18n::lang();
	}

	private static function t( $en, $fr, $lang ) {
		return 'fr' === $lang ? $fr : $en;
	}

	/** Committees that have a published page. */
	private static function committees() {
		$out = array();
		foreach ( FV_Committees::all() as $c ) {
			if ( $c->page_id && 'publish' === get_post_status( $c->page_id ) ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	/** Committee ids the signed-in user belongs to. */
	private static function mine() {
		if ( ! is_user_logged_in() ) {
			return array();
		}
		global $wpdb;
		$u = wp_get_current_user();
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			'SELECT DISTINCT committee_id FROM ' . FV_DB::t( 'members' ) . ' WHERE user_id = %d OR email = %s',
			$u->ID,
			strtolower( $u->user_email )
		) ) );
	}

	private static function link( $c, $lang ) {
		$url = get_permalink( $c->page_id );
		return 'fr' === $lang ? add_query_arg( 'fv_lang', 'fr', $url ) : $url;
	}

	/** After signing in from the home page: to the member's committee page. */
	public static function go() {
		if ( empty( $_GET['fv_go'] ) ) {
			return;
		}
		$to = '';
		if ( is_user_logged_in() ) {
			$to = FV_Account::home_for( wp_get_current_user() );
		}
		wp_safe_redirect( $to ? $to : home_url( '/#governance' ) );
		exit;
	}

	/** Which list to show: '' (the two links), 'national' or 'provinces' (?fv_gov=). */
	private static function view() {
		$v = isset( $_GET['fv_gov'] ) ? sanitize_key( wp_unslash( $_GET['fv_gov'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $v, array( 'national', 'provinces' ), true ) ? $v : '';
	}

	private static function back( $here, $jump, $lang ) {
		return '<p class="fv-gov-back"><a href="' . esc_url( $here . $jump ) . '">&larr; ' . esc_html( self::t( 'Governance', 'Gouvernance', $lang ) ) . '</a></p>';
	}

	/** A list of committee links, the member's own marked. */
	private static function items( $cs, $mine, $lang ) {
		$h = '<ul>';
		foreach ( $cs as $c ) {
			$is = in_array( (int) $c->id, $mine, true );
			$h .= '<li' . ( $is ? ' class="fv-gov-mine"' : '' ) . '><a href="' . esc_url( self::link( $c, $lang ) ) . '">' . esc_html( FV_Committees::name( $c, $lang ) ) . '</a>' .
				( $is ? ' <small>· ' . esc_html( self::t( 'your committee', 'votre comité', $lang ) ) . '</small>' : '' ) . '</li>';
		}
		return $h . '</ul>';
	}

	public static function shortcode() {
		$lang = self::lang();
		$list = self::committees();
		$mine = self::mine();
		$h    = '<style>.fv-gov{display:flex;flex-direction:column;gap:14px}.fv-gov ul{margin:0;padding-left:20px}.fv-gov-mine{font-weight:700}.fv-gov-prov{font-weight:700}.fv-gov ul.fv-gov-provs{padding-left:0;list-style:none;display:flex;flex-direction:column;gap:8px}.fv-gov-provs ul{margin-top:4px}.fv-gov ul.fv-gov-main{font-size:17px;display:flex;flex-direction:column;gap:6px}.fv-gov-main small{color:var(--bc-grey,#5f6368)}.fv-gov-title{font-size:19px;margin:0}.fv-gov-back{margin:0;font-size:14px}' .
			'.fv-gov-mine small{font-weight:400;color:var(--bc-grey,#5f6368)}.fv-gov-box{border-top:1px solid var(--bc-line,#e3e3e6);padding-top:14px}' .
			'.fv-gov-box h3{font-size:17px;margin:0 0 8px}.fv-gov form p{margin:0 0 10px}.fv-gov label{display:block;font-size:14px;font-weight:600;margin-bottom:3px}' .
			'.fv-gov input[type=text],.fv-gov input[type=password]{width:100%;font:inherit;font-size:16px;padding:9px 10px;border:1px solid #8c8f94;border-radius:6px}' .
			'.fv-gov .login-remember label{display:flex;gap:6px;align-items:center;font-weight:400}' .
			'.fv-gov input[type=submit]{font:inherit;font-weight:700;font-size:16px;padding:10px 22px;border:0;border-radius:999px;background:var(--bc-red,#bd1f2d);color:#fff;cursor:pointer}' .
			'.fv-gov input[type=submit]:hover{background:var(--bc-red-dark,#9a1824)}.fv-gov-note{font-size:14px;color:var(--bc-grey,#5f6368);margin:0}</style>';
		$h   .= '<div class="fv-gov">';
		$view = self::view();
		$here = remove_query_arg( 'fv_gov' );
		$jump = is_front_page() ? '#governance' : '';
		$nat  = array();
		$prov = array();
		foreach ( $list as $c ) {
			$code = (string) ( $c->province ?? '' );
			if ( '' === $code ) {
				$nat[] = $c;
			} else {
				$prov[ $code ][] = $c;
			}
		}
		if ( 'national' === $view ) {
			$h .= self::back( $here, $jump, $lang );
			$h .= '<h3 class="fv-gov-title">' . esc_html( self::t( 'Boxing Canada committees', 'Comités de Boxe Canada', $lang ) ) . '</h3>';
			$h .= $nat ? self::items( $nat, $mine, $lang ) : '<p class="fv-gov-note">' . esc_html( self::t( 'No committees yet.', 'Aucun comité pour l’instant.', $lang ) ) . '</p>';
		} elseif ( 'provinces' === $view ) {
			$h .= self::back( $here, $jump, $lang );
			$h .= '<h3 class="fv-gov-title">' . esc_html( self::t( 'Provinces and territories', 'Provinces et territoires', $lang ) ) . '</h3>';
			// Every province and territory, alphabetically in the page's language (accents ignored), with the committees it hosts here.
			$codes = array_keys( FV_DB::default_provinces() );
			usort( $codes, function ( $a, $b ) use ( $lang ) {
				return strcasecmp( remove_accents( FV_Provinces::name( $a, $lang ) ), remove_accents( FV_Provinces::name( $b, $lang ) ) );
			} );
			$h .= '<ul class="fv-gov-provs">';
			foreach ( $codes as $code ) {
				$h .= '<li><span class="fv-gov-prov">' . esc_html( FV_Provinces::name( $code, $lang ) ) . '</span>';
				$h .= empty( $prov[ $code ] ) ? '' : self::items( $prov[ $code ], $mine, $lang );
				$h .= '</li>';
			}
			$h .= '</ul>';
		} else {
			$n  = count( $prov ) ? array_sum( array_map( 'count', $prov ) ) : 0;
			$h .= '<ul class="fv-gov-main">';
			$h .= '<li><a href="' . esc_url( add_query_arg( 'fv_gov', 'national', $here ) . $jump ) . '">' . esc_html( self::t( 'Boxing Canada committees', 'Comités de Boxe Canada', $lang ) ) . '</a> <small>(' . count( $nat ) . ')</small></li>';
			$h .= '<li><a href="' . esc_url( add_query_arg( 'fv_gov', 'provinces', $here ) . $jump ) . '">' . esc_html( self::t( 'Provinces and territories', 'Provinces et territoires', $lang ) ) . '</a> <small>(' . esc_html( 1 === $n ? self::t( '1 committee', '1 comité', $lang ) : sprintf( self::t( '%d committees', '%d comités', $lang ), $n ) ) . ')</small></li>';
			$h .= '</ul>';
			// The member's own committees, so they are one click away from this view too.
			$own = array_values( array_filter( $list, function ( $c ) use ( $mine ) {
				return in_array( (int) $c->id, $mine, true );
			} ) );
			if ( $own ) {
				$h .= '<div class="fv-gov-box"><h3>' . esc_html( self::t( 'Your committees', 'Vos comités', $lang ) ) . '</h3>' . self::items( $own, array(), $lang ) . '</div>';
			}
		}
		$h .= '<div class="fv-gov-box">';
		if ( is_user_logged_in() ) {
			$u  = wp_get_current_user();
			$h .= '<h3>' . esc_html( sprintf( self::t( 'Signed in as %s', 'Connecté en tant que %s', $lang ), $u->display_name ) ) . '</h3>';
			$h .= '<p class="fv-gov-note">' . esc_html( $mine ? self::t( 'Open your committee above for its meetings, agendas and votes.', 'Ouvrez votre comité ci-dessus pour ses réunions, ordres du jour et votes.', $lang ) : ( FV_Perm::is_admin() ? self::t( 'As a site administrator, you can open and manage any committee.', 'En tant qu’administrateur du site, vous pouvez ouvrir et gérer tous les comités.', $lang ) : self::t( 'You are not on a committee list. If you should be, ask the committee chair or secretary.', 'Vous ne figurez sur la liste d’aucun comité. Si vous devriez y être, adressez-vous à la présidence ou au secrétariat du comité.', $lang ) ) ) . '</p>';
			if ( FV_Site_Admin::allowed() && FV_Site_Admin::url() ) { // Admins, provincial admins, chairs and secretaries.
				$h .= '<p><a class="fv-gov-admin" href="' . esc_url( FV_Site_Admin::url() ) . '">&#9881; ' . esc_html( self::t( 'Committee administration', 'Administration des comités', $lang ) ) . '</a></p>';
			}
			$h .= '<p class="fv-gov-note"><a href="' . esc_url( wp_logout_url( home_url( '/#governance' ) ) ) . '">' . esc_html( self::t( 'Sign out', 'Se déconnecter', $lang ) ) . '</a></p>';
		} else {
			$h .= '<h3>' . esc_html( self::t( 'Committee sign-in', 'Connexion des comités', $lang ) ) . '</h3>';
			$h .= wp_login_form( array(
				'echo'           => false,
				'redirect'       => add_query_arg( 'fv_go', 1, home_url( '/' ) ),
				'form_id'        => 'fv-gov-login',
				'id_username'    => 'fv-gov-user',
				'id_password'    => 'fv-gov-pass',
				'id_remember'    => 'fv-gov-remember',
				'id_submit'      => 'fv-gov-submit',
				'label_username' => self::t( 'Email address', 'Adresse courriel', $lang ),
				'label_password' => self::t( 'Password', 'Mot de passe', $lang ),
				'label_remember' => self::t( 'Remember me', 'Se souvenir de moi', $lang ),
				'label_log_in'   => self::t( 'Sign in', 'Se connecter', $lang ),
			) );
			$h .= '<p class="fv-gov-note">' . esc_html( self::t( 'No password, or forgot it? Open your committee’s page above and ask for a private sign-in link by email.', 'Pas de mot de passe, ou oublié? Ouvrez la page de votre comité ci-dessus et demandez un lien de connexion privé par courriel.', $lang ) ) . '</p>';
		}
		$h .= '</div></div>';
		return $h;
	}
}
