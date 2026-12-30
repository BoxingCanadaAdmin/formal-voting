<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FV_Admin {

	const CAP = 'fv_manage';

	/** True while the management screens are shown on the website (committee page "Manage" tab). */
	public static $front = false;
	/** The committee page the website screens live on, and its committee. */
	public static $front_base = '';
	public static $front_committee = 0;

	/** Website views: everything a chair or secretary does (site-wide settings stay in the backend). */
	const FRONT_VIEWS = array( 'committee', 'meeting', 'ballot', 'item', 'results', 'voter', 'turnout' );
	/** Screens not tied to one committee: shown on the website's Committee administration page. */
	const SITE_VIEWS  = array( 'list', 'overview', 'calendar', 'cards', 'translation', 'provadmins' );

	/** A request (form post, download) that came from the website screens returns to the website. */
	public static function detect_front() {
		$base = isset( $_REQUEST['fv_front_base'] ) ? esc_url_raw( wp_unslash( $_REQUEST['fv_front_base'] ) ) : '';
		if ( ! $base ) {
			return;
		}
		$ok = wp_validate_redirect( $base, '' );
		if ( ! $ok || wp_parse_url( $base, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) || false !== strpos( $base, '/wp-admin' ) ) {
			return;
		}
		self::$front      = true;
		self::$front_base = remove_query_arg( array( 'fv_manage', 'view', 'id', 'meeting', 'parent', 'fv_notice', 'fv_type', 'fv_restore', 'kind' ), $base );
		$pid              = url_to_postid( self::$front_base );
		$c                = $pid ? FV_Committees::by_page( $pid ) : null;
		self::$front_committee = $c ? (int) $c->id : 0;
	}

	/** Show the management screens inside the committee page (shortcode "Manage" tab). */
	public static function render_front( $c, $base ) {
		require_once ABSPATH . 'wp-admin/includes/template.php'; // submit_button() and friends.
		self::$front           = true;
		self::$front_base      = $base;
		self::$front_committee = (int) $c->id;
		$view = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'committee';
		if ( ! in_array( $view, self::FRONT_VIEWS, true ) ) {
			$view = 'committee';
		}
		if ( 'committee' === $view ) {
			$_GET['id'] = (int) $c->id;
		}
		$_GET['view'] = $view;
		$cid = self::committee_of_view( $view );
		if ( $cid && (int) $cid !== (int) $c->id ) {
			$other = FV_Committees::get( $cid );
			$link  = $other && $other->page_id ? add_query_arg( array_merge( array( 'fv_manage' => 1 ), array_map( 'sanitize_text_field', wp_unslash( $_GET ) ) ), get_permalink( $other->page_id ) ) : '';
			echo '<p>' . esc_html__( 'This belongs to another committee.', 'formal-voting' ) . ( $link ? ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Open it on that committee\'s page', 'formal-voting' ) . '</a>' : '' ) . '</p>';
			return;
		}
		self::router();
	}

	/** The site-wide screens on the website's Committee administration page ([fv_admin]). */
	public static function render_site( $base ) {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		self::$front           = true;
		self::$front_base      = $base;
		self::$front_committee = 0;
		$view = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'list';
		if ( ! in_array( $view, array_merge( self::SITE_VIEWS, self::FRONT_VIEWS ), true ) ) {
			$view = 'list';
		}
		$_GET['view'] = $view;
		self::router();
	}

	/** Committee an admin URL's arguments point at (like committee_of_view(), but for a link being built). */
	private static function committee_of_args( $args ) {
		$saved = $_GET;
		$_GET  = $args;
		$cid   = self::committee_of_view( $args['view'] ?? '' );
		$_GET  = $saved;
		return $cid;
	}

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'detect_front' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		$actions = array( 'save_provinces', 'save_voter', 'resend_link', 'delete_voter', 'send_invites', 'ballot_action', 'download_record', 'export_turnout', 'export_voters', 'move_ballot' );
		foreach ( $actions as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
		add_action( 'wp_ajax_fv_reorder', array( __CLASS__, 'ajax_reorder' ) );
		FV_Admin_Agenda::init();
		FV_Admin_Committees::init();
		add_action( 'load-toplevel_page_fv', array( __CLASS__, 'early_check' ) );
	}

	/** Refuse access before the admin page starts rendering (proper 403 response). */
	public static function early_check() {
		$view = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'list';
		$site = in_array( $view, self::SITE_VIEWS, true );
		$ok   = 'list' === $view || ( 'overview' === $view && ( FV_Perm::is_admin() || FV_Perm::is_prov_admin() ) ) || ( $site ? FV_Perm::is_admin() : FV_Perm::can_edit( self::committee_of_view( $view ) ) );
		if ( ! $ok ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'formal-voting' ), esc_html__( 'Not allowed', 'formal-voting' ), array( 'response' => 403, 'back_link' => true ) );
		}
	}

	/** Chairs and secretaries who are not site administrators land on their committees after signing in. */
	public static function login_redirect( $to, $requested, $user ) {
		if ( $user instanceof WP_User && ! user_can( $user, 'edit_posts' ) && ( ! $requested || false !== strpos( $requested, '/wp-admin' ) ) ) {
			wp_set_current_user( $user->ID );
			$front = self::front_home();
			if ( $front ) {
				return $front;
			}
			if ( FV_Perm::editable_committees() || FV_Perm::is_prov_admin() ) {
				return self::url();
			}
		}
		return $to;
	}

	/** Website "Manage" page of the first committee the current user manages that has a page, or ''. */
	public static function front_home() {
		if ( FV_Perm::is_prov_admin() && ! FV_Perm::is_admin() && FV_Site_Admin::url() ) {
			return FV_Site_Admin::url();
		}
		foreach ( (array) FV_Perm::editable_committees() as $cid ) {
			$c = FV_Committees::get( is_object( $cid ) ? $cid->id : $cid );
			if ( $c && $c->page_id && get_post_status( $c->page_id ) ) {
				return add_query_arg( array( 'fv_manage' => 1, 'view' => 'committee', 'id' => (int) $c->id ), get_permalink( $c->page_id ) );
			}
		}
		// Provincial administrators (or anyone managing several committees) start on Committee administration.
		return FV_Site_Admin::allowed() ? FV_Site_Admin::url() : '';
	}

	/** Chairs and secretaries (who are not site editors) work on the website, not in the backend. */
	public static function website_only_user() {
		return is_user_logged_in() && ! current_user_can( 'edit_posts' ) && ( FV_Perm::editable_committees() || FV_Perm::is_prov_admin() ) && self::front_home();
	}

	public static function keep_out_of_backend() {
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		$script = basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) );
		if ( in_array( $script, array( 'admin-post.php', 'admin-ajax.php' ), true ) ) {
			return;
		}
		if ( self::website_only_user() ) {
			wp_safe_redirect( self::front_home() );
			exit;
		}
	}

	private static function cap() {
		return current_user_can( self::CAP ) ? self::CAP : 'manage_options';
	}

	public static function menu() {
		// Site administrators, and chairs/secretaries of at least one committee.
		if ( FV_Perm::is_admin() || FV_Perm::editable_committees() || FV_Perm::is_prov_admin() ) {
			add_menu_page( __( 'Boxing Canada Committees', 'formal-voting' ), __( 'Boxing Canada Committees', 'formal-voting' ), 'read', 'fv', array( __CLASS__, 'router' ), 'dashicons-groups', '1.03' ); // Top of the admin menu, after Portal (1.01) and Tournaments (1.02).
		}
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_fv' === $hook ) {
			wp_enqueue_style( 'fv-admin', FV_URL . 'assets/admin.css', array(), FV_VERSION );
			wp_enqueue_style( 'fv-results', FV_URL . 'assets/results.css', array(), FV_VERSION );
			wp_enqueue_script( 'fv-format', FV_URL . 'assets/format.js', array(), FV_VERSION, true );
		wp_enqueue_script( 'fv-keep-scroll', FV_URL . 'assets/keep-scroll.js', array(), FV_VERSION, true );
			if ( isset( $_GET['view'] ) && 'meeting' === $_GET['view'] ) {
				wp_enqueue_script( 'jquery-ui-sortable' );
			}
			if ( isset( $_GET['view'] ) && in_array( $_GET['view'], array( 'meeting', 'committee' ), true ) ) {
				FV_Cards::enqueue();
			}
		}
	}

	/* ================================================================== */
	/* Helpers                                                             */
	/* ================================================================== */

	public static function url( $args = array() ) {
		if ( self::$front && self::$front_base ) {
			$view = empty( $args['view'] ) ? 'list' : $args['view'];
			$site = FV_Site_Admin::url();
			// Site-wide screens live on the Committee administration page.
			if ( in_array( $view, self::SITE_VIEWS, true ) && $site ) {
				return add_query_arg( array_merge( $args, array( 'view' => $view ) ), $site );
			}
			// A committee's screens live on that committee's page (its Manage tab), when it has one.
			if ( in_array( $view, self::FRONT_VIEWS, true ) ) {
				$cid = 'committee' === $view ? absint( $args['id'] ?? 0 ) : self::committee_of_args( $args );
				$c   = $cid && $cid !== self::$front_committee ? FV_Committees::get( $cid ) : null;
				if ( $c && $c->page_id && get_post_status( $c->page_id ) ) {
					return add_query_arg( array_merge( array( 'fv_manage' => 1 ), $args ), get_permalink( $c->page_id ) );
				}
				if ( $cid || self::$front_committee ) {
					return add_query_arg( array_merge( array( 'fv_manage' => 1 ), $args ), self::$front_committee || ! $site ? self::$front_base : $site );
				}
			}
			if ( self::$front_committee ) {
				$args = array_merge( $args, array( 'view' => 'committee', 'id' => self::$front_committee ) );
			}
			return add_query_arg( array_merge( array( 'fv_manage' => 1 ), $args ), self::$front_base );
		}
		return add_query_arg( array_merge( array( 'page' => 'fv' ), $args ), admin_url( 'admin.php' ) );
	}

	private static function post_url( $action ) {
		return admin_url( 'admin-post.php' );
	}

	/** Nonce check plus: the user must be able to manage the committee this request acts on. */
	public static function guard( $action ) {
		check_admin_referer( 'fv_' . $action );
		if ( ! FV_Perm::can_edit( FV_Perm::committee_from_request( $action ) ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'formal-voting' ), esc_html__( 'Not allowed', 'formal-voting' ), array( 'response' => 403 ) );
		}
	}

	/** Same check for screens and downloads (no nonce). */
	public static function require_edit( $cid ) {
		if ( ! FV_Perm::can_edit( $cid ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'formal-voting' ), esc_html__( 'Not allowed', 'formal-voting' ), array( 'response' => 403 ) );
		}
	}

	/** "← Back" link above a screen in the WordPress backend. On the website the "You are here" line does this job. Arguments come escaped. */
	public static function back_link( $url, $label ) {
		if ( ! self::$front ) {
			printf( '<p class="fv-noprint"><a href="%s">&larr; %s</a></p>', $url, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	public static function back( $args, $notice, $type = 'success' ) {
		$args['fv_notice'] = rawurlencode( $notice );
		$args['fv_type']   = $type;
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/** Opening tag of a GET form (filters) that stays on the current screen, in the dashboard or on the website. */
	public static function get_form_open( $args, $attrs = '' ) {
		$url   = self::url( $args );
		$parts = wp_parse_url( $url );
		$q     = array();
		parse_str( $parts['query'] ?? '', $q );
		$base  = strtok( $url, '?' );
		echo '<form method="get" action="' . esc_url( $base ) . '" ' . $attrs . '>'; // phpcs:ignore
		foreach ( $q as $k => $v ) {
			if ( is_scalar( $v ) ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
		}
	}

	public static function form_open( $action, $extra = array(), $attrs = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $attrs . '>'; // phpcs:ignore
		echo '<input type="hidden" name="action" value="fv_' . esc_attr( $action ) . '">';
		foreach ( $extra as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		wp_nonce_field( 'fv_' . $action );
		if ( self::$front && self::$front_base ) {
			echo '<input type="hidden" name="fv_front_base" value="' . esc_attr( self::$front_base ) . '">';
		}
	}

	public static function status_badge( $status ) {
		$labels = array(
			'draft'     => __( 'Draft', 'formal-voting' ),
			'open'      => __( 'Open', 'formal-voting' ),
			'closed'    => __( 'Closed', 'formal-voting' ),
			'finalized' => __( 'Finalized', 'formal-voting' ),
		);
		return '<span class="fv-badge fv-badge-' . esc_attr( $status ) . '">' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</span>';
	}

	public static function in_local( $utc ) {
		return $utc ? get_date_from_gmt( $utc, 'Y-m-d\TH:i' ) : '';
	}

	public static function to_utc( $local ) {
		$local = trim( (string) $local );
		if ( '' === $local ) {
			return null;
		}
		return get_gmt_from_date( str_replace( 'T', ' ', $local ) . ( 16 === strlen( $local ) ? ':00' : '' ), 'Y-m-d H:i:s' );
	}

	public static function class_rule_text() {
		$parts = array();
		$rows  = FV_Weights::classes();
		usort( $rows, function ( $a, $b ) { return $b['min'] - $a['min']; } );
		$prev = null;
		foreach ( $rows as $r ) {
			if ( null === $prev ) {
				$range = sprintf( __( '%s+ Registrants', 'formal-voting' ), FV_I18n::num( $r['min'], FV_I18n::screen_lang() ) );
			} elseif ( 0 === (int) $r['min'] ) {
				$range = sprintf( __( 'under %s', 'formal-voting' ), FV_I18n::num( $prev, FV_I18n::screen_lang() ) );
			} else {
				$range = sprintf( __( '%1$s–%2$s', 'formal-voting' ), FV_I18n::num( $r['min'], FV_I18n::screen_lang() ), FV_I18n::num( $prev - 1, FV_I18n::screen_lang() ) );
			}
			/* translators: 1: class 2: range 3: votes */
			$parts[] = sprintf( _n( 'Class %1$s (%2$s) = %3$d vote', 'Class %1$s (%2$s) = %3$d votes', $r['votes'], 'formal-voting' ), $r['class'], $range, $r['votes'] );
			$prev    = (int) $r['min'];
		}
		return implode( '; ', $parts ) . '.';
	}

	public static function roll_locked( $meeting_id ) {
		return FV_Voting::meeting_has_open_ballot( $meeting_id );
	}

	/* ================================================================== */
	/* Router                                                              */
	/* ================================================================== */

	/** Committee of the object a screen shows. */
	public static function committee_of_view( $view ) {
		$id = absint( $_GET['id'] ?? 0 );
		switch ( $view ) {
			case 'committee':
				return $id;
			case 'meeting':
			case 'turnout':
				$m = FV_DB::meeting( $id );
				return $m ? (int) $m->committee_id : 0;
			case 'ballot':
				$m = FV_DB::meeting( absint( $_GET['meeting'] ?? 0 ) );
				return $m ? (int) $m->committee_id : 0;
			case 'item':
			case 'results':
				$b = FV_DB::ballot( $id );
				$m = $b ? FV_DB::meeting( $b->meeting_id ) : null;
				return $m ? (int) $m->committee_id : 0;
			case 'voter':
				$v = FV_DB::voter( $id );
				$m = $v ? FV_DB::meeting( $v->meeting_id ) : null;
				return $m ? (int) $m->committee_id : 0;
		}
		return 0;
	}

	public static function router() {
		$view = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'list';
		if ( 'overview' === $view ) {
			if ( ! FV_Perm::is_admin() && ! FV_Perm::is_prov_admin() ) {
				self::require_edit( 0 );
			}
		} elseif ( in_array( $view, self::SITE_VIEWS, true ) ) {
			if ( 'list' !== $view && ! FV_Perm::is_admin() ) {
				self::require_edit( 0 ); // Site-wide settings: site administrators only.
			}
		} else {
			self::require_edit( self::committee_of_view( $view ) );
		}
		echo '<div class="wrap fv-admin' . ( self::$front ? ' fv-front-admin' : '' ) . '">';
		if ( self::$front ) {
			echo FV_UI::crumbs( FV_UI::trail( $view ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by FV_UI.
		}
		if ( ! empty( $_GET['fv_notice'] ) ) {
			$type = isset( $_GET['fv_type'] ) && 'error' === $_GET['fv_type'] ? 'error' : 'success';
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( rawurldecode( $_GET['fv_notice'] ) ) ) ) );
		}
		switch ( $view ) {
			case 'committee':
				FV_Admin_Committees::view_committee( absint( $_GET['id'] ?? 0 ) );
				break;
			case 'meeting':
				FV_Admin_Committees::view_meeting( absint( $_GET['id'] ?? 0 ) );
				break;
			case 'ballot':
				if ( absint( $_GET['id'] ?? 0 ) ) {
					// Editing an existing item happens on its page (the form opens in place).
					FV_Admin_Agenda::view_item( absint( $_GET['id'] ), true );
				} else {
					FV_Admin_Agenda::view_editor( absint( $_GET['meeting'] ?? 0 ), 0, absint( $_GET['parent'] ?? 0 ) );
				}
				break;
			case 'item':
				FV_Admin_Agenda::view_item( absint( $_GET['id'] ?? 0 ) );
				break;
			case 'results':
				self::view_results( absint( $_GET['id'] ?? 0 ) );
				break;
			case 'voter':
				self::view_voter_edit( absint( $_GET['id'] ?? 0 ) );
				break;
			case 'turnout':
				self::view_turnout( absint( $_GET['id'] ?? 0 ) );
				break;
			case 'translation':
				FV_Translate::view_settings();
				break;
			case 'calendar':
				FV_Calendar::view_settings();
				break;
			case 'cards':
				FV_Cards::view_settings();
				break;
			case 'overview':
				FV_Overview::view();
				break;
			case 'provadmins':
				FV_Provinces::view();
				break;
			default:
				FV_Admin_Committees::view_list();
		}
		echo '</div>';
	}

	/* ================================================================== */
	/* Views                                                               */
	/* ================================================================== */

	private static function view_voter_edit( $id ) {
		global $wpdb;
		$v = FV_DB::voter( $id );
		if ( ! $v ) {
			echo '<p>' . esc_html__( 'Voter not found.', 'formal-voting' ) . '</p>';
			return;
		}
		$m         = FV_DB::meeting( $v->meeting_id );
		$provinces = FV_DB::provinces( $m->id );
		$locked    = self::roll_locked( $m->id );
		$has_voted = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . FV_DB::t( 'participation' ) . ' WHERE voter_id = %d LIMIT 1', $v->id ) );
		$branch_ro = $locked || $has_voted;

		FV_Admin::back_link( esc_url( self::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ), esc_html( FV_DB::title( $m ) ) );
		echo '<h1>' . esc_html__( 'Edit voter', 'formal-voting' ) . '</h1>';
		self::form_open( 'save_voter', array( 'voter_id' => $v->id ) );
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th><label for="fv_ve">%s</label></th><td><input type="email" required class="regular-text" id="fv_ve" name="email" value="%s"><p class="description">%s</p></td></tr>', esc_html__( 'Email', 'formal-voting' ), esc_attr( $v->email ), esc_html__( 'Changing the email cancels any voting links already sent to the old address.', 'formal-voting' ) );
		printf( '<tr><th><label for="fv_vn">%s</label></th><td><input class="regular-text" id="fv_vn" name="name" value="%s"></td></tr>', esc_html__( 'Name', 'formal-voting' ), esc_attr( $v->name ) );
		echo '<tr><th><label for="fv_vp">' . esc_html__( 'Branch', 'formal-voting' ) . '</label></th><td>';
		echo '<select id="fv_vp" name="province" ' . ( $branch_ro ? 'disabled' : '' ) . '><option value="">' . esc_html__( '— None (equal ballots only) —', 'formal-voting' ) . '</option>';
		foreach ( $provinces as $code => $p ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $code ), selected( $v->province, $code, false ), esc_html( $code . ' — ' . FV_I18n::branch_name( $p, FV_I18n::screen_lang() ) ) );
		}
		echo '</select>';
		if ( $has_voted ) {
			echo '<p class="description">' . esc_html__( 'This voter has already voted, so their Branch cannot be changed.', 'formal-voting' ) . '</p>';
		} elseif ( $locked ) {
			echo '<p class="description">' . esc_html__( 'The Branch cannot be changed while a ballot is open.', 'formal-voting' ) . '</p>';
		}
		echo '</td></tr>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="send_link" value="1" %s> %s</label></td></tr>', esc_html__( 'Voting link', 'formal-voting' ), disabled( false, true, false ), esc_html__( 'Email a new voting link after saving', 'formal-voting' ) );
		echo '</tbody></table>';
		submit_button( __( 'Save voter', 'formal-voting' ) );
		echo '</form>';
	}

	/** "Cancel vote" — back to before the vote; discards the votes received so far. */
	private static function revert_button( $b, $act ) {
		$n = FV_Voting::participation_count( $b->id );
		$act(
			'revert',
			__( 'Cancel vote (back to before voting)', 'formal-voting' ),
			'button fv-btn-revert',
			sprintf(
				/* translators: %d number of votes */
				_n( 'Cancel this vote and return the item to how it was before voting opened? The %d vote received so far will be permanently discarded. You can then edit the item and open the vote again.', 'Cancel this vote and return the item to how it was before voting opened? All %d votes received so far will be permanently discarded. You can then edit the item and open the vote again.', $n, 'formal-voting' ),
				$n
			)
		);
	}

	public static function ballot_buttons( $b, $back = '' ) {
		$act = function ( $do, $label, $class = 'button', $confirm = '', $disabled = '' ) use ( $b, $back ) {
			self::form_open( 'ballot_action', array( 'ballot_id' => $b->id, 'do' => $do, 'back' => $back ), 'class="fv-inline"' . ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\');"' : '' ) );
			echo '<button class="' . esc_attr( $class ) . '"' . ( $disabled ? ' disabled title="' . esc_attr( $disabled ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form> ';
		};
		if ( ! FV_Items::is_votable( $b ) ) {
			return;
		}
		switch ( $b->status ) {
			case 'draft':
				$can = FV_Items::can_open( $b );
				$act( 'open', __( 'Open vote', 'formal-voting' ), 'button button-primary', __( 'Open the vote now? The item can no longer be edited.', 'formal-voting' ), is_wp_error( $can ) ? $can->get_error_message() : '' );
				break;
			case 'open':
				printf( '<a class="button" href="%s">%s</a> ', esc_url( self::url( array( 'view' => 'turnout', 'id' => $b->meeting_id ) ) ), esc_html__( 'Turnout', 'formal-voting' ) );
				if ( 'item' !== $back ) {
					printf( '<a class="button" href="%s">%s</a> ', esc_url( self::url( array( 'view' => 'results', 'id' => $b->id ) ) ), esc_html__( 'Results', 'formal-voting' ) );
				}
				$act( 'close', __( 'Close voting', 'formal-voting' ), 'button button-primary', __( 'Close the vote? No further votes will be accepted.', 'formal-voting' ) );
				self::revert_button( $b, $act );
				break;
			case 'closed':
				if ( 'item' !== $back ) {
					printf( '<a class="button" href="%s">%s</a> ', esc_url( self::url( array( 'view' => 'results', 'id' => $b->id ) ) ), esc_html__( 'Results', 'formal-voting' ) );
				}
				$act( 'open', __( 'Reopen', 'formal-voting' ), 'button', __( 'Reopen voting?', 'formal-voting' ) );
				$act(
					'finalize',
					__( 'Finalize and declare', 'formal-voting' ),
					'button button-primary',
					'secret' === $b->secrecy
						? __( 'Finalize this SECRET ballot? The result will be declared and frozen, a PDF record created, and every individual ballot PERMANENTLY DESTROYED. This cannot be undone.', 'formal-voting' )
						: __( 'Finalize? The result will be declared and frozen and the PDF record created. This cannot be undone.', 'formal-voting' )
				);
				self::revert_button( $b, $act );
				break;
			case 'finalized':
				if ( 'item' !== $back ) {
					printf( '<a class="button" href="%s">%s</a> ', esc_url( self::url( array( 'view' => 'results', 'id' => $b->id ) ) ), esc_html__( 'Results', 'formal-voting' ) );
				}
				if ( $b->record_file ) {
					printf( '<a class="button button-primary" href="%s">%s</a>', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_download_record&ballot_id=' . $b->id ), 'fv_download_record' ) ), esc_html__( 'PDF record', 'formal-voting' ) );
				}
				break;
		}
	}

	private static function view_results( $id ) {
		$b = FV_DB::ballot( $id );
		if ( ! $b ) {
			echo '<p>' . esc_html__( 'Not found.', 'formal-voting' ) . '</p>';
			return;
		}
		$m = FV_DB::meeting( $b->meeting_id );
		FV_Voting::apply_schedule( $m->id );
		$b = FV_DB::ballot( $id );
		FV_Admin::back_link( esc_url( self::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ), esc_html( FV_DB::title( $m ) ) );
		echo '<h1>' . esc_html( FV_DB::title( $b ) ) . ' ' . self::status_badge( $b->status ) . '</h1>'; // phpcs:ignore
		if ( $b->title_fr ) {
			echo '<p class="description" lang="fr">' . esc_html( $b->title_fr ) . '</p>';
		}

		if ( ! FV_Results::available( $b, $m ) ) {
			$n = FV_Voting::participation_count( $b->id );
			echo '<div class="fv-res fv-res-neutral"><p>' . esc_html__( 'Results appear here — and on every voter\'s screen — as soon as all eligible votes have been received or voting is closed. Until then nobody, administrators included, can see a running count.', 'formal-voting' ) . '</p>';
			/* translators: 1: received 2: eligible */
			echo '<p><strong>' . esc_html( sprintf( __( '%1$d of %2$d received.', 'formal-voting' ), $n, FV_Weights::eligible_units( $b, $m ) ) ) . '</strong> ' . esc_html__( 'This page updates automatically.', 'formal-voting' ) . '</p></div>';
			echo '<p>';
			self::ballot_buttons( $b );
			echo '</p>';
			echo FV_Frontend::poll_script( $m->id, FV_Results::signature( $m, null, true ), true ); // phpcs:ignore
			return;
		}

		echo '<div class="fv-admin-results">' . FV_Results::render( $b, $m, array( 'en', 'fr' ) ) . '</div>'; // phpcs:ignore -- escaped in render().
		$r = FV_Voting::tally( $b );

		if ( 'finalized' === $b->status ) {
			if ( isset( $r['integrity_ok'] ) ) {
				echo '<p>' . ( $r['integrity_ok'] ? '&#9989; ' : '&#9888;&#65039; ' ) . esc_html( sprintf( __( 'Integrity check: %1$d ballots vs %2$d participation records.', 'formal-voting' ), $r['ballots'], $r['participation'] ) ) . '</p>';
			}
			if ( 'secret' === $b->secrecy ) {
				echo '<p>' . esc_html( sprintf( __( 'Individual ballots destroyed: %1$d on %2$s.', 'formal-voting' ), $r['destroyed'] ?? 0, FV_DB::local( $r['destroyed_at'] ?? $b->finalized_at ) ) ) . '</p>';
			}
			if ( $b->record_file ) {
				printf( '<p><a class="button button-primary" href="%s">%s</a> <span class="description">SHA-256: <code>%s</code></span></p>', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_download_record&ballot_id=' . $b->id ), 'fv_download_record' ) ), esc_html__( 'Download PDF record', 'formal-voting' ), esc_html( $b->record_hash ) );
			}
		} else {
			echo '<p class="description">' . esc_html__( 'These results become final when the ballot is finalized.', 'formal-voting' ) . '</p>';
			echo '<p>';
			self::ballot_buttons( $b );
			echo '</p>';
			echo FV_Frontend::poll_script( $m->id, FV_Results::signature( $m, null, true ), true ); // phpcs:ignore
		}
	}

	private static function view_turnout( $meeting_id ) {
		global $wpdb;
		$m = FV_DB::meeting( $meeting_id );
		if ( ! $m ) {
			echo '<p>' . esc_html__( 'Not found.', 'formal-voting' ) . '</p>';
			return;
		}
		FV_Voting::apply_schedule( $m->id );
		$ballots = array_values( array_filter( FV_DB::ballots( $m->id ), function ( $b ) { return 'draft' !== $b->status; } ) );
		$voters  = FV_DB::voters( $m->id );

		$part   = array(); // [ballot][voter_id] => row
		$blocks = array(); // [ballot][block_key] => row
		if ( $ballots ) {
			$ids  = implode( ',', array_map( 'intval', wp_list_pluck( $ballots, 'id' ) ) );
			$rows = $wpdb->get_results( 'SELECT ballot_id, voter_id, block_key, weight, voted_at FROM ' . FV_DB::t( 'participation' ) . " WHERE ballot_id IN ($ids)" ); // phpcs:ignore -- ints only.
			foreach ( $rows as $r ) {
				$part[ $r->ballot_id ][ $r->voter_id ]    = $r;
				$blocks[ $r->ballot_id ][ $r->block_key ] = $r;
			}
		}
		$branches = FV_Weights::voting_branches( $m->id );
		$by_id    = array();
		foreach ( $voters as $v ) {
			$by_id[ $v->id ] = $v;
		}

		FV_Admin::back_link( esc_url( self::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ), esc_html( FV_DB::title( $m ) ) );
		echo '<h1>' . esc_html__( 'Turnout', 'formal-voting' ) . '</h1>';
		echo '<p>' . esc_html__( 'Shows who has voted on each ballot — never how they voted.', 'formal-voting' ) . ' ';
		printf( '<a class="button" href="%s">%s</a></p>', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_export_turnout&meeting_id=' . $m->id ), 'fv_export_turnout' ) ), esc_html__( 'Export CSV', 'formal-voting' ) );
		echo FV_Frontend::poll_script( $m->id, FV_Results::signature( $m, null, true ), true ); // phpcs:ignore
		echo '<p class="description">' . esc_html( sprintf( __( 'Updates automatically as votes arrive. Last updated %s', 'formal-voting' ), FV_DB::local( FV_DB::now(), get_option( 'time_format' ) . ':s' ) ) ) . '</p>';

		if ( ! $ballots ) {
			echo '<p>' . esc_html__( 'No ballots have been opened yet.', 'formal-voting' ) . '</p>';
			return;
		}

		// Summary cards.
		echo '<div class="fv-summary">';
		foreach ( $ballots as $b ) {
			$is_block = FV_Weights::is_block( $b );
			$n        = isset( $part[ $b->id ] ) ? count( $part[ $b->id ] ) : 0;
			$units    = FV_Weights::eligible_units( $b, $m );
			$pct      = $units ? round( 100 * $n / $units ) : 0;
			echo '<div class="fv-sum-card"><div class="fv-sum-title">' . esc_html( FV_DB::title( $b ) ) . ' ' . self::status_badge( $b->status ) . '</div>'; // phpcs:ignore
			echo '<div class="fv-sum-num">' . (int) $n . ' <small>/ ' . (int) $units . ' ' . esc_html( $is_block ? __( 'Branches', 'formal-voting' ) : __( 'voters', 'formal-voting' ) ) . '</small></div>';
			echo '<div class="fv-bar"><span style="width:' . (int) $pct . '%"></span></div>';
			$missing = array();
			if ( $is_block ) {
				$w = 0;
				foreach ( $part[ $b->id ] ?? array() as $p ) {
					$w += $p->weight;
				}
				/* translators: 1: cast 2: total */
				echo '<div class="description">' . esc_html( sprintf( __( 'Votes: %1$s of %2$s', 'formal-voting' ), FV_Weights::fmt( $w ), FV_Weights::fmt( FV_Weights::eligible_total( $b, $m ) ) ) ) . '</div>';
				foreach ( $branches as $code => $p ) {
					if ( ! isset( $blocks[ $b->id ][ 'P:' . $code ] ) ) {
						$missing[] = $code;
					}
				}
			} else {
				$missing = array_fill( 0, max( 0, FV_Weights::eligible_units( $b, $m ) - $n ), 1 );
			}
			if ( ! $missing ) {
				echo '<div class="description"><strong>' . esc_html__( 'All votes received', 'formal-voting' ) . '</strong></div>';
			} elseif ( $is_block ) {
				/* translators: %s: list of branch codes */
				echo '<div class="description">' . esc_html( sprintf( __( 'Waiting for: %s', 'formal-voting' ), implode( ', ', $missing ) ) ) . '</div>';
			} else {
				echo '<div class="description">' . esc_html( sprintf( _n( '%d outstanding', '%d outstanding', count( $missing ), 'formal-voting' ), count( $missing ) ) ) . '</div>';
			}
			if ( FV_Results::available( $b, $m ) ) {
				printf( '<p><a class="button button-primary" href="%s">%s</a></p>', esc_url( self::url( array( 'view' => 'results', 'id' => $b->id ) ) ), esc_html__( 'View results', 'formal-voting' ) );
			}
			echo '</div>';
		}
		echo '</div>';

		// Matrix.
		echo '<table class="widefat striped fv-matrix"><thead><tr><th>' . esc_html__( 'Voter', 'formal-voting' ) . '</th><th>' . esc_html__( 'Branch', 'formal-voting' ) . '</th>';
		foreach ( $ballots as $b ) {
			echo '<th>' . esc_html( FV_DB::title( $b ) ) . ( FV_Weights::is_block( $b ) ? '<br><span class="description">' . esc_html__( 'Branch block vote', 'formal-voting' ) . '</span>' : '' ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $voters as $v ) {
			echo '<tr><td>' . esc_html( $v->name ? $v->name : $v->email ) . ( $v->name ? '<br><span class="description">' . esc_html( $v->email ) . '</span>' : '' ) . '</td><td>' . esc_html( $v->province ? $v->province : '—' ) . '</td>';
			foreach ( $ballots as $b ) {
				$is_block = FV_Weights::is_block( $b );
				if ( isset( $part[ $b->id ][ $v->id ] ) ) {
					$r = $part[ $b->id ][ $v->id ];
					printf(
						'<td class="fv-yes" title="%s">&#10003;%s</td>',
						esc_attr( FV_DB::local( $r->voted_at ) ),
						$is_block ? ' <span class="description">' . esc_html( sprintf( _n( '%s vote', '%s votes', (int) $r->weight, 'formal-voting' ), FV_Weights::fmt( $r->weight ) ) ) . '</span>' : ''
					);
				} elseif ( $is_block && ( ! $v->province || ! isset( $branches[ $v->province ] ) ) ) {
					echo '<td class="fv-no">' . esc_html__( 'not a delegate', 'formal-voting' ) . '</td>';
				} elseif ( $is_block && isset( $blocks[ $b->id ][ 'P:' . $v->province ] ) ) {
					$caster = $by_id[ $blocks[ $b->id ][ 'P:' . $v->province ]->voter_id ] ?? null;
					/* translators: %s: delegate who cast the block */
					echo '<td class="fv-no">' . esc_html( sprintf( __( 'cast by %s', 'formal-voting' ), $caster ? ( $caster->name ? $caster->name : $caster->email ) : __( 'another delegate', 'formal-voting' ) ) ) . '</td>';
				} else {
					echo '<td class="fv-no">' . ( 'open' === $b->status ? esc_html__( 'waiting', 'formal-voting' ) : '—' ) . '</td>';
				}
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/* ================================================================== */
	/* Handlers                                                            */
	/* ================================================================== */

	public static function do_save_provinces() {
		global $wpdb;
		self::guard( 'save_provinces' );
		$mid = absint( $_POST['meeting_id'] ?? 0 );
		if ( self::roll_locked( $mid ) ) {
			self::back( array( 'view' => 'meeting', 'id' => $mid ), __( 'Locked while a ballot is open.', 'formal-voting' ), 'error' );
		}
		$rows = isset( $_POST['prov'] ) && is_array( $_POST['prov'] ) ? wp_unslash( $_POST['prov'] ) : array();
		foreach ( $rows as $r ) {
			$code = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $r['code'] ?? '' ) ) );
			$code = substr( $code, 0, 10 );
			$name = sanitize_text_field( $r['name'] ?? '' );
			$std  = FV_DB::default_provinces()[ $code ] ?? '';
			if ( '' !== $std && ( FV_I18n::province_fr()[ $code ] ?? '' ) === $name ) {
				$name = $std; // The French screen shows the standard names in French: keep the standard name.
			}
			if ( '' === $code ) {
				continue;
			}
			if ( '' === $name ) {
				$wpdb->delete( FV_DB::t( 'provinces' ), array( 'meeting_id' => $mid, 'code' => $code ) );
				continue;
			}
			$wpdb->replace( FV_DB::t( 'provinces' ), array( 'meeting_id' => $mid, 'code' => $code, 'name' => $name, 'members' => absint( $r['members'] ?? 0 ) ) );
		}
		FV_DB::audit( 'provinces_saved', '', $mid );
		self::back( array( 'view' => 'meeting', 'id' => $mid ), __( 'Registrant numbers saved.', 'formal-voting' ) );
	}

	public static function do_save_voter() {
		global $wpdb;
		self::guard( 'save_voter' );
		$v = FV_DB::voter( absint( $_POST['voter_id'] ?? 0 ) );
		if ( ! $v ) {
			self::back( array(), __( 'Voter not found.', 'formal-voting' ), 'error' );
		}
		$m    = FV_DB::meeting( $v->meeting_id );
		$edit = array( 'view' => 'voter', 'id' => $v->id );

		$email = strtolower( sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) );
		if ( ! is_email( $email ) ) {
			self::back( $edit, __( 'Please enter a valid email address.', 'formal-voting' ), 'error' );
		}
		$other = FV_DB::voter_by_email( $m->id, $email );
		if ( $other && (int) $other->id !== (int) $v->id ) {
			self::back( $edit, __( 'Another voter in this meeting already uses that email address.', 'formal-voting' ), 'error' );
		}
		$data = array(
			'email' => $email,
			'name'  => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
		);

		if ( isset( $_POST['province'] ) ) {
			$province = substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['province'] ) ) ), 0, 10 );
			if ( $province !== (string) $v->province ) {
				$has_voted = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . FV_DB::t( 'participation' ) . ' WHERE voter_id = %d LIMIT 1', $v->id ) );
				if ( $has_voted || self::roll_locked( $m->id ) ) {
					self::back( $edit, __( 'The Branch cannot be changed while a ballot is open or after this voter has voted.', 'formal-voting' ), 'error' );
				}
				if ( '' !== $province && ! isset( FV_DB::provinces( $m->id )[ $province ] ) ) {
					self::back( $edit, __( 'Unknown Branch.', 'formal-voting' ), 'error' );
				}
				$data['province'] = $province;
			}
		}

		$wpdb->update( FV_DB::t( 'voters' ), $data, array( 'id' => $v->id ) );
		$changes = array();
		foreach ( $data as $k => $val ) {
			if ( (string) $v->$k !== (string) $val ) {
				$changes[] = $k . ': ' . $v->$k . ' → ' . $val;
			}
		}
		if ( $email !== $v->email ) {
			FV_Auth::revoke_voter( $v->id ); // Links sent to the old address stop working.
		}
		if ( $changes ) {
			FV_DB::audit( 'voter_edited', implode( '; ', $changes ), $m->id );
		}

		$msg = __( 'Voter saved.', 'formal-voting' );
		if ( ! empty( $_POST['send_link'] ) ) {
			$sent = self::send_one_link( FV_DB::voter( $v->id ), $m );
			if ( is_wp_error( $sent ) ) {
				self::back( array( 'view' => 'meeting', 'id' => $m->id ), $msg . ' ' . $sent->get_error_message(), 'error' );
			}
			/* translators: %s: email */
			$msg .= ' ' . sprintf( __( 'A new voting link was sent to %s.', 'formal-voting' ), $email );
		}
		self::back( array( 'view' => 'meeting', 'id' => $m->id ), $msg );
	}

	/** Sends a fresh 72-hour link to one voter. */
	private static function send_one_link( $v, $m ) {
		$c = FV_Committees::for_meeting( $m );
		if ( ! ( $c && $c->page_id ) && ! $m->vote_page_id ) {
			return new WP_Error( 'fv_page', __( 'Choose the committee page in the committee settings first.', 'formal-voting' ) );
		}
		$ok = FV_Auth::send_link( $v, $m, FV_Committees::meeting_url( $m ), FV_Auth::LINK_TTL_INVITE, true );
		FV_DB::audit( $ok ? 'link_resent' : 'link_resend_failed', $v->email, $m->id );
		if ( ! $ok ) {
			return new WP_Error( 'fv_mail', __( 'WordPress could not send the email. Check that your site can send email (an SMTP plugin is recommended).', 'formal-voting' ) );
		}
		return true;
	}

	public static function do_resend_link() {
		self::guard( 'resend_link' );
		$v = FV_DB::voter( absint( $_POST['voter_id'] ?? 0 ) );
		if ( ! $v ) {
			self::back( array(), __( 'Voter not found.', 'formal-voting' ), 'error' );
		}
		$m    = FV_DB::meeting( $v->meeting_id );
		$back = array( 'view' => 'meeting', 'id' => $m->id );
		$res  = self::send_one_link( $v, $m );
		if ( is_wp_error( $res ) ) {
			self::back( $back, $res->get_error_message(), 'error' );
		}
		/* translators: %s: email */
		self::back( $back, sprintf( __( 'A new voting link was sent to %s. It is valid for 72 hours.', 'formal-voting' ), $v->email ) );
	}

	public static function do_delete_voter_guard( $v ) {
		if ( $v && 'member' === $v->kind ) {
			self::back( array( 'view' => 'meeting', 'id' => $v->meeting_id ), __( 'Members are removed on the committee screen.', 'formal-voting' ), 'error' );
		}
	}

	public static function do_delete_voter() {
		global $wpdb;
		self::guard( 'delete_voter' );
		$v = FV_DB::voter( absint( $_POST['voter_id'] ?? 0 ) );
		if ( ! $v ) {
			self::back( array(), __( 'Voter not found.', 'formal-voting' ), 'error' );
		}
		self::do_delete_voter_guard( $v );
		$back = array( 'view' => 'meeting', 'id' => $v->meeting_id );
		if ( self::roll_locked( $v->meeting_id ) ) {
			self::back( $back, __( 'Voters cannot be removed while a ballot is open.', 'formal-voting' ), 'error' );
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . FV_DB::t( 'participation' ) . ' WHERE voter_id = %d', $v->id ) ) ) {
			self::back( $back, __( 'This voter has already voted and cannot be removed from the roll.', 'formal-voting' ), 'error' );
		}
		FV_Auth::revoke_voter( $v->id );
		$wpdb->delete( FV_DB::t( 'voters' ), array( 'id' => $v->id ) );
		FV_DB::audit( 'voter_removed', $v->email, $v->meeting_id );
		self::back( $back, __( 'Voter removed.', 'formal-voting' ) );
	}

	public static function do_send_invites() {
		self::guard( 'send_invites' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		$c = $m ? FV_Committees::for_meeting( $m ) : null;
		if ( ! $m || ! ( ( $c && $c->page_id ) || $m->vote_page_id ) ) {
			self::back( $m ? array( 'view' => 'meeting', 'id' => $m->id ) : array(), __( 'Choose the committee page in the committee settings first.', 'formal-voting' ), 'error' );
		}
		$who  = sanitize_key( $_POST['who'] ?? 'uninvited' );
		$url  = FV_Committees::meeting_url( $m );
		$open = FV_DB::ballots( $m->id, 'open' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		$sent = 0;
		$fail = 0;
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			if ( 'uninvited' === $who && $v->invited_at ) {
				continue;
			}
			if ( 'pending' === $who ) {
				if ( ! $open ) {
					continue;
				}
				$done = true;
				foreach ( $open as $b ) {
					if ( ! FV_DB::has_voted( $b->id, $v->id ) ) {
						$done = false;
						break;
					}
				}
				if ( $done ) {
					continue;
				}
			}
			if ( FV_Auth::send_link( $v, $m, $url, FV_Auth::LINK_TTL_INVITE, true ) ) {
				$sent++;
			} else {
				$fail++;
			}
		}
		FV_DB::audit( 'invites_sent', "who=$who sent=$sent fail=$fail", $m->id );
		/* translators: 1: sent 2: failed */
		self::back( array( 'view' => 'meeting', 'id' => $m->id ), sprintf( __( 'Voting links sent: %1$d. Failed: %2$d.', 'formal-voting' ), $sent, $fail ), $fail ? 'error' : 'success' );
	}

	/** Store a new order for a meeting's ballots: positions 10, 20, 30… in the order given. */
	public static function set_order( $mid, $ids ) {
		global $wpdb;
		$current = array_map( 'intval', wp_list_pluck( FV_DB::agenda( $mid ), 'id' ) );
		$ids     = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		sort( $current );
		$check = $ids;
		sort( $check );
		if ( $check !== $current ) {
			return false; // Must be exactly this meeting's ballots.
		}
		foreach ( $ids as $i => $id ) {
			$wpdb->update( FV_DB::t( 'ballots' ), array( 'sort_order' => ( $i + 1 ) * 10 ), array( 'id' => $id, 'meeting_id' => $mid ) );
		}
		FV_DB::audit( 'ballots_reordered', implode( ',', $ids ), $mid );
		return true;
	}

	public static function do_move_ballot() {
		self::guard( 'move_ballot' );
		$b = FV_DB::ballot( absint( $_POST['ballot_id'] ?? 0 ) );
		if ( ! $b ) {
			self::back( array(), __( 'Item not found.', 'formal-voting' ), 'error' );
		}
		$ids = array_map( 'intval', wp_list_pluck( FV_DB::agenda( $b->meeting_id ), 'id' ) );
		$pos = array_search( (int) $b->id, $ids, true );
		$to  = 'up' === ( $_POST['dir'] ?? '' ) ? $pos - 1 : $pos + 1;
		if ( false !== $pos && $to >= 0 && $to < count( $ids ) ) {
			$ids[ $pos ] = $ids[ $to ];
			$ids[ $to ]  = (int) $b->id;
			self::set_order( $b->meeting_id, $ids );
		}
		wp_safe_redirect( self::url( array( 'view' => 'meeting', 'id' => $b->meeting_id ) ) . '#fv-ballot-sort' );
		exit;
	}

	public static function ajax_reorder() {
		if ( ! check_ajax_referer( 'fv_reorder', '_wpnonce', false ) || ! FV_Perm::can_edit( FV_Perm::committee_from_request() ) ) {
			wp_send_json_error( __( 'Permission denied. Reload the page and try again.', 'formal-voting' ), 403 );
		}
		$mid = absint( $_POST['meeting'] ?? 0 );
		$ids = isset( $_POST['order'] ) ? explode( ',', sanitize_text_field( wp_unslash( $_POST['order'] ) ) ) : array();
		if ( ! FV_DB::meeting( $mid ) || ! self::set_order( $mid, $ids ) ) {
			wp_send_json_error( __( 'The ballot list changed. Reload the page and try again.', 'formal-voting' ), 409 );
		}
		wp_send_json_success();
	}

	public static function sort_script( $mid ) {
		?>
		<script>
		jQuery(function($){
			var $tb=$('#fv-ballot-sort'), $st=$('#fv-order-status');
			function renumber(){
				var rows=$tb.children('tr'); rows.each(function(i){
					$(this).find('td.fv-col-order .fv-pos').text(i+1);
					$(this).find('.fv-child .fv-pos').each(function(k){ $(this).text((i+1)+'.'+(k+1)); });
					$(this).find('input[name=dir][value=up]').closest('form').find('button').prop('disabled', i===0);
					$(this).find('input[name=dir][value=down]').closest('form').find('button').prop('disabled', i===rows.length-1);
				});
			}
			$tb.sortable({
				handle:'.fv-handle', items:'> tr:not(.fv-pinned)', axis:'y', cursor:'grabbing', placeholder:'fv-sort-placeholder',
				helper:function(e,tr){ var $o=tr.children(), $h=tr.clone(); $h.children().each(function(i){ $(this).width($o.eq(i).width()); }); return $h; },
				start:function(e,ui){ ui.placeholder.html('<td colspan="'+ui.item.children().length+'">&nbsp;</td>'); },
				update:function(){
					renumber();
					$st.removeClass('fv-err').text(<?php echo wp_json_encode( __( 'Saving…', 'formal-voting' ) ); ?>);
					$.post(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>,{action:'fv_reorder',meeting:<?php echo (int) $mid; ?>,meeting_id:<?php echo (int) $mid; ?>,order:$tb.children('tr').map(function(){return $(this).data('id');}).get().join(','),_wpnonce:<?php echo wp_json_encode( wp_create_nonce( 'fv_reorder' ) ); ?>})
						.done(function(r){ if(r && r.success){ $st.text(<?php echo wp_json_encode( __( 'Order saved.', 'formal-voting' ) ); ?>); } else { $st.addClass('fv-err').text((r&&r.data)||'Error'); } })
						.fail(function(x){ $st.addClass('fv-err').text((x.responseJSON&&x.responseJSON.data)||<?php echo wp_json_encode( __( 'Could not save the order. Reload the page and try again.', 'formal-voting' ) ); ?>); });
				}
			});
		});
		</script>
		<?php
	}

	public static function do_ballot_action() {
		global $wpdb;
		self::guard( 'ballot_action' );
		$b = FV_DB::ballot( absint( $_POST['ballot_id'] ?? 0 ) );
		if ( ! $b ) {
			self::back( array(), __( 'Item not found.', 'formal-voting' ), 'error' );
		}
		$to_item = in_array( $_POST['back'] ?? '', array( 'item', 'meeting' ), true );
		$to_meet = 'meeting' === ( $_POST['back'] ?? '' );
		$back    = $to_meet ? array( 'view' => 'meeting', 'id' => $b->meeting_id ) : ( $to_item ? array( 'view' => 'item', 'id' => $b->id ) : array( 'view' => 'meeting', 'id' => $b->meeting_id ) );
		$do      = sanitize_key( $_POST['do'] ?? '' );
		switch ( $do ) {
			case 'open':
				$r = FV_Voting::open( $b );
				$msg = __( 'Voting is open.', 'formal-voting' );
				break;
			case 'close':
				$r = FV_Voting::close( $b );
				$msg = __( 'Voting closed.', 'formal-voting' );
				$back = $to_item ? $back : array( 'view' => 'results', 'id' => $b->id );
				break;
			case 'revert':
				$r = FV_Voting::revert( $b );
				/* translators: %d votes discarded */
				$msg = is_wp_error( $r ) ? '' : sprintf( _n( 'Vote cancelled: %d vote discarded. The item is back to its state before voting.', 'Vote cancelled: %d votes discarded. The item is back to its state before voting.', (int) $r, 'formal-voting' ), (int) $r );
				$back = $to_item ? $back : array( 'view' => 'meeting', 'id' => $b->meeting_id );
				break;
			case 'finalize':
				$r = FV_Voting::finalize( $b );
				$msg = 'secret' === $b->secrecy ? __( 'Result declared. Individual ballots have been destroyed and the PDF record created.', 'formal-voting' ) : __( 'Result declared and PDF record created.', 'formal-voting' );
				$back = $to_item ? $back : array( 'view' => 'results', 'id' => $b->id );
				break;
			case 'delete':
				$kids = FV_DB::children( $b->id );
				if ( FV_Specials::is_special( $b ) ) {
					$r = new WP_Error( 'x', __( 'Standing items (Schedule next meeting, Adjournment) cannot be deleted.', 'formal-voting' ) );
				} elseif ( 'draft' !== $b->status || array_filter( $kids, function ( $c ) { return 'draft' !== $c->status; } ) ) {
					$r = new WP_Error( 'x', __( 'Only items whose vote has not been opened (and whose amendments have not been voted on) can be deleted.', 'formal-voting' ) );
				} else {
					foreach ( $kids as $c ) {
						FV_Attachments::delete_for_item( $c->id );
						$wpdb->delete( FV_DB::t( 'ballots' ), array( 'id' => $c->id ) );
					}
					FV_Attachments::delete_for_item( $b->id );
					$wpdb->delete( FV_DB::t( 'ballots' ), array( 'id' => $b->id ) );
					// Contributions to the minutes on a deleted item are kept as general notes.
					foreach ( array_merge( array( $b->id ), wp_list_pluck( $kids, 'id' ) ) as $gone ) {
						$wpdb->update( FV_DB::t( 'minute_notes' ), array( 'ballot_id' => 0 ), array( 'ballot_id' => $gone ) );
					}
					$wpdb->update( FV_DB::t( 'meetings' ), array( 'current_item_id' => null ), array( 'id' => $b->meeting_id, 'current_item_id' => $b->id ) );
					FV_DB::audit( 'item_deleted', $b->title, $b->meeting_id, $b->id );
					$r = true;
				}
				$msg  = __( 'Item deleted.', 'formal-voting' );
				$back = $b->parent_id ? array( 'view' => 'item', 'id' => $b->parent_id ) : array( 'view' => 'meeting', 'id' => $b->meeting_id );
				break;
			default:
				$r = new WP_Error( 'x', __( 'Unknown action.', 'formal-voting' ) );
		}
		if ( is_wp_error( $r ) ) {
			self::back( $back, $r->get_error_message(), 'error' );
		}
		self::back( $back, $msg );
	}

	public static function do_download_record() {
		check_admin_referer( 'fv_download_record' );
		self::require_edit( FV_Perm::committee_from_request() );
		$b = FV_DB::ballot( absint( $_GET['ballot_id'] ?? 0 ) );
		if ( ! $b || ! $b->record_file ) {
			wp_die( esc_html__( 'Record not found.', 'formal-voting' ), 404 );
		}
		$path = FV_Install::records_dir() . '/' . basename( $b->record_file );
		if ( ! is_readable( $path ) ) {
			wp_die( esc_html__( 'The PDF file is missing from the server.', 'formal-voting' ), 404 );
		}
		FV_DB::audit( 'record_downloaded', '', $b->meeting_id, $b->id );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . FV_Records::filename( $b ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore
		exit;
	}

	/** Spreadsheet-safe CSV cell: neutralise formula injection. */
	private static function csv_cell( $c ) {
		$c = (string) $c;
		return preg_match( '/^[=+\-@\t\r]/', $c ) ? "'" . $c : $c;
	}

	public static function do_export_voters() {
		global $wpdb;
		check_admin_referer( 'fv_export_voters' );
		self::require_edit( FV_Perm::committee_from_request() );
		$m = FV_DB::meeting( absint( $_GET['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			wp_die( esc_html__( 'Meeting not found.', 'formal-voting' ), 404 );
		}
		$provinces = FV_DB::provinces( $m->id );
		$voted     = $wpdb->get_results( $wpdb->prepare(
			'SELECT p.voter_id, COUNT(*) AS n FROM ' . FV_DB::t( 'participation' ) . ' p JOIN ' . FV_DB::t( 'ballots' ) . ' b ON b.id = p.ballot_id WHERE b.meeting_id = %d GROUP BY p.voter_id',
			$m->id
		), OBJECT_K );

		FV_DB::audit( 'voters_exported', '', $m->id );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="voters-' . sanitize_title( $m->title ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // UTF-8 BOM so Excel shows accents correctly.
		fputcsv( $out, array( 'email', 'name', 'province', 'branch_name', 'member_class', 'branch_votes', 'last_link_sent', 'ballots_voted' ) );
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			$p   = ( $v->province && isset( $provinces[ $v->province ] ) ) ? $provinces[ $v->province ] : null;
			$cls = $p ? FV_Weights::class_for( $p->members ) : null;
			fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), array(
				$v->email,
				$v->name,
				$v->province,
				$p ? $p->name : '',
				$cls ? $cls['class'] : '',
				$cls ? $cls['votes'] : '',
				$v->invited_at ? FV_DB::local( $v->invited_at, 'Y-m-d H:i' ) : '',
				isset( $voted[ $v->id ] ) ? (int) $voted[ $v->id ]->n : 0,
			) ) );
		}
		fclose( $out );
		exit;
	}

	public static function do_export_turnout() {
		global $wpdb;
		check_admin_referer( 'fv_export_turnout' );
		self::require_edit( FV_Perm::committee_from_request() );
		$m = FV_DB::meeting( absint( $_GET['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			wp_die( '', 404 );
		}
		$ballots = array_values( array_filter( FV_DB::ballots( $m->id ), function ( $b ) { return 'draft' !== $b->status; } ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="turnout-' . sanitize_title( $m->title ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		$head = array( 'email', 'name', 'province' );
		foreach ( $ballots as $b ) {
			$head[] = $b->title;
		}
		fputcsv( $out, $head );
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			$row = array( $v->email, $v->name, $v->province );
			foreach ( $ballots as $b ) {
				$t     = $wpdb->get_var( $wpdb->prepare( 'SELECT voted_at FROM ' . FV_DB::t( 'participation' ) . ' WHERE ballot_id = %d AND voter_id = %d', $b->id, $v->id ) );
				$row[] = $t ? FV_DB::local( $t, 'Y-m-d H:i:s' ) : '';
			}
			$row = array_map( array( __CLASS__, 'csv_cell' ), $row );
			fputcsv( $out, $row );
		}
		fclose( $out );
		exit;
	}
}
