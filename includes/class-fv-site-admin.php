<?php
/**
 * Committee administration on the website: everything the WordPress dashboard screens do, without the backend.
 *
 * A page holding [fv_admin] (created automatically: /committee-administration/) shows the site-wide screens — the
 * committee list and "Add committee", the Committees dashboard / comparison / recent work, Events Calendar,
 * Membership cards and Translation settings, Provincial administrators — and any committee screen for a committee that has no page of its own.
 * Each committee's own screens stay on its page's "Manage" tab. Same permissions as the dashboard: site
 * administrators see everything; chairs and secretaries see their committees.
 */
defined( 'ABSPATH' ) || exit;

class FV_Site_Admin {

	const OPTION = 'fv_admin_page_id';

	public static function init() {
		add_shortcode( 'fv_admin', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'prepare' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_page' ) );
		add_filter( 'get_pages', array( __CLASS__, 'hide_from_menus' ) );
		add_filter( 'wp_list_pages_excludes', array( __CLASS__, 'exclude_ids' ) );
	}

	/** Keep the page out of automatic page menus for visitors who can't use it. */
	public static function hide_from_menus( $pages ) {
		if ( is_admin() || self::allowed() || ! self::page_id() ) {
			return $pages;
		}
		return array_values( array_filter( (array) $pages, function ( $p ) {
			return (int) $p->ID !== self::page_id();
		} ) );
	}

	public static function exclude_ids( $ids ) {
		if ( ! self::allowed() && self::page_id() ) {
			$ids[] = self::page_id();
		}
		return $ids;
	}

	/** The page's id, if it exists and is published. */
	public static function page_id() {
		$id = (int) get_option( self::OPTION );
		return $id && 'publish' === get_post_status( $id ) ? $id : 0;
	}

	/** Address of the Committee administration page ('' if there is none). */
	public static function url( $args = array() ) {
		$id = self::page_id();
		return $id ? add_query_arg( $args, get_permalink( $id ) ) : '';
	}

	/** Create the page once (and again if it was deleted). Only site administrators trigger this. */
	public static function ensure_page() {
		if ( self::page_id() || ! current_user_can( 'manage_options' ) || wp_doing_ajax() ) {
			return;
		}
		$found = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => '[fv_admin]', 'numberposts' => 1, 'fields' => 'ids' ) );
		$id    = $found ? (int) $found[0] : (int) wp_insert_post( array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'post_title'     => 'Committee administration',
			'post_name'      => 'committee-administration',
			'post_content'   => '<!-- wp:shortcode -->[fv_admin]<!-- /wp:shortcode -->',
			'comment_status' => 'closed',
		) );
		if ( $id ) {
			update_option( self::OPTION, $id, false );
		}
	}

	public static function is_page() {
		return self::page_id() && is_page( self::page_id() );
	}

	/** Styles/scripts of the management screens, and no caching, on this page. */
	public static function prepare() {
		if ( ! self::is_page() ) {
			return;
		}
		nocache_headers();
		add_action( 'wp_enqueue_scripts', function () {
			wp_enqueue_style( 'fv-front', FV_URL . 'assets/front.css', array(), FV_VERSION );
		} );
		if ( is_user_logged_in() ) {
			add_action( 'wp_enqueue_scripts', array( 'FV_Committee_Page', 'manage_assets' ) );
		}
		add_action( 'wp_head', function () {
			echo '<meta name="robots" content="noindex,nofollow">' . "\n";
		} );
	}

	/** Can the signed-in user use this page? Site administrators, and chairs/secretaries of a committee. */
	public static function allowed() {
		return is_user_logged_in() && ( FV_Perm::is_admin() || FV_Perm::is_prov_admin() || FV_Perm::editable_committees() );
	}

	public static function shortcode() {
		if ( is_admin() || wp_is_json_request() ) {
			return '';
		}
		$base = get_permalink();
		ob_start();
		echo '<div class="fv fv-site-admin">';
		if ( ! is_user_logged_in() ) {
			echo '<h2>' . esc_html__( 'Committee administration', 'formal-voting' ) . '</h2><p>' . esc_html__( 'Sign in to manage committees, meetings, agendas and votes.', 'formal-voting' ) . '</p>';
			wp_login_form( array( 'redirect' => $base, 'label_username' => __( 'Email address', 'formal-voting' ), 'label_log_in' => __( 'Sign in', 'formal-voting' ) ) );
			echo '<p><a href="' . esc_url( wp_lostpassword_url( $base ) ) . '">' . esc_html__( 'Forgot your password?', 'formal-voting' ) . '</a></p></div>';
			return ob_get_clean();
		}
		if ( ! self::allowed() ) {
			echo '<div class="fv-notice fv-error">' . esc_html__( 'Committee administration is for site administrators and committee chairs and secretaries.', 'formal-voting' ) . '</div></div>';
			return ob_get_clean();
		}
		$view = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'list'; // phpcs:ignore
		if ( ! FV_Perm::is_admin() && in_array( $view, FV_Admin::SITE_VIEWS, true ) && 'list' !== $view && ! ( 'overview' === $view && FV_Perm::is_prov_admin() ) ) {
			$view = 'list'; // Settings and the all-committees dashboard are for site administrators.
			$_GET['view'] = 'list';
		}
		$tabs = array();
		if ( FV_Perm::is_admin() ) {
			$tabs = array(
				'list'        => __( 'Committees', 'formal-voting' ),
				'overview'    => __( 'Dashboard', 'formal-voting' ),
				'provadmins'  => __( 'Provincial administrators', 'formal-voting' ),
				'calendar'    => __( 'Events Calendar', 'formal-voting' ),
				'cards'       => __( 'Membership cards', 'formal-voting' ),
				'translation' => __( 'Translation', 'formal-voting' ),
			);
		} elseif ( FV_Perm::is_prov_admin() ) {
			$tabs = array(
				'list'     => __( 'Committees', 'formal-voting' ),
				'overview' => __( 'Dashboard', 'formal-voting' ),
			);
		}
		if ( $tabs ) {
			echo '<nav class="fv-tabs fv-site-tabs" aria-label="' . esc_attr__( 'Committee administration', 'formal-voting' ) . '">';
			foreach ( $tabs as $k => $label ) {
				$on = $k === $view || ( 'list' === $k && ! in_array( $view, array_keys( $tabs ), true ) );
				echo '<a href="' . esc_url( add_query_arg( 'view', $k, $base ) ) . '"' . ( $on ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
			}
			echo '</nav>';
		}
		echo '</div>'; // The screens use the full width, like a committee's Manage tab.
		ob_start();
		FV_Admin::render_site( $base );
		$screen = ob_get_clean();
		echo '<div class="fv-manage">' . $screen . '</div>'; // phpcs:ignore -- escaped by the screens.
		return ob_get_clean();
	}
}
