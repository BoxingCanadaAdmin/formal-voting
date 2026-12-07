<?php
/**
 * [bc_governance]: the Governance section of the website's home page — links to every committee page, and a
 * sign-in that takes members straight to their committee (or, once signed in, their committees).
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

	public static function shortcode() {
		$lang = self::lang();
		$list = self::committees();
		$mine = self::mine();
		$h    = '<style>.fv-gov{display:flex;flex-direction:column;gap:14px}.fv-gov ul{margin:0;padding-left:20px}.fv-gov-mine{font-weight:700}.fv-gov-prov{margin:6px 0 4px;font-size:15px}' .
			'.fv-gov-mine small{font-weight:400;color:var(--bc-grey,#5f6368)}.fv-gov-box{border-top:1px solid var(--bc-line,#e3e3e6);padding-top:14px}' .
			'.fv-gov-box h3{font-size:17px;margin:0 0 8px}.fv-gov form p{margin:0 0 10px}.fv-gov label{display:block;font-size:14px;font-weight:600;margin-bottom:3px}' .
			'.fv-gov input[type=text],.fv-gov input[type=password]{width:100%;font:inherit;font-size:16px;padding:9px 10px;border:1px solid #8c8f94;border-radius:6px}' .
			'.fv-gov .login-remember label{display:flex;gap:6px;align-items:center;font-weight:400}' .
			'.fv-gov input[type=submit]{font:inherit;font-weight:700;font-size:16px;padding:10px 22px;border:0;border-radius:999px;background:var(--bc-red,#bd1f2d);color:#fff;cursor:pointer}' .
			'.fv-gov input[type=submit]:hover{background:var(--bc-red-dark,#9a1824)}.fv-gov-note{font-size:14px;color:var(--bc-grey,#5f6368);margin:0}</style>';
		$h   .= '<div class="fv-gov">';
		if ( $list ) {
			// National committees first, then each province's (shown only when provinces have committees).
			$groups = array();
			foreach ( $list as $c ) {
				$groups[ (string) ( $c->province ?? '' ) ][] = $c;
			}
			uksort( $groups, function ( $a, $b ) use ( $lang ) {
				return '' === $a ? -1 : ( '' === $b ? 1 : strcmp( FV_Provinces::name( $a, $lang ), FV_Provinces::name( $b, $lang ) ) );
			} );
			$headed = count( $groups ) > 1 || ! isset( $groups[''] );
			foreach ( $groups as $code => $cs ) {
				if ( $headed ) {
					$h .= '<h4 class="fv-gov-prov">' . esc_html( '' === $code ? self::t( 'Boxing Canada', 'Boxe Canada', $lang ) : FV_Provinces::name( $code, $lang ) ) . '</h4>';
				}
				$h .= '<ul>';
				foreach ( $cs as $c ) {
					$is = in_array( (int) $c->id, $mine, true );
					$h .= '<li' . ( $is ? ' class="fv-gov-mine"' : '' ) . '><a href="' . esc_url( self::link( $c, $lang ) ) . '">' . esc_html( FV_Committees::name( $c, $lang ) ) . '</a>' .
						( $is ? ' <small>· ' . esc_html( self::t( 'your committee', 'votre comité', $lang ) ) . '</small>' : '' ) . '</li>';
				}
				$h .= '</ul>';
			}
		}
		$h .= '<div class="fv-gov-box">';
		if ( is_user_logged_in() ) {
			$u  = wp_get_current_user();
			$h .= '<h3>' . esc_html( sprintf( self::t( 'Signed in as %s', 'Connecté en tant que %s', $lang ), $u->display_name ) ) . '</h3>';
			$h .= '<p class="fv-gov-note">' . esc_html( $mine ? self::t( 'Open your committee above for its meetings, agendas and votes.', 'Ouvrez votre comité ci-dessus pour ses réunions, ordres du jour et votes.', $lang ) : ( FV_Perm::is_admin() ? self::t( 'As a site administrator, you can open and manage any committee above.', 'En tant qu’administrateur du site, vous pouvez ouvrir et gérer tous les comités ci-dessus.', $lang ) : self::t( 'You are not on a committee list. If you should be, ask the committee chair or secretary.', 'Vous ne figurez sur la liste d’aucun comité. Si vous devriez y être, adressez-vous à la présidence ou au secrétariat du comité.', $lang ) ) ) . '</p>';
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
