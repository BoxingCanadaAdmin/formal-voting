<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FV_Admin {

	const CAP = 'fv_manage';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		$actions = array( 'save_meeting', 'delete_meeting', 'save_provinces', 'import_voters', 'add_voter', 'save_voter', 'resend_link', 'delete_voter', 'send_invites', 'ballot_action', 'download_record', 'export_turnout', 'export_voters', 'move_ballot' );
		foreach ( $actions as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
		add_action( 'wp_ajax_fv_reorder', array( __CLASS__, 'ajax_reorder' ) );
		FV_Admin_Agenda::init();
	}

	private static function cap() {
		return current_user_can( self::CAP ) ? self::CAP : 'manage_options';
	}

	public static function menu() {
		add_menu_page( __( 'Boxing Canada Meetings', 'formal-voting' ), __( 'Boxing Canada Meetings', 'formal-voting' ), self::cap(), 'fv', array( __CLASS__, 'router' ), 'dashicons-yes-alt', 30 );
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_fv' === $hook ) {
			wp_enqueue_style( 'fv-admin', FV_URL . 'assets/admin.css', array(), FV_VERSION );
			wp_enqueue_style( 'fv-results', FV_URL . 'assets/results.css', array(), FV_VERSION );
			if ( isset( $_GET['view'] ) && 'meeting' === $_GET['view'] ) {
				wp_enqueue_script( 'jquery-ui-sortable' );
			}
		}
	}

	/* ================================================================== */
	/* Helpers                                                             */
	/* ================================================================== */

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'fv' ), $args ), admin_url( 'admin.php' ) );
	}

	private static function post_url( $action ) {
		return admin_url( 'admin-post.php' );
	}

	public static function guard( $action ) {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'formal-voting' ), 403 );
		}
		check_admin_referer( 'fv_' . $action );
	}

	public static function back( $args, $notice, $type = 'success' ) {
		$args['fv_notice'] = rawurlencode( $notice );
		$args['fv_type']   = $type;
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	public static function form_open( $action, $extra = array(), $attrs = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $attrs . '>'; // phpcs:ignore
		echo '<input type="hidden" name="action" value="fv_' . esc_attr( $action ) . '">';
		foreach ( $extra as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		wp_nonce_field( 'fv_' . $action );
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
				$range = sprintf( __( '%s+ Registrants', 'formal-voting' ), number_format_i18n( $r['min'] ) );
			} elseif ( 0 === (int) $r['min'] ) {
				$range = sprintf( __( 'under %s', 'formal-voting' ), number_format_i18n( $prev ) );
			} else {
				$range = sprintf( __( '%1$s–%2$s', 'formal-voting' ), number_format_i18n( $r['min'] ), number_format_i18n( $prev - 1 ) );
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

	public static function router() {
		if ( ! current_user_can( self::cap() ) ) {
			return;
		}
		$view = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'list';
		echo '<div class="wrap fv-admin">';
		if ( ! empty( $_GET['fv_notice'] ) ) {
			$type = isset( $_GET['fv_type'] ) && 'error' === $_GET['fv_type'] ? 'error' : 'success';
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( rawurldecode( $_GET['fv_notice'] ) ) ) ) );
		}
		switch ( $view ) {
			case 'meeting':
				self::view_meeting( absint( $_GET['id'] ?? 0 ) );
				break;
			case 'ballot':
				FV_Admin_Agenda::view_editor( absint( $_GET['meeting'] ?? 0 ), absint( $_GET['id'] ?? 0 ), absint( $_GET['parent'] ?? 0 ) );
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
			default:
				self::view_list();
		}
		echo '</div>';
	}

	/* ================================================================== */
	/* Views                                                               */
	/* ================================================================== */

	private static function view_list() {
		$types = FV_DB::meeting_types();
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Meetings', 'formal-voting' ) . '</h1>';
		echo ' <a class="page-title-action" href="#fv-new">' . esc_html__( 'Add meeting', 'formal-voting' ) . '</a><hr class="wp-header-end">';

		$meetings = FV_DB::meetings();
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Meeting', 'formal-voting' ) . '</th><th>' . esc_html__( 'Type', 'formal-voting' ) . '</th><th>' . esc_html__( 'Date', 'formal-voting' ) . '</th><th>' . esc_html__( 'Voters', 'formal-voting' ) . '</th><th>' . esc_html__( 'Agenda items', 'formal-voting' ) . '</th></tr></thead><tbody>';
		if ( ! $meetings ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No meetings yet. Create one below.', 'formal-voting' ) . '</td></tr>';
		}
		foreach ( $meetings as $m ) {
			$ballots = FV_DB::ballots( $m->id );
			$open    = count( array_filter( $ballots, function ( $b ) { return 'open' === $b->status; } ) );
			printf(
				'<tr><td><strong><a href="%s">%s</a></strong></td><td>%s</td><td>%s</td><td>%d</td><td>%d%s</td></tr>',
				esc_url( self::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ),
				esc_html( $m->title ),
				esc_html( $types[ $m->meeting_type ] ?? $m->meeting_type ),
				esc_html( $m->meeting_date ? mysql2date( get_option( 'date_format' ), $m->meeting_date ) : '—' ),
				count( FV_DB::voters( $m->id ) ),
				count( $ballots ),
				$open ? ' <span class="fv-badge fv-badge-open">' . esc_html( sprintf( __( '%d open', 'formal-voting' ), $open ) ) . '</span>' : ''
			);
		}
		echo '</tbody></table>';

		echo '<h2 id="fv-new">' . esc_html__( 'Add meeting', 'formal-voting' ) . '</h2>';
		self::meeting_form( null );
	}

	private static function meeting_form( $m ) {
		self::form_open( 'save_meeting', array( 'id' => $m ? $m->id : 0 ) );
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th><label for="fv_t">%s</label></th><td><input required class="regular-text" id="fv_t" name="title" value="%s"></td></tr>', esc_html__( 'Title (English)', 'formal-voting' ), esc_attr( $m ? $m->title : '' ) );
		printf( '<tr><th><label for="fv_tf">%s</label></th><td><input class="regular-text" id="fv_tf" name="title_fr" lang="fr" value="%s"></td></tr>', esc_html__( 'Titre (français)', 'formal-voting' ), esc_attr( $m && isset( $m->title_fr ) ? $m->title_fr : '' ) );
		echo '<tr><th>' . esc_html__( 'Type', 'formal-voting' ) . '</th><td><select name="meeting_type">';
		foreach ( FV_DB::meeting_types() as $k => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $m ? $m->meeting_type : 'agm', $k, false ), esc_html( $label ) );
		}
		echo '</select></td></tr>';
		printf( '<tr><th>%s</th><td><input type="date" name="meeting_date" value="%s"></td></tr>', esc_html__( 'Date', 'formal-voting' ), esc_attr( $m ? $m->meeting_date : '' ) );
		echo '<tr><th>' . esc_html__( 'Voting page', 'formal-voting' ) . '</th><td>';
		wp_dropdown_pages( array( 'name' => 'vote_page_id', 'selected' => $m ? (int) $m->vote_page_id : 0, 'show_option_none' => __( '— Select the page with the voting shortcode —', 'formal-voting' ), 'option_none_value' => 0 ) );
		echo '<p class="description">' . esc_html__( 'Invitation emails link to this page. Put the shortcode shown on the meeting screen on it.', 'formal-voting' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Weighted votes', 'formal-voting' ) . '</th><td><p class="description">' . esc_html( self::class_rule_text() ) . ' ' . esc_html__( 'Each Branch casts its votes as one block. Applies to ballots set to "Weighted by Member class"; equal ballots count one vote per voter.', 'formal-voting' ) . '</p></td></tr>';
		printf( '<tr><th>%s</th><td><textarea name="description" rows="3" class="large-text">%s</textarea></td></tr>', esc_html__( 'Notes', 'formal-voting' ), esc_textarea( $m ? $m->description : '' ) );
		echo '</tbody></table>';
		submit_button( $m ? __( 'Save meeting', 'formal-voting' ) : __( 'Create meeting', 'formal-voting' ) );
		echo '</form>';
	}

	private static function view_meeting( $id ) {
		global $wpdb;
		$m = FV_DB::meeting( $id );
		if ( ! $m ) {
			echo '<p>' . esc_html__( 'Meeting not found.', 'formal-voting' ) . '</p>';
			return;
		}
		FV_Voting::apply_schedule( $m->id );
		$voters    = FV_DB::voters( $m->id );
		$provinces = FV_DB::provinces( $m->id );
		$ballots   = FV_DB::ballots( $m->id );
		$locked    = self::roll_locked( $m->id );

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::url() ), esc_html__( 'All meetings', 'formal-voting' ) );
		echo '<h1>' . esc_html( $m->title ) . '</h1>';
		echo '<div class="fv-shortcode">' . esc_html__( 'Voting page shortcode:', 'formal-voting' ) . ' <code>[formal_voting meeting="' . (int) $m->id . '"]</code>';
		if ( $m->vote_page_id ) {
			printf( ' &middot; <a href="%s" target="_blank">%s</a>', esc_url( get_permalink( $m->vote_page_id ) ), esc_html__( 'View voting page', 'formal-voting' ) );
		} else {
			echo ' &middot; <strong>' . esc_html__( 'Select a voting page below before sending invitations.', 'formal-voting' ) . '</strong>';
		}
		echo '</div>';

		FV_Admin_Agenda::render_agenda( $m, $voters );

		/* ---------- Voter roll ---------- */
		echo '<h2>' . esc_html__( 'Voter roll', 'formal-voting' ) . ' <span class="count">(' . count( $voters ) . ')</span></h2>';
		if ( $locked ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The voter roll and provincial weights are locked while a ballot is open, so weights cannot shift mid-vote.', 'formal-voting' ) . '</p></div>';
		}

		echo '<div class="fv-cols"><div>';
		echo '<h3>' . esc_html__( 'Send voting links by email', 'formal-voting' ) . '</h3>';
		self::form_open( 'send_invites', array( 'meeting_id' => $m->id ) );
		echo '<p><select name="who">';
		echo '<option value="uninvited">' . esc_html__( 'Voters not yet invited', 'formal-voting' ) . '</option>';
		echo '<option value="pending">' . esc_html__( 'Voters who have not voted on every open vote', 'formal-voting' ) . '</option>';
		echo '<option value="all">' . esc_html__( 'All voters', 'formal-voting' ) . '</option>';
		echo '</select> ';
		submit_button( __( 'Send links', 'formal-voting' ), 'secondary', 'submit', false, $m->vote_page_id ? array( 'onclick' => "return confirm('" . esc_js( __( 'Email voting links now?', 'formal-voting' ) ) . "');" ) : array( 'disabled' => 'disabled' ) );
		echo '</p><p class="description">' . esc_html__( 'Each voter gets a private link valid for 72 hours. Voters can also request a fresh link themselves on the voting page.', 'formal-voting' ) . '</p></form>';

		echo '<h3>' . esc_html__( 'Export voters (CSV)', 'formal-voting' ) . '</h3>';
		printf(
			'<p><a class="button" href="%s">%s</a></p><p class="description">%s</p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_export_voters&meeting_id=' . $m->id ), 'fv_export_voters' ) ),
			esc_html( sprintf( _n( 'Download %d voter', 'Download all %d voters', count( $voters ), 'formal-voting' ), count( $voters ) ) ),
			esc_html__( 'The first three columns (email, name, province) match the import format, so the file can be edited and imported again, or used for a later meeting.', 'formal-voting' )
		);

		echo '<h3>' . esc_html__( 'Import voters (CSV)', 'formal-voting' ) . '</h3>';
		self::form_open( 'import_voters', array( 'meeting_id' => $m->id ), 'enctype="multipart/form-data"' );
		echo '<p class="description">' . esc_html__( 'Columns: email, name, province. A header row is detected automatically. Province is the Branch code, e.g. ON, QC, BC; leave it blank for people who vote only on equal ballots (e.g. directors).', 'formal-voting' ) . '</p>';
		echo '<p><input type="file" name="csv" accept=".csv,text/csv"></p>';
		echo '<p>' . esc_html__( 'or paste:', 'formal-voting' ) . '<br><textarea name="csv_text" rows="5" class="large-text code" placeholder="jane@example.org,Jane Doe,ON"></textarea></p>';
		echo '<p><label><input type="checkbox" name="replace" value="1"> ' . esc_html__( 'Replace the whole roll (only allowed before any votes are cast)', 'formal-voting' ) . '</label></p>';
		submit_button( __( 'Import', 'formal-voting' ), 'secondary', 'submit', false, $locked ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form>';

		echo '<h3>' . esc_html__( 'Add one voter', 'formal-voting' ) . '</h3>';
		self::form_open( 'add_voter', array( 'meeting_id' => $m->id ) );
		echo '<p><input type="email" name="email" required placeholder="email"> <input name="name" placeholder="' . esc_attr__( 'Name', 'formal-voting' ) . '"> <input name="province" size="4" placeholder="ON"> ';
		submit_button( __( 'Add', 'formal-voting' ), 'secondary', 'submit', false, $locked ? array( 'disabled' => 'disabled' ) : array() );
		echo '</p></form>';
		echo '</div>';

		/* ---------- Provinces ---------- */
		echo '<div><h3>' . esc_html__( 'Branches and Member class (for weighted ballots)', 'formal-voting' ) . '</h3>';
		echo '<p class="description">' . esc_html( self::class_rule_text() ) . ' ' . esc_html__( 'Enter paid registered Registrants as validated at December 31 of the preceding year.', 'formal-voting' ) . '</p>';
		self::form_open( 'save_provinces', array( 'meeting_id' => $m->id ) );
		echo '<table class="widefat striped fv-prov"><thead><tr><th>' . esc_html__( 'Code', 'formal-voting' ) . '</th><th>' . esc_html__( 'Branch', 'formal-voting' ) . '</th><th>' . esc_html__( 'Registrants', 'formal-voting' ) . '</th><th>' . esc_html__( 'Class', 'formal-voting' ) . '</th><th>' . esc_html__( 'Votes', 'formal-voting' ) . '</th><th>' . esc_html__( 'Delegates', 'formal-voting' ) . '</th></tr></thead><tbody>';
		$counts = array();
		foreach ( $voters as $v ) {
			$counts[ $v->province ] = ( $counts[ $v->province ] ?? 0 ) + 1;
		}
		$rows          = $provinces;
		$rows['__new'] = (object) array( 'code' => '', 'name' => '', 'members' => '' );
		$total_votes   = 0;
		foreach ( $rows as $key => $p ) {
			$new = '__new' === $key;
			$c   = $counts[ $p->code ] ?? 0;
			$cls = $new ? null : FV_Weights::class_for( $p->members );
			if ( $cls && $c ) {
				$total_votes += $cls['votes'];
			}
			printf(
				'<tr%8$s><td><input name="prov[%1$s][code]" value="%2$s" size="4" %6$s></td><td><input name="prov[%1$s][name]" value="%3$s"></td><td><input type="number" min="0" name="prov[%1$s][members]" value="%4$s" style="width:90px"></td><td>%7$s</td><td>%9$s</td><td>%5$s</td></tr>',
				esc_attr( $key ),
				esc_attr( $p->code ),
				esc_attr( $p->name ),
				esc_attr( $p->members ),
				$new ? '' : ( $c ? (int) $c : '<span class="description">' . esc_html__( 'none', 'formal-voting' ) . '</span>' ),
				$new ? 'placeholder="' . esc_attr__( 'new', 'formal-voting' ) . '"' : 'readonly',
				$cls ? esc_html( $cls['class'] ) : '',
				( ! $new && ! $c ) ? ' class="fv-muted"' : '',
				$cls ? (int) $cls['votes'] : ''
			);
		}
		echo '</tbody></table><p class="description">';
		/* translators: %d: votes */
		echo esc_html( sprintf( __( 'Total votes available on weighted ballots: %d (Branches with at least one registered delegate). Clear a name to remove a Branch.', 'formal-voting' ), $total_votes ) );
		echo '</p>';
		submit_button( __( 'Save registrant numbers', 'formal-voting' ), 'secondary', 'submit', true, $locked ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form></div></div>';

		/* ---------- Voter list ---------- */
		$voted_ids = array_flip( array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			'SELECT DISTINCT p.voter_id FROM ' . FV_DB::t( 'participation' ) . ' p JOIN ' . FV_DB::t( 'ballots' ) . ' b ON b.id = p.ballot_id WHERE b.meeting_id = %d',
			$m->id
		) ) ) );
		echo '<table class="widefat striped fv-voters"><thead><tr><th>' . esc_html__( 'Email', 'formal-voting' ) . '</th><th>' . esc_html__( 'Name', 'formal-voting' ) . '</th><th>' . esc_html__( 'Branch', 'formal-voting' ) . '</th><th>' . esc_html__( 'Last link sent', 'formal-voting' ) . '</th><th>' . esc_html__( 'Actions', 'formal-voting' ) . '</th></tr></thead><tbody>';
		if ( ! $voters ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No voters yet.', 'formal-voting' ) . '</td></tr>';
		}
		foreach ( $voters as $v ) {
			$has_voted = isset( $voted_ids[ (int) $v->id ] );
			echo '<tr><td>' . esc_html( $v->email ) . ( $has_voted ? ' <span class="fv-badge" title="' . esc_attr__( 'Has voted at least once', 'formal-voting' ) . '">' . esc_html__( 'voted', 'formal-voting' ) . '</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( $v->name ) . '</td><td>' . esc_html( $v->province ? $v->province : '—' ) . '</td>';
			echo '<td>' . esc_html( FV_DB::local( $v->invited_at ) ) . '</td><td class="fv-actions">';
			printf( '<a class="button button-small" href="%s">%s</a> ', esc_url( self::url( array( 'view' => 'voter', 'id' => $v->id ) ) ), esc_html__( 'Edit', 'formal-voting' ) );
			self::form_open( 'resend_link', array( 'voter_id' => $v->id ), 'class="fv-inline"' );
			printf(
				'<button class="button button-small" %s>%s</button></form> ',
				$m->vote_page_id ? '' : 'disabled title="' . esc_attr__( 'Choose a voting page in the meeting settings first', 'formal-voting' ) . '"',
				esc_html__( 'Resend link', 'formal-voting' )
			);
			if ( $has_voted ) {
				echo '<button class="button-link" disabled title="' . esc_attr__( 'Voters who have voted stay on the roll so the record is complete.', 'formal-voting' ) . '">' . esc_html__( 'Remove', 'formal-voting' ) . '</button>';
			} elseif ( $locked ) {
				echo '<button class="button-link" disabled title="' . esc_attr__( 'Voters cannot be removed while a ballot is open.', 'formal-voting' ) . '">' . esc_html__( 'Remove', 'formal-voting' ) . '</button>';
			} else {
				self::form_open( 'delete_voter', array( 'voter_id' => $v->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( sprintf( __( 'Remove %s from the voter roll? Their voting link will stop working.', 'formal-voting' ), $v->email ) ) . '\');"' );
				echo '<button class="button-link fv-danger">' . esc_html__( 'Remove', 'formal-voting' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		/* ---------- Meeting settings ---------- */
		echo '<h2>' . esc_html__( 'Meeting settings', 'formal-voting' ) . '</h2>';
		self::meeting_form( $m );
		self::form_open( 'delete_meeting', array( 'id' => $m->id ), 'onsubmit="return confirm(\'' . esc_js( __( 'Permanently delete this meeting, its voter roll, ballots and all stored votes? Saved PDF records are kept on disk.', 'formal-voting' ) ) . '\');"' );
		submit_button( __( 'Delete meeting', 'formal-voting' ), 'delete', 'submit', false, $locked ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form>';
	}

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

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ), esc_html( $m->title ) );
		echo '<h1>' . esc_html__( 'Edit voter', 'formal-voting' ) . '</h1>';
		self::form_open( 'save_voter', array( 'voter_id' => $v->id ) );
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th><label for="fv_ve">%s</label></th><td><input type="email" required class="regular-text" id="fv_ve" name="email" value="%s"><p class="description">%s</p></td></tr>', esc_html__( 'Email', 'formal-voting' ), esc_attr( $v->email ), esc_html__( 'Changing the email cancels any voting links already sent to the old address.', 'formal-voting' ) );
		printf( '<tr><th><label for="fv_vn">%s</label></th><td><input class="regular-text" id="fv_vn" name="name" value="%s"></td></tr>', esc_html__( 'Name', 'formal-voting' ), esc_attr( $v->name ) );
		echo '<tr><th><label for="fv_vp">' . esc_html__( 'Branch', 'formal-voting' ) . '</label></th><td>';
		echo '<select id="fv_vp" name="province" ' . ( $branch_ro ? 'disabled' : '' ) . '><option value="">' . esc_html__( '— None (equal ballots only) —', 'formal-voting' ) . '</option>';
		foreach ( $provinces as $code => $p ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $code ), selected( $v->province, $code, false ), esc_html( $code . ' — ' . $p->name ) );
		}
		echo '</select>';
		if ( $has_voted ) {
			echo '<p class="description">' . esc_html__( 'This voter has already voted, so their Branch cannot be changed.', 'formal-voting' ) . '</p>';
		} elseif ( $locked ) {
			echo '<p class="description">' . esc_html__( 'The Branch cannot be changed while a ballot is open.', 'formal-voting' ) . '</p>';
		}
		echo '</td></tr>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="send_link" value="1" %s> %s</label></td></tr>', esc_html__( 'Voting link', 'formal-voting' ), disabled( ! $m->vote_page_id, true, false ), esc_html__( 'Email a new voting link after saving', 'formal-voting' ) );
		echo '</tbody></table>';
		submit_button( __( 'Save voter', 'formal-voting' ) );
		echo '</form>';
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
		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ), esc_html( $m->title ) );
		echo '<h1>' . esc_html( $b->title ) . ' ' . self::status_badge( $b->status ) . '</h1>'; // phpcs:ignore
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

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ), esc_html( $m->title ) );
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
			$units    = $is_block ? count( $branches ) : count( $voters );
			$pct      = $units ? round( 100 * $n / $units ) : 0;
			echo '<div class="fv-sum-card"><div class="fv-sum-title">' . esc_html( $b->title ) . ' ' . self::status_badge( $b->status ) . '</div>'; // phpcs:ignore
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
				$missing = array_fill( 0, count( $voters ) - $n, 1 );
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
			echo '<th>' . esc_html( $b->title ) . ( FV_Weights::is_block( $b ) ? '<br><span class="description">' . esc_html__( 'Branch block vote', 'formal-voting' ) . '</span>' : '' ) . '</th>';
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

	public static function do_save_meeting() {
		global $wpdb;
		self::guard( 'save_meeting' );
		$id   = absint( $_POST['id'] ?? 0 );
		$type = sanitize_key( $_POST['meeting_type'] ?? 'agm' );
		$date = sanitize_text_field( wp_unslash( $_POST['meeting_date'] ?? '' ) );
		$data = array(
			'title'        => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
			'title_fr'     => sanitize_text_field( wp_unslash( $_POST['title_fr'] ?? '' ) ),
			'meeting_type' => array_key_exists( $type, FV_DB::meeting_types() ) ? $type : 'agm',
			'meeting_date' => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : null,
			'description'  => sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) ),
			'vote_page_id' => absint( $_POST['vote_page_id'] ?? 0 ) ? absint( $_POST['vote_page_id'] ) : null,
		);
		if ( '' === $data['title'] ) {
			self::back( $id ? array( 'view' => 'meeting', 'id' => $id ) : array(), __( 'Title is required.', 'formal-voting' ), 'error' );
		}
		if ( $id ) {
			$wpdb->update( FV_DB::t( 'meetings' ), $data, array( 'id' => $id ) );
		} else {
			$data['created_at']   = FV_DB::now();
			$wpdb->insert( FV_DB::t( 'meetings' ), $data );
			$id = (int) $wpdb->insert_id;
			foreach ( FV_DB::default_provinces() as $code => $name ) {
				$wpdb->insert( FV_DB::t( 'provinces' ), array( 'meeting_id' => $id, 'code' => $code, 'name' => $name, 'members' => 0 ) );
			}
			FV_DB::audit( 'meeting_created', $data['title'], $id );
		}
		self::back( array( 'view' => 'meeting', 'id' => $id ), __( 'Meeting saved.', 'formal-voting' ) );
	}

	public static function do_delete_meeting() {
		global $wpdb;
		self::guard( 'delete_meeting' );
		$id = absint( $_POST['id'] ?? 0 );
		if ( self::roll_locked( $id ) ) {
			self::back( array( 'view' => 'meeting', 'id' => $id ), __( 'Close all open ballots first.', 'formal-voting' ), 'error' );
		}
		$ballot_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'ballots' ) . ' WHERE meeting_id = %d', $id ) );
		foreach ( $ballot_ids as $bid ) {
			FV_Attachments::delete_for_item( $bid );
			foreach ( array( 'participation', 'votes', 'secret_votes' ) as $t ) {
				$wpdb->delete( FV_DB::t( $t ), array( 'ballot_id' => $bid ) );
			}
		}
		$voter_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'voters' ) . ' WHERE meeting_id = %d', $id ) );
		foreach ( $voter_ids as $vid ) {
			FV_Auth::revoke_voter( $vid );
		}
		foreach ( array( 'ballots', 'voters', 'provinces' ) as $t ) {
			$wpdb->delete( FV_DB::t( $t ), array( 'meeting_id' => $id ) );
		}
		$wpdb->delete( FV_DB::t( 'meetings' ), array( 'id' => $id ) );
		FV_DB::audit( 'meeting_deleted', '', $id );
		self::back( array(), __( 'Meeting deleted.', 'formal-voting' ) );
	}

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

	private static function upsert_voter( $mid, $email, $name, $province ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return false;
		}
		$province = substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $province ) ), 0, 10 );
		$data     = array(
			'meeting_id'      => $mid,
			'email'           => $email,
			'name'            => sanitize_text_field( $name ),
			'province'        => $province,
		);
		$existing = FV_DB::voter_by_email( $mid, $email );
		if ( $existing ) {
			$wpdb->update( FV_DB::t( 'voters' ), $data, array( 'id' => $existing->id ) );
		} else {
			$wpdb->insert( FV_DB::t( 'voters' ), $data );
		}
		if ( $province && ! isset( FV_DB::provinces( $mid )[ $province ] ) ) {
			$wpdb->insert( FV_DB::t( 'provinces' ), array( 'meeting_id' => $mid, 'code' => $province, 'name' => $province, 'members' => 0 ) );
		}
		return true;
	}

	public static function do_import_voters() {
		global $wpdb;
		self::guard( 'import_voters' );
		$mid = absint( $_POST['meeting_id'] ?? 0 );
		$back = array( 'view' => 'meeting', 'id' => $mid );
		if ( self::roll_locked( $mid ) ) {
			self::back( $back, __( 'Locked while a ballot is open.', 'formal-voting' ), 'error' );
		}
		$text = '';
		if ( ! empty( $_FILES['csv']['tmp_name'] ) && is_uploaded_file( $_FILES['csv']['tmp_name'] ) ) {
			$text = file_get_contents( $_FILES['csv']['tmp_name'] ); // phpcs:ignore
		} elseif ( ! empty( $_POST['csv_text'] ) ) {
			$text = wp_unslash( $_POST['csv_text'] ); // Parsed and sanitized per field below.
		}
		$text = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		if ( '' === trim( $text ) ) {
			self::back( $back, __( 'Nothing to import.', 'formal-voting' ), 'error' );
		}

		if ( ! empty( $_POST['replace'] ) ) {
			$has_votes = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . FV_DB::t( 'participation' ) . ' p JOIN ' . FV_DB::t( 'ballots' ) . ' b ON b.id = p.ballot_id WHERE b.meeting_id = %d', $mid ) );
			if ( $has_votes ) {
				self::back( $back, __( 'Votes have already been cast, so the roll cannot be replaced. Import without "replace" to add or update voters.', 'formal-voting' ), 'error' );
			}
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'voters' ) . ' WHERE meeting_id = %d', $mid ) ) as $vid ) {
				FV_Auth::revoke_voter( $vid );
			}
			$wpdb->delete( FV_DB::t( 'voters' ), array( 'meeting_id' => $mid ) );
		}

		$ok = 0;
		$bad = 0;
		$delim = ( substr_count( strtok( $text, "\n" ), ';' ) > substr_count( strtok( $text, "\n" ), ',' ) ) ? ';' : ',';
		foreach ( preg_split( "/\r\n|\n|\r/", $text ) as $i => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cols = array_map( 'trim', str_getcsv( $line, $delim ) );
			if ( 0 === $i && ! is_email( $cols[0] ?? '' ) && false !== stripos( $cols[0] ?? '', 'mail' ) ) {
				continue; // Header row.
			}
			if ( self::upsert_voter( $mid, $cols[0] ?? '', $cols[1] ?? '', $cols[2] ?? '' ) ) {
				$ok++;
			} else {
				$bad++;
			}
		}
		FV_DB::audit( 'voters_imported', "ok=$ok bad=$bad", $mid );
		/* translators: 1: imported 2: skipped */
		self::back( $back, sprintf( __( 'Imported %1$d voters. Skipped %2$d invalid rows.', 'formal-voting' ), $ok, $bad ), $bad ? 'error' : 'success' );
	}

	public static function do_add_voter() {
		self::guard( 'add_voter' );
		$mid  = absint( $_POST['meeting_id'] ?? 0 );
		$back = array( 'view' => 'meeting', 'id' => $mid );
		if ( self::roll_locked( $mid ) ) {
			self::back( $back, __( 'Locked while a ballot is open.', 'formal-voting' ), 'error' );
		}
		$ok = self::upsert_voter( $mid, wp_unslash( $_POST['email'] ?? '' ), wp_unslash( $_POST['name'] ?? '' ), wp_unslash( $_POST['province'] ?? '' ) );
		self::back( $back, $ok ? __( 'Voter saved.', 'formal-voting' ) : __( 'Invalid email address.', 'formal-voting' ), $ok ? 'success' : 'error' );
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
		if ( ! $m->vote_page_id || ! get_permalink( $m->vote_page_id ) ) {
			return new WP_Error( 'fv_page', __( 'Choose a voting page in the meeting settings first.', 'formal-voting' ) );
		}
		$ok = FV_Auth::send_link( $v, $m, get_permalink( $m->vote_page_id ), FV_Auth::LINK_TTL_INVITE, true );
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

	public static function do_delete_voter() {
		global $wpdb;
		self::guard( 'delete_voter' );
		$v = FV_DB::voter( absint( $_POST['voter_id'] ?? 0 ) );
		if ( ! $v ) {
			self::back( array(), __( 'Voter not found.', 'formal-voting' ), 'error' );
		}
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
		if ( ! $m || ! $m->vote_page_id ) {
			self::back( $m ? array( 'view' => 'meeting', 'id' => $m->id ) : array(), __( 'Select a voting page in the meeting settings first.', 'formal-voting' ), 'error' );
		}
		$who  = sanitize_key( $_POST['who'] ?? 'uninvited' );
		$url  = get_permalink( $m->vote_page_id );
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
	private static function set_order( $mid, $ids ) {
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
		if ( ! current_user_can( self::cap() ) || ! check_ajax_referer( 'fv_reorder', '_wpnonce', false ) ) {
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
				handle:'.fv-handle', axis:'y', cursor:'grabbing', placeholder:'fv-sort-placeholder',
				helper:function(e,tr){ var $o=tr.children(), $h=tr.clone(); $h.children().each(function(i){ $(this).width($o.eq(i).width()); }); return $h; },
				start:function(e,ui){ ui.placeholder.html('<td colspan="'+ui.item.children().length+'">&nbsp;</td>'); },
				update:function(){
					renumber();
					$st.removeClass('fv-err').text(<?php echo wp_json_encode( __( 'Saving…', 'formal-voting' ) ); ?>);
					$.post(ajaxurl,{action:'fv_reorder',meeting:<?php echo (int) $mid; ?>,order:$tb.children('tr').map(function(){return $(this).data('id');}).get().join(','),_wpnonce:<?php echo wp_json_encode( wp_create_nonce( 'fv_reorder' ) ); ?>})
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
		$to_item = 'item' === ( $_POST['back'] ?? '' );
		$back    = $to_item ? array( 'view' => 'item', 'id' => $b->id ) : array( 'view' => 'meeting', 'id' => $b->meeting_id );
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
			case 'finalize':
				$r = FV_Voting::finalize( $b );
				$msg = 'secret' === $b->secrecy ? __( 'Result declared. Individual ballots have been destroyed and the PDF record created.', 'formal-voting' ) : __( 'Result declared and PDF record created.', 'formal-voting' );
				$back = $to_item ? $back : array( 'view' => 'results', 'id' => $b->id );
				break;
			case 'delete':
				$kids = FV_DB::children( $b->id );
				if ( 'draft' !== $b->status || array_filter( $kids, function ( $c ) { return 'draft' !== $c->status; } ) ) {
					$r = new WP_Error( 'x', __( 'Only items whose vote has not been opened (and whose amendments have not been voted on) can be deleted.', 'formal-voting' ) );
				} else {
					foreach ( $kids as $c ) {
						FV_Attachments::delete_for_item( $c->id );
						$wpdb->delete( FV_DB::t( 'ballots' ), array( 'id' => $c->id ) );
					}
					FV_Attachments::delete_for_item( $b->id );
					$wpdb->delete( FV_DB::t( 'ballots' ), array( 'id' => $b->id ) );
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
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( '', 403 );
		}
		check_admin_referer( 'fv_download_record' );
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
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( '', 403 );
		}
		check_admin_referer( 'fv_export_voters' );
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
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( '', 403 );
		}
		check_admin_referer( 'fv_export_turnout' );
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
