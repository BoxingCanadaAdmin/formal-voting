<?php
/**
 * Boxing Canada's shared look (the "bcu" UI kit, also in the Portal and Tournaments plugins): the top bar that
 * names the Boxing Canada app you're in, the app header with its main tabs, and the "You are here" line.
 *
 * Apps on the same website find each other through the bcu_apps filter: each adds itself (key, label, url,
 * order) when the signed-in person can use it, and every app draws the same top bar from the list.
 */
defined( 'ABSPATH' ) || exit;

class FV_UI {

	const FONTS = 'https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600;700&family=Barlow+Condensed:wght@600;700&display=swap';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register' ), 5 );
		add_filter( 'bcu_apps', array( __CLASS__, 'app' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'site_header' ), 20 );
	}

	/** The kit's styles; the plugin's own website styles depend on them. */
	public static function register() {
		wp_register_style( 'bcu-fonts', self::FONTS, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		wp_register_style( 'fv-bcu', FV_URL . 'assets/bcu.css', array( 'bcu-fonts' ), FV_VERSION );
	}

	private static function fr() {
		return 'fr' === FV_I18n::lang();
	}

	private static function t( $en, $fr ) {
		return self::fr() ? $fr : $en;
	}

	/** Where Committees starts for the signed-in person: the administration page, or their committee's page. */
	public static function home() {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		if ( FV_Site_Admin::allowed() && FV_Site_Admin::url() ) {
			return FV_Site_Admin::url();
		}
		return FV_Account::home_for( wp_get_current_user() );
	}

	/** bcu_apps: Governance, for everyone: the person's committees, or the public Governance page. */
	public static function app( $apps, $lang = 'en' ) {
		$url = self::home();
		$url = $url ? $url : self::governance_url();
		if ( $url ) {
			$apps[] = array( 'key' => 'committees', 'label' => 'fr' === $lang ? 'Gouvernance' : 'Governance', 'url' => $url, 'order' => 30 );
		}
		return $apps;
	}

	/** The public Governance page ([bc_governance]), not the home page. */
	public static function governance_url() {
		static $url = null;
		if ( null === $url ) {
			$url   = '';
			$front = (int) get_option( 'page_on_front' );
			foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => '[bc_governance', 'numberposts' => 5, 'fields' => 'ids' ) ) as $id ) {
				if ( (int) $id !== $front ) {
					$url = get_permalink( $id );
					break;
				}
			}
		}
		return $url;
	}

	/** Who is signed in, for the bar on phones (bcu.js). The Member Portal adds the card, the profile and the notifications. */
	private static function me( $lang ) {
		$u = wp_get_current_user();
		return apply_filters( 'bcu_me', $u->exists() ? array( 'name' => $u->display_name, 'initials' => mb_strtoupper( mb_substr( $u->display_name, 0, 1 ) ), 'out' => html_entity_decode( wp_logout_url( home_url( '/' ) ) ) ) : array( 'in' => wp_login_url( remove_query_arg( array( 'fv_msg', 'fv_token', 'fv_m' ) ) ) ), $lang );
	}

	/**
	 * The dark site header (same in the Portal and Tournaments): logo + "Ring – Boxing Canada's Online Services"
	 * to the home page, every Boxing Canada app the person can use (current one underlined), English / Français.
	 */
	public static function appbar( $current = 'committees' ) {
		$lang = self::fr() ? 'fr' : 'en';
		$list = array();
		foreach ( (array) apply_filters( 'bcu_apps', array(), $lang ) as $a ) {
			if ( is_array( $a ) && ! empty( $a['key'] ) && ! empty( $a['url'] ) && ! isset( $list[ $a['key'] ] ) ) {
				$list[ $a['key'] ] = $a;
			}
		}
		uasort( $list, function ( $a, $b ) {
			return ( $a['order'] ?? 50 ) <=> ( $b['order'] ?? 50 );
		} );
		$name = self::t( 'Ring – Boxing Canada’s Online Services', 'Ring – Services en ligne de Boxe Canada' );
		$home = 'fr' === $lang ? add_query_arg( 'lang', 'fr', home_url( '/' ) ) : home_url( '/' );
		$out  = '<div class="bcu-appbar" role="banner" data-title="' . esc_attr( self::page_name() ) . '" data-me="' . esc_attr( wp_json_encode( self::me( $lang ) ) ) . '"><a class="bcu-site" href="' . esc_url( $home ) . '" rel="home"><img class="bcu-logo" src="' . esc_url( FV_URL . 'assets/boxing-canada-logo.png' ) . '" alt="" width="40" height="40"><span class="bcu-name">' . esc_html( $name ) . '</span></a>';
		$out .= '<nav class="bcu-apps" aria-label="' . esc_attr( self::t( 'Boxing Canada apps', 'Applications de Boxe Canada' ) ) . '">';
		foreach ( $list as $k => $a ) {
			$out .= '<a href="' . esc_url( $a['url'] ) . '"' . ( $k === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $a['label'] ) . '</a>';
		}
		$out .= '</nav><div class="bcu-lang" role="group" aria-label="Language / Langue">';
		foreach ( array( 'en' => array( 'EN', 'English' ), 'fr' => array( 'FR', 'Français' ) ) as $k => $l ) {
			$url  = add_query_arg( array( 'lang' => $k, 'fv_lang' => $k ), remove_query_arg( array( 'fv_msg', 'fv_token', 'fv_m' ) ) );
			$out .= '<a href="' . esc_url( $url ) . '" lang="' . $k . '" title="' . esc_attr( $l[1] ) . '"' . ( $k === $lang ? ' aria-current="true"' : '' ) . '>' . $l[0] . '</a>';
		}
		return $out . '</div></div><script src="' . esc_url( FV_URL . 'assets/bcu.js?ver=' . FV_VERSION ) . '"></script>';   // phones: one bar // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript
	}

	/** The page being shown, for the bar on phones. */
	private static function page_name() {
		$post = get_queried_object();
		foreach ( $post instanceof WP_Post ? FV_Committees::all() : array() as $c ) {
			if ( (int) $c->page_id === (int) $post->ID ) {
				return FV_Committees::name( $c );
			}
		}
		return $post instanceof WP_Post ? html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ) : self::t( 'Governance', 'Gouvernance' );
	}

	/** Committees' own pages (administration, committee pages, voting pages): the dark header replaces the website's. */
	public static function is_app_page() {
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'page' !== $post->post_type ) {
			return false;
		}
		foreach ( array( 'fv_admin', 'bc_committee', 'formal_voting' ) as $sc ) {
			if ( has_shortcode( $post->post_content, $sc ) ) {
				return true;
			}
		}
		$id = (int) $post->ID;
		if ( $id === FV_Site_Admin::page_id() || in_array( $id, FV_DB::vote_page_ids(), true ) ) {
			return true;
		}
		foreach ( FV_Committees::all() as $c ) {
			if ( (int) $c->page_id === $id ) {
				return true;
			}
		}
		return false;
	}

	private static $bar_done = false;

	public static function site_header() {
		if ( is_admin() || ! self::is_app_page() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', function () {
			wp_enqueue_style( 'fv-bcu' );
		}, 20 );
		add_action( 'wp_head', function () {
			// the website's own header (logo, menu, Français) makes way for the dark one
			echo '<style id="fv-site-head">header.bc-head{display:none !important}body{margin-top:0}</style>' . "\n";
		}, 30 );
		add_action( 'wp_body_open', array( __CLASS__, 'print_bar' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'print_bar_late' ), 1 );
	}

	public static function print_bar() {
		if ( self::$bar_done ) {
			return;
		}
		self::$bar_done = true;
		echo self::appbar( 'committees' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** Themes without wp_body_open: print it at the end and move it to the top of the page. */
	public static function print_bar_late() {
		if ( self::$bar_done ) {
			return;
		}
		self::$bar_done = true;
		echo '<div id="fv-bar-late">' . self::appbar( 'committees' ) . '</div><script>(function(){var w=document.getElementById("fv-bar-late");if(w&&w.firstChild){document.body.insertBefore(w.firstChild,document.body.firstChild);w.remove();}})();</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * The app header: "Governance" and the main tabs (the dark site header sits above it).
	 *
	 * @param array $tabs Each: array( label, url, current ).
	 */
	public static function header( $tabs = array() ) {
		$home = self::home();
		$logo = function_exists( 'bct_logo' ) ? '' : '<img src="' . esc_url( FV_URL . 'assets/boxing-canada-logo.png' ) . '" alt="" width="29" height="32">'; // the website's own header shows the logo
		$name = esc_html( self::t( 'Governance', 'Gouvernance' ) );
		$out  = '<div class="fv-wide fv-bcu-head"><div class="bcu-head"><div class="bcu-head-in">';
		$out .= $home ? '<a class="bcu-app" href="' . esc_url( $home ) . '">' . $logo . $name . '</a>' : '<span class="bcu-app">' . $logo . $name . '</span>';
		$out .= '</div>';
		if ( $tabs ) {
			$out .= '<nav class="bcu-tabs" aria-label="' . esc_attr( self::t( 'Governance', 'Gouvernance' ) ) . '">';
			foreach ( $tabs as $t ) {
				$out .= '<a href="' . esc_url( $t[1] ) . '"' . ( ! empty( $t[2] ) ? ' aria-current="page"' : '' ) . '>' . esc_html( $t[0] ) . '</a>';
			}
			$out .= '</nav>';
		}
		return $out . '</div></div>';
	}

	/**
	 * "You are here": a trail of links, the last one being the page itself.
	 *
	 * @param array $items Each: array( label, url ). The last item's url is not used.
	 */
	public static function crumbs( $items ) {
		$items = array_values( array_filter( (array) $items ) );
		if ( count( $items ) < 2 ) {
			return '';
		}
		$parts = array();
		$last  = count( $items ) - 1;
		foreach ( $items as $i => $it ) {
			$parts[] = $i === $last || empty( $it[1] ) ? '<span' . ( $i === $last ? ' aria-current="page"' : '' ) . '>' . esc_html( $it[0] ) . '</span>' : '<a href="' . esc_url( $it[1] ) . '">' . esc_html( $it[0] ) . '</a>';
		}
		return '<nav class="bcu-crumbs fv-noprint" aria-label="' . esc_attr( self::t( 'You are here', 'Vous êtes ici' ) ) . '">' . implode( '<span class="bcu-sep" aria-hidden="true">›</span>', $parts ) . '</nav>';
	}

	/** Labels of the administration page's main tabs, by view. */
	public static function site_tabs() {
		if ( FV_Perm::is_admin() ) {
			return array(
				'list'        => __( 'All committees', 'formal-voting' ),
				'overview'    => __( 'Dashboard', 'formal-voting' ),
				'provadmins'  => __( 'Provincial administrators', 'formal-voting' ),
				'calendar'    => FV_Calendar::bc() ? __( 'Calendar', 'formal-voting' ) : __( 'Events Calendar', 'formal-voting' ),
				'cards'       => __( 'Membership cards', 'formal-voting' ),
				'translation' => __( 'Translation', 'formal-voting' ),
			);
		}
		if ( FV_Perm::is_prov_admin() ) {
			return array(
				'list'     => __( 'All committees', 'formal-voting' ),
				'overview' => __( 'Dashboard', 'formal-voting' ),
			);
		}
		return array();
	}

	/** The trail for a management screen (website only), from the app down to the screen being shown. */
	public static function trail( $view ) {
		$id    = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$trail = array();
		$cid   = FV_Admin::$front_committee;
		$site  = FV_Site_Admin::allowed() ? FV_Site_Admin::url() : '';
		$trail[] = array( self::t( 'Governance', 'Gouvernance' ), $site );
		if ( ! $cid ) {
			$tabs = self::site_tabs();
			if ( isset( $tabs[ $view ] ) ) {
				$trail[] = array( $tabs[ $view ], '' );
				return $trail;
			}
			$trail[] = array( __( 'All committees', 'formal-voting' ), $site );
		}
		$m = null;
		$b = null;
		switch ( $view ) {
			case 'meeting':
				$m = FV_DB::meeting( $id );
				break;
			case 'ballot':
				$b = $id ? FV_DB::ballot( $id ) : null;
				$m = $b ? FV_DB::meeting( $b->meeting_id ) : FV_DB::meeting( absint( $_GET['meeting'] ?? 0 ) ); // phpcs:ignore
				break;
			case 'item':
			case 'results':
			case 'turnout':
				$b = 'turnout' === $view ? null : FV_DB::ballot( $id );
				$m = $b ? FV_DB::meeting( $b->meeting_id ) : ( 'turnout' === $view ? FV_DB::meeting( $id ) : null );
				break;
			case 'voter':
				$v = FV_DB::voter( $id );
				$m = $v ? FV_DB::meeting( $v->meeting_id ) : null;
				break;
		}
		$c = $m ? FV_Committees::get( $m->committee_id ) : ( 'committee' === $view ? FV_Committees::get( $id ) : null );
		if ( $c ) {
			$page = $c->page_id && get_post_status( $c->page_id ) ? get_permalink( $c->page_id ) : '';
			$trail[] = array( FV_Committees::name( $c ), $page );
			if ( $cid ) {
				$trail[] = array( FV_I18n::t( 'manage_committee' ), FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) ) );
			} elseif ( 'committee' !== $view ) {
				$trail[ count( $trail ) - 1 ][1] = FV_Admin::url( array( 'view' => 'committee', 'id' => $c->id ) );
			}
		}
		if ( $m ) {
			$trail[] = array( FV_DB::title( $m ), FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) );
		}
		if ( $b && ! empty( $b->parent_id ) ) {
			$p = FV_DB::ballot( $b->parent_id );
			if ( $p ) {
				$trail[] = array( FV_DB::title( $p ), FV_Admin::url( array( 'view' => 'item', 'id' => $p->id ) ) );
			}
		}
		$here = array(
			'ballot'  => $b ? __( 'Edit agenda item', 'formal-voting' ) : __( 'New agenda item', 'formal-voting' ),
			'item'    => $b ? $b->title : '',
			'results' => $b ? $b->title : '',
			'turnout' => __( 'Turnout', 'formal-voting' ),
			'voter'   => __( 'Edit voter', 'formal-voting' ),
		);
		if ( 'results' === $view && $b ) {
			$trail[] = array( FV_DB::title( $b ), FV_Admin::url( array( 'view' => 'item', 'id' => $b->id ) ) );
			$here['results'] = __( 'Results', 'formal-voting' );
		}
		if ( ! empty( $here[ $view ] ) ) {
			$trail[] = array( $here[ $view ], '' );
		}
		return $trail;
	}
}
