<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin: committees (details, terms of reference, members and their sign-in accounts),
 * and each meeting's settings, status and attendance.
 */
class FV_Admin_Committees {

	public static function init() {
		foreach ( array( 'save_committee', 'delete_committee', 'save_member', 'save_members', 'delete_member', 'import_members', 'member_account', 'member_reset', 'save_meeting', 'delete_meeting', 'meeting_status', 'add_guest', 'toggle_present', 'all_present', 'email_agenda' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
		add_action( 'wp_ajax_fv_attendance', array( __CLASS__, 'ajax_attendance' ) );
		add_action( 'admin_post_fv_export_emails', array( __CLASS__, 'do_export_emails' ) );
	}

	/** Site administrators only (in the dashboard or on the website). */
	private static function can_export() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Click Name, Branch or Role to sort the members table (again to reverse); ties fall back to name.
	 * The choice is remembered in this browser. (No "&&" in here: the website's text filter would mangle it.)
	 */
	private static function members_sort_script( $cid ) {
		?>
<script>
(function(){
	var t=document.getElementById('fv-members-<?php echo (int) $cid; ?>'); if(!t){return;}
	var tb=t.tBodies[0], key='fv_msort_<?php echo (int) $cid; ?>';
	function val(r,k){ return k==='role' ? ('0'+r.getAttribute('data-role')) : (r.getAttribute('data-'+k)||''); }
	function apply(k,dir){
		var rows=Array.prototype.slice.call(tb.rows);
		rows.sort(function(a,b){
			var x=val(a,k), y=val(b,k);
			if(k==='branch'||k==='title'){ if(!x){ if(y){return 1;} } else if(!y){ return -1; } }
			var c=x.localeCompare(y);
			if(c===0){ c=val(a,'name').localeCompare(val(b,'name')); }
			return dir*c;
		});
		rows.forEach(function(r){ tb.appendChild(r); });
		t.querySelectorAll('th[aria-sort]').forEach(function(th){
			var b=th.querySelector('.fv-sort'), on=(b.getAttribute('data-sort')===k);
			th.setAttribute('aria-sort', on ? (dir>0?'ascending':'descending') : 'none');
			th.querySelector('.fv-sort-ind').textContent = on ? (dir>0?' ▲':' ▼') : '';
		});
		try{ localStorage.setItem(key, k+':'+dir); }catch(e){}
	}
	t.querySelectorAll('.fv-sort').forEach(function(b){
		b.addEventListener('click',function(){
			var th=b.parentNode, k=b.getAttribute('data-sort');
			apply(k, th.getAttribute('aria-sort')==='ascending' ? -1 : 1);
		});
	});
	var saved=null; try{ saved=localStorage.getItem(key); }catch(e){}
	if(saved){ var p=saved.split(':'); apply(p[0], parseInt(p[1],10)||1); }
})();
</script>
		<?php
	}

	/** "Email list" box on the committee screen: copy-paste addresses and a CSV download. */
	private static function email_export_box( $c, $members ) {
		if ( ! self::can_export() || ! $members ) {
			return;
		}
		$list = array();
		foreach ( $members as $mem ) {
			if ( is_email( $mem->email ) ) {
				$name   = trim( str_replace( array( '"', '<', '>', ',', ';' ), ' ', (string) $mem->name ) );
				$list[] = $name ? '"' . $name . '" <' . $mem->email . '>' : $mem->email;
			}
		}
		echo '<details class="fv-panel fv-email-export"><summary><strong>' . esc_html__( 'Email list', 'formal-voting' ) . '</strong> <span class="description">(' . esc_html__( 'administrators only', 'formal-voting' ) . ')</span></summary>';
		echo '<p class="description">' . esc_html__( 'All members of this committee, ready to paste into the To or Bcc field of an email. Use Bcc to keep addresses private.', 'formal-voting' ) . '</p>';
		echo '<textarea readonly rows="4" class="large-text code" id="fv-email-list" onclick="this.select()">' . esc_textarea( implode( '; ', $list ) ) . '</textarea>';
		echo '<p><button type="button" class="button" onclick="var t=document.getElementById(\'fv-email-list\');t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}this.textContent=\'' . esc_js( __( 'Copied', 'formal-voting' ) ) . '\';">' . esc_html__( 'Copy addresses', 'formal-voting' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_export_emails&committee_id=' . (int) $c->id ), 'fv_export_emails_' . (int) $c->id ) ) . '">' . esc_html__( 'Download CSV (name, email, role, branch)', 'formal-voting' ) . '</a></p></details>';
	}

	public static function do_export_emails() {
		$cid = absint( $_GET['committee_id'] ?? 0 );
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'fv_export_emails_' . $cid ) ) {
			wp_die( esc_html__( 'Only site administrators can export the email list.', 'formal-voting' ), 403 );
		}
		$c = FV_Committees::get( $cid );
		if ( ! $c ) {
			wp_die( esc_html__( 'Committee not found.', 'formal-voting' ), 404 );
		}
		FV_DB::audit( 'members_exported', $c->name );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $c->name . ' - members ' . wp_date( 'Y-m-d' ) ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // Excel reads UTF-8 (accents) correctly with a BOM.
		fputcsv( $out, array( 'Name', 'Email', 'Role', 'Branch', 'Title', 'Term ends' ) );
		foreach ( FV_Committees::members( $cid ) as $mem ) {
			$row = array( $mem->name, $mem->email, FV_Committees::role_label( $mem->role ), $mem->province, (string) ( $mem->title ?? '' ), (string) $mem->term_ends );
			// Keep spreadsheet formulas out of the file.
			$row = array_map( function ( $v ) {
				$v = (string) $v;
				return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
			}, $row );
			fputcsv( $out, $row );
		}
		fclose( $out );
		exit;
	}

	private static function curl( $id ) {
		return FV_Admin::url( array( 'view' => 'committee', 'id' => $id ) );
	}

	private static function murl( $id ) {
		return FV_Admin::url( array( 'view' => 'meeting', 'id' => $id ) );
	}

	public static function status_label( $status ) {
		$l = array( 'scheduled' => __( 'Scheduled', 'formal-voting' ), 'in_progress' => __( 'In progress', 'formal-voting' ), 'adjourned' => __( 'Adjourned', 'formal-voting' ) );
		return $l[ $status ] ?? $status;
	}

	private static function when( $m ) {
		return $m->starts_at ? FV_DB::local( $m->starts_at ) : ( $m->meeting_date ? ( FV_I18n::screens_in_french() ? FV_I18n::date( $m->meeting_date . ' 12:00:00', 'fr' ) : mysql2date( get_option( 'date_format' ), $m->meeting_date ) ) : '—' );
	}

	/* ================================================================== */
	/* Committee list                                                      */
	/* ================================================================== */

	public static function view_list() {
		$list = FV_Perm::editable_committees();
		if ( FV_Admin::$front ) {
			// On the website the other screens are main tabs: only the screen's own action stays by the title.
			echo '<div class="fv-titlebar"><h1>' . esc_html__( 'All committees', 'formal-voting' ) . '</h1>';
			if ( FV_Perm::can_create_committee() ) {
				echo '<a class="bcu-btn bcu-btn-primary" href="#fv-new">+ ' . esc_html__( 'Add committee', 'formal-voting' ) . '</a>';
			}
			echo '</div>';
		} else {
			echo '<h1 class="wp-heading-inline">' . esc_html__( 'Committees', 'formal-voting' ) . '</h1>';
		}
		if ( ! FV_Admin::$front && FV_Perm::can_create_committee() && ! FV_Perm::is_admin() ) {
			echo ' <a class="page-title-action" href="#fv-new">' . esc_html__( 'Add committee', 'formal-voting' ) . '</a>';
			echo ' <a class="page-title-action" href="' . esc_url( FV_Admin::url( array( 'view' => 'overview' ) ) ) . '">&#128202; ' . esc_html__( 'Committees dashboard', 'formal-voting' ) . '</a>';
		}
		if ( ! FV_Admin::$front && FV_Perm::is_admin() ) {
			echo ' <a class="page-title-action" href="#fv-new">' . esc_html__( 'Add committee', 'formal-voting' ) . '</a>';
			echo ' <a class="page-title-action" href="' . esc_url( FV_Admin::url( array( 'view' => 'provadmins' ) ) ) . '">' . esc_html__( 'Provincial administrators', 'formal-voting' ) . '</a>';
			echo ' <a class="page-title-action" href="' . esc_url( FV_Admin::url( array( 'view' => 'overview' ) ) ) . '">&#128202; ' . esc_html__( 'Committees dashboard', 'formal-voting' ) . '</a>';
			if ( ! FV_Admin::$front && FV_Site_Admin::url() ) {
				echo ' <a class="page-title-action" href="' . esc_url( FV_Site_Admin::url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open on the website', 'formal-voting' ) . ' &#8599;</a>';
			}
			if ( FV_Calendar::bc() ) {
				echo ' <a class="page-title-action" href="' . esc_url( FV_Calendar::bc_url() ) . '">' . esc_html__( 'Calendar', 'formal-voting' ) . '</a>';
			}
			if ( ! FV_Calendar::bc() || FV_Calendar::enabled() ) {
				echo ' <a class="page-title-action" href="' . esc_url( FV_Admin::url( array( 'view' => 'calendar' ) ) ) . '">' . esc_html__( 'Events Calendar', 'formal-voting' ) . '</a>';
			}
			echo ' <a class="page-title-action" href="' . esc_url( FV_Admin::url( array( 'view' => 'cards' ) ) ) . '">' . esc_html__( 'Membership cards', 'formal-voting' ) . '</a>';
			echo ' <a class="page-title-action" href="' . esc_url( FV_Admin::url( array( 'view' => 'translation' ) ) ) . '">' . esc_html( FV_Translate::enabled() ? __( 'Translation settings', 'formal-voting' ) : __( 'Set up automatic translation', 'formal-voting' ) ) . '</a>';
		}
		echo '<hr class="wp-header-end">';
		if ( FV_Perm::is_prov_admin() && ! FV_Perm::is_admin() ) {
			echo '<p class="description">' . esc_html( sprintf( __( 'You are the provincial administrator for: %s.', 'formal-voting' ), implode( ', ', array_map( array( 'FV_Provinces', 'name' ), FV_Perm::prov_codes() ) ) ) ) . '</p>';
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Committee', 'formal-voting' ) . '</th><th>' . esc_html__( 'Province', 'formal-voting' ) . '</th><th>' . esc_html__( 'Access', 'formal-voting' ) . '</th><th>' . esc_html__( 'Members', 'formal-voting' ) . '</th><th>' . esc_html__( 'Meetings', 'formal-voting' ) . '</th><th>' . esc_html__( 'Page', 'formal-voting' ) . '</th></tr></thead><tbody>';
		if ( ! $list ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No committees yet.', 'formal-voting' ) . '</td></tr>';
		}
		foreach ( $list as $c ) {
			printf(
				'<tr><td><strong><a href="%s">%s</a></strong>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%s</td></tr>',
				esc_url( self::curl( $c->id ) ),
				esc_html( FV_Committees::name( $c, FV_I18n::screen_lang() ) ),
				$c->name_fr ? '<br>' . FV_DB::other_title( $c->name, $c->name_fr ) : '',
				esc_html( '' === (string) ( $c->province ?? '' ) ? __( 'National', 'formal-voting' ) : FV_Provinces::name( $c->province ) ),
				'open' === $c->visibility ? '<span class="fv-badge fv-badge-open">' . esc_html__( 'Open', 'formal-voting' ) . '</span>' : '<span class="fv-badge">' . esc_html__( 'Closed', 'formal-voting' ) . '</span>',
				count( FV_Committees::members( $c->id ) ),
				count( FV_Committees::meetings( $c->id ) ),
				$c->page_id ? '<a href="' . esc_url( get_permalink( $c->page_id ) ) . '" target="_blank">' . esc_html__( 'View', 'formal-voting' ) . '</a>' : '—'
			);
		}
		echo '</tbody></table>';
		if ( FV_Perm::can_create_committee() ) {
			echo '<h2 id="fv-new">' . esc_html__( 'Add committee', 'formal-voting' ) . '</h2>';
			self::committee_form( null );
		}
	}

	private static function committee_form( $c ) {
		FV_Admin::form_open( 'save_committee', array( 'committee_id' => $c ? $c->id : 0 ) );
		echo '<table class="form-table fv-ballot-form"><tbody>';
		echo '<tr><th></th><td class="fv-langhead"><span>English</span><span>Français</span></td></tr>';
		printf( '<tr><th>%s</th><td class="fv-bi"><input required name="name" value="%s"><input name="name_fr" lang="fr" value="%s"></td></tr>', esc_html__( 'Name', 'formal-voting' ), esc_attr( $c ? $c->name : '' ), esc_attr( $c ? $c->name_fr : '' ) );
		echo '<tr><th>' . esc_html__( 'Province', 'formal-voting' ) . '</th><td>' . FV_Provinces::committee_select( $c ? (string) ( $c->province ?? '' ) : '' ) . '<p class="description">' . esc_html__( 'Whose committee this is. Provincial administrators of that province can run it. Members can come from any province.', 'formal-voting' ) . '</p></td></tr>'; // phpcs:ignore -- escaped in committee_select().
		echo '<tr><th>' . esc_html__( 'Access', 'formal-voting' ) . '</th><td>';
		printf( '<label><input type="radio" name="visibility" value="open" %s> <strong>%s</strong> — %s</label><br>', checked( $c && 'open' === $c->visibility, true, false ), esc_html__( 'Open', 'formal-voting' ), esc_html__( 'members list, published agendas, documents, results and minutes are public.', 'formal-voting' ) );
		printf( '<label><input type="radio" name="visibility" value="closed" %s> <strong>%s</strong> — %s</label>', checked( ! $c || 'closed' === $c->visibility, true, false ), esc_html__( 'Closed', 'formal-voting' ), esc_html__( 'the public sees only the terms of reference and minutes approved at a later meeting.', 'formal-voting' ) );
		echo '</td></tr>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="suggestions" value="1" %s> %s</label></td></tr>', esc_html__( 'Agenda suggestions', 'formal-voting' ), checked( ! $c || ! empty( $c->suggestions ), true, false ), esc_html__( 'Members can suggest agenda items from the meeting page (reviewed by the chair or secretary before they are added)', 'formal-voting' ) );
		if ( FV_Cards::available() ) {
			printf( '<tr><th>%s</th><td><label><input type="checkbox" name="card_signin" value="1" %s> %s</label></td></tr>', esc_html__( 'Membership card sign-in', 'formal-voting' ), checked( ! $c || ! empty( $c->card_signin ), true, false ), esc_html__( 'Members can sign in to the committee page and its meetings by scanning their Boxing Canada membership card (current membership, email on this committee\'s or the meeting\'s list)', 'formal-voting' ) );
		}
		printf( '<tr><th>%s</th><td class="fv-bi"><textarea name="description" rows="3">%s</textarea><textarea name="description_fr" lang="fr" rows="3">%s</textarea></td></tr>', esc_html__( 'Description', 'formal-voting' ), esc_textarea( $c ? $c->description : '' ), esc_textarea( $c ? $c->description_fr : '' ) );
		printf( '<tr><th>%s<p class="description">%s</p></th><td class="fv-bi"><textarea name="tor_text" rows="8">%s</textarea><textarea name="tor_text_fr" lang="fr" rows="8">%s</textarea></td></tr>', esc_html__( 'Terms of reference', 'formal-voting' ), esc_html__( 'Always public. You can also attach the document below.', 'formal-voting' ), esc_textarea( $c ? $c->tor_text : '' ), esc_textarea( $c ? $c->tor_text_fr : '' ) );
		echo '<tr><th>' . esc_html__( 'Committee page', 'formal-voting' ) . '</th><td>';
		if ( FV_Perm::is_admin() ) {
			wp_dropdown_pages( array( 'name' => 'page_id', 'selected' => $c ? (int) $c->page_id : 0, 'show_option_none' => __( '— Create a page for this committee —', 'formal-voting' ), 'option_none_value' => 0 ) );
			echo '<p class="description">' . esc_html__( 'Leave on “Create a page” and one is made automatically with the committee on it. Emails link to it.', 'formal-voting' ) . '</p>';
		} elseif ( $c && $c->page_id ) {
			echo '<a href="' . esc_url( get_permalink( $c->page_id ) ) . '" target="_blank">' . esc_html( get_permalink( $c->page_id ) ) . '</a>';
		} else {
			echo '<span class="description">' . esc_html__( 'A page is created automatically for the committee when you save.', 'formal-voting' ) . '</span>';
		}
		echo '</td></tr>';
		echo '</tbody></table>';
		submit_button( $c ? __( 'Save committee', 'formal-voting' ) : __( 'Create committee', 'formal-voting' ) );
		echo '</form>';
	}

	/* ================================================================== */
	/* Committee screen                                                    */
	/* ================================================================== */

	public static function view_committee( $id ) {
		$c = FV_Committees::get( $id );
		if ( ! $c ) {
			echo '<p>' . esc_html__( 'Committee not found.', 'formal-voting' ) . '</p>';
			return;
		}
		$members  = FV_Committees::members( $c->id );
		$meetings = FV_Committees::meetings( $c->id );

		FV_Admin::back_link( esc_url( FV_Admin::url() ), esc_html__( 'All committees', 'formal-voting' ) );
		echo '<h1>' . esc_html( FV_Committees::name( $c, FV_I18n::screen_lang() ) ) . ' ' . ( 'open' === $c->visibility ? '<span class="fv-badge fv-badge-open">' . esc_html__( 'Open', 'formal-voting' ) . '</span>' : '<span class="fv-badge">' . esc_html__( 'Closed', 'formal-voting' ) . '</span>' ) . '</h1>';
		echo '<div class="fv-shortcode">' . esc_html__( 'Committee page shortcode:', 'formal-voting' ) . ' <code>[bc_committee id="' . (int) $c->id . '"]</code>';
		echo $c->page_id ? ' &middot; <a href="' . esc_url( get_permalink( $c->page_id ) ) . '" target="_blank">' . esc_html__( 'View committee page', 'formal-voting' ) . '</a>' : ' &middot; <strong>' . esc_html__( 'Choose the committee page in the settings below.', 'formal-voting' ) . '</strong>';
		echo '</div>';

		/* ---------- Meetings ---------- */
		echo '<h2>' . esc_html__( 'Meetings', 'formal-voting' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Meeting', 'formal-voting' ) . '</th><th>' . esc_html__( 'When', 'formal-voting' ) . '</th><th>' . esc_html__( 'Status', 'formal-voting' ) . '</th><th>' . esc_html__( 'Agenda', 'formal-voting' ) . '</th><th>' . esc_html__( 'Minutes', 'formal-voting' ) . '</th></tr></thead><tbody>';
		if ( ! $meetings ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No meetings yet.', 'formal-voting' ) . '</td></tr>';
		}
		foreach ( $meetings as $m ) {
			printf(
				'<tr><td><strong><a href="%s">%s</a></strong></td><td>%s</td><td>%s</td><td>%s</td><td>%s%s</td></tr>',
				esc_url( self::murl( $m->id ) ),
				esc_html( FV_DB::title( $m ) ),
				esc_html( self::when( $m ) ),
				esc_html( self::status_label( $m->status ) ),
				esc_html( sprintf( _n( '%d item', '%d items', count( FV_DB::agenda( $m->id ) ), 'formal-voting' ), count( FV_DB::agenda( $m->id ) ) ) . ( (int) $m->agenda_published ? '' : ' · ' . __( 'not published', 'formal-voting' ) ) ),
				esc_html( 'approved' === $m->minutes_status ? sprintf( __( 'Approved %s', 'formal-voting' ), FV_DB::local( $m->minutes_approved_at, get_option( 'date_format' ) ) ) : __( 'Draft', 'formal-voting' ) ),
				( ( $pc = FV_Minute_Notes::pending_count( $m->id ) ) ? ' <a class="fv-badge fv-badge-pending" href="' . esc_url( self::murl( $m->id ) . '#fv-mnotes' ) . '">' . esc_html( sprintf( _n( '%d contribution to review', '%d contributions to review', $pc, 'formal-voting' ), $pc ) ) . '</a>' : '' ) . ( ( $sc = FV_Suggestions::pending_count( $m->id ) ) ? ' <a class="fv-badge fv-badge-pending" href="' . esc_url( self::murl( $m->id ) . '#fv-sugg' ) . '">' . esc_html( sprintf( _n( '%d agenda suggestion', '%d agenda suggestions', $sc, 'formal-voting' ), $sc ) ) . '</a>' : '' )
			);
		}
		echo '</tbody></table>';
		echo '<details class="fv-new-meeting"><summary class="button button-primary">' . esc_html__( 'New meeting', 'formal-voting' ) . '</summary>';
		self::meeting_form( null, $c );
		echo '</details>';

		/* ---------- Members ---------- */
		echo '<h2>' . esc_html__( 'Members', 'formal-voting' ) . ' <span class="count">(' . count( $members ) . ')</span></h2>';
		echo '<p class="description">' . esc_html__( 'Chairs and secretaries can manage meetings and agenda items; they sign in with their email and a password (an account is created for them and they receive an email to set the password). Other members can sign in with a private email link, or be given a password account too.', 'formal-voting' ) . '</p>';
		self::email_export_box( $c, $members );
		$sort_th = function ( $key, $label ) {
			return '<th aria-sort="none"><button type="button" class="fv-sort" data-sort="' . esc_attr( $key ) . '" title="' . esc_attr__( 'Sort by this column (click again to reverse)', 'formal-voting' ) . '">' . esc_html( $label ) . '<span class="fv-sort-ind" aria-hidden="true"></span></button></th>';
		};
		echo '<table class="widefat striped fv-members" id="fv-members-' . (int) $c->id . '"><thead><tr>' . $sort_th( 'name', __( 'Name', 'formal-voting' ) ) . '<th>' . esc_html__( 'Email', 'formal-voting' ) . '</th>' . $sort_th( 'branch', __( 'Branch', 'formal-voting' ) ) . $sort_th( 'role', __( 'Role', 'formal-voting' ) ) . $sort_th( 'title', __( 'Title', 'formal-voting' ) ) . $sort_th( 'term', __( 'Term ends', 'formal-voting' ) ) . '<th>' . esc_html__( 'Account and sign-in', 'formal-voting' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $members ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No members yet.', 'formal-voting' ) . '</td></tr>';
		}
		$role_rank = array( 'chair' => 1, 'secretary' => 2, 'member' => 3, 'nonvoting' => 4 );
		$fid       = 'fv-members-save-' . (int) $c->id;
		$f         = 'form="' . $fid . '"';
		foreach ( $members as $mem ) {
			$n = 'members[' . (int) $mem->id . ']';
			echo '<tr data-name="' . esc_attr( strtolower( remove_accents( (string) $mem->name ) ) ) . '" data-branch="' . esc_attr( strtoupper( (string) $mem->province ) ) . '" data-role="' . (int) ( $role_rank[ $mem->role ] ?? 9 ) . '" data-title="' . esc_attr( strtolower( remove_accents( (string) ( $mem->title ?? '' ) ) ) ) . '" data-term="' . esc_attr( $mem->term_ends ? $mem->term_ends : '9999-99-99' ) . '">';
			// Every row's fields belong to one form: any Save button saves all members' changes.
			printf( '<td><input %1$s name="%2$s[name]" value="%3$s"></td><td><input %1$s type="email" name="%2$s[email]" value="%4$s" required></td><td><input %1$s name="%2$s[province]" value="%5$s" size="4"></td><td>%6$s</td>', $f, esc_attr( $n ), esc_attr( $mem->name ), esc_attr( $mem->email ), esc_attr( $mem->province ), self::role_select( $mem->role, $f, $n . '[role]' ) ); // phpcs:ignore
			$past = $mem->term_ends && $mem->term_ends < wp_date( 'Y-m-d' );
			printf( '<td><input %1$s name="%2$s[title]" value="%3$s" placeholder="%4$s" class="fv-mem-title"></td><td><input %1$s type="date" name="%2$s[term_ends]" value="%5$s" title="%6$s">%7$s</td>', $f, esc_attr( $n ), esc_attr( (string) ( $mem->title ?? '' ) ), esc_attr__( 'e.g. Vice-President', 'formal-voting' ), esc_attr( (string) $mem->term_ends ), esc_attr__( 'Leave blank for an indefinite term', 'formal-voting' ), $past ? '<br><span class="fv-badge fv-dash-flag-warn">' . esc_html__( 'term ended', 'formal-voting' ) . '</span>' : '' ); // phpcs:ignore
			echo '<td class="fv-acct">';
			$st = FV_Committees::account_status( $mem );
			if ( $st['account'] ) {
				if ( 'set' === $st['password'] ) {
					echo '<span class="fv-acct-state fv-acct-ok">&#10003; ' . esc_html__( 'Password set', 'formal-voting' ) . '</span>';
				} elseif ( 'pending' === $st['password'] ) {
					/* translators: %s date */
					echo '<span class="fv-acct-state fv-acct-wait">&#9203; ' . esc_html__( 'Has not set a password yet', 'formal-voting' ) . '</span><br><span class="description">' . esc_html( sprintf( __( 'Link sent %s', 'formal-voting' ), FV_DB::local( $st['link_sent'] ) ) ) . '</span>';
				} else {
					/* translators: %s date */
					echo '<span class="fv-acct-state fv-acct-bad">&#9888; ' . esc_html__( 'Has not set a password — link expired', 'formal-voting' ) . '</span><br><span class="description">' . esc_html( sprintf( __( 'Link sent %s', 'formal-voting' ), FV_DB::local( $st['link_sent'] ) ) ) . '</span>';
				}
				echo '<br><span class="description">' . esc_html( $st['last_login'] ? sprintf( /* translators: %s date */ __( 'Last signed in %s', 'formal-voting' ), FV_DB::local( $st['last_login'] ) ) : __( 'No password sign-in recorded', 'formal-voting' ) ) . '</span>';
				if ( 'set' === $st['password'] && $st['link_sent'] ) {
					/* translators: %s date */
					echo '<br><span class="description">' . esc_html( sprintf( __( 'Reset link sent %s', 'formal-voting' ), FV_DB::local( $st['link_sent'] ) ) ) . '</span>';
				}
				echo '<br>';
				FV_Admin::form_open( 'member_reset', array( 'member_id' => $mem->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( sprintf( __( 'Email %s a link to set a new password?', 'formal-voting' ), $mem->email ) ) . '\');"' );
				echo '<button class="button-link">' . esc_html( 'set' === $st['password'] ? __( 'Send password reset', 'formal-voting' ) : __( 'Send a new set-password link', 'formal-voting' ) ) . '</button></form>';
			} else {
				echo '<span class="description">' . esc_html__( 'No account (email-link sign-in only)', 'formal-voting' ) . '</span><br>';
				FV_Admin::form_open( 'member_account', array( 'member_id' => $mem->id ), 'class="fv-inline"' );
				echo '<button class="button button-small">' . esc_html__( 'Create account', 'formal-voting' ) . '</button></form>';
			}
			if ( $st['last_link'] ) {
				/* translators: %s date */
				echo '<br><span class="description">' . esc_html( sprintf( __( 'Last used an email sign-in link %s', 'formal-voting' ), FV_DB::local( $st['last_link'] ) ) ) . '</span>';
			}
			echo '</td><td class="fv-actions"><button class="button button-small" ' . $f . ' title="' . esc_attr__( 'Saves the changes to every member in the table', 'formal-voting' ) . '">' . esc_html__( 'Save', 'formal-voting' ) . '</button> '; // phpcs:ignore
			FV_Admin::form_open( 'delete_member', array( 'member_id' => $mem->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Remove this member from the committee? Their WordPress account (if any) is not deleted.', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button-link fv-danger">' . esc_html__( 'Remove', 'formal-voting' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
		if ( $members ) {
			FV_Admin::form_open( 'save_members', array( 'committee_id' => $c->id ), 'id="' . esc_attr( $fid ) . '" class="fv-members-save"' );
			echo '<p class="fv-members-savebar"><button class="button button-primary">' . esc_html__( 'Save all changes', 'formal-voting' ) . '</button> <span class="fv-members-dirty" aria-live="polite"></span></p></form>';
			self::members_dirty_script( $fid );
		}
		if ( count( $members ) > 1 ) {
			self::members_sort_script( (int) $c->id );
		}

		echo '<div class="fv-cols"><div>';
		echo '<h3>' . esc_html__( 'Add a member', 'formal-voting' ) . '</h3>';
		FV_Admin::form_open( 'save_member', array( 'committee_id' => $c->id, 'member_id' => 0 ) );
		echo '<p>' . FV_Provinces::search_input() . '</p><p class="description">' . esc_html__( 'Search people already on a committee, site accounts and Boxing Canada membership records — or type the details yourself. Members can be from any province.', 'formal-voting' ) . '</p>'; // phpcs:ignore -- escaped in search_input().
		echo '<p><input name="name" placeholder="' . esc_attr__( 'Name', 'formal-voting' ) . '"> <input type="email" name="email" required placeholder="email"> <input name="province" size="4" placeholder="' . esc_attr__( 'Branch', 'formal-voting' ) . '"> ' . self::role_select( 'member' ) . '</p>'; // phpcs:ignore
		echo '<p><label>' . esc_html__( 'Title', 'formal-voting' ) . ' <input name="title" placeholder="' . esc_attr__( 'e.g. Vice-President', 'formal-voting' ) . '"></label> <label>' . esc_html__( 'Term ends', 'formal-voting' ) . ' <input type="date" name="term_ends"></label> <span class="description">' . esc_html__( 'Leave the date blank for an indefinite term.', 'formal-voting' ) . '</span></p><p>';
		echo '<button class="button button-primary">' . esc_html__( 'Add', 'formal-voting' ) . '</button></p>';
		echo FV_Cards::available() ? '<p>' . FV_Cards::fill_button( $c->id ) . '</p>' : ''; // phpcs:ignore -- escaped in fill_button().
		echo '</form>';
		echo '</div><div><h3>' . esc_html__( 'Import members (CSV)', 'formal-voting' ) . '</h3>';
		FV_Admin::form_open( 'import_members', array( 'committee_id' => $c->id ), 'enctype="multipart/form-data"' );
		echo '<p class="description">' . esc_html__( 'Columns: email, name, Branch code, role (chair, secretary, member or nonvoting), title, term end date (YYYY-MM-DD, blank = indefinite). Title and term end are optional. Existing members are updated.', 'formal-voting' ) . '</p>';
		echo '<p><input type="file" name="csv" accept=".csv,text/csv"></p><p><textarea name="csv_text" rows="4" class="large-text code" placeholder="jane@example.org,Jane Doe,ON,chair,President,2027-06-30"></textarea></p>';
		echo '<p><button class="button">' . esc_html__( 'Import', 'formal-voting' ) . '</button></p></form></div></div>';

		/* ---------- Projects ---------- */
		FV_Projects::admin_panel( $c );

		/* ---------- Terms of reference documents ---------- */
		echo '<h2>' . esc_html__( 'Terms of reference documents', 'formal-voting' ) . '</h2>';
		FV_Admin_Agenda::attachments_panel( null, $c );

		/* ---------- Settings ---------- */
		echo '<h2>' . esc_html__( 'Committee settings', 'formal-voting' ) . '</h2>';
		self::committee_form( $c );
		if ( FV_Perm::can_admin_committee( $c ) ) {
			FV_Admin::form_open( 'delete_committee', array( 'committee_id' => $c->id ), 'onsubmit="return confirm(\'' . esc_js( __( 'Delete this committee? Only possible when it has no meetings.', 'formal-voting' ) ) . '\');"' );
			submit_button( __( 'Delete committee', 'formal-voting' ), 'delete', 'submit', false, $meetings ? array( 'disabled' => 'disabled' ) : array() );
			echo '</form>';
		}
	}

	private static function role_select( $role, $form_attr = '', $name = 'role' ) {
		$h = '<select name="' . esc_attr( $name ) . '" ' . $form_attr . '>';
		foreach ( FV_Committees::roles() as $k => $l ) {
			if ( 'guest' !== $k ) {
				$h .= '<option value="' . esc_attr( $k ) . '" ' . selected( $role, $k, false ) . '>' . esc_html( $l[ FV_I18n::screens_in_french() ? 'fr' : 'en' ] ) . '</option>';
			}
		}
		return $h . '</select>';
	}

	/* ================================================================== */
	/* Meeting screen                                                      */
	/* ================================================================== */

	public static function meeting_form( $m, $c ) {
		FV_Admin::form_open( 'save_meeting', array( 'id' => $m ? $m->id : 0, 'committee_id' => $c->id ) );
		echo '<table class="form-table fv-ballot-form"><tbody>';
		echo '<tr><th></th><td class="fv-langhead"><span>English</span><span>Français</span></td></tr>';
		printf( '<tr><th>%s</th><td class="fv-bi"><input required name="title" value="%s"><input name="title_fr" lang="fr" value="%s"></td></tr>', esc_html__( 'Title', 'formal-voting' ), esc_attr( $m ? $m->title : '' ), esc_attr( $m ? $m->title_fr : '' ) );
		echo '<tr><th>' . esc_html__( 'Type', 'formal-voting' ) . '</th><td><select name="meeting_type">';
		foreach ( FV_DB::meeting_types() as $k => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $m ? $m->meeting_type : 'committee', $k, false ), esc_html( $label ) );
		}
		echo '</select></td></tr>';
		printf( '<tr><th>%s</th><td><input type="datetime-local" name="starts_at" value="%s"> <span class="description">%s</span></td></tr>', esc_html__( 'Date and time', 'formal-voting' ), esc_attr( $m ? FV_Admin::in_local( $m->starts_at ) : '' ), esc_html( wp_timezone_string() ) );
		printf( '<tr><th>%s</th><td><input type="time" name="ends_time" value="%s"> <span class="description">%s</span></td></tr>', esc_html__( 'Ends at', 'formal-voting' ), esc_attr( $m && $m->ends_at ? get_date_from_gmt( $m->ends_at, 'H:i' ) : '' ), esc_html__( 'Optional; used for the calendar.', 'formal-voting' ) );
		printf( '<tr><th>%s</th><td><input class="regular-text" name="location" value="%s" placeholder="%s"></td></tr>', esc_html__( 'Location', 'formal-voting' ), esc_attr( $m ? $m->location : '' ), esc_attr__( 'e.g. Online (Zoom) / Ottawa', 'formal-voting' ) );
		// Format: a live meeting, or an asynchronous one open over several days.
		$async = $m && ! empty( $m->is_async );
		echo '<tr><th>' . esc_html__( 'Format', 'formal-voting' ) . '</th><td>';
		echo '<label style="display:block;margin:2px 0"><input type="radio" name="is_async" value="0" ' . checked( $async, false, false ) . ' onchange="document.getElementById(\'fv-async-fields\').hidden=true"> ' . esc_html__( 'Live meeting — held at one time, run item by item', 'formal-voting' ) . '</label>';
		echo '<label style="display:block;margin:2px 0"><input type="radio" name="is_async" value="1" ' . checked( $async, true, false ) . ' onchange="document.getElementById(\'fv-async-fields\').hidden=false"> ' . esc_html__( 'Asynchronous — open online over several days; members read, comment and vote whenever suits them', 'formal-voting' ) . '</label>';
		echo '<div id="fv-async-fields" class="fv-async-fields"' . ( $async ? '' : ' hidden' ) . '>';
		echo '<p><label>' . esc_html__( 'Closes at', 'formal-voting' ) . ' <input type="datetime-local" name="async_closes_at" value="' . esc_attr( $m && $m->async_closes_at ? FV_Admin::in_local( $m->async_closes_at ) : '' ) . '"></label> <span class="description">' . esc_html__( 'It opens at the date and time above.', 'formal-voting' ) . '</span></p>';
		echo '<p><label>' . esc_html__( 'Quorum', 'formal-voting' ) . ' <input type="number" name="quorum" min="0" step="1" style="width:80px" value="' . esc_attr( $m ? (int) ( $m->quorum ?? 0 ) : 0 ) . '"></label> <span class="description">' . esc_html__( 'Voting members who must vote on a motion for it to be decided (0 = no quorum rule).', 'formal-voting' ) . '</span></p>';
		echo '<p class="description">' . esc_html__( 'Motions must be moved and seconded beforehand (enter the mover and seconder on each motion). Members can comment on each item but not propose amendments, and can change their vote until the meeting closes. At the close, votes are counted automatically and the meeting is marked closed.', 'formal-voting' ) . '</p></div></td></tr>';
		$am = $m ? FV_Committees::attendance_mode( $m ) : 'auto';
		echo '<tr><th>' . esc_html__( 'Attendance', 'formal-voting' ) . '</th><td>';
		foreach ( array(
			'auto'    => __( 'Automatic — a member is recorded present when they open the meeting page (signed in) while the meeting is in progress', 'formal-voting' ),
			'confirm' => __( 'Members confirm — they click “I’m here” on the meeting page (from 30 minutes before the start)', 'formal-voting' ),
			'manual'  => __( 'Secretary only — attendance is recorded on this screen (or by membership-card check-in)', 'formal-voting' ),
		) as $k => $label ) {
			echo '<label style="display:block;margin:2px 0"><input type="radio" name="attendance_mode" value="' . esc_attr( $k ) . '" ' . checked( $am, $k, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'The chair or secretary can always correct attendance here. Members joining by phone or in person without the page can be marked by hand.', 'formal-voting' ) . '</p></td></tr>';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="presence_required" value="1" %s> %s</label></td></tr>', esc_html__( 'Voting', 'formal-voting' ), checked( ! $m || (int) $m->presence_required, true, false ), esc_html__( 'Only voting members recorded as present can vote', 'formal-voting' ) );
		FV_Calendar::form_row( $m, $c );
		echo '</tbody></table>';
		submit_button( $m ? __( 'Save meeting', 'formal-voting' ) : __( 'Create meeting', 'formal-voting' ) );
		echo '</form>';
	}

	public static function view_meeting( $id ) {
		global $wpdb;
		$m = FV_DB::meeting( $id );
		if ( ! $m ) {
			echo '<p>' . esc_html__( 'Meeting not found.', 'formal-voting' ) . '</p>';
			return;
		}
		$c = FV_Committees::for_meeting( $m );
		FV_Voting::apply_schedule( $m->id );
		if ( 'adjourned' !== $m->status ) {
			FV_Committees::sync_roster( $m );
		}
		$voters    = FV_DB::voters( $m->id );
		$provinces = FV_DB::provinces( $m->id );
		$locked    = FV_Admin::roll_locked( $m->id );

		FV_Admin::back_link( esc_url( $c ? self::curl( $c->id ) : FV_Admin::url() ), esc_html( $c ? FV_Committees::name( $c, FV_I18n::screen_lang() ) : __( 'All committees', 'formal-voting' ) ) );
		echo '<h1>' . esc_html( FV_DB::title( $m ) ) . ' <span class="fv-badge fv-mstatus-' . esc_attr( $m->status ) . '">' . esc_html( self::status_label( $m->status ) ) . '</span></h1>';
		echo '<p class="description">' . esc_html( self::when( $m ) ) . ( $m->location ? ' · ' . FV_Text::links( $m->location ) : '' ) . ( $m->title_fr ? ' · ' . FV_DB::other_title( $m->title, $m->title_fr ) : '' ) . '</p>';

		FV_Calendar::meeting_line( $m );
		FV_Voting::apply_schedule( $m->id );
		$m     = FV_DB::meeting( $m->id );
		$async = FV_Async::is_async( $m );
		echo '<p class="fv-toolbar">';
		$status_btn = function ( $to, $label, $primary = false, $confirm = '' ) use ( $m ) {
			FV_Admin::form_open( 'meeting_status', array( 'meeting_id' => $m->id, 'to' => $to ), 'class="fv-inline"' . ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\');"' : '' ) );
			echo '<button class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form> ';
		};
		if ( $async ) {
			// Opening and closing are on the Asynchronous meeting panel below.
			if ( 'adjourned' === $m->status ) {
				$status_btn( 'in_progress', __( 'Reopen meeting', 'formal-voting' ), false, __( 'Reopen this meeting? Counted votes stay counted; new votes would need to be opened by hand.', 'formal-voting' ) );
			}
		} elseif ( 'scheduled' === $m->status ) {
			$status_btn( 'in_progress', __( 'Start meeting', 'formal-voting' ), true );
		} elseif ( 'in_progress' === $m->status ) {
			echo '<a class="button button-primary" href="#fv-end" onclick="var d=document.querySelector(\'.fv-end-panel\');if(d){d.open=true;}">' . esc_html__( 'End meeting…', 'formal-voting' ) . '</a> ';
		} else {
			$status_btn( 'in_progress', __( 'Reopen meeting', 'formal-voting' ) );
		}
		$status_btn( (int) $m->agenda_published ? 'unpublish' : 'publish', (int) $m->agenda_published ? __( 'Unpublish agenda', 'formal-voting' ) : __( 'Publish agenda', 'formal-voting' ) );
		if ( $c && $c->page_id ) {
			printf( '<a class="button" href="%s" target="_blank">%s</a> ', esc_url( FV_Committees::meeting_url( $m ) ), esc_html__( 'View on committee page', 'formal-voting' ) );
			if ( '' !== ( $pv = FV_Preview::url( $m ) ) ) {
				printf( '<a class="button fv-preview-btn" href="%s" target="_blank" rel="noopener" title="%s">&#128065; %s</a> ', esc_url( $pv ), esc_attr__( 'Opens a new tab showing this meeting as a voting member who is present sees it. Nothing can be clicked there.', 'formal-voting' ), esc_html__( 'View as a voting member', 'formal-voting' ) );
			}
		}
		// Right after "View as a voting member".
		if ( ! FV_Test_Mode::is_on( $m ) ) {
			FV_Test_Mode::admin_meeting_box( $m );
		}
		echo '</p>';
		FV_Async::admin_panel( $m );
		if ( 'in_progress' === $m->status && ! $async ) {
			echo '<div id="fv-end"></div>';
			FV_Specials::end_panel( $m );
		}
		if ( FV_Test_Mode::is_on( $m ) ) {
			FV_Test_Mode::admin_meeting_box( $m );
		}
		echo '<p class="description">' . esc_html( (int) $m->agenda_published
			? ( $c && 'open' === $c->visibility ? __( 'Agenda published: visible to the public on the committee page.', 'formal-voting' ) : __( 'Agenda published: visible to members and invited guests.', 'formal-voting' ) )
			: __( 'Agenda not published yet: only chairs and secretaries see it. Publishing it notifies the committee’s members in the portal, once per meeting.', 'formal-voting' ) ) . ' ' . esc_html( 'approved' === $m->minutes_status ? sprintf( __( 'Minutes approved on %s and published.', 'formal-voting' ), FV_DB::local( $m->minutes_approved_at, get_option( 'date_format' ) ) ) : __( 'Minutes: draft (published when approved at a later meeting).', 'formal-voting' ) ) . '</p>';

		FV_Admin_Agenda::render_agenda( $m, $voters );

		/* ---------- Suggested agenda items ---------- */
		FV_Suggestions::admin_panel( $m );

		/* ---------- Contributions to the minutes ---------- */
		FV_Minute_Notes::admin_panel( $m );

		/* ---------- Attendance ---------- */
		$present = count( array_filter( $voters, function ( $v ) { return (int) $v->present; } ) );
		echo '<h2 id="fv-attendance">' . esc_html__( 'Attendance', 'formal-voting' ) . ' <span class="count">(' . esc_html( sprintf( __( '%1$d of %2$d present', 'formal-voting' ), $present, count( $voters ) ) ) . ')</span></h2>';
		echo '<p class="description">' . esc_html( (int) $m->presence_required ? __( 'Only voting members marked present can vote. Guests and non-voting members never vote.', 'formal-voting' ) : __( 'All voting members can vote, present or not. Guests and non-voting members never vote.', 'formal-voting' ) ) . '</p>';
		if ( $c && $c->page_id ) {
			$mlink = FV_Committees::meeting_url( $m );
			echo '<div class="fv-meeting-link"><strong>' . esc_html__( 'Meeting link — the same for everyone:', 'formal-voting' ) . '</strong> <input type="text" readonly class="regular-text code" id="fv-mlink" value="' . esc_attr( $mlink ) . '" onclick="this.select()"> <button type="button" class="button" onclick="var t=document.getElementById(\'fv-mlink\');t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}this.textContent=\'' . esc_js( __( 'Copied', 'formal-voting' ) ) . '\';">' . esc_html__( 'Copy', 'formal-voting' ) . '</button>';
			echo '<p class="description">' . esc_html( 'open' === $c->visibility
				? __( 'Anyone can read the agenda at this link. People on the list enter their email there and get a 6-digit code to sign in (to vote, move motions, add to the minutes). Put it in the Zoom invitation or an email.', 'formal-voting' )
				: __( 'Safe to share with everyone on the list: it shows nothing until a person enters their email and the 6-digit code emailed to them (or signs in with their password). Anyone not on the list cannot get in. Put it in the Zoom invitation or an email.', 'formal-voting' ) ) . '</p></div>';
		}
		self::email_help( $m, $c );
		echo '<p class="fv-toolbar">';
		FV_Admin::form_open( 'all_present', array( 'meeting_id' => $m->id, 'on' => 1 ), 'class="fv-inline"' );
		echo '<button class="button">' . esc_html__( 'Mark all members present', 'formal-voting' ) . '</button></form> ';
		FV_Admin::form_open( 'send_invites', array( 'meeting_id' => $m->id ), 'class="fv-inline"' );
		echo '<input type="hidden" name="who" value="all"><button class="button" title="' . esc_attr__( 'A personal one-click link for each person, valid 72 hours. See “Which email should I send?” above.', 'formal-voting' ) . '" onclick="return confirm(\'' . esc_js( __( 'Email everyone on this list their private sign-in link for this meeting?', 'formal-voting' ) ) . '\');">' . esc_html__( 'Email sign-in links', 'formal-voting' ) . '</button></form> ';
		if ( $c && $c->page_id ) {
			FV_Admin::form_open( 'email_agenda', array( 'meeting_id' => $m->id ), 'class="fv-inline"' );
			echo '<button class="button" title="' . esc_attr__( 'The same link for everyone, with the agenda and how to sign in. Never expires.', 'formal-voting' ) . '" onclick="return confirm(\'' . esc_js( __( 'Email everyone on this list the meeting link (the same link for everyone, with how to get in)?', 'formal-voting' ) ) . '\');">' . esc_html__( 'Email the meeting link', 'formal-voting' ) . '</button></form>';
		}
		echo ' ';
		FV_Ics::admin_controls( $m );
		echo ' ' . FV_Cards::checkin_button( $m ); // phpcs:ignore -- escaped in checkin_button().
		echo '</p>';
		echo FV_Cards::checkin_log(); // phpcs:ignore
		echo '<table class="widefat striped fv-attendance-table" data-meeting="' . (int) $m->id . '" data-live="' . ( in_array( $m->status, array( 'scheduled', 'in_progress' ), true ) ? 1 : 0 ) . '"><thead><tr><th>' . esc_html__( 'Present', 'formal-voting' ) . '</th><th>' . esc_html__( 'Checked in', 'formal-voting' ) . '</th><th>' . esc_html__( 'Name', 'formal-voting' ) . '</th><th>' . esc_html__( 'Role', 'formal-voting' ) . '</th><th>' . esc_html__( 'Branch', 'formal-voting' ) . '</th><th>' . esc_html__( 'Last link sent', 'formal-voting' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $voters as $v ) {
			echo '<tr data-voter="' . (int) $v->id . '"><td>';
			FV_Admin::form_open( 'toggle_present', array( 'voter_id' => $v->id, 'on' => (int) $v->present ? 0 : 1 ), 'class="fv-inline"' );
			echo '<button class="fv-present-btn' . ( (int) $v->present ? ' is-on' : '' ) . '" aria-pressed="' . ( (int) $v->present ? 'true' : 'false' ) . '" title="' . esc_attr( (int) $v->present ? __( 'Present — click to mark absent', 'formal-voting' ) : __( 'Absent — click to mark present', 'formal-voting' ) ) . '">' . ( (int) $v->present ? '&#10003;' : '&ndash;' ) . '</button></form>';
			echo '</td><td class="fv-checkin-at">' . esc_html( (int) $v->present && $v->present_at ? get_date_from_gmt( $v->present_at, 'g:i a' ) : '' ) . '</td><td><strong>' . esc_html( $v->name ? $v->name : $v->email ) . '</strong><br><span class="description">' . esc_html( $v->email ) . '</span></td>';
			echo '<td>' . esc_html( FV_Committees::role_label( 'guest' === $v->kind ? 'guest' : $v->role ) ) . '</td><td>' . esc_html( $v->province ? $v->province : '—' ) . '</td><td>' . esc_html( FV_DB::local( $v->invited_at ) ) . '</td><td class="fv-actions">';
			FV_Admin::form_open( 'resend_link', array( 'voter_id' => $v->id ), 'class="fv-inline"' );
			echo '<button class="button button-small">' . esc_html__( 'Send link', 'formal-voting' ) . '</button></form> ';
			if ( 'guest' === $v->kind ) {
				FV_Admin::form_open( 'delete_voter', array( 'voter_id' => $v->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Remove this guest?', 'formal-voting' ) ) . '\');"' );
				echo '<button class="button-link fv-danger">' . esc_html__( 'Remove', 'formal-voting' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::attendance_live_script( $m );
		echo '<h3>' . esc_html__( 'Invite a guest', 'formal-voting' ) . '</h3>';
		FV_Admin::form_open( 'add_guest', array( 'meeting_id' => $m->id ) );
		echo '<p><input name="name" placeholder="' . esc_attr__( 'Name', 'formal-voting' ) . '"> <input type="email" name="email" required placeholder="email"> <label><input type="checkbox" name="send" value="1" checked> ' . esc_html__( 'Email them a sign-in link now', 'formal-voting' ) . '</label> <button class="button">' . esc_html__( 'Add guest', 'formal-voting' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Guests can see this meeting\'s agenda and documents (even for a closed committee) but cannot vote. Members are added on the committee screen.', 'formal-voting' ) . '</p></form>';

		/* ---------- Branches ---------- */
		echo '<details class="fv-branches"' . ( array_filter( FV_DB::ballots( $m->id ), function ( $b ) { return 'weighted' === $b->weighting; } ) ? ' open' : '' ) . '><summary><h2 style="display:inline">' . esc_html__( 'Branches and Member class (weighted votes)', 'formal-voting' ) . '</h2></summary>';
		self::provinces_panel( $m, $voters, $provinces, $locked );
		echo '</details>';

		/* ---------- Settings ---------- */
		echo '<h2>' . esc_html__( 'Meeting settings', 'formal-voting' ) . '</h2>';
		self::meeting_form( $m, $c );
		FV_Admin::form_open( 'delete_meeting', array( 'id' => $m->id ), 'onsubmit="return confirm(\'' . esc_js( __( 'Permanently delete this meeting, its agenda and all stored votes? Saved PDF records are kept on disk.', 'formal-voting' ) ) . '\');"' );
		if ( $m->ics_sent_at && $m->starts_at ) {
			echo '<p><label><input type="checkbox" name="ics_cancel" value="1" checked> ' . esc_html__( 'Email a cancellation to the people who were sent the calendar invitation (removes it from their calendars)', 'formal-voting' ) . '</label></p>';
		}
		submit_button( __( 'Delete meeting', 'formal-voting' ), 'delete', 'submit', false, $locked ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form>';
	}

	private static function provinces_panel( $m, $voters, $provinces, $locked ) {
		/* ---------- Provinces ---------- */
		echo '<div class="fv-panel"><h3>' . esc_html__( 'Branches and Member class (for weighted ballots)', 'formal-voting' ) . '</h3>';
		echo '<p class="description">' . esc_html( FV_Admin::class_rule_text() ) . ' ' . esc_html__( 'Enter paid registered Registrants as validated at December 31 of the preceding year.', 'formal-voting' ) . '</p>';
		FV_Admin::form_open( 'save_provinces', array( 'meeting_id' => $m->id ) );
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
				esc_attr( FV_I18n::branch_name( $p, FV_I18n::screen_lang() ) ),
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
		echo '</form></div>';

	}

	/* ================================================================== */
	/* Handlers                                                            */
	/* ================================================================== */

	public static function do_save_committee() {
		global $wpdb;
		$id = absint( $_POST['committee_id'] ?? 0 );
		if ( $id ) {
			FV_Admin::guard( 'save_committee' );
		} else {
			check_admin_referer( 'fv_save_committee' );
			if ( ! FV_Perm::can_create_committee() ) {
				wp_die( esc_html__( 'Only site administrators and provincial administrators can create committees.', 'formal-voting' ), 403 );
			}
		}
		$old  = $id ? FV_Committees::get( $id ) : null;
		$prov = FV_Provinces::allowed_province( wp_unslash( $_POST['province'] ?? '' ) );
		if ( null === $prov || ( $old && ! FV_Perm::is_admin() && ! FV_Perm::can_admin_committee( $old ) && (string) $prov !== (string) $old->province ) ) {
			$prov = $old ? (string) $old->province : null; // Chairs/secretaries can't move a committee to another province.
		}
		if ( null === $prov ) {
			wp_die( esc_html__( 'Choose one of your provinces.', 'formal-voting' ), 403 );
		}
		$t    = function ( $f ) {
			return sanitize_textarea_field( wp_unslash( $_POST[ $f ] ?? '' ) );
		};
		$data = array(
			'name'           => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'name_fr'        => sanitize_text_field( wp_unslash( $_POST['name_fr'] ?? '' ) ),
			'visibility'     => 'open' === ( $_POST['visibility'] ?? '' ) ? 'open' : 'closed',
			'description'    => $t( 'description' ),
			'description_fr' => $t( 'description_fr' ),
			'tor_text'       => wp_kses_post( wp_unslash( $_POST['tor_text'] ?? '' ) ),
			'tor_text_fr'    => wp_kses_post( wp_unslash( $_POST['tor_text_fr'] ?? '' ) ),
			'page_id'        => FV_Perm::is_admin() ? ( absint( $_POST['page_id'] ?? 0 ) ? absint( $_POST['page_id'] ) : null ) : ( $old ? $old->page_id : null ),
			'province'       => $prov,
			'suggestions'    => empty( $_POST['suggestions'] ) ? 0 : 1,
			'card_signin'    => FV_Cards::available() ? ( empty( $_POST['card_signin'] ) ? 0 : 1 ) : ( $id && ( $old = FV_Committees::get( $id ) ) ? (int) ( $old->card_signin ?? 1 ) : 1 ),
		);
		if ( '' === $data['name'] ) {
			FV_Admin::back( $id ? array( 'view' => 'committee', 'id' => $id ) : array(), __( 'A committee needs a name.', 'formal-voting' ), 'error' );
		}
		$data['slug'] = sanitize_title( $data['name'] );
		if ( $id ) {
			$wpdb->update( FV_DB::t( 'committees' ), $data, array( 'id' => $id ) );
		} else {
			$data['created_at'] = FV_DB::now();
			$wpdb->insert( FV_DB::t( 'committees' ), $data );
			$id = (int) $wpdb->insert_id;
		}
		if ( empty( $data['page_id'] ) || ! get_post_status( (int) $data['page_id'] ) ) {
			// Every committee gets its website page (where members sign in, see meetings and vote).
			$page = wp_insert_post( array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => $data['name'],
				'post_name'      => sanitize_title( $data['name'] ),
				'post_content'   => '<!-- wp:shortcode -->[bc_committee id="' . (int) $id . '"]<!-- /wp:shortcode -->',
				'comment_status' => 'closed',
			) );
			if ( $page && ! is_wp_error( $page ) ) {
				$wpdb->update( FV_DB::t( 'committees' ), array( 'page_id' => (int) $page ), array( 'id' => $id ) );
			}
		}
		FV_DB::audit( 'committee_saved', $data['name'] );
		FV_Admin::back( array( 'view' => 'committee', 'id' => $id ), __( 'Committee saved.', 'formal-voting' ) );
	}

	public static function do_delete_committee() {
		global $wpdb;
		check_admin_referer( 'fv_delete_committee' );
		$id = absint( $_POST['committee_id'] ?? 0 );
		if ( ! FV_Perm::can_admin_committee( $id ) ) {
			wp_die( '', 403 );
		}
		if ( FV_Committees::meetings( $id ) ) {
			FV_Admin::back( array( 'view' => 'committee', 'id' => $id ), __( 'Delete the committee\'s meetings first.', 'formal-voting' ), 'error' );
		}
		foreach ( FV_Attachments::for_committee( $id ) as $a ) {
			FV_Attachments::delete( $a );
		}
		$wpdb->delete( FV_DB::t( 'members' ), array( 'committee_id' => $id ) );
		$wpdb->delete( FV_DB::t( 'committees' ), array( 'id' => $id ) );
		FV_Admin::back( array(), __( 'Committee deleted.', 'formal-voting' ) );
	}

	public static function do_save_member() {
		FV_Admin::guard( 'save_member' );
		$cid = absint( $_POST['committee_id'] ?? 0 );
		$mid = absint( $_POST['member_id'] ?? 0 );
		if ( $mid ) {
			$mem = FV_Committees::member( $mid );
			if ( ! $mem || (int) $mem->committee_id !== $cid ) {
				FV_Admin::back( array( 'view' => 'committee', 'id' => $cid ), __( 'Member not found.', 'formal-voting' ), 'error' );
			}
		}
		$role = sanitize_key( $_POST['role'] ?? 'member' );
		$r    = FV_Committees::save_member( $cid, wp_unslash( $_POST['email'] ?? '' ), wp_unslash( $_POST['name'] ?? '' ), wp_unslash( $_POST['province'] ?? '' ), $role, $mid, array( 'title' => wp_unslash( $_POST['title'] ?? '' ), 'term_ends' => wp_unslash( $_POST['term_ends'] ?? '' ) ) );
		if ( is_wp_error( $r ) ) {
			FV_Admin::back( array( 'view' => 'committee', 'id' => $cid ), $r->get_error_message(), 'error' );
		}
		$msg = __( 'Member saved.', 'formal-voting' );
		$mem = FV_Committees::member( $r );
		if ( in_array( $mem->role, array( 'chair', 'secretary' ), true ) && ! ( $mem->user_id && get_user_by( 'id', $mem->user_id ) ) ) {
			$acc = FV_Committees::ensure_account( $mem );
			$msg .= ' ' . ( is_wp_error( $acc ) ? $acc->get_error_message() : sprintf( __( 'A password sign-in was created; %s has been emailed a link to set their password.', 'formal-voting' ), $mem->email ) );
		}
		FV_DB::audit( 'member_saved', $mem->email . ' (' . $mem->role . ')' );
		FV_Admin::back( array( 'view' => 'committee', 'id' => $cid ), $msg );
	}

	/** Attendance for the live refresh of the meeting screen. */
	public static function ajax_attendance() {
		$m = FV_DB::meeting( absint( $_GET['meeting_id'] ?? 0 ) );
		if ( ! $m || ! check_ajax_referer( 'fv_att_' . $m->id, 'nonce', false ) || ! FV_Perm::can_edit( (int) $m->committee_id ) ) {
			wp_send_json_error( null, 403 );
		}
		$out = array();
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			$out[ (int) $v->id ] = array( (int) $v->present, (int) $v->present && $v->present_at ? get_date_from_gmt( $v->present_at, 'g:i a' ) : '' );
		}
		wp_send_json_success( $out );
	}

	/** Every 10 s while the meeting is scheduled or running: tick people as they check themselves in. */
	private static function attendance_live_script( $m ) {
		?>
<script>
(function(){
	var t=document.querySelector('.fv-attendance-table[data-live="1"]'); if(!t){return;}
	var mid=t.getAttribute('data-meeting'), nonce=<?php echo wp_json_encode( wp_create_nonce( 'fv_att_' . (int) $m->id ) ); ?>;
	var url=<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>+'?action=fv_attendance&meeting_id='+mid+'&nonce='+nonce;
	var cnt=document.querySelector('#fv-attendance .count');
	function tick(){
		if(document.hidden){return;}
		fetch(url,{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
			if(!j.success){return;}
			var n=0, all=0;
			Object.keys(j.data).forEach(function(id){
				var row=t.querySelector('tr[data-voter="'+id+'"]'); all++; if(j.data[id][0]){n++;}
				if(!row){return;}
				var b=row.querySelector('.fv-present-btn'), on=!!j.data[id][0], was=b.classList.contains('is-on');
				row.querySelector('.fv-checkin-at').textContent=j.data[id][1];
				if(on!==was){
					b.classList.toggle('is-on',on); b.setAttribute('aria-pressed',on?'true':'false'); b.innerHTML=on?'&#10003;':'&ndash;';
					var f=b.form, h=f?f.querySelector('input[name="on"]'):null; if(h){h.value=on?0:1;}
					row.classList.add('fv-just-in'); setTimeout(function(){row.classList.remove('fv-just-in');},4000);
				}
			});
			if(cnt){cnt.textContent='('+<?php echo wp_json_encode( __( '%1$d of %2$d present', 'formal-voting' ) ); ?>.replace('%1$d',n).replace('%2$d',all)+')';}
		}).catch(function(){});
	}
	setInterval(tick,10000);
})();
</script>
		<?php
	}

	/** "Which email should I send?" — what each of the attendance emails does, above the buttons. */
	private static function email_help( $m, $c ) {
		$items = array(
			array(
				__( 'Email sign-in links', 'formal-voting' ),
				__( 'Each person gets their own private link. One click signs them straight into this meeting — no password, no code. The link works for 72 hours and only for that person, so it must not be forwarded.', 'formal-voting' ),
				__( 'Best a day or two before the meeting, or for anyone who is having trouble getting in. Send it again if it has expired.', 'formal-voting' ),
			),
		);
		if ( $c && $c->page_id ) {
			$items[] = array(
				__( 'Email the meeting link', 'formal-voting' ),
				__( 'Everyone gets the same link, with the agenda and simple instructions. To sign in, a person enters their email on the page and types the 6-digit code that is emailed to them (or uses their password if they have one). The link never expires and is safe to forward: nobody who is not on this list can get in.', 'formal-voting' ),
				__( 'Best when the agenda is published — and the link to put in the Zoom/Teams invitation.', 'formal-voting' ),
			);
		}
		$items[] = array(
			__( 'Send calendar invitation', 'formal-voting' ),
			__( 'Each person gets a calendar invitation (.ics) that Outlook, Gmail and Apple Calendar add to their calendar, with the meeting link inside. If you later change the date, time or place, the button becomes “Send updated invitation”, which moves the existing event in their calendars instead of adding a second one. Deleting the meeting can send a cancellation.', 'formal-voting' ),
			__( 'Best as soon as the date and time are set. “People not yet invited” sends only to those added since.', 'formal-voting' ),
		);
		echo '<details class="fv-email-help"><summary>' . esc_html__( 'Which email should I send?', 'formal-voting' ) . '</summary><dl>';
		foreach ( $items as $it ) {
			echo '<dt>' . esc_html( $it[0] ) . '</dt><dd>' . esc_html( $it[1] ) . '<br><em>' . esc_html( $it[2] ) . '</em></dd>';
		}
		echo '</dl><p class="description">' . esc_html__( 'All three go to everyone on the attendance list below (members and guests), one email each, in English and French. A usual sequence: calendar invitation when the meeting is scheduled → meeting link when the agenda is published → sign-in links the day before, or to anyone stuck.', 'formal-voting' ) . '</p></details>';
	}

	/** Save every row of the members table at once (only rows that changed are written). */
	public static function do_save_members() {
		FV_Admin::guard( 'save_members' );
		$cid   = absint( $_POST['committee_id'] ?? 0 );
		$back  = array( 'view' => 'committee', 'id' => $cid );
		$rows  = isset( $_POST['members'] ) && is_array( $_POST['members'] ) ? wp_unslash( $_POST['members'] ) : array(); // phpcs:ignore -- each field sanitized in save_member().
		$saved = 0;
		$errs  = array();
		$notes = array();
		foreach ( $rows as $mid => $r ) {
			$mem = FV_Committees::member( absint( $mid ) );
			if ( ! $mem || (int) $mem->committee_id !== $cid || ! is_array( $r ) ) {
				continue;
			}
			$new = array(
				'name'      => sanitize_text_field( (string) ( $r['name'] ?? '' ) ),
				'email'     => strtolower( sanitize_email( (string) ( $r['email'] ?? '' ) ) ),
				'province'  => substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $r['province'] ?? '' ) ) ), 0, 10 ),
				'role'      => sanitize_key( (string) ( $r['role'] ?? $mem->role ) ),
				'title'     => mb_substr( sanitize_text_field( (string) ( $r['title'] ?? '' ) ), 0, 190 ),
				'term_ends' => (string) FV_Committees::parse_date( $r['term_ends'] ?? '' ),
			);
			$old = array( 'name' => (string) $mem->name, 'email' => (string) $mem->email, 'province' => (string) $mem->province, 'role' => (string) $mem->role, 'title' => (string) ( $mem->title ?? '' ), 'term_ends' => (string) $mem->term_ends );
			if ( $new === $old ) {
				continue;
			}
			$res = FV_Committees::save_member( $cid, $new['email'], $new['name'], $new['province'], $new['role'], $mem->id, array( 'title' => $new['title'], 'term_ends' => $new['term_ends'] ) );
			if ( is_wp_error( $res ) ) {
				$errs[] = ( $mem->name ? $mem->name : $mem->email ) . ': ' . $res->get_error_message();
				continue;
			}
			$saved++;
			$m2 = FV_Committees::member( $res );
			FV_DB::audit( 'member_saved', $m2->email . ' (' . $m2->role . ')' );
			if ( in_array( $m2->role, array( 'chair', 'secretary' ), true ) && ! ( $m2->user_id && get_user_by( 'id', $m2->user_id ) ) ) {
				$acc     = FV_Committees::ensure_account( $m2 );
				$notes[] = is_wp_error( $acc ) ? $acc->get_error_message() : sprintf( __( 'A password sign-in was created; %s has been emailed a link to set their password.', 'formal-voting' ), $m2->email );
			}
		}
		/* translators: %d: number of members */
		$msg = $saved ? sprintf( _n( '%d member saved.', '%d members saved.', $saved, 'formal-voting' ), $saved ) : ( $errs ? '' : __( 'No changes to save.', 'formal-voting' ) );
		$msg = trim( $msg . ' ' . implode( ' ', $notes ) . ( $errs ? ' ' . __( 'Not saved:', 'formal-voting' ) . ' ' . implode( '; ', $errs ) : '' ) );
		FV_Admin::back( $back, $msg, $errs ? 'error' : 'success' );
	}

	/** Highlight edited rows, count unsaved changes, and warn before leaving the page with changes unsaved. */
	private static function members_dirty_script( $fid ) {
		?>
<script>
(function(){
	var form=document.getElementById(<?php echo wp_json_encode( $fid ); ?>); if(!form){return;}
	var fields=Array.prototype.slice.call(document.querySelectorAll('[form="'+form.id+'"]')).filter(function(e){return e.name;});
	var out=form.querySelector('.fv-members-dirty'), submitting=false;
	function changed(e){ return e.tagName==='SELECT' ? !e.options[e.selectedIndex].defaultSelected : e.value!==e.defaultValue; }
	function update(){
		var rows=[];
		fields.forEach(function(e){ var tr=e.closest('tr'), c=changed(e); e.classList.toggle('fv-changed',c); if(c){ if(rows.indexOf(tr)<0){rows.push(tr);} } });
		Array.prototype.forEach.call(document.querySelectorAll('tr.fv-row-changed'),function(tr){ if(rows.indexOf(tr)<0){tr.classList.remove('fv-row-changed');} });
		rows.forEach(function(tr){ tr.classList.add('fv-row-changed'); });
		out.textContent = rows.length ? (rows.length===1 ? <?php echo wp_json_encode( __( '1 member has unsaved changes', 'formal-voting' ) ); ?> : <?php echo wp_json_encode( __( '%d members have unsaved changes', 'formal-voting' ) ); ?>.replace('%d',rows.length)) : '';
		form.classList.toggle('is-dirty', rows.length>0);
		return rows.length;
	}
	fields.forEach(function(e){ e.addEventListener('input',update); e.addEventListener('change',update); });
	form.addEventListener('submit',function(){ submitting=true; });
	window.addEventListener('beforeunload',function(ev){ if(!submitting){ if(update()){ ev.preventDefault(); ev.returnValue=''; } } });
})();
</script>
		<?php
	}

	public static function do_member_account() {
		FV_Admin::guard( 'member_account' );
		$mem = FV_Committees::member( absint( $_POST['member_id'] ?? 0 ) );
		if ( ! $mem ) {
			FV_Admin::back( array(), __( 'Member not found.', 'formal-voting' ), 'error' );
		}
		$r = FV_Committees::ensure_account( $mem );
		FV_Admin::back( array( 'view' => 'committee', 'id' => $mem->committee_id ), is_wp_error( $r ) ? $r->get_error_message() : sprintf( __( 'Account ready; %s has been emailed a link to set their password.', 'formal-voting' ), $mem->email ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_member_reset() {
		FV_Admin::guard( 'member_reset' );
		$mem  = FV_Committees::member( absint( $_POST['member_id'] ?? 0 ) );
		$user = $mem && $mem->user_id ? get_user_by( 'id', (int) $mem->user_id ) : null;
		if ( ! $user ) {
			FV_Admin::back( array(), __( 'This member has no account.', 'formal-voting' ), 'error' );
		}
		$r = retrieve_password( $user->user_login );
		FV_DB::audit( 'member_password_reset_sent', $user->user_email, 0 );
		/* translators: %s email */
		FV_Admin::back( array( 'view' => 'committee', 'id' => $mem->committee_id ), is_wp_error( $r ) ? $r->get_error_message() : sprintf( __( 'A password link has been emailed to %s. It is valid for 24 hours.', 'formal-voting' ), $user->user_email ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_delete_member() {
		FV_Admin::guard( 'delete_member' );
		$mem = FV_Committees::member( absint( $_POST['member_id'] ?? 0 ) );
		if ( ! $mem ) {
			FV_Admin::back( array(), __( 'Member not found.', 'formal-voting' ), 'error' );
		}
		if ( ! FV_Perm::is_admin() && FV_Perm::user_member( $mem->committee_id ) && (int) FV_Perm::user_member( $mem->committee_id )->id === (int) $mem->id ) {
			FV_Admin::back( array( 'view' => 'committee', 'id' => $mem->committee_id ), __( 'You cannot remove yourself. Ask another chair or secretary, or a site administrator.', 'formal-voting' ), 'error' );
		}
		FV_Committees::remove_member( $mem );
		FV_DB::audit( 'member_removed', $mem->email );
		FV_Admin::back( array( 'view' => 'committee', 'id' => $mem->committee_id ), __( 'Member removed.', 'formal-voting' ) );
	}

	public static function do_import_members() {
		FV_Admin::guard( 'import_members' );
		$cid  = absint( $_POST['committee_id'] ?? 0 );
		$text = '';
		if ( ! empty( $_FILES['csv']['tmp_name'] ) && is_uploaded_file( $_FILES['csv']['tmp_name'] ) ) {
			$text = file_get_contents( $_FILES['csv']['tmp_name'] ); // phpcs:ignore
		} elseif ( ! empty( $_POST['csv_text'] ) ) {
			$text = wp_unslash( $_POST['csv_text'] ); // Parsed and sanitized per field.
		}
		$text = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		$ok   = 0;
		$bad  = 0;
		$first = strtok( $text, "\n" );
		$delim = substr_count( (string) $first, ';' ) > substr_count( (string) $first, ',' ) ? ';' : ',';
		foreach ( preg_split( "/\r\n|\n|\r/", $text ) as $i => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cols = array_map( 'trim', str_getcsv( $line, $delim ) );
			if ( 0 === $i && ! is_email( $cols[0] ?? '' ) && false !== stripos( $cols[0] ?? '', 'mail' ) ) {
				continue;
			}
			$role = strtolower( $cols[3] ?? 'member' );
			$role = array( 'président' => 'chair', 'presidence' => 'chair', 'secrétaire' => 'secretary', 'non-voting' => 'nonvoting' )[ $role ] ?? $role;
			$extra = array();
			if ( isset( $cols[4] ) ) {
				$extra['title'] = $cols[4];
			}
			if ( isset( $cols[5] ) ) {
				$extra['term_ends'] = $cols[5];
			}
			$r    = FV_Committees::save_member( $cid, $cols[0] ?? '', $cols[1] ?? '', $cols[2] ?? '', $role, 0, $extra );
			is_wp_error( $r ) ? $bad++ : $ok++;
			if ( ! is_wp_error( $r ) ) {
				$mem = FV_Committees::member( $r );
				if ( in_array( $mem->role, array( 'chair', 'secretary' ), true ) && ! $mem->user_id ) {
					FV_Committees::ensure_account( $mem );
				}
			}
		}
		/* translators: 1 ok 2 bad */
		FV_Admin::back( array( 'view' => 'committee', 'id' => $cid ), sprintf( __( 'Imported %1$d members. Skipped %2$d invalid rows.', 'formal-voting' ), $ok, $bad ), $bad ? 'error' : 'success' );
	}

	public static function do_save_meeting() {
		global $wpdb;
		FV_Admin::guard( 'save_meeting' );
		$id   = absint( $_POST['id'] ?? 0 );
		$cid  = absint( $_POST['committee_id'] ?? 0 );
		$c    = FV_Committees::get( $cid );
		if ( ! $c ) {
			FV_Admin::back( array(), __( 'Committee not found.', 'formal-voting' ), 'error' );
		}
		if ( $id ) {
			$existing = FV_DB::meeting( $id );
			if ( ! $existing || (int) $existing->committee_id !== $cid ) {
				FV_Admin::back( array( 'view' => 'committee', 'id' => $cid ), __( 'Meeting not found.', 'formal-voting' ), 'error' );
			}
		}
		$type   = sanitize_key( $_POST['meeting_type'] ?? 'committee' );
		$starts = FV_Admin::to_utc( sanitize_text_field( wp_unslash( $_POST['starts_at'] ?? '' ) ) );
		$data   = array(
			'committee_id'      => $cid,
			'title'             => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
			'title_fr'          => sanitize_text_field( wp_unslash( $_POST['title_fr'] ?? '' ) ),
			'meeting_type'      => array_key_exists( $type, FV_DB::meeting_types() ) ? $type : 'committee',
			'starts_at'         => $starts,
			'meeting_date'      => $starts ? get_date_from_gmt( $starts, 'Y-m-d' ) : null,
			'location'          => sanitize_text_field( wp_unslash( $_POST['location'] ?? '' ) ),
			'presence_required' => empty( $_POST['presence_required'] ) ? 0 : 1,
			'attendance_mode'   => in_array( $_POST['attendance_mode'] ?? '', array( 'auto', 'confirm', 'manual' ), true ) ? sanitize_key( $_POST['attendance_mode'] ) : 'auto',
			'is_async'          => empty( $_POST['is_async'] ) ? 0 : 1,
			'quorum'            => max( 0, (int) ( $_POST['quorum'] ?? 0 ) ),
		);
		$closes = FV_Admin::to_utc( sanitize_text_field( wp_unslash( $_POST['async_closes_at'] ?? '' ) ) );
		$data['async_closes_at'] = $closes ? $closes : null;
		if ( $data['is_async'] && ( ! $starts || ! $closes || $closes <= $starts ) ) {
			FV_Admin::back( $id ? array( 'view' => 'meeting', 'id' => $id ) : array( 'view' => 'committee', 'id' => $cid ), __( 'An asynchronous meeting needs an opening date and time and a later closing time.', 'formal-voting' ), 'error' );
		}
		if ( $id && $data['is_async'] && $closes ) {
			// A changed closing time also moves the closing time of the votes already open.
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . FV_DB::t( 'ballots' ) . " SET closes_at = %s WHERE meeting_id = %d AND status = 'open'", $closes, $id ) ); // phpcs:ignore
		}
		$end_time = preg_match( '/^\d{2}:\d{2}$/', (string) ( $_POST['ends_time'] ?? '' ) ) ? $_POST['ends_time'] : '';
		$data['ends_at'] = ( $starts && $end_time ) ? FV_Admin::to_utc( get_date_from_gmt( $starts, 'Y-m-d' ) . 'T' . $end_time ) : null;
		if ( isset( $_POST['calendar'] ) || FV_Calendar::enabled() || FV_Calendar::bc() ) {
			$data['calendar'] = empty( $_POST['calendar'] ) ? 0 : 1;
		}
		if ( '' === $data['title'] ) {
			FV_Admin::back( array( 'view' => 'committee', 'id' => $cid ), __( 'A meeting needs a title.', 'formal-voting' ), 'error' );
		}
		if ( $id ) {
			$wpdb->update( FV_DB::t( 'meetings' ), $data, array( 'id' => $id ) );
		} else {
			$id = FV_Committees::create_meeting( $data );
			if ( FV_Items::$carried ) {
				/* translators: %d count */
				$carry_msg = sprintf( _n( '%d item was carried forward from the previous meeting.', '%d items were carried forward from the previous meeting.', FV_Items::$carried, 'formal-voting' ), FV_Items::$carried );
			}
		}
		$saved = FV_DB::meeting( $id );
		if ( FV_Ics::outdated( $saved ) ) {
			$carry_msg = ( isset( $carry_msg ) ? $carry_msg . ' ' : '' ) . __( 'Calendar invitations were sent before this change: use "Send updated invitation" in the Attendance section.', 'formal-voting' );
		}
		if ( FV_Calendar::to_send( $saved ) ) {
			$r = FV_Calendar::sync( $saved );
			if ( is_wp_error( $r ) ) {
				/* translators: %s error */
				FV_Admin::back( array( 'view' => 'meeting', 'id' => $id ), sprintf( __( 'Meeting saved, but the Events Calendar was not updated: %s', 'formal-voting' ), $r->get_error_message() ), 'error' );
			}
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $id ), ( (int) $saved->calendar ? __( 'Meeting saved and the Events Calendar updated.', 'formal-voting' ) : __( 'Meeting saved and removed from the Events Calendar.', 'formal-voting' ) ) . ( isset( $carry_msg ) ? ' ' . $carry_msg : '' ) );
		}
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $id ), __( 'Meeting saved.', 'formal-voting' ) . ( isset( $carry_msg ) ? ' ' . $carry_msg : '' ) );
	}

	public static function do_delete_meeting() {
		global $wpdb;
		FV_Admin::guard( 'delete_meeting' );
		$id = absint( $_POST['id'] ?? 0 );
		$m  = FV_DB::meeting( $id );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		if ( FV_Admin::roll_locked( $id ) ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $id ), __( 'Close all open votes first.', 'formal-voting' ), 'error' );
		}
		if ( $m->calendar_event_id ) {
			FV_Calendar::remove( $m ); // Best effort: the meeting is deleted either way.
		}
		if ( ! empty( $_POST['ics_cancel'] ) && $m->ics_sent_at && $m->starts_at ) {
			$wpdb->update( FV_DB::t( 'meetings' ), array( 'ics_sequence' => (int) $m->ics_sequence + 1 ), array( 'id' => $m->id ) );
			FV_Ics::send( FV_DB::meeting( $m->id ), 'invited', 'CANCEL' );
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'ballots' ) . ' WHERE meeting_id = %d', $id ) ) as $bid ) {
			FV_Attachments::delete_for_item( $bid );
			foreach ( array( 'participation', 'votes', 'secret_votes' ) as $t ) {
				$wpdb->delete( FV_DB::t( $t ), array( 'ballot_id' => $bid ) );
			}
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . FV_DB::t( 'voters' ) . ' WHERE meeting_id = %d', $id ) ) as $vid ) {
			FV_Auth::revoke_voter( $vid );
		}
		foreach ( array( 'ballots', 'voters', 'provinces', 'minute_notes', 'item_suggestions' ) as $t ) {
			$wpdb->delete( FV_DB::t( $t ), array( 'meeting_id' => $id ) );
		}
		$wpdb->delete( FV_DB::t( 'meetings' ), array( 'id' => $id ) );
		FV_DB::audit( 'meeting_deleted', $m->title, $id );
		FV_Admin::back( array( 'view' => 'committee', 'id' => $m->committee_id ), __( 'Meeting deleted.', 'formal-voting' ) );
	}

	public static function do_meeting_status() {
		global $wpdb;
		FV_Admin::guard( 'meeting_status' );
		$m  = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		$to = sanitize_key( $_POST['to'] ?? '' );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		if ( in_array( $to, array( 'publish', 'unpublish' ), true ) ) {
			$wpdb->update( FV_DB::t( 'meetings' ), array( 'agenda_published' => 'publish' === $to ? 1 : 0 ), array( 'id' => $m->id ) );
			FV_DB::audit( 'agenda_' . $to . 'ed', '', $m->id );
			$told = 'publish' === $to && ! (int) $m->agenda_published ? FV_Notify::agenda_published( $m->id ) : null;
			$msg  = 'publish' === $to ? __( 'Agenda published.', 'formal-voting' ) : __( 'Agenda unpublished.', 'formal-voting' );
			if ( $told ) {
				/* translators: 1: members told, 2: members of the committee */
				$msg .= ' ' . sprintf( __( 'Committee members notified in the portal: %1$d of %2$d.', 'formal-voting' ), $told[0], $told[1] );
			}
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), $msg );
		}
		if ( ! in_array( $to, array( 'scheduled', 'in_progress', 'adjourned' ), true ) ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), __( 'Unknown action.', 'formal-voting' ), 'error' );
		}
		if ( 'adjourned' === $to && FV_Admin::roll_locked( $m->id ) ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), __( 'Close all open votes before adjourning.', 'formal-voting' ), 'error' );
		}
		if ( FV_Async::is_async( $m ) && 'scheduled' === $m->status && 'in_progress' === $to ) {
			$n = FV_Async::start( $m, true );
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), sprintf( __( 'Meeting opened: %d vote(s) are open, and everyone has been emailed.', 'formal-voting' ), $n ) );
		}
		if ( FV_Async::is_async( $m ) && 'in_progress' === $m->status && 'adjourned' === $to ) {
			FV_Async::close( $m, true );
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), __( 'Meeting closed. The votes have been counted.', 'formal-voting' ) );
		}
		$data = array( 'status' => $to );
		if ( 'in_progress' === $to && 'adjourned' === $m->status ) {
			FV_Specials::on_reopen( $m->id );
		}
		if ( 'in_progress' === $to ) {
			$data['agenda_published'] = 1; // A meeting in progress always shows its agenda.
		}
		$wpdb->update( FV_DB::t( 'meetings' ), $data, array( 'id' => $m->id ) );
		FV_DB::audit( 'meeting_' . $to, '', $m->id );
		if ( 'in_progress' === $to && ! (int) $m->agenda_published ) {
			FV_Notify::agenda_published( $m->id ); // Starting the meeting published it.
		}
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), sprintf( __( 'Meeting status: %s.', 'formal-voting' ), self::status_label( $to ) ) );
	}

	public static function do_add_guest() {
		FV_Admin::guard( 'add_guest' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		$r = FV_Committees::add_guest( $m, wp_unslash( $_POST['email'] ?? '' ), wp_unslash( $_POST['name'] ?? '' ) );
		if ( is_wp_error( $r ) ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), $r->get_error_message(), 'error' );
		}
		$msg = __( 'Guest added.', 'formal-voting' );
		if ( ! empty( $_POST['send'] ) ) {
			$ok   = FV_Auth::send_link( FV_DB::voter( $r ), $m, FV_Committees::meeting_url( $m ), FV_Auth::LINK_TTL_INVITE, true );
			$msg .= ' ' . ( $ok ? __( 'Sign-in link sent.', 'formal-voting' ) : __( 'WordPress could not send the email.', 'formal-voting' ) );
		}
		FV_DB::audit( 'guest_added', sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ), $m->id );
		wp_safe_redirect( add_query_arg( array( 'fv_notice' => rawurlencode( $msg ), 'fv_type' => 'success' ), self::murl( $m->id ) ) . '#fv-attendance' );
		exit;
	}

	public static function do_toggle_present() {
		FV_Admin::guard( 'toggle_present' );
		$v = FV_DB::voter( absint( $_POST['voter_id'] ?? 0 ) );
		if ( ! $v ) {
			FV_Admin::back( array(), __( 'Not found.', 'formal-voting' ), 'error' );
		}
		FV_Committees::set_present( $v, ! empty( $_POST['on'] ) );
		FV_DB::audit( ! empty( $_POST['on'] ) ? 'marked_present' : 'marked_absent', $v->email, $v->meeting_id );
		wp_safe_redirect( self::murl( $v->meeting_id ) . '#fv-attendance' );
		exit;
	}

	public static function do_all_present() {
		FV_Admin::guard( 'all_present' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			if ( 'member' === $v->kind && ! (int) $v->present ) {
				FV_Committees::set_present( $v, true );
			}
		}
		FV_DB::audit( 'all_present', '', $m->id );
		wp_safe_redirect( self::murl( $m->id ) . '#fv-attendance' );
		exit;
	}

	public static function do_email_agenda() {
		FV_Admin::guard( 'email_agenda' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		$c = FV_Committees::for_meeting( $m );
		if ( ! $m || ! $c || ! $c->page_id ) {
			FV_Admin::back( array(), __( 'This committee has no page on the website yet.', 'formal-voting' ), 'error' );
		}
		if ( ! (int) $m->agenda_published ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), __( 'Publish the agenda first.', 'formal-voting' ), 'error' );
		}
		$url  = FV_Committees::meeting_url( $m );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$when = $m->starts_at ? FV_I18n::datetime( $m->starts_at, 'en' ) . ' / ' . FV_I18n::datetime( $m->starts_at, 'fr' ) : '';
		$sent = 0;
		foreach ( FV_DB::voters( $m->id ) as $v ) {
			$body = FV_I18n::meeting_title( $m, 'en' ) . "\n" . FV_I18n::meeting_title( $m, 'fr' ) . "\n" . $when . ( $m->location ? "\n" . $m->location : '' ) . "\n\n"
				. "Meeting page (agenda, documents, votes):\n" . add_query_arg( 'fv_lang', 'en', $url ) . "\n"
				. "To get in, open the link, enter this email address ({$v->email}) and type the 6-digit code we email you. Members with a password can sign in with it instead.\n\n"
				. "Page de la réunion (ordre du jour, documents, votes) :\n" . add_query_arg( 'fv_lang', 'fr', $url ) . "\n"
				. "Pour entrer, ouvrez le lien, saisissez cette adresse courriel ({$v->email}) et le code à 6 chiffres que nous vous enverrons. Les membres qui ont un mot de passe peuvent l’utiliser.\n";
			if ( FV_Preview::TEST_EMAIL === $v->email ) {
				continue;
			}
			if ( wp_mail( $v->email, sprintf( '[%s] %s — Meeting link / Lien de la réunion', $site, FV_I18n::meeting_title( $m, 'en' ) ), $body ) ) {
				$sent++;
			}
		}
		FV_DB::audit( 'agenda_emailed', (string) $sent, $m->id );
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), sprintf( __( 'Meeting link emailed to %d people.', 'formal-voting' ), $sent ) );
	}
}
