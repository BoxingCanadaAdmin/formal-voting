<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Voter-facing page: [formal_voting meeting="ID"]
 * Optional attribute show_results="yes" shows finalized results to signed-in voters.
 */
class FV_Frontend {

	public static function init() {
		add_shortcode( 'formal_voting', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ), 1 );
	}

	private static function page_url() {
		$id = get_queried_object_id();
		return $id ? get_permalink( $id ) : home_url( '/' );
	}

	private static function redirect( $url, $msg ) {
		wp_safe_redirect( add_query_arg( 'fv_msg', $msg, $url ) . '#fv' );
		exit;
	}

	public static function handle() {
		$post = get_queried_object();
		if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'formal_voting' ) ) {
			// Personalised, session-dependent page: never serve from cache.
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}

		// Magic link click.
		if ( isset( $_GET['fv_token'], $_GET['fv_m'] ) ) {
			$meeting_id = absint( $_GET['fv_m'] );
			$voter      = FV_Auth::consume_link( sanitize_text_field( wp_unslash( $_GET['fv_token'] ) ), $meeting_id );
			header( 'Referrer-Policy: no-referrer' );
			$url = remove_query_arg( array( 'fv_token', 'fv_m', 'fv_msg' ) );
			self::redirect( $url, $voter ? 'verified' : 'badlink' );
		}

		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST['fv_action'] ) ) {
			return;
		}

		$action     = sanitize_key( $_POST['fv_action'] );
		$meeting_id = isset( $_POST['fv_meeting'] ) ? absint( $_POST['fv_meeting'] ) : 0;
		$meeting    = FV_DB::meeting( $meeting_id );
		$url        = self::page_url();
		if ( ! $meeting ) {
			return;
		}

		if ( ! isset( $_POST['_fv_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_fv_nonce'] ) ), 'fv_' . $action . '_' . $meeting_id ) ) {
			self::redirect( $url, 'expired' );
		}

		switch ( $action ) {
			case 'request':
				$email = isset( $_POST['fv_email'] ) ? sanitize_email( wp_unslash( $_POST['fv_email'] ) ) : '';
				$res   = FV_Auth::request_link( $meeting, $email, $url );
				if ( is_wp_error( $res ) ) {
					self::redirect( $url, 'rate' === substr( $res->get_error_code(), 5 ) ? 'rate' : 'bademail' );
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
				$ballot = FV_DB::ballot( isset( $_POST['fv_ballot'] ) ? absint( $_POST['fv_ballot'] ) : 0 );
				if ( ! $ballot ) {
					self::redirect( $url, 'closed' );
				}
				FV_Voting::apply_schedule( $meeting_id );
				$ballot  = FV_DB::ballot( $ballot->id );
				$choices = isset( $_POST['fv_choice'] ) ? wp_unslash( $_POST['fv_choice'] ) : array(); // Validated against option keys in cast().
				$res     = FV_Voting::cast( $ballot, $voter, $meeting, $choices );
				if ( is_wp_error( $res ) ) {
					set_transient( 'fv_err_' . $voter->id, $res->get_error_message(), 60 );
					self::redirect( $url, 'error' );
				}
				self::redirect( $url, 'voted' );
				break;
		}
	}

	private static function message( $code, $voter ) {
		$map = array(
			'sent'      => array( 'info', __( 'If that email address is on the voter list for this meeting, a private voting link has been sent to it. Check your inbox (and spam folder). The link expires in 30 minutes.', 'formal-voting' ) ),
			'verified'  => array( 'success', __( 'Your email has been verified. You can now vote.', 'formal-voting' ) ),
			'badlink'   => array( 'error', __( 'That voting link is invalid or has expired. Please request a new one below.', 'formal-voting' ) ),
			'bademail'  => array( 'error', __( 'Please enter a valid email address.', 'formal-voting' ) ),
			'rate'      => array( 'error', __( 'Too many requests. Please wait a few minutes and try again.', 'formal-voting' ) ),
			'expired'   => array( 'error', __( 'Your form expired. Please try again.', 'formal-voting' ) ),
			'session'   => array( 'error', __( 'Your voting session has expired. Please verify your email again.', 'formal-voting' ) ),
			'voted'     => array( 'success', __( 'Thank you — your vote has been received.', 'formal-voting' ) ),
			'loggedout' => array( 'info', __( 'You have signed out.', 'formal-voting' ) ),
			'closed'    => array( 'error', __( 'That ballot is not open for voting.', 'formal-voting' ) ),
		);
		if ( 'error' === $code && $voter ) {
			$m = get_transient( 'fv_err_' . $voter->id );
			delete_transient( 'fv_err_' . $voter->id );
			return array( 'error', $m ? $m : __( 'Your vote could not be recorded.', 'formal-voting' ) );
		}
		return isset( $map[ $code ] ) ? $map[ $code ] : null;
	}

	public static function shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'meeting' => 0, 'show_results' => 'no' ), $atts, 'formal_voting' );
		$meeting = FV_DB::meeting( absint( $atts['meeting'] ) );
		if ( ! $meeting ) {
			return '<p>' . esc_html__( 'Voting is not available: meeting not found.', 'formal-voting' ) . '</p>';
		}
		FV_Voting::apply_schedule( $meeting->id );
		wp_enqueue_style( 'fv-front', FV_URL . 'assets/front.css', array(), FV_VERSION );

		$voter = FV_Auth::current_voter( $meeting->id );
		$msg   = isset( $_GET['fv_msg'] ) ? self::message( sanitize_key( $_GET['fv_msg'] ), $voter ) : null;

		ob_start();
		echo '<div id="fv" class="fv">';
		echo '<h2 class="fv-title">' . esc_html( $meeting->title ) . '</h2>';
		if ( $msg ) {
			printf( '<div class="fv-notice fv-%s" role="status">%s</div>', esc_attr( $msg[0] ), esc_html( $msg[1] ) );
		}

		if ( ! $voter ) {
			self::render_login( $meeting );
		} else {
			self::render_ballots( $meeting, $voter, 'yes' === $atts['show_results'] );
		}
		echo '</div>';
		return ob_get_clean();
	}

	private static function render_login( $meeting ) {
		?>
		<div class="fv-card">
			<h3><?php esc_html_e( 'Verify your email to vote', 'formal-voting' ); ?></h3>
			<p><?php esc_html_e( 'Enter the email address registered for this meeting. We will send you a private link that signs you in to vote.', 'formal-voting' ); ?></p>
			<form method="post" class="fv-login">
				<input type="hidden" name="fv_action" value="request">
				<input type="hidden" name="fv_meeting" value="<?php echo esc_attr( $meeting->id ); ?>">
				<?php wp_nonce_field( 'fv_request_' . $meeting->id, '_fv_nonce' ); ?>
				<label for="fv_email"><?php esc_html_e( 'Email address', 'formal-voting' ); ?></label>
				<input type="email" id="fv_email" name="fv_email" required autocomplete="email">
				<button type="submit" class="fv-btn"><?php esc_html_e( 'Send my voting link', 'formal-voting' ); ?></button>
			</form>
		</div>
		<?php
	}

	private static function render_ballots( $meeting, $voter, $show_results ) {
		$ballots = array_filter( FV_DB::ballots( $meeting->id ), function ( $b ) {
			return 'draft' !== $b->status;
		} );
		$pending = 0;
		?>
		<div class="fv-who">
			<span>
				<?php
				/* translators: %s: voter name or email */
				printf( esc_html__( 'Voting as %s', 'formal-voting' ), '<strong>' . esc_html( $voter->name ? $voter->name : $voter->email ) . '</strong>' );
				if ( $voter->province ) {
					echo ' · ' . esc_html( $voter->province );
				}
				?>
			</span>
			<form method="post">
				<input type="hidden" name="fv_action" value="logout">
				<input type="hidden" name="fv_meeting" value="<?php echo esc_attr( $meeting->id ); ?>">
				<?php wp_nonce_field( 'fv_logout_' . $meeting->id, '_fv_nonce' ); ?>
				<button type="submit" class="fv-link"><?php esc_html_e( 'Sign out', 'formal-voting' ); ?></button>
			</form>
		</div>
		<?php
		if ( ! $ballots ) {
			echo '<div class="fv-card"><p>' . esc_html__( 'No ballots are open yet. This page will refresh automatically when voting begins.', 'formal-voting' ) . '</p></div>';
		}

		foreach ( $ballots as $b ) {
			$is_block  = FV_Weights::is_block( $b );
			$branch    = $is_block ? FV_Weights::branch( $voter, $meeting->id ) : null;
			$cast      = FV_DB::block_cast( $b->id, FV_Weights::block_key( $voter, $b ) );
			$accepting = FV_Voting::is_accepting( $b );
			echo '<div class="fv-card fv-ballot">';
			echo '<div class="fv-ballot-head"><h3>' . esc_html( $b->title ) . '</h3>';
			echo '<span class="fv-tag">' . esc_html( 'secret' === $b->secrecy ? __( 'Secret ballot', 'formal-voting' ) : __( 'Recorded vote', 'formal-voting' ) ) . '</span></div>';
			if ( $b->description ) {
				echo '<div class="fv-desc">' . wp_kses_post( wpautop( $b->description ) ) . '</div>';
			}

			if ( $is_block && ! $branch ) {
				echo '<p class="fv-meta">' . esc_html__( 'This ballot is voted by Provincial/Territorial Branches. You are not registered as a delegate of a Branch, so you cannot vote on it.', 'formal-voting' ) . '</p>';
			} elseif ( $cast && (int) $cast->voter_id === (int) $voter->id ) {
				echo '<p class="fv-done">&#10003; ' . esc_html(
					$is_block
						/* translators: 1: branch 2: votes */
						? sprintf( _n( "Your Branch's block vote (%2\$s vote for %1\$s) has been received.", "Your Branch's block vote (%2\$s votes for %1\$s) has been received.", (int) $cast->weight, 'formal-voting' ), $branch->name, FV_Weights::fmt( $cast->weight ) )
						: __( 'Your vote on this ballot has been received.', 'formal-voting' )
				) . '</p>';
			} elseif ( $cast ) {
				$by = FV_DB::voter( $cast->voter_id );
				/* translators: 1: branch 2: votes 3: delegate name */
				echo '<p class="fv-done">&#10003; ' . esc_html( sprintf( __( '%1$s\'s block of %2$s vote(s) has already been cast by %3$s.', 'formal-voting' ), $branch->name, FV_Weights::fmt( $cast->weight ), $by ? ( $by->name ? $by->name : $by->email ) : __( 'another delegate', 'formal-voting' ) ) ) . '</p>';
			} elseif ( $accepting ) {
				$pending++;
				$weight = FV_Weights::for_voter( $voter, $b, $meeting );
				$multi  = $b->max_choices > 1;
				?>
				<form method="post" class="fv-vote" onsubmit="return confirm('<?php echo esc_js( __( 'Submit your vote? It cannot be changed afterwards.', 'formal-voting' ) ); ?>');">
					<input type="hidden" name="fv_action" value="vote">
					<input type="hidden" name="fv_meeting" value="<?php echo esc_attr( $meeting->id ); ?>">
					<input type="hidden" name="fv_ballot" value="<?php echo esc_attr( $b->id ); ?>">
					<?php wp_nonce_field( 'fv_vote_' . $meeting->id, '_fv_nonce' ); ?>
					<fieldset>
						<legend>
							<?php
							if ( $multi ) {
								/* translators: %d: max choices */
								printf( esc_html__( 'Select up to %d', 'formal-voting' ), (int) $b->max_choices );
							} else {
								esc_html_e( 'Select one', 'formal-voting' );
							}
							?>
						</legend>
						<?php foreach ( $b->options as $i => $label ) : ?>
							<label class="fv-opt">
								<input type="<?php echo $multi ? 'checkbox' : 'radio'; ?>" name="fv_choice[]" value="<?php echo esc_attr( $i ); ?>" <?php echo $multi ? '' : 'required'; ?>>
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<?php if ( $is_block ) : ?>
						<p class="fv-weight">
							<?php
							$cls = FV_Weights::class_for( $branch->members );
							/* translators: 1: branch 2: class letter 3: votes */
							printf( esc_html( _n( 'You are voting for %1$s (Class %2$s Member): %3$d vote.', 'You are voting for %1$s (Class %2$s Member): %3$d votes, cast as one block.', (int) $weight, 'formal-voting' ) ), '<strong>' . esc_html( $branch->name ) . '</strong>', esc_html( $cls['class'] ), (int) $weight );
							echo ' ' . esc_html__( 'The first delegate of your Branch to submit casts the whole block for the Branch.', 'formal-voting' );
							?>
						</p>
					<?php endif; ?>
					<?php if ( $b->closes_at ) : ?>
						<p class="fv-meta">
							<?php
							/* translators: %s: date/time */
							printf( esc_html__( 'Voting closes %s', 'formal-voting' ), esc_html( FV_DB::local( $b->closes_at ) ) );
							?>
						</p>
					<?php endif; ?>
					<button type="submit" class="fv-btn"><?php esc_html_e( 'Submit vote', 'formal-voting' ); ?></button>
				</form>
				<?php
			} else {
				echo '<p class="fv-meta">' . esc_html__( 'Voting on this ballot is closed.', 'formal-voting' ) . '</p>';
			}

			if ( $show_results && 'finalized' === $b->status && $b->results ) {
				self::render_results( $b );
			}
			echo '</div>';
		}

		// While nothing is waiting for this voter's input, refresh so newly opened ballots appear.
		if ( 0 === $pending ) {
			echo '<p class="fv-meta">' . esc_html__( 'This page refreshes every 30 seconds to show newly opened ballots.', 'formal-voting' ) . '</p>';
			echo '<script>setTimeout(function(){var u=new URL(window.location.href);u.searchParams.delete("fv_msg");u.hash="";if(u.toString()===window.location.href){window.location.reload();}else{window.location.replace(u.toString());}},30000);</script>';
		}
	}

	private static function render_results( $b ) {
		$r        = $b->results;
		$weighted = 'weighted' === $b->weighting;
		$base     = $weighted ? (float) $r['weight_cast'] : (float) $r['ballots'];
		echo '<table class="fv-results"><thead><tr><th>' . esc_html__( 'Option', 'formal-voting' ) . '</th><th>' . esc_html( $weighted ? __( 'Weighted', 'formal-voting' ) : __( 'Votes', 'formal-voting' ) ) . '</th><th>%</th></tr></thead><tbody>';
		foreach ( $r['options'] as $o ) {
			$v = $weighted ? (float) $o['weight'] : (float) $o['count'];
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $o['label'] ),
				esc_html( FV_Weights::fmt( $v ) ),
				esc_html( $base > 0 ? number_format_i18n( 100 * $v / $base, 1 ) . '%' : '—' )
			);
		}
		echo '</tbody></table>';
	}
}
