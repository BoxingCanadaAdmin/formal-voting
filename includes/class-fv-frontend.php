<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Voter-facing page: [formal_voting meeting="ID"]
 * Optional show_results="no" hides result charts on the voter page.
 */
class FV_Frontend {

	public static function init() {
		add_shortcode( 'formal_voting', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ), 1 );
		add_action( 'wp_ajax_fv_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_nopriv_fv_status', array( __CLASS__, 'ajax_status' ) );

		// Keep voting pages out of site navigation and search engines.
		add_filter( 'wp_get_nav_menu_items', array( __CLASS__, 'hide_from_menus' ), 20 );
		add_filter( 'wp_list_pages_excludes', array( __CLASS__, 'exclude_ids' ) );
		add_filter( 'wp_page_menu_args', array( __CLASS__, 'page_menu_args' ) );
		add_filter( 'get_pages', array( __CLASS__, 'hide_from_page_lists' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'noindex' ) );

		// Show the meeting's French title as the page heading when French is selected.
		add_filter( 'the_title', array( __CLASS__, 'page_title' ), 10, 2 );
		add_filter( 'document_title_parts', array( __CLASS__, 'document_title' ) );
	}

	private static function hide_pages() {
		return (bool) apply_filters( 'fv_hide_vote_pages_from_menus', true );
	}

	public static function hide_from_menus( $items ) {
		if ( is_admin() || ! self::hide_pages() ) {
			return $items;
		}
		$ids = FV_DB::vote_page_ids();
		return array_values( array_filter( (array) $items, function ( $i ) use ( $ids ) {
			return ! ( isset( $i->object, $i->object_id ) && 'page' === $i->object && in_array( (int) $i->object_id, $ids, true ) );
		} ) );
	}

	public static function exclude_ids( $exclude ) {
		return self::hide_pages() ? array_merge( (array) $exclude, FV_DB::vote_page_ids() ) : $exclude;
	}

	public static function page_menu_args( $args ) {
		if ( self::hide_pages() && FV_DB::vote_page_ids() ) {
			$args['exclude'] = trim( ( isset( $args['exclude'] ) ? $args['exclude'] . ',' : '' ) . implode( ',', FV_DB::vote_page_ids() ), ',' );
		}
		return $args;
	}

	/** Block themes build their menu from a page list; leave admin screens untouched. */
	public static function hide_from_page_lists( $pages ) {
		if ( is_admin() || wp_doing_ajax() || ! self::hide_pages() || ! is_array( $pages ) ) {
			return $pages;
		}
		$ids = FV_DB::vote_page_ids();
		return array_values( array_filter( $pages, function ( $p ) use ( $ids ) {
			return ! ( is_object( $p ) && in_array( (int) $p->ID, $ids, true ) );
		} ) );
	}

	public static function noindex( $robots ) {
		if ( is_page() && in_array( (int) get_queried_object_id(), FV_DB::vote_page_ids(), true ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	private static function current_meeting_page() {
		if ( is_admin() || ! is_page() ) {
			return null;
		}
		$id = (int) get_queried_object_id();
		return in_array( $id, FV_DB::vote_page_ids(), true ) ? FV_DB::meeting_for_page( $id ) : null;
	}

	/** Set when the theme has already printed the meeting title as the page heading. */
	private static $title_shown = false;

	/** The voting page's heading shows the meeting title in the voter's language. */
	public static function page_title( $title, $post_id = 0 ) {
		if ( ! in_the_loop() || (int) $post_id !== (int) get_queried_object_id() || did_action( 'fv_rendering' ) ) {
			return $title;
		}
		$h = self::page_heading();
		if ( null === $h ) {
			return $title;
		}
		self::$title_shown = true;
		return $h;
	}

	public static function document_title( $parts ) {
		$h = self::page_heading();
		if ( null !== $h ) {
			$parts['title'] = $h;
		}
		return $parts;
	}

	/** Heading for a committee page (committee name) or an old voting page (meeting title), in the viewer's language. */
	private static function page_heading() {
		if ( is_admin() || ! is_page() ) {
			return null;
		}
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'committees' ) . ' WHERE page_id = %d LIMIT 1', get_queried_object_id() ) );
		if ( $c ) {
			return FV_Committees::name( $c );
		}
		$m = self::current_meeting_page();
		return $m ? FV_I18n::meeting_title( $m ) : null;
	}

	public static function title_shown() {
		return self::$title_shown;
	}

	private static function page_url() {
		$id = get_queried_object_id();
		return $id ? get_permalink( $id ) : home_url( '/' );
	}

	private static function redirect( $url, $msg ) {
		wp_safe_redirect( add_query_arg( 'fv_msg', $msg, $url ) . '#fv' );
		exit;
	}

	/** Lightweight change check used by the 2-second poll (voter page and admin screens). */
	public static function ajax_status() {
		nocache_headers();
		$meeting = FV_DB::meeting( absint( $_GET['meeting'] ?? 0 ) );
		if ( ! $meeting ) {
			wp_send_json_error( null, 404 );
		}
		FV_Voting::apply_schedule( $meeting->id );
		$detail = ! empty( $_GET['detail'] ) && ( current_user_can( 'fv_manage' ) || current_user_can( 'manage_options' ) );
		// Admin screens (detail) never mix in a voter session, so their signature stays comparable.
		$voter = $detail ? null : FV_Auth::current_voter( $meeting->id );
		wp_send_json_success( array( 'sig' => FV_Results::signature( $meeting, $voter, $detail ) ) );
	}

	/** Inline script: poll every 2 s, reload when something changed (unless a vote is being filled in). */
	public static function poll_script( $meeting_id, $sig, $detail = false ) {
		$url = add_query_arg( array( 'action' => 'fv_status', 'meeting' => (int) $meeting_id, 'detail' => $detail ? 1 : 0 ), admin_url( 'admin-ajax.php' ) );
		if ( ! $detail && FV_Preview::active( $meeting_id ) ) {
			$url = add_query_arg( 'fv_preview', 1, $url );
		}
		if ( ! $detail && FV_Preview::test_active( $meeting_id ) ) {
			$url = add_query_arg( 'fv_test', 1, $url );
		}
		ob_start();
		?>
		<script>
		(function(){
			var sig=<?php echo wp_json_encode( $sig ); ?>, url=<?php echo wp_json_encode( $url ); ?>, busy=false, pending=false;
			// Keep the reader's place when the page refreshes itself: remember the agenda item at the top of the
			// screen (and how far down it was), then put it back in the same spot after the reload.
			var skey='fv_scroll_<?php echo (int) $meeting_id; ?>';
			try{ if('scrollRestoration' in history){ history.scrollRestoration='manual'; } }catch(e){}
			function anchor(){
				var els=document.querySelectorAll('[data-fv-item]'), i, r;
				for(i=0;i<els.length;i++){ r=els[i].getBoundingClientRect(); if(r.bottom>0){ return {item:els[i].getAttribute('data-fv-item'), top:r.top}; } }
				return null;
			}
			function save(){
				var a=anchor(), st={y:window.scrollY, t:Date.now(), path:location.pathname};
				if(a){ st.item=a.item; st.top=a.top; }
				try{ sessionStorage.setItem(skey, JSON.stringify(st)); }catch(e){}
			}
			function restore(final){
				var st=null; try{ st=JSON.parse(sessionStorage.getItem(skey)||'null'); }catch(e){}
				if(!st || st.path!==location.pathname || Date.now()-st.t>60000){ return; }
				var el=st.item ? document.querySelector('[data-fv-item="'+st.item+'"]') : null;
				window.scrollTo(0, el ? Math.max(0, el.getBoundingClientRect().top+window.scrollY-st.top) : st.y);
				if(final){ try{ sessionStorage.removeItem(skey); }catch(e){} }
			}
			if(document.readyState==='loading'){ document.addEventListener('DOMContentLoaded',function(){ restore(false); }); } else { restore(false); }
			window.addEventListener('load',function(){ restore(true); });
			function filling(){
				if(document.querySelector('.fv-vote input:checked')){ return true; }
				return Array.prototype.some.call(document.querySelectorAll('textarea.fv-hold'),function(t){ return t===document.activeElement || t.value!==t.defaultValue; });
			}
			function reload(){ save(); var u=new URL(window.location.href); u.searchParams.delete('fv_msg'); u.hash=''; window.location.replace(u.toString()); }
			window.fvReload=reload;
<?php if ( ! $detail ) : ?>
			// "I move" / "I second": send in the background and say so at once, then refresh in place.
			document.addEventListener('submit',function(e){
				var f=e.target;
				if(!f.classList || !f.classList.contains('fv-mover-form')){ return; }
				e.preventDefault();
				var b=f.querySelector('button');
				if(!b || b.disabled){ return; }
				b.disabled=true; b.textContent=<?php echo wp_json_encode( FV_I18n::t( 'mv_sending' ) ); ?>;
				var fd=new FormData(f); fd.append('fv_ajax','1');
				fetch(window.location.href,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){ return r.json(); }).then(function(j){
					var box=f.closest('.fv-movers'), p=document.createElement('p');
					p.className='fv-mover-result '+(j.ok ? 'is-ok' : 'is-err'); p.textContent=(j.ok ? '\u2713 ' : '')+j.msg;
					box.innerHTML=''; box.appendChild(p);
					if(j.ok){ var bar=document.querySelector('.fv-mover-bar'); if(bar){ bar.parentNode.removeChild(bar); } }
					setTimeout(reload, j.ok ? 900 : 3000);
				}).catch(function(){ f.submit(); });
			},true);
<?php endif; ?>
			function tick(){
				if(busy || document.hidden){ return; }
				busy=true;
				fetch(url+'&_='+Date.now(),{credentials:'same-origin',cache:'no-store'}).then(function(r){return r.json();}).then(function(j){
					busy=false;
					if(!j || !j.success || j.data.sig===sig){ return; }
					if(filling()){ if(!pending){ pending=true; var n=document.getElementById('fv-pending'); if(n){ n.hidden=false; } } return; }
					reload();
				}).catch(function(){ busy=false; });
			}
			setInterval(tick,2000);
			document.addEventListener('visibilitychange',function(){ if(!document.hidden){ tick(); } });
		})();
		</script>
		<?php
		return ob_get_clean();
	}

	public static function handle() {
		// Remember an explicit language choice on any page (works with page builders and blocks).
		FV_I18n::persist_choice();
		$post = get_queried_object();
		$is_vote_page = $post instanceof WP_Post && ( has_shortcode( $post->post_content, 'formal_voting' ) || in_array( (int) $post->ID, FV_DB::vote_page_ids(), true ) );
		if ( $is_vote_page ) {
			// Personalised, session-dependent page: never serve from cache.
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}

		// Magic link click.
		if ( isset( $_GET['fv_token'], $_GET['fv_m'] ) ) {
			FV_I18n::persist_choice();
			$meeting_id = absint( $_GET['fv_m'] );
			$voter      = FV_Auth::consume_link( sanitize_text_field( wp_unslash( $_GET['fv_token'] ) ), $meeting_id );
			header( 'Referrer-Policy: no-referrer' );
			$url = remove_query_arg( array( 'fv_token', 'fv_m', 'fv_msg', 'fv_lang' ) );
			self::redirect( $url, $voter ? 'verified' : 'badlink' );
		}

		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST['fv_action'] ) ) {
			return;
		}

		$action     = sanitize_key( $_POST['fv_action'] );
		$meeting_id = isset( $_POST['fv_meeting'] ) ? absint( $_POST['fv_meeting'] ) : 0;
		$meeting    = FV_DB::meeting( $meeting_id );
		// Back to the same page and view (e.g. the committee page's ?fv_meeting=…). Built from the
		// page's permalink, so links emailed from here are absolute and never use the request's Host header.
		$url        = self::page_url();
		if ( ! empty( $_GET['fv_meeting'] ) ) {
			$url = add_query_arg( 'fv_meeting', absint( $_GET['fv_meeting'] ), $url );
		}
		if ( ! $meeting ) {
			return;
		}

		// A member preview is look-only.
		if ( FV_Preview::active( $meeting_id ) ) {
			self::redirect( add_query_arg( 'fv_preview', 1, $url ), 'preview' );
		}
		// Acting as the test voter: stay in that view after each action.
		if ( FV_Preview::test_active( $meeting_id ) ) {
			$url = add_query_arg( 'fv_test', 1, $url );
		}
		if ( ! isset( $_POST['_fv_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_fv_nonce'] ) ), 'fv_' . $action . '_' . $meeting_id ) ) {
			self::redirect( $url, 'expired' );
		}

		switch ( $action ) {
			case 'request':
				$email = isset( $_POST['fv_email'] ) ? sanitize_email( wp_unslash( $_POST['fv_email'] ) ) : '';
				$res   = FV_Auth::request_link( $meeting, $email, $url );
				if ( is_wp_error( $res ) ) {
					self::redirect( $url, 'fv_rate' === $res->get_error_code() ? 'rate' : 'bademail' );
				}
				self::redirect( $url, 'sent' );
				break;

			case 'logout':
				FV_Auth::logout( $meeting_id );
				self::redirect( $url, 'loggedout' );
				break;

			case 'vote':
				$voter = FV_Auth::current_voter( $meeting_id );
				if ( ! $voter ) {
					self::redirect( $url, 'session' );
				}
				FV_Voting::apply_schedule( $meeting_id );
				$ballot = FV_DB::ballot( isset( $_POST['fv_ballot'] ) ? absint( $_POST['fv_ballot'] ) : 0 );
				if ( ! $ballot ) {
					self::redirect( $url, 'closed' );
				}
				$choices = isset( $_POST['fv_choice'] ) ? wp_unslash( $_POST['fv_choice'] ) : array(); // Validated against option keys in cast().
				$res     = FV_Voting::cast( $ballot, $voter, $meeting, $choices, ! empty( $_POST['fv_abstain'] ) );
				if ( is_wp_error( $res ) ) {
					$code = substr( $res->get_error_code(), 3 );
					set_transient( 'fv_err_' . $voter->id, array( $code, $ballot->max_choices ), 60 );
					self::redirect( $url, 'error' );
				}
				self::redirect( $url, 'voted' );
				break;

			case 'suggest_item':
				$voter = FV_Auth::current_voter( $meeting_id );
				if ( ! $voter ) {
					self::redirect( $url, 'session' );
				}
				$res = FV_Suggestions::add( $meeting, $voter, wp_unslash( $_POST ), FV_I18n::lang() );
				if ( is_wp_error( $res ) ) {
					self::redirect( $url, 'fv_empty' === $res->get_error_code() ? 'sg_empty' : 'sg_closed' );
				}
				self::redirect( $url, 'sg_done' );
				break;

			case 'im_here':
				$voter = FV_Auth::current_voter( $meeting_id );
				if ( ! $voter ) {
					self::redirect( $url, 'session' );
				}
				self::redirect( $url, FV_Committees::self_check_in( $meeting, $voter ) );
				break;

			case 'motion_person':
				$voter = FV_Auth::current_voter( $meeting_id );
				if ( ! $voter ) {
					self::redirect( $url, 'session' );
				}
				$code = self::motion_person( $meeting, $voter, FV_DB::ballot( absint( $_POST['fv_item'] ?? 0 ) ), sanitize_key( $_POST['fv_do'] ?? '' ) );
				if ( ! empty( $_POST['fv_ajax'] ) ) {
					// Clicked with the page's script: answer at once, no page reload needed for feedback.
					wp_send_json( array( 'ok' => in_array( $code, array( 'mv_moved', 'mv_seconded', 'mv_withdrawn' ), true ), 'msg' => FV_I18n::t( 'msg_' . $code ) ) );
				}
				self::redirect( $url, $code );
				break;

			case 'suggest':
				$voter = FV_Auth::current_voter( $meeting_id );
				if ( ! $voter ) {
					self::redirect( $url, 'session' );
				}
				$raw = sanitize_key( wp_unslash( $_POST['fv_item'] ?? '' ) );
				if ( '' === $raw ) {
					self::redirect( $url, 'suggest_noitem' );
				}
				$res = FV_Minute_Notes::add( $meeting, $voter, 'g' === $raw ? 0 : absint( $raw ), wp_unslash( $_POST['fv_note'] ?? '' ), FV_I18n::lang() );
				if ( is_wp_error( $res ) ) {
					self::redirect( $url, 'fv_empty' === $res->get_error_code() ? 'suggest_empty' : 'suggest_closed' );
				}
				self::redirect( $url, 'suggested' );
				break;
		}
	}

	private static function message( $code, $voter ) {
		$map = array(
			'sent'      => 'info',
			'verified'  => 'success',
			'badlink'   => 'error',
			'bademail'  => 'error',
			'rate'      => 'error',
			'expired'   => 'error',
			'session'   => 'error',
			'voted'     => 'success',
			'loggedout' => 'info',
			'closed'    => 'error',
			'suggested' => 'success',
			'suggest_empty'  => 'error',
			'suggest_closed' => 'error',
			'suggest_noitem' => 'error',
			'sg_done'        => 'success',
			'sg_empty'       => 'error',
			'sg_closed'      => 'error',
			'preview'        => 'info',
			'mv_moved'       => 'success',
			'mv_seconded'    => 'success',
			'mv_withdrawn'   => 'info',
			'mv_taken'       => 'error',
			'mv_self'        => 'error',
			'mv_notnow'      => 'error',
			'mv_novote'      => 'error',
			'here'           => 'success',
			'here_closed'    => 'error',
		);
		if ( 'error' === $code && $voter ) {
			$e = get_transient( 'fv_err_' . $voter->id );
			delete_transient( 'fv_err_' . $voter->id );
			$known = array( 'invalid', 'choose', 'toomany', 'dupe', 'dupe_block', 'nobranch', 'noweight', 'closed', 'error', 'nonvoting', 'notpresent' );
			if ( is_array( $e ) && in_array( $e[0], $known, true ) ) {
				return array( 'error', FV_I18n::t( 'msg_' . $e[0], (int) $e[1] ) );
			}
			return array( 'error', FV_I18n::t( 'msg_error' ) );
		}
		return isset( $map[ $code ] ) ? array( $map[ $code ], FV_I18n::t( 'msg_' . $code ) ) : null;
	}

	private static function lang_toggle() {
		$cur = FV_I18n::lang();
		$out = '<nav class="fv-lang" aria-label="Language / Langue">';
		foreach ( FV_I18n::langs() as $code => $label ) {
			$url  = add_query_arg( 'fv_lang', $code, remove_query_arg( array( 'fv_msg', 'fv_lang' ) ) ) . '#fv';
			$out .= $code === $cur
				? '<span class="fv-lang-on" aria-current="true" lang="' . esc_attr( $code ) . '">' . esc_html( $label ) . '</span>'
				: '<a href="' . esc_url( $url ) . '" lang="' . esc_attr( $code ) . '" hreflang="' . esc_attr( $code ) . '">' . esc_html( $label ) . '</a>';
		}
		return $out . '</nav>';
	}

	public static function shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'meeting' => 0, 'show_results' => 'yes' ), $atts, 'formal_voting' );
		$meeting = FV_DB::meeting( absint( $atts['meeting'] ) );
		if ( ! $meeting ) {
			return '<p>' . esc_html( FV_I18n::t( 'not_found' ) ) . '</p>';
		}
		FV_Voting::apply_schedule( $meeting->id );
		wp_enqueue_style( 'fv-front', FV_URL . 'assets/front.css', array( 'fv-bcu' ), FV_VERSION );
		wp_enqueue_script( 'fv-format', FV_URL . 'assets/format.js', array(), FV_VERSION, true );
		wp_enqueue_script( 'fv-keep-scroll', FV_URL . 'assets/keep-scroll.js', array(), FV_VERSION, true );
		wp_enqueue_style( 'fv-results', FV_URL . 'assets/results.css', array(), FV_VERSION );

		$voter = FV_Auth::current_voter( $meeting->id );
		$msg   = isset( $_GET['fv_msg'] ) ? self::message( sanitize_key( $_GET['fv_msg'] ), $voter ) : null;

		ob_start();
		echo '<div id="fv" class="fv" lang="' . esc_attr( FV_I18n::lang() ) . '">';
		// Skip our own heading when the theme already shows the meeting title as the page heading.
		$heading = self::$title_shown ? '<span></span>' : '<h2 class="fv-title">' . esc_html( FV_I18n::meeting_title( $meeting ) ) . '</h2>';
		echo '<div class="fv-top">' . $heading . self::lang_toggle() . '</div>'; // phpcs:ignore -- escaped above / in lang_toggle().
		if ( $msg ) {
			printf( '<div class="fv-notice fv-%s" role="status">%s</div>', esc_attr( $msg[0] ), esc_html( $msg[1] ) );
		}

		if ( ! $voter ) {
			self::render_login( $meeting );
		} else {
			self::render_ballots( $meeting, $voter, 'no' !== $atts['show_results'] );
			echo self::poll_script( $meeting->id, FV_Results::signature( $meeting, $voter ) ); // phpcs:ignore
		}
		echo '</div>';
		return ob_get_clean();
	}

	private static function render_login( $meeting ) {
		?>
		<div class="fv-card">
			<h3><?php echo esc_html( FV_I18n::t( 'verify_title' ) ); ?></h3>
			<p><?php echo esc_html( FV_I18n::t( 'verify_intro' ) ); ?></p>
			<form method="post" class="fv-login">
				<input type="hidden" name="fv_action" value="request">
				<input type="hidden" name="fv_meeting" value="<?php echo esc_attr( $meeting->id ); ?>">
				<?php wp_nonce_field( 'fv_request_' . $meeting->id, '_fv_nonce' ); ?>
				<label for="fv_email"><?php echo esc_html( FV_I18n::t( 'email_label' ) ); ?></label>
				<input type="email" id="fv_email" name="fv_email" required autocomplete="email">
				<button type="submit" class="fv-btn"><?php echo esc_html( FV_I18n::t( 'send_link' ) ); ?></button>
			</form>
		</div>
		<?php
	}

	private static function votes_text( $n ) {
		return 1 == $n ? FV_I18n::t( 'one_vote' ) : FV_I18n::t( 'n_votes', FV_I18n::num( $n ) );
	}

	/**
	 * The agenda. $voter is the viewer's roster entry, or null for a public (read-only) view.
	 * $embedded: shown inside the committee page (which has its own sign-in bar).
	 */
	public static function render_ballots( $meeting, $voter, $show_results, $embedded = false ) {
		$agenda  = FV_DB::agenda( $meeting->id );
		$numbers = FV_Items::numbers( $agenda );
		$current = (int) $meeting->current_item_id;
		$attach  = FV_Attachments::for_meeting( $meeting->id );
		$mn_ok   = FV_Perm::can_view_minutes( $meeting );
		$mn_app  = $mn_ok ? FV_Minute_Notes::live_by_item( $meeting->id ) : array();
		$mn_mine = FV_Minute_Notes::mine( $meeting->id, $voter );
		if ( $embedded || ! $voter ) {
			echo '<div id="fv-pending" class="fv-notice fv-info" role="status" hidden>' . esc_html( FV_I18n::t( 'updates_wait' ) ) . '</div>';
		} else {
		?>
		<div class="fv-who">
			<span><?php printf( esc_html( FV_I18n::t( 'voting_as', '%s' ) ), '<strong>' . esc_html( $voter->name ? $voter->name : $voter->email ) . '</strong>' ); ?><?php echo $voter->province ? ' · ' . esc_html( $voter->province ) : ''; ?></span>
			<form method="post">
				<input type="hidden" name="fv_action" value="logout">
				<input type="hidden" name="fv_meeting" value="<?php echo esc_attr( $meeting->id ); ?>">
				<?php wp_nonce_field( 'fv_logout_' . $meeting->id, '_fv_nonce' ); ?>
				<button type="submit" class="fv-link"><?php echo esc_html( FV_I18n::t( 'sign_out' ) ); ?></button>
			</form>
		</div>
		<div id="fv-pending" class="fv-notice fv-info" role="status" hidden><?php echo esc_html( FV_I18n::t( 'updates_wait' ) ); ?></div>
		<?php
		}
		if ( $meeting->starts_at && 'adjourned' !== $meeting->status && ( ! $embedded || FV_Perm::can_view_agenda( $meeting ) ) ) {
			echo '<p class="fv-ics-link"><a href="' . esc_url( FV_Ics::download_url( $meeting ) ) . '">&#128197; ' . esc_html( FV_I18n::t( 'ics_add' ) ) . '</a></p>';
		}
		if ( FV_Test_Mode::is_on( $meeting ) ) {
			echo '<div class="fv-test-banner" role="note"><strong>' . esc_html( FV_I18n::t( 'test_title' ) ) . '</strong> ' . esc_html( FV_I18n::t( 'test_text' ) ) . '</div>';
		}
		if ( ! $agenda ) {
			echo '<div class="fv-card"><p>' . esc_html( FV_I18n::t( 'none_open' ) ) . '</p></div>';
		}
		echo '<h3 class="fv-agenda-h">' . esc_html( FV_I18n::t( 'agenda' ) ) . '</h3>';

		foreach ( $agenda as $b ) {
			$is_cur   = $current === (int) $b->id;
			$kids     = $b->children;
			$open     = FV_Voting::is_accepting( $b ) || (bool) array_filter( $kids, array( 'FV_Voting', 'is_accepting' ) );
			$todo     = self::needs_vote( $b, $meeting, $voter ) || (bool) array_filter( $kids, function ( $c ) use ( $meeting, $voter ) { return self::needs_vote( $c, $meeting, $voter ); } );
			$done     = FV_Items::is_done( $b ) && ! $is_cur && ! $open;
			$head     = '<span class="fv-num">' . esc_html( $numbers[ $b->id ] ) . '</span> ' . esc_html( FV_I18n::ballot_title( $b ) );
			$badges   = self::badges( $b, $meeting, $voter, $is_cur, $open, $todo );

			if ( $done ) {
				$out = self::outcome_text( $b, $meeting, $show_results );
				echo '<details class="fv-card fv-ballot fv-ballot-final" data-fv-item="' . (int) $b->id . '"><summary><span class="fv-sum-main"><h3>' . $head . '</h3>' . ( $out ? '<span class="fv-outcome fv-outcome-' . esc_attr( $out[1] ) . '">' . esc_html( $out[0] ) . '</span>' : '' ) . '</span><span class="fv-sum-side">' . $badges . ( FV_Minute_Notes::can_contribute( $meeting, $voter ) ? '<span class="fv-add-min" role="button" tabindex="0" data-item="' . (int) $b->id . '">&#9998; ' . esc_html( FV_I18n::t( 'add_min_short' ) ) . '</span>' : '' ) . '<span class="fv-more"><span class="fv-more-show">' . esc_html( FV_I18n::t( 'show_details' ) ) . '</span><span class="fv-more-hide">' . esc_html( FV_I18n::t( 'hide_details' ) ) . '</span></span></span></summary><div class="fv-final-body">'; // phpcs:ignore -- escaped above.
			} else {
				$cls = 'fv-card fv-ballot' . ( $is_cur ? ' fv-item-current' : '' ) . ( $open ? ' fv-ballot-open' : '' ) . ( $todo ? ' fv-ballot-todo' : '' );
				echo '<div class="' . esc_attr( $cls ) . '" id="fv-item-' . (int) $b->id . '" data-fv-item="' . (int) $b->id . '"><div class="fv-ballot-head"><h3>' . $head . '</h3><span class="fv-head-badges">' . $badges . '</span></div>'; // phpcs:ignore
			}

			$desc = FV_I18n::ballot_desc( $b );
			if ( $desc ) {
				echo '<div class="fv-desc fv-fmt">' . FV_Text::html( $desc ) . '</div>'; // phpcs:ignore -- kses inside.
			}
			$item_att = $attach[ (int) $b->id ] ?? array();
			echo FV_Attachments::render_list( FV_Attachments::scoped( $item_att, 'item' ) ); // phpcs:ignore -- escaped in render_list().
			if ( FV_Items::has_motion( $b ) ) {
				self::render_motion( $b, FV_Attachments::scoped( $item_att, 'motion' ), $meeting, $voter, $is_cur );
			}
			if ( $kids ) {
				echo '<div class="fv-amends"><h4>' . esc_html( FV_I18n::t( 'amendments' ) ) . '</h4>';
				foreach ( $kids as $c ) {
					$c_open = FV_Voting::is_accepting( $c );
					echo '<div class="fv-amend' . ( $c_open ? ' fv-ballot-open' : '' ) . ( self::needs_vote( $c, $meeting, $voter ) ? ' fv-ballot-todo' : '' ) . '">';
					echo '<div class="fv-ballot-head"><h4><span class="fv-num">' . esc_html( $numbers[ $c->id ] ) . '</span> ' . esc_html( FV_Items::type_label( $c, FV_I18n::lang() ) ) . '</h4><span class="fv-head-badges">' . self::badges( $c, $meeting, $voter, false, $c_open, self::needs_vote( $c, $meeting, $voter ) ) . '</span></div>'; // phpcs:ignore
					self::render_motion( $c, $attach[ (int) $c->id ] ?? array(), $meeting, $voter, $is_cur );
					self::render_vote_area( $c, $meeting, $voter, $show_results );
					echo '</div>';
				}
				echo '</div>';
			}
			if ( 'next' === $b->special && '' !== ( $nl = FV_Specials::next_line( $b, FV_I18n::lang() ) ) ) {
				echo '<div class="fv-res fv-res-neutral"><p class="fv-declare-head" style="margin:0">' . esc_html( $nl ) . '</p></div>';
			}
			if ( 'election' === $b->ballot_type && in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true ) ) {
				$d = FV_Items::election_declaration( $b, FV_I18n::lang() );
				echo '<div class="fv-res fv-res-' . ( 'acclaimed' === $b->motion_state ? 'success' : 'neutral' ) . '"><div class="fv-declare" style="border:0;margin:0;padding:0"><p class="fv-declare-head">' . esc_html( $d['headline'] ) . '</p>' . ( $d['names'] ? '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $d['names'] ) ) . '</li></ul>' : '' ) . ( $d['lines'] ? '<p>' . esc_html( implode( ' ', $d['lines'] ) ) . '</p>' : '' ) . '</div></div>';
			} elseif ( FV_Items::is_votable( $b ) ) {
				if ( 'draft' === $b->status && FV_Items::pending_amendments( $b ) ) {
					echo '<p class="fv-meta">' . esc_html( FV_I18n::t( 'amend_first' ) ) . '</p>';
				}
				self::render_vote_area( $b, $meeting, $voter, $show_results );
			}
			echo FV_Minute_Notes::render_front( $meeting, $b, $voter, $mn_app, $mn_mine ); // phpcs:ignore -- escaped inside.
			echo $done ? '</div></details>' : '</div>';
		}
		echo self::mover_bar( $meeting, $voter, $agenda, $numbers ); // phpcs:ignore -- escaped inside.
		echo FV_Suggestions::render_front( $meeting, $voter ); // phpcs:ignore -- escaped inside.
		echo FV_Minute_Notes::render_front( $meeting, null, $voter, $mn_app, $mn_mine ); // phpcs:ignore -- escaped inside.
		echo '<p class="fv-meta fv-refresh">' . esc_html( FV_I18n::t( 'auto_refresh' ) ) . '</p>';
		// "Add to minutes" on a collapsed item: open it and its minutes box, and focus the text box.
		echo "<script>(function(){function go(e){var t=e.target.closest('.fv-add-min');if(!t){return;}if(e.type==='keydown'){if(e.key!=='Enter'){if(e.key!==' '){return;}}}e.preventDefault();e.stopPropagation();var d=t.closest('details');if(d){d.open=true;}var s=document.getElementById('fv-sg-'+t.dataset.item);if(s){s.open=true;var a=s.querySelector('textarea');if(a){a.focus();a.scrollIntoView({block:'center'});}}}document.addEventListener('click',go,true);document.addEventListener('keydown',go,true);})();</script>";
		// Keep completed items the viewer opened open across the automatic refresh.
		echo "<script>(function(){var k='fv_open_" . (int) $meeting->id . "',o;try{o=JSON.parse(sessionStorage.getItem(k)||'[]');}catch(e){o=[];}document.querySelectorAll('details[data-fv-item]').forEach(function(d){if(o.indexOf(d.dataset.fvItem)>-1){d.open=true;}d.addEventListener('toggle',function(){var i=o.indexOf(d.dataset.fvItem);if(d.open){if(i<0){o.push(d.dataset.fvItem);}}else if(i>-1){o.splice(i,1);}try{sessionStorage.setItem(k,JSON.stringify(o));}catch(e){}});});})();</script>";
	}

	private static function needs_vote( $b, $meeting, $voter ) {
		if ( ! $voter || ! FV_Items::is_votable( $b ) || ! FV_Voting::is_accepting( $b ) ) {
			return false;
		}
		if ( $meeting->committee_id && ! FV_Committees::can_vote( $voter, $meeting ) ) {
			return false;
		}
		if ( FV_Weights::is_block( $b ) && ! FV_Weights::branch( $voter, $meeting->id ) ) {
			return false;
		}
		return ! FV_DB::block_cast( $b->id, FV_Weights::block_key( $voter, $b ) );
	}

	private static function badges( $b, $meeting, $voter, $is_cur, $open, $todo ) {
		$h = '';
		if ( $is_cur ) {
			$h .= '<span class="fv-badge fv-badge-current">' . esc_html( FV_I18n::t( 'now_current' ) ) . '</span>';
		}
		if ( $open ) {
			$h .= '<span class="fv-badge fv-badge-open"><span class="fv-dot" aria-hidden="true"></span>' . esc_html( FV_I18n::t( $todo ? 'badge_todo' : 'badge_open' ) ) . '</span>';
		} elseif ( FV_Items::has_motion( $b ) && 'draft' === $b->status ) {
			$h .= '<span class="fv-badge fv-badge-state">' . esc_html( FV_Items::state_label( FV_Items::motion_state( $b ), FV_I18n::lang() ) ) . '</span>';
		} elseif ( 'finalized' === $b->status ) {
			$h .= '<span class="fv-badge fv-badge-final">' . esc_html( FV_I18n::t( 'badge_final' ) ) . '</span>';
		} elseif ( 'closed' === $b->status ) {
			$h .= '<span class="fv-badge fv-badge-closed">' . esc_html( FV_I18n::t( 'badge_closed' ) ) . '</span>';
		}
		if ( 'amendment' !== $b->ballot_type ) {
			$h .= '<span class="fv-tag">' . esc_html( FV_Items::type_label( $b, FV_I18n::lang() ) ) . '</span>';
		}
		if ( FV_Items::is_votable( $b ) && 'draft' !== $b->status ) {
			$h .= '<span class="fv-tag">' . esc_html( FV_I18n::t( 'secret' === $b->secrecy ? 'secret' : 'recorded' ) ) . '</span>';
		}
		return $h;
	}

	/** One-line outcome for a finished item: array( text, success|fail|neutral ) or null. */
	private static function outcome_text( $b, $meeting, $show_results ) {
		$lang = FV_I18n::lang();
		if ( '' !== ( $ended = FV_Specials::ended_line( $b, $lang ) ) ) {
			return array( $ended, 'neutral' );
		}
		if ( 'election' === $b->ballot_type && in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true ) ) {
			return array( FV_Items::outcome_line( $b, $meeting, $lang ), 'acclaimed' === $b->motion_state ? 'success' : 'neutral' );
		}
		if ( FV_Items::is_votable( $b ) && $show_results && FV_Results::available( $b, $meeting ) ) {
			$d = FV_Results::declaration( $b, FV_Results::analyse( $b, $meeting ), $lang );
			return array( $d['headline'] . ( $d['names'] ? ' ' . implode( ', ', $d['names'] ) : '' ), null === $d['success'] ? 'neutral' : ( $d['success'] ? 'success' : 'fail' ) );
		}
		if ( FV_Items::has_motion( $b ) && FV_Items::is_disposed( $b ) ) {
			return array( FV_Items::outcome_line( $b, $meeting, $lang ) ?: FV_Items::state_label( FV_Items::motion_state( $b ), $lang ), 'neutral' );
		}
		if ( 'discussion' === $b->ballot_type ) {
			return array( FV_I18n::t( 'item_discussed' ), 'neutral' );
		}
		if ( 'report' === $b->ballot_type ) {
			return array( FV_I18n::t( 'item_presented' ), 'neutral' );
		}
		return array( FV_I18n::t( 'item_done' ), 'neutral' );
	}

	private static function render_motion( $b, $attachments = array(), $meeting = null, $voter = null, $is_cur = false ) {
		$lang = FV_I18n::lang();
		$is_a = 'amendment' === $b->ballot_type;
		echo '<div class="fv-motion">';
		$label = $is_a ? FV_I18n::t( 'change' ) : FV_I18n::t( 'motion_lbl' ) . ( FV_Items::was_amended( $b ) ? ' (' . FV_I18n::t( 'as_amended' ) . ')' : '' );
		echo '<div class="fv-motion-label">' . esc_html( $label ) . '</div>';
		echo '<div class="fv-motion-text fv-fmt">' . FV_Text::html( FV_Items::motion_text( $b ) ) . '</div>'; // phpcs:ignore -- kses inside.
		if ( $is_a ) {
			$reads = FV_I18n::pick( (string) $b->amended_text, (string) $b->amended_text_fr );
			if ( '' !== trim( $reads ) ) {
				echo '<div class="fv-motion-label">' . esc_html( FV_I18n::t( 'if_carried' ) ) . '</div><div class="fv-motion-text fv-reads fv-fmt">' . FV_Text::html( $reads ) . '</div>'; // phpcs:ignore -- kses inside.
			}
		}
		$who = array();
		if ( FV_Items::has_person( $b, 'mover' ) ) {
			$who[] = FV_I18n::t( 'moved_by', FV_Items::person( $b, 'mover', $lang ) );
		}
		if ( FV_Items::has_person( $b, 'seconder' ) ) {
			$who[] = FV_I18n::t( 'seconded_by', FV_Items::person( $b, 'seconder', $lang ) );
		}
		echo FV_Attachments::render_list( $attachments ); // phpcs:ignore -- escaped in render_list().
		if ( $who ) {
			echo '<div class="fv-motion-who">' . esc_html( implode( ', ', $who ) ) . '</div>';
		}
		if ( $meeting ) {
			echo self::motion_people_buttons( $b, $meeting, $voter, $is_cur ); // phpcs:ignore -- escaped inside.
		}
		if ( in_array( $b->motion_state, FV_Items::chair_dispositions(), true ) ) {
			echo '<div class="fv-motion-who"><strong>' . esc_html( FV_Items::state_label( $b->motion_state, $lang ) ) . '</strong>' . ( $b->disposition_note ? ' — ' . esc_html( __( $b->disposition_note, 'formal-voting' ) ) : '' ) . '</div>';
		}
		echo '</div>';
	}

	/** Can this voter move or second motions at this meeting? (voting members only) */
	private static function can_move( $meeting, $voter ) {
		return $voter && ( ! $meeting->committee_id || FV_Committees::can_vote( $voter, $meeting ) );
	}

	/** Is the motion still open to a mover / seconder? (not yet put to a vote, not disposed of) */
	private static function motion_open( $b, $meeting ) {
		return 'draft' === $b->status && ! FV_Items::is_disposed( $b ) && ! in_array( $b->motion_state, FV_Items::chair_dispositions(), true ) && 'adjourned' !== $meeting->status && ! $b->completed;
	}

	/**
	 * "I move this motion" / "I second this motion" for voting members. Live only while the item is the
	 * current item; before that they show greyed out. The chair can still set or change them on the meeting screen.
	 */
	private static function motion_people_buttons( $b, $meeting, $voter, $is_cur ) {
		if ( ! self::can_move( $meeting, $voter ) || ! self::motion_open( $b, $meeting ) ) {
			return '';
		}
		$mover  = FV_Items::has_person( $b, 'mover' );
		$second = FV_Items::has_person( $b, 'seconder' );
		$me_m   = (int) $b->mover_voter_id === (int) $voter->id;
		$me_s   = (int) $b->seconder_voter_id === (int) $voter->id;
		if ( $mover && $second && ! $me_m && ! $me_s ) {
			return '';
		}
		$live = $is_cur && 'adjourned' !== $meeting->status;
		$btn  = function ( $do, $label, $enabled, $cls = '' ) use ( $b, $meeting, $live ) {
			$on = $enabled && $live;
			return '<form method="post" class="fv-mover-form"><input type="hidden" name="fv_action" value="motion_person"><input type="hidden" name="fv_meeting" value="' . (int) $meeting->id . '"><input type="hidden" name="fv_item" value="' . (int) $b->id . '"><input type="hidden" name="fv_do" value="' . esc_attr( $do ) . '">'
				. wp_nonce_field( 'fv_motion_person_' . $meeting->id, '_fv_nonce', false, false )
				. '<button type="submit" class="fv-btn fv-btn-small fv-mover-btn ' . esc_attr( $cls ) . '"' . ( $on ? '' : ' disabled aria-disabled="true"' ) . '>' . esc_html( $label ) . '</button></form>';
		};
		$need = $live && ! $me_m && ! $me_s && ( ! $mover || ! $second );
		$out  = '<div class="fv-movers' . ( $live ? ' is-live' : ' is-waiting' ) . ( $need ? ' is-needed' : '' ) . '">';
		if ( $need ) {
			$out .= '<p class="fv-mover-prompt">' . esc_html( FV_I18n::t( $mover ? 'mv_prompt_second' : 'mv_prompt_move' ) ) . '</p>';
		}
		if ( $me_m ) {
			$out .= '<span class="fv-mover-me">' . esc_html( FV_I18n::t( 'mv_you_moved' ) ) . '</span>' . $btn( 'withdraw', FV_I18n::t( 'mv_withdraw' ), true, 'fv-btn-ghost' );
		} elseif ( $me_s ) {
			$out .= '<span class="fv-mover-me">' . esc_html( FV_I18n::t( 'mv_you_seconded' ) ) . '</span>' . $btn( 'withdraw', FV_I18n::t( 'mv_withdraw' ), true, 'fv-btn-ghost' );
		} else {
			if ( ! $mover ) {
				$out .= $btn( 'move', '✋ ' . FV_I18n::t( 'mv_move' ), true, 'fv-mover-go' );
			}
			$out .= $btn( 'second', '✋ ' . FV_I18n::t( 'mv_second' ), $mover, $mover ? 'fv-mover-go' : '' );
		}
		if ( ! $live ) {
			$out .= '<span class="fv-meta fv-mover-hint">' . esc_html( FV_I18n::t( 'mv_wait' ) ) . '</span>';
		}
		return $out . '</div>';
	}

	/**
	 * A bar pinned to the bottom of the screen when the current item's motion (or one of its amendments) still
	 * needs a mover or seconder that this voting member can provide, with a link to jump to it.
	 */
	private static function mover_bar( $meeting, $voter, $agenda, $numbers ) {
		$cur = (int) $meeting->current_item_id;
		if ( ! $cur || FV_Preview::is_preview_voter( $voter ) || ! self::can_move( $meeting, $voter ) || 'adjourned' === $meeting->status ) {
			return '';
		}
		$top = null;
		foreach ( $agenda as $b ) {
			if ( (int) $b->id === $cur ) {
				$top = $b;
				break;
			}
		}
		if ( ! $top ) {
			return '';
		}
		$check = array_merge( FV_Items::pending_amendments( $top ), array( $top ) );
		foreach ( $check as $b ) {
			if ( ! FV_Items::has_motion( $b ) || ! self::motion_open( $b, $meeting ) ) {
				continue;
			}
			$mover  = FV_Items::has_person( $b, 'mover' );
			$second = FV_Items::has_person( $b, 'seconder' );
			if ( $mover && $second ) {
				continue;
			}
			if ( (int) $b->mover_voter_id === (int) $voter->id || (int) $b->seconder_voter_id === (int) $voter->id ) {
				return '';
			}
			$num = $numbers[ $b->id ] ?? ( $numbers[ $top->id ] ?? '' );
			return '<a class="fv-mover-bar" href="#fv-item-' . (int) $top->id . '"><span>' . esc_html( FV_I18n::t( $mover ? 'mv_bar_second' : 'mv_bar_move', $num ) ) . '</span><strong>' . esc_html( FV_I18n::t( 'mv_bar_go' ) ) . ' &#8595;</strong></a>';
		}
		return '';
	}

	/** Handle "I move" / "I second" / "Withdraw" from the meeting page. Returns a message code. */
	private static function motion_person( $meeting, $voter, $b, $do ) {
		global $wpdb;
		if ( ! $b || (int) $b->meeting_id !== (int) $meeting->id || ! FV_Items::has_motion( $b ) ) {
			return 'mv_notnow';
		}
		$top = $b->parent_id ? FV_DB::ballot( $b->parent_id ) : $b;
		if ( ! self::can_move( $meeting, $voter ) ) {
			return 'mv_novote';
		}
		if ( ! $top || (int) $meeting->current_item_id !== (int) $top->id || ! self::motion_open( $b, $meeting ) ) {
			return 'mv_notnow';
		}
		$t   = FV_DB::t( 'ballots' );
		$vid = (int) $voter->id;
		if ( 'move' === $do ) {
			$n = $wpdb->query( $wpdb->prepare( "UPDATE $t SET mover_voter_id = %d, mover_name = '' WHERE id = %d AND status = 'draft' AND ( mover_voter_id IS NULL OR mover_voter_id = 0 ) AND mover_name = ''", $vid, $b->id ) ); // phpcs:ignore
			$code = $n ? 'mv_moved' : 'mv_taken';
		} elseif ( 'second' === $do ) {
			$n = $wpdb->query( $wpdb->prepare( "UPDATE $t SET seconder_voter_id = %d, seconder_name = '' WHERE id = %d AND status = 'draft' AND ( ( mover_voter_id IS NOT NULL AND mover_voter_id > 0 ) OR mover_name <> '' ) AND ( mover_voter_id IS NULL OR mover_voter_id <> %d ) AND ( seconder_voter_id IS NULL OR seconder_voter_id = 0 ) AND seconder_name = ''", $vid, $b->id, $vid ) ); // phpcs:ignore
			$code = $n ? 'mv_seconded' : ( (int) $b->mover_voter_id === $vid ? 'mv_self' : 'mv_taken' );
		} elseif ( 'withdraw' === $do ) {
			if ( (int) $b->mover_voter_id === $vid ) {
				// No mover, no motion: the seconder goes too.
				$wpdb->query( $wpdb->prepare( "UPDATE $t SET mover_voter_id = NULL, mover_name = '', seconder_voter_id = NULL, seconder_name = '' WHERE id = %d AND status = 'draft'", $b->id ) ); // phpcs:ignore
			} elseif ( (int) $b->seconder_voter_id === $vid ) {
				$wpdb->query( $wpdb->prepare( "UPDATE $t SET seconder_voter_id = NULL, seconder_name = '' WHERE id = %d AND status = 'draft'", $b->id ) ); // phpcs:ignore
			} else {
				return 'mv_notnow';
			}
			$code = 'mv_withdrawn';
		} else {
			return 'mv_notnow';
		}
		if ( in_array( $code, array( 'mv_moved', 'mv_seconded', 'mv_withdrawn' ), true ) ) {
			$who = $voter->name ? $voter->name : $voter->email;
			FV_DB::audit( 'motion_people', $who . ': ' . $do . ' (' . __( 'from the meeting page', 'formal-voting' ) . ')', $meeting->id, $b->id );
		}
		return $code;
	}

	/**
	 * The candidates (elections) or choices (multiple-choice questions) of an item, shown on the agenda before the
	 * vote is called, and whenever the ballot itself or its results are not on the page.
	 */
	private static function candidates_list( $b ) {
		if ( FV_Items::is_motion_vote( $b ) || empty( $b->options ) ) {
			return '';
		}
		$elec = 'election' === $b->ballot_type;
		$out  = '<div class="fv-candidates"><h4>' . esc_html( FV_I18n::t( $elec ? 'cand_h' : 'choices_h' ) )
			. ( $b->max_choices > 1 ? ' <span class="fv-meta">· ' . esc_html( FV_I18n::t( $elec ? 'cand_seats' : 'choices_up_to', (int) $b->max_choices ) ) . '</span>' : '' ) . '</h4><ul>';
		foreach ( $b->options as $i => $unused ) {
			$out .= '<li>' . esc_html( FV_I18n::option( $b, $i ) ) . '</li>';
		}
		return $out . '</ul></div>';
	}

	private static function render_vote_area( $b, $meeting, $voter, $show_results ) {
		if ( ! FV_Items::is_votable( $b ) && FV_Items::is_motion_vote( $b ) ) {
			return;
		}
		if ( 'draft' === $b->status ) {
			echo self::candidates_list( $b ); // phpcs:ignore -- escaped inside.
			return;
		}
		if ( ! FV_Items::is_votable( $b ) ) {
			return;
		}
		$accepting = FV_Voting::is_accepting( $b );
		$eligible  = $voter && ( ! $meeting->committee_id || FV_Committees::can_vote( $voter, $meeting ) );
		$results   = $show_results && FV_Results::available( $b, $meeting );
		if ( ! $eligible ) {
			// Public, guests, non-voting members and absent members see the item without a ballot.
			if ( $accepting ) {
				echo '<p class="fv-meta">' . esc_html( FV_I18n::t( $voter ? 'vote_open_not_you' : 'vote_open_public' ) ) . '</p>';
			}
			if ( $results ) {
				echo FV_Results::render( $b, $meeting ); // phpcs:ignore -- escaped in render().
			} else {
				echo self::candidates_list( $b ); // phpcs:ignore -- escaped inside.
			}
			return;
		}
		$is_block  = FV_Weights::is_block( $b );
		$branch    = $is_block ? FV_Weights::branch( $voter, $meeting->id ) : null;
		$cast      = FV_DB::block_cast( $b->id, FV_Weights::block_key( $voter, $b ) );

		if ( $is_block && ! $branch ) {
			echo '<p class="fv-meta">' . esc_html( FV_I18n::t( 'not_delegate' ) ) . '</p>';
		} elseif ( $cast && (int) $cast->voter_id === (int) $voter->id && FV_Async::can_revote( $meeting, $b ) ) {
			// Asynchronous meeting: show what you chose, and let you change it until the meeting closes.
			$mine = FV_Async::my_choices( $b, $voter );
			$said = $mine ? implode( ', ', array_map( function ( $i ) use ( $b ) { return FV_I18n::option( $b, $i ); }, $mine ) ) : FV_I18n::t( 'abstained' );
			echo '<p class="fv-done">&#10003; ' . esc_html( FV_I18n::t( 'received_async', $said ) ) . '</p>';
			echo '<details class="fv-change-vote"><summary>' . esc_html( FV_I18n::t( 'change_vote' ) ) . '</summary>';
			self::render_form( $b, $meeting, $voter, $branch, (array) $mine );
			echo '</details>';
		} elseif ( $cast && (int) $cast->voter_id === (int) $voter->id ) {
			echo '<p class="fv-done">&#10003; ' . esc_html( $is_block ? FV_I18n::t( 'received_block', FV_I18n::branch_name( $branch ), self::votes_text( $cast->weight ) ) : FV_I18n::t( 'received' ) ) . '</p>';
		} elseif ( $cast ) {
			$by = FV_DB::voter( $cast->voter_id );
			echo '<p class="fv-done">&#10003; ' . esc_html( FV_I18n::t( 'cast_by_other', FV_I18n::branch_name( $branch ), self::votes_text( $cast->weight ), $by ? ( $by->name ? $by->name : $by->email ) : FV_I18n::t( 'another_del' ) ) ) . '</p>';
		} elseif ( $accepting ) {
			self::render_form( $b, $meeting, $voter, $branch );
		} elseif ( 'finalized' !== $b->status ) {
			echo '<p class="fv-meta">' . esc_html( FV_I18n::t( 'closed_wait' ) ) . '</p>';
		}
		$form_shown = ! ( $is_block && ! $branch ) && ! $cast && $accepting;
		if ( $results ) {
			echo FV_Results::render( $b, $meeting ); // phpcs:ignore -- escaped in render().
		} elseif ( ! $form_shown ) {
			echo self::candidates_list( $b ); // phpcs:ignore -- escaped inside.
		}
	}

	private static function render_form( $b, $meeting, $voter, $branch, $selected = array() ) {
		$weight = FV_Weights::for_voter( $voter, $b, $meeting );
		$multi  = $b->max_choices > 1;
		$elec   = 'election' === $b->ballot_type;
		?>
		<form method="post" class="fv-vote" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( FV_I18n::t( FV_Async::is_open( $meeting ) ? 'confirm_async' : 'confirm' ) ) ); ?>);">
			<input type="hidden" name="fv_action" value="vote">
			<input type="hidden" name="fv_meeting" value="<?php echo esc_attr( $meeting->id ); ?>">
			<input type="hidden" name="fv_ballot" value="<?php echo esc_attr( $b->id ); ?>">
			<?php wp_nonce_field( 'fv_vote_' . $meeting->id, '_fv_nonce' ); ?>
			<fieldset>
				<legend><?php echo esc_html( $multi ? FV_I18n::t( 'select_up_to', (int) $b->max_choices ) : FV_I18n::t( 'select_one' ) ); ?></legend>
				<?php foreach ( $b->options as $i => $unused ) : ?>
					<label class="fv-opt">
						<input class="fv-choice" type="<?php echo $multi ? 'checkbox' : 'radio'; ?>" name="fv_choice[]" value="<?php echo esc_attr( $i ); ?>" <?php echo ( $multi || $elec ) ? '' : 'required'; ?> <?php checked( in_array( (int) $i, array_map( 'intval', $selected ), true ) ); ?>>
						<span><?php echo esc_html( FV_I18n::option( $b, $i ) ); ?></span>
					</label>
				<?php endforeach; ?>
				<?php if ( $elec ) : ?>
					<label class="fv-opt fv-opt-abstain">
						<input class="fv-abstain" type="checkbox" name="fv_abstain" value="1">
						<span><?php echo esc_html( FV_I18n::t( 'abstain_elec' ) ); ?></span>
					</label>
				<?php endif; ?>
			</fieldset>
			<?php if ( $branch ) : ?>
				<?php $cls = FV_Weights::class_for( $branch->members ); ?>
				<p class="fv-weight"><?php echo esc_html( FV_I18n::t( 'block_info', FV_I18n::branch_name( $branch ), $cls['class'], self::votes_text( $weight ) ) ); ?></p>
			<?php endif; ?>
			<?php if ( $b->closes_at ) : ?>
				<p class="fv-meta"><?php echo esc_html( FV_I18n::t( 'closes', FV_I18n::datetime( $b->closes_at ) ) ); ?></p>
			<?php endif; ?>
			<button type="submit" class="fv-btn"><?php echo esc_html( FV_I18n::t( 'submit' ) ); ?></button>
		</form>
		<?php if ( $elec || $multi ) : ?>
		<script>
		(function(f){
			var max=<?php echo (int) $b->max_choices; ?>, boxes=f.querySelectorAll('.fv-choice'), ab=f.querySelector('.fv-abstain');
			function sync(){
				var n=0; boxes.forEach(function(x){ if(x.checked){ n++; } });
				boxes.forEach(function(x){ x.disabled = (ab && ab.checked) || (!x.checked && x.type==='checkbox' && n>=max); });
			}
			f.addEventListener('change',function(e){ if(ab && e.target===ab && ab.checked){ boxes.forEach(function(x){ x.checked=false; }); } sync(); });
			f.addEventListener('submit',function(e){
				var n=0; boxes.forEach(function(x){ if(x.checked){ n++; } });
				if(!n && !(ab && ab.checked)){ e.preventDefault(); e.stopImmediatePropagation(); alert(<?php echo wp_json_encode( FV_I18n::t( 'msg_choose' ) ); ?>); }
			}, true);
			sync();
		})(document.currentScript.previousElementSibling);
		</script>
		<?php endif; ?>
		<?php
	}
}
