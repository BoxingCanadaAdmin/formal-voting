<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The committee's own page: [bc_committee id="3"] (or slug="audit-committee").
 *
 * Public (open committee): description, terms of reference, members, meetings with published
 * agendas, documents, results and minutes.
 * Public (closed committee): terms of reference and minutes approved at a later meeting.
 * Members (WordPress sign-in, or a committee email link): everything, plus voting.
 * Chairs and secretaries also get a "Manage this committee" button.
 */
class FV_Committee_Page {

	public static function init() {
		add_shortcode( 'bc_committee', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ), 2 );
	}

	private static function page_url() {
		$id = get_queried_object_id();
		return $id ? get_permalink( $id ) : home_url( '/' );
	}

	private static function back( $msg, $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( $args, array( 'fv_msg' => $msg ) ), remove_query_arg( array( 'fv_ctoken', 'fv_c', 'fv_msg', 'fv_lang' ) ) ) . '#fv' );
		exit;
	}

	/** Styles and scripts for the "Manage" tab (the management screens shown on the website). */
	public static function manage_assets() {
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'fv-admin', FV_URL . 'assets/admin.css', array(), FV_VERSION );
		wp_enqueue_style( 'fv-front-admin', FV_URL . 'assets/front-admin.css', array( 'fv-admin', 'fv-bcu' ), FV_VERSION );
		wp_enqueue_script( 'jquery-ui-sortable' );
		FV_Translate::enqueue();
		wp_enqueue_script( 'fv-format', FV_URL . 'assets/format.js', array(), FV_VERSION, true );
		wp_enqueue_script( 'fv-keep-scroll', FV_URL . 'assets/keep-scroll.js', array(), FV_VERSION, true );
		FV_Cards::enqueue();
	}

	public static function handle() {
		if ( ! empty( $_GET['fv_manage'] ) && is_user_logged_in() ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'manage_assets' ) );
			nocache_headers();
		}
		// Public minutes download.
		if ( ! empty( $_GET['fv_minutes'] ) ) {
			self::serve_minutes( absint( $_GET['fv_minutes'] ), 'fr' === ( $_GET['lang'] ?? '' ) ? 'fr' : 'en' );
		}
		// Committee email-link sign-in.
		if ( isset( $_GET['fv_ctoken'], $_GET['fv_c'] ) ) {
			header( 'Referrer-Policy: no-referrer' );
			$mem = FV_Auth::consume_committee_link( sanitize_text_field( wp_unslash( $_GET['fv_ctoken'] ) ), absint( $_GET['fv_c'] ) );
			self::back( $mem ? 'verified' : 'badlink' );
		}
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['fv_caction'] ) ) {
			return;
		}
		$c = FV_Committees::get( absint( $_POST['fv_committee'] ?? 0 ) );
		if ( ! $c ) {
			return;
		}
		$action = sanitize_key( $_POST['fv_caction'] );
		if ( ! isset( $_POST['_fv_cnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_fv_cnonce'] ) ), 'fv_c' . $action . '_' . $c->id ) ) {
			self::back( 'expired' );
		}
		if ( in_array( $action, array( 'project_update', 'project_update_delete' ), true ) ) {
			list( $code, $pid ) = FV_Projects::handle_front( $c, $action );
			wp_safe_redirect( add_query_arg( array( 'fv_msg' => $code, 'fv_pu' => $pid ), remove_query_arg( array( 'fv_ctoken', 'fv_c', 'fv_msg', 'fv_lang', 'fv_pu' ) ) ) . '#fv-project-' . $pid );
			exit;
		}
		if ( in_array( $action, array( 'join_request', 'join_verify', 'join_restart' ), true ) ) {
			$m = FV_DB::meeting( absint( $_POST['fv_meeting'] ?? 0 ) );
			if ( ! $m || (int) $m->committee_id !== (int) $c->id ) {
				self::back( 'expired' );
			}
			$args = array( 'fv_meeting' => $m->id );
			if ( 'join_restart' === $action ) {
				setcookie( FV_Auth::join_cookie( $m->id ), '', time() - 3600, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
				self::back( 'join_restart', $args );
			}
			if ( 'join_request' === $action ) {
				$r = FV_Auth::request_code( $m, wp_unslash( $_POST['fv_email'] ?? '' ) );
				self::back( is_wp_error( $r ) ? ( 'fv_rate' === $r->get_error_code() ? 'rate' : 'bademail' ) : 'code_sent', $args );
			}
			$email = isset( $_COOKIE[ FV_Auth::join_cookie( $m->id ) ] ) ? sanitize_email( wp_unslash( $_COOKIE[ FV_Auth::join_cookie( $m->id ) ] ) ) : '';
			$r     = FV_Auth::verify_code( $m, $email, wp_unslash( $_POST['fv_code'] ?? '' ) );
			self::back( is_wp_error( $r ) ? ( 'fv_rate' === $r->get_error_code() ? 'code_rate' : 'code_bad' ) : 'verified', $args );
		}
		if ( 'request' === $action ) {
			$r = FV_Auth::request_committee_link( $c, sanitize_email( wp_unslash( $_POST['fv_email'] ?? '' ) ), self::page_url() );
			self::back( is_wp_error( $r ) ? ( 'fv_rate' === $r->get_error_code() ? 'rate' : 'bademail' ) : 'csent' );
		}
		if ( 'logout' === $action ) {
			FV_Auth::committee_logout( $c->id );
			foreach ( FV_Committees::meetings( $c->id ) as $m ) {
				FV_Auth::logout( $m->id );
			}
			self::back( 'loggedout' );
		}
	}

	private static function serve_minutes( $mid, $lang ) {
		$m = FV_DB::meeting( $mid );
		if ( ! $m || ! FV_Perm::can_view_minutes( $m ) ) {
			status_header( 403 );
			wp_die( esc_html( FV_I18n::in( $lang, 'minutes_private' ) ), '', array( 'response' => 403 ) );
		}
		$file  = 'approved' === $m->minutes_status ? $m->{'minutes_file_' . $lang} : '';
		$path  = $file ? FV_Install::records_dir() . '/' . basename( $file ) : '';
		$bytes = ( $path && is_readable( $path ) ) ? file_get_contents( $path ) : FV_Minutes::build( $m, $lang ); // phpcs:ignore
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . sanitize_file_name( ( 'fr' === $lang ? 'proces-verbal-' : 'minutes-' ) . sanitize_title( $m->title ) . '.pdf' ) . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes; // phpcs:ignore
		exit;
	}

	/* ================================================================== */
	/* Rendering                                                           */
	/* ================================================================== */

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0, 'slug' => '' ), $atts, 'bc_committee' );
		$c    = $atts['id'] ? FV_Committees::get( absint( $atts['id'] ) ) : FV_Committees::by_slug( sanitize_title( $atts['slug'] ) );
		if ( ! $c ) {
			return '<p>' . esc_html( FV_I18n::t( 'c_not_found' ) ) . '</p>';
		}
		wp_enqueue_style( 'fv-front', FV_URL . 'assets/front.css', array( 'fv-bcu' ), FV_VERSION );
		wp_enqueue_style( 'fv-results', FV_URL . 'assets/results.css', array(), FV_VERSION );
		wp_enqueue_script( 'fv-format', FV_URL . 'assets/format.js', array(), FV_VERSION, true );
		wp_enqueue_script( 'fv-keep-scroll', FV_URL . 'assets/keep-scroll.js', array(), FV_VERSION, true );

		$member  = FV_Perm::viewer_member( $c->id );
		$editor  = FV_Perm::can_edit( $c->id );
		$insider = $editor || $member;
		$mid     = absint( $_GET['fv_meeting'] ?? 0 );
		$meeting = $mid ? FV_DB::meeting( $mid ) : null;
		if ( $meeting && (int) $meeting->committee_id !== (int) $c->id ) {
			$meeting = null;
		}

		ob_start();
		$manage = ! empty( $_GET['fv_manage'] );
		echo '<div id="fv" class="fv fv-committee" lang="' . esc_attr( FV_I18n::lang() ) . '">';
		if ( is_user_logged_in() ) {
			// Boxing Canada's shared app header: top bar, "Committees", and the page / manage tabs for chairs and secretaries.
			$page = self::page_url();
			$tabs = $editor ? array(
				array( FV_I18n::t( 'tab_page' ), $page, ! $manage ),
				array( FV_I18n::t( 'manage_committee' ), add_query_arg( array( 'fv_manage' => 1 ), $page ), $manage ),
			) : array();
			echo FV_UI::header( $tabs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by FV_UI.
		}
		if ( ! FV_Frontend::title_shown() ) {
			echo '<h2 class="fv-title" data-bcu="title">' . esc_html( FV_Committees::name( $c ) ) . '</h2>';
		}
		echo '<div class="fv-top"><span class="fv-access fv-access-' . esc_attr( $c->visibility ) . '">' . esc_html( FV_I18n::t( 'open' === $c->visibility ? 'c_open' : 'c_closed' ) ) . '</span>' . self::lang_toggle() . '</div>'; // phpcs:ignore
		$msg = isset( $_GET['fv_msg'] ) ? sanitize_key( $_GET['fv_msg'] ) : '';
		if ( $msg ) {
			$type = in_array( $msg, array( 'verified', 'voted', 'pwset', 'pu_saved', 'pu_deleted' ), true ) ? 'success' : ( in_array( $msg, array( 'csent', 'loggedout', 'code_sent', 'join_restart' ), true ) ? 'info' : 'error' );
			$key = array( 'csent' => 'msg_csent', 'verified' => 'msg_cverified' )[ $msg ] ?? 'msg_' . $msg;
			printf( '<div class="fv-notice fv-%s" role="status">%s</div>', esc_attr( $type ), esc_html( FV_I18n::t( $key ) ) );
		}
		self::member_bar( $c, $member, $editor );

		if ( $manage ) {
			if ( ! $editor ) {
				echo '<div class="fv-notice fv-error">' . esc_html( FV_I18n::t( is_user_logged_in() ? 'manage_denied' : 'manage_signin' ) ) . '</div>';
				if ( ! is_user_logged_in() ) {
					echo '<p><a class="fv-btn" href="' . esc_url( wp_login_url( add_query_arg( array( 'fv_manage' => 1 ), self::page_url() ) ) ) . '">' . esc_html( FV_I18n::t( 'signin_password' ) ) . '</a></p>';
				}
			} else {
				echo '</div>'; // Leave the narrow page styles: the management screens use the full width.
				ob_start();
				FV_Admin::render_front( $c, self::page_url() );
				$screen = ob_get_clean();
				echo '<div class="fv-manage">' . $screen . '</div><div class="fv fv-committee fv-tail">'; // phpcs:ignore -- escaped by the screens.
			}
			echo '</div>';
			return ob_get_clean();
		}

		if ( $meeting ) {
			self::render_meeting( $c, $meeting, $insider );
		} else {
			self::render_home( $c, $insider );
		}
		echo '</div>';
		return ob_get_clean();
	}

	private static function lang_toggle() {
		$cur = FV_I18n::lang();
		$out = '<nav class="fv-lang" aria-label="Language / Langue">';
		foreach ( FV_I18n::langs() as $code => $label ) {
			$url  = add_query_arg( 'fv_lang', $code, remove_query_arg( array( 'fv_msg', 'fv_lang' ) ) ) . '#fv';
			$out .= $code === $cur ? '<span class="fv-lang-on" aria-current="true" lang="' . esc_attr( $code ) . '">' . esc_html( $label ) . '</span>' : '<a href="' . esc_url( $url ) . '" lang="' . esc_attr( $code ) . '" hreflang="' . esc_attr( $code ) . '">' . esc_html( $label ) . '</a>';
		}
		return $out . '</nav>';
	}

	private static function member_bar( $c, $member, $editor ) {
		echo '<div class="fv-memberbar"' . ( is_user_logged_in() && ( $member || $editor ) ? ' data-bcu="hide"' : '' ) . '>';   // on phones the account menu has it
		if ( $member || $editor ) {
			$name = $member ? ( $member->name ? $member->name : $member->email ) : wp_get_current_user()->display_name;
			echo '<span>' . esc_html( FV_I18n::t( 'signed_in_as', $name ) ) . ( $member ? ' · ' . esc_html( FV_Committees::role_label( $member->role, FV_I18n::lang() ) ) : '' ) . '</span><span class="fv-memberbar-actions">';
			if ( is_user_logged_in() ) {
				echo '<a class="fv-link" href="' . esc_url( wp_logout_url( self::page_url() ) ) . '">' . esc_html( FV_I18n::t( 'sign_out' ) ) . '</a>';
			} else {
				echo '<form method="post" class="fv-inline-form"><input type="hidden" name="fv_caction" value="logout"><input type="hidden" name="fv_committee" value="' . (int) $c->id . '">';
				wp_nonce_field( 'fv_clogout_' . $c->id, '_fv_cnonce' );
				echo '<button class="fv-link">' . esc_html( FV_I18n::t( 'sign_out' ) ) . '</button></form>';
			}
			echo '</span>';
		} else {
			echo '<details class="fv-signin" id="fv-signin"' . ( empty( $_GET['fv_signin'] ) ? '' : ' open' ) . '><summary>' . esc_html( FV_I18n::t( 'members_signin' ) ) . '</summary><div class="fv-signin-body">';
			echo '<p><a class="fv-btn" href="' . esc_url( wp_login_url( self::page_url() ) ) . '">' . esc_html( FV_I18n::t( 'signin_password' ) ) . '</a></p>';
			echo FV_Cards::signin_button( $c ); // phpcs:ignore -- escaped inside.
			echo '<p class="fv-meta">' . esc_html( FV_I18n::t( 'signin_or_link' ) ) . '</p>';
			echo '<form method="post" class="fv-login"><input type="hidden" name="fv_caction" value="request"><input type="hidden" name="fv_committee" value="' . (int) $c->id . '">';
			wp_nonce_field( 'fv_crequest_' . $c->id, '_fv_cnonce' );
			echo '<label for="fv_cemail">' . esc_html( FV_I18n::t( 'email_label' ) ) . '</label><input type="email" id="fv_cemail" name="fv_email" required autocomplete="email"><button class="fv-btn fv-btn-secondary">' . esc_html( FV_I18n::t( 'send_signin' ) ) . '</button></form>';
			echo '</div></details>';
		}
		echo '</div>';
	}

	private static function when( $m ) {
		return $m->starts_at ? FV_I18n::datetime( $m->starts_at ) : ( $m->meeting_date ? FV_I18n::datetime( $m->meeting_date . ' 17:00:00' ) : '' );
	}

	private static function status_badge( $m ) {
		$k = array( 'scheduled' => 'm_scheduled', 'in_progress' => 'm_in_progress', 'adjourned' => 'm_adjourned' );
		return '<span class="fv-badge fv-mstatus fv-mstatus-' . esc_attr( $m->status ) . '">' . ( 'in_progress' === $m->status ? '<span class="fv-dot" aria-hidden="true"></span>' : '' ) . esc_html( FV_I18n::t( $k[ $m->status ] ?? 'm_scheduled' ) ) . '</span>';
	}

	private static function minutes_links( $m ) {
		if ( ! FV_Perm::can_view_minutes( $m ) || 'scheduled' === $m->status ) {
			return '';
		}
		$label = 'approved' === $m->minutes_status ? FV_I18n::t( 'minutes_approved' ) : FV_I18n::t( 'minutes_draft' );
		return '<span class="fv-minutes-links">' . esc_html( $label ) . ': <a href="' . esc_url( FV_Committees::minutes_url( $m, 'en' ) ) . '" target="_blank" rel="noopener">English</a> · <a href="' . esc_url( FV_Committees::minutes_url( $m, 'fr' ) ) . '" target="_blank" rel="noopener" lang="fr">Français</a></span>';
	}

	private static function render_home( $c, $insider ) {
		$lang = FV_I18n::lang();
		$desc = FV_I18n::pick( (string) $c->description, (string) $c->description_fr );
		if ( '' !== trim( $desc ) ) {
			echo '<div class="fv-desc fv-fmt">' . FV_Text::html( $desc ) . '</div>'; // phpcs:ignore -- kses inside.
		}

		// Terms of reference: always public.
		$tor  = FV_I18n::pick( (string) $c->tor_text, (string) $c->tor_text_fr );
		$docs = FV_Attachments::for_committee( $c->id );
		if ( '' !== trim( wp_strip_all_tags( $tor ) ) || $docs ) {
			$count = $docs ? ' <span class="fv-meta">(' . esc_html( sprintf( 1 === count( $docs ) ? FV_I18n::t( 'doc_count_1' ) : FV_I18n::t( 'doc_count' ), count( $docs ) ) ) . ')</span>' : '';
			echo '<details class="fv-card fv-tor" open><summary><h3>' . esc_html( FV_I18n::t( 'tor' ) ) . '</h3>' . $count . '</summary>'; // phpcs:ignore -- escaped above.
			if ( '' !== trim( wp_strip_all_tags( $tor ) ) ) {
				echo '<div class="fv-desc">' . wp_kses_post( wpautop( $tor ) ) . '</div>';
			}
			echo FV_Attachments::render_list( $docs ); // phpcs:ignore
			echo '</details>';
		}

		// Members: public for open committees, members-only for closed.
		if ( 'open' === $c->visibility || $insider ) {
			$members = FV_Committees::members( $c->id );
			if ( $members ) {
				echo '<div class="fv-card"><h3>' . esc_html( FV_I18n::t( 'members' ) ) . '</h3><ul class="fv-memberlist">';
				foreach ( $members as $mem ) {
					$term = FV_Committees::term_line( $mem, $lang );
					echo '<li><span>' . esc_html( $mem->name ? $mem->name : __( 'Member', 'formal-voting' ) ) . ( $mem->province ? ' <span class="fv-meta">(' . esc_html( $mem->province ) . ')</span>' : '' ) . ( ! empty( $mem->title ) ? '<br><span class="fv-mem-title">' . esc_html( $mem->title ) . '</span>' : '' ) . ( '' !== $term ? '<br><span class="fv-meta">' . esc_html( $term ) . '</span>' : '' ) . '</span>' . ( 'member' !== $mem->role ? ' <span class="fv-tag">' . esc_html( FV_Committees::role_label( $mem->role, $lang ) ) . '</span>' : '' ) . '</li>';
				}
				echo '</ul></div>';
			}
			echo FV_Projects::render( $c ); // phpcs:ignore -- escaped inside.
			echo FV_Leaderboard::render( $c ); // phpcs:ignore -- escaped inside.
		}

		// Meetings.
		$meetings = FV_Committees::meetings( $c->id );
		$upcoming = array();
		$past     = array();
		foreach ( $meetings as $m ) {
			if ( 'adjourned' === $m->status ) {
				$past[] = $m;
			} else {
				$upcoming[] = $m;
			}
		}
		$upcoming = array_reverse( $upcoming ); // Soonest first.
		$editor   = FV_Perm::can_edit( $c->id );
		$show     = function ( $m ) use ( $c, $insider, $editor ) {
			if ( $editor ) {
				return true;
			}
			if ( $insider || 'open' === $c->visibility ) {
				return (int) $m->agenda_published || 'approved' === $m->minutes_status;
			}
			return 'approved' === $m->minutes_status; // Closed committee, public: approved minutes only.
		};
		$upcoming = array_values( array_filter( $upcoming, $show ) );
		$past     = array_values( array_filter( $past, $show ) );

		foreach ( array( 'upcoming' => $upcoming, 'past' => $past ) as $key => $list ) {
			echo '<h3 class="fv-agenda-h">' . esc_html( FV_I18n::t( 'upcoming' === $key ? 'meetings_upcoming' : 'meetings_past' ) ) . '</h3>';
			if ( ! $list ) {
				echo '<p class="fv-meta">' . esc_html( FV_I18n::t( 'upcoming' === $key ? 'none_upcoming' : ( 'closed' === $c->visibility && ! $insider ? 'none_published' : 'none_past' ) ) ) . '</p>';
				continue;
			}
			echo '<ul class="fv-meetings">';
			foreach ( $list as $m ) {
				$can_agenda = FV_Perm::can_view_agenda( $m );
				$title      = esc_html( FV_I18n::meeting_title( $m ) );
				echo '<li class="fv-meeting-row' . ( 'in_progress' === $m->status ? ' fv-meeting-live' : '' ) . '"><div class="fv-meeting-main">';
				echo $can_agenda ? '<a class="fv-meeting-title" href="' . esc_url( add_query_arg( 'fv_meeting', (int) $m->id, remove_query_arg( array( 'fv_msg', 'fv_lang' ) ) ) ) . '#fv">' . $title . '</a>' : '<span class="fv-meeting-title">' . $title . '</span>'; // phpcs:ignore -- escaped.
				echo '<span class="fv-meta">' . esc_html( self::when( $m ) ) . ( $m->location ? ' · ' . FV_Text::links( $m->location ) : '' ) . '</span></div>'; // phpcs:ignore -- escaped by FV_Text::links.
				echo '<div class="fv-meeting-side">' . self::status_badge( $m ) . self::minutes_links( $m ) . '</div></li>'; // phpcs:ignore
			}
			echo '</ul>';
		}
	}

	/**
	 * "Join this meeting": the box shown on a meeting's page (its one shared link) to anyone not yet signed in to it.
	 * Step 1 asks for an email; step 2 for the 6-digit code emailed to it. Password holders can sign in instead.
	 */
	private static function join_box( $c, $m ) {
		if ( 'adjourned' === $m->status || FV_Auth::current_voter( $m->id ) || FV_Perm::can_edit( $c->id ) ) {
			return;
		}
		$email = isset( $_COOKIE[ FV_Auth::join_cookie( $m->id ) ] ) ? sanitize_email( wp_unslash( $_COOKIE[ FV_Auth::join_cookie( $m->id ) ] ) ) : '';
		$hid   = '<input type="hidden" name="fv_committee" value="' . (int) $c->id . '"><input type="hidden" name="fv_meeting" value="' . (int) $m->id . '">';
		echo '<div class="fv-card fv-join" id="fv-join"><h4>' . esc_html( FV_I18n::t( 'join_title' ) ) . '</h4>';
		if ( $email ) {
			echo '<p>' . esc_html( FV_I18n::t( 'join_code_help', $email ) ) . '</p>';
			echo '<form method="post" class="fv-join-form">' . $hid . '<input type="hidden" name="fv_caction" value="join_verify">'; // phpcs:ignore -- built above.
			wp_nonce_field( 'fv_cjoin_verify_' . $c->id, '_fv_cnonce' );
			echo '<label for="fv_code">' . esc_html( FV_I18n::t( 'join_code_label' ) ) . '</label><input type="text" id="fv_code" name="fv_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required class="fv-code-input"><button class="fv-btn">' . esc_html( FV_I18n::t( 'join_enter' ) ) . '</button></form>';
			echo '<form method="post" class="fv-inline-form fv-join-again">' . $hid . '<input type="hidden" name="fv_caction" value="join_restart">'; // phpcs:ignore
			wp_nonce_field( 'fv_cjoin_restart_' . $c->id, '_fv_cnonce' );
			echo '<button class="fv-link">' . esc_html( FV_I18n::t( 'join_other_email' ) ) . '</button></form>';
		} else {
			echo '<p>' . esc_html( FV_I18n::t( 'join_help' ) ) . '</p>';
			echo '<form method="post" class="fv-join-form">' . $hid . '<input type="hidden" name="fv_caction" value="join_request">'; // phpcs:ignore
			wp_nonce_field( 'fv_cjoin_request_' . $c->id, '_fv_cnonce' );
			echo '<label for="fv_jemail">' . esc_html( FV_I18n::t( 'email_label' ) ) . '</label><input type="email" id="fv_jemail" name="fv_email" required autocomplete="email"><button class="fv-btn">' . esc_html( FV_I18n::t( 'join_send_code' ) ) . '</button></form>';
		}
		echo FV_Cards::signin_button( $c, $m ); // phpcs:ignore -- escaped inside.
		if ( ! is_user_logged_in() ) {
			echo '<p class="fv-meta">' . esc_html( FV_I18n::t( 'join_password' ) ) . ' <a href="' . esc_url( wp_login_url( add_query_arg( 'fv_meeting', (int) $m->id, self::page_url() ) ) ) . '">' . esc_html( FV_I18n::t( 'signin_password' ) ) . '</a></p>';
		}
		echo '</div>';
	}

	private static function render_meeting( $c, $m, $insider ) {
		FV_Voting::apply_schedule( $m->id );
		$m = FV_DB::meeting( $m->id );
		echo '<p><a class="fv-link" href="' . esc_url( remove_query_arg( array( 'fv_meeting', 'fv_msg', 'fv_lang' ) ) ) . '#fv">&larr; ' . esc_html( FV_I18n::t( 'all_meetings' ) ) . '</a></p>';
		$manage_btn = FV_Perm::can_edit( $c->id ) ? '<a class="fv-btn fv-btn-small fv-manage-meeting" href="' . esc_url( add_query_arg( array( 'fv_manage' => 1, 'view' => 'meeting', 'id' => $m->id ), self::page_url() ) ) . '">&#9881; ' . esc_html( FV_I18n::t( 'manage_meeting' ) ) . '</a>' : '';
		echo '<div class="fv-meeting-head"><h3>' . esc_html( FV_I18n::meeting_title( $m ) ) . '</h3>' . self::status_badge( $m ) . $manage_btn . '</div>'; // phpcs:ignore
		self::join_box( $c, $m );
		echo '<p class="fv-meta">' . esc_html( self::when( $m ) ) . ( $m->location ? ' · ' . FV_Text::links( $m->location ) : '' ) . '</p>'; // phpcs:ignore -- escaped by FV_Text::links.
		FV_Voting::apply_schedule( $m->id ); // Opens/closes an asynchronous meeting on time even if the schedule is late.
		$m = FV_DB::meeting( $m->id );
		echo FV_Async::banner( $m ); // phpcs:ignore -- escaped inside.
		$links = self::minutes_links( $m );
		if ( $links ) {
			echo '<p>' . $links . '</p>'; // phpcs:ignore
		}
		if ( ! FV_Perm::can_view_agenda( $m ) ) {
			echo '<div class="fv-card"><p>' . esc_html( FV_I18n::t( 'closed' === $c->visibility ? 'agenda_members_only' : 'agenda_not_published' ) ) . '</p></div>';
			return;
		}
		$voter = FV_Auth::current_voter( $m->id );
		if ( FV_Preview::is_preview_voter( $voter ) ) {
			FV_Preview::banner();
			if ( 'scheduled' !== $m->status || FV_DB::ballots( $m->id, 'open' ) ) {
				echo '<p class="fv-meta fv-eligibility">' . esc_html( self::eligibility_text( $voter, $m ) ) . '</p>';
			}
		} elseif ( FV_Preview::is_test_voter( $voter ) ) {
			FV_Preview::test_banner();
			echo '<p class="fv-meta fv-eligibility">' . esc_html( self::eligibility_text( $voter, $m ) ) . '</p>';
		} elseif ( $voter ) {
			FV_Committees::auto_present( $m, $voter );
			$voter = FV_DB::voter( $voter->id );
			echo self::attendance_box( $m, $voter ); // phpcs:ignore -- escaped inside.
			if ( 'scheduled' !== $m->status || FV_DB::ballots( $m->id, 'open' ) ) {
				echo '<p class="fv-meta fv-eligibility">' . esc_html( self::eligibility_text( $voter, $m ) ) . '</p>';
			}
		}
		FV_Frontend::render_ballots( $m, $voter, true, true );
		if ( FV_Perm::can_view_agenda( $m ) && 'scheduled' !== $m->status ) {
			echo FV_Leaderboard::render( $c, $m ); // phpcs:ignore -- escaped inside.
		}
		echo FV_Frontend::poll_script( $m->id, FV_Results::signature( $m, $voter ) ); // phpcs:ignore
	}

	/** "You are recorded as present" — or the "I'm here" button while check-in is open. */
	private static function attendance_box( $m, $voter ) {
		if ( 'adjourned' === $m->status ) {
			return '';
		}
		if ( (int) $voter->present ) {
			$when = $voter->present_at ? get_date_from_gmt( $voter->present_at, 'fr' === FV_I18n::lang() ? 'G \h i' : 'g:i a' ) : '';
			return '<p class="fv-here is-in">&#10003; ' . esc_html( FV_I18n::t( 'here_done', $when ) ) . '</p>';
		}
		if ( FV_Committees::check_in_open( $m ) ) {
			return '<form method="post" class="fv-here"><input type="hidden" name="fv_action" value="im_here"><input type="hidden" name="fv_meeting" value="' . (int) $m->id . '">'
				. wp_nonce_field( 'fv_im_here_' . $m->id, '_fv_nonce', false, false )
				. '<span>' . esc_html( FV_I18n::t( 'here_prompt' ) ) . '</span> <button type="submit" class="fv-btn fv-here-btn">&#9995; ' . esc_html( FV_I18n::t( 'here_btn' ) ) . '</button></form>';
		}
		if ( 'manual' === FV_Committees::attendance_mode( $m ) && 'in_progress' === $m->status ) {
			return '<p class="fv-here fv-meta">' . esc_html( FV_I18n::t( 'here_manual' ) ) . '</p>';
		}
		return '';
	}

	private static function eligibility_text( $voter, $m ) {
		if ( 'guest' === $voter->kind ) {
			return FV_I18n::t( 'elig_guest' );
		}
		if ( 'nonvoting' === $voter->role ) {
			return FV_I18n::t( 'elig_nonvoting' );
		}
		if ( (int) $m->presence_required && ! (int) $voter->present ) {
			return FV_I18n::t( FV_Committees::check_in_open( $m ) ? 'elig_absent_confirm' : 'elig_absent' );
		}
		return FV_I18n::t( 'elig_ok' );
	}
}
