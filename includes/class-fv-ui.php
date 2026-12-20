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

	/** bcu_apps: Committees, for people who manage a committee or sit on one with a page. */
	public static function app( $apps, $lang = 'en' ) {
		$url = self::home();
		if ( $url ) {
			$apps[] = array( 'key' => 'committees', 'label' => 'fr' === $lang ? 'Comités' : 'Committees', 'url' => $url, 'order' => 30 );
		}
		return $apps;
	}

	/** The top bar: every Boxing Canada app the signed-in person can use, the current one underlined. */
	public static function appbar( $current = 'committees' ) {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$lang = self::fr() ? 'fr' : 'en';
		$list = array();
		foreach ( (array) apply_filters( 'bcu_apps', array(), $lang ) as $a ) {
			if ( is_array( $a ) && ! empty( $a['key'] ) && ! empty( $a['url'] ) && ! isset( $list[ $a['key'] ] ) ) {
				$list[ $a['key'] ] = $a;
			}
		}
		if ( count( $list ) < 2 ) {
			return '';
		}
		uasort( $list, function ( $a, $b ) {
			return ( $a['order'] ?? 50 ) <=> ( $b['order'] ?? 50 );
		} );
		$out = '<nav class="bcu-appbar" aria-label="' . esc_attr( self::t( 'Boxing Canada apps', 'Applications de Boxe Canada' ) ) . '"><b>' . esc_html( self::t( 'BOXING CANADA', 'BOXE CANADA' ) ) . '</b>';
		foreach ( $list as $k => $a ) {
			$out .= '<a href="' . esc_url( $a['url'] ) . '"' . ( $k === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $a['label'] ) . '</a>';
		}
		return $out . '</nav>';
	}

	/**
	 * The app header: top bar, "Committees" and the main tabs.
	 *
	 * @param array $tabs Each: array( label, url, current ).
	 */
	public static function header( $tabs = array() ) {
		$home = self::home();
		$logo = function_exists( 'bct_logo' ) ? '' : '<img src="' . esc_url( FV_URL . 'assets/boxing-canada-logo.png' ) . '" alt="" width="29" height="32">'; // the website's own header shows the logo
		$name = esc_html( self::t( 'Committees', 'Comités' ) );
		$out  = '<div class="fv-wide fv-bcu-head">' . self::appbar() . '<div class="bcu-head"><div class="bcu-head-in">';
		$out .= $home ? '<a class="bcu-app" href="' . esc_url( $home ) . '">' . $logo . $name . '</a>' : '<span class="bcu-app">' . $logo . $name . '</span>';
		$out .= '</div>';
		if ( $tabs ) {
			$out .= '<nav class="bcu-tabs" aria-label="' . esc_attr( self::t( 'Committees', 'Comités' ) ) . '">';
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
				'calendar'    => __( 'Events Calendar', 'formal-voting' ),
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
		$trail[] = array( self::t( 'Committees', 'Comités' ), $site );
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
			$trail[] = array( $m->title, FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) );
		}
		if ( $b && ! empty( $b->parent_id ) ) {
			$p = FV_DB::ballot( $b->parent_id );
			if ( $p ) {
				$trail[] = array( $p->title, FV_Admin::url( array( 'view' => 'item', 'id' => $p->id ) ) );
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
			$trail[] = array( $b->title, FV_Admin::url( array( 'view' => 'item', 'id' => $b->id ) ) );
			$here['results'] = __( 'Results', 'formal-voting' );
		}
		if ( ! empty( $here[ $view ] ) ) {
			$trail[] = array( $here[ $view ], '' );
		}
		return $trail;
	}
}
