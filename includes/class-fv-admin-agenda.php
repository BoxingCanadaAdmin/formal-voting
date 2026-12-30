<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin: the meeting agenda, the item editor, and the chair's screen for each item
 * (mover/seconder, amendments, outcomes without a vote, current item, minutes notes).
 */
class FV_Admin_Agenda {

	public static function init() {
		foreach ( array( 'save_item', 'item_people', 'item_dispose', 'item_reinstate', 'set_current', 'next_item', 'item_complete', 'item_notes', 'download_minutes', 'attach_add', 'attach_delete', 'attach_move', 'attach_edit', 'duplicate_item', 'election_declare', 'step_item', 'item_carry' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	private static function item_url( $id ) {
		return FV_Admin::url( array( 'view' => 'item', 'id' => $id ) );
	}

	/* ================================================================== */
	/* Agenda table on the meeting screen                                  */
	/* ================================================================== */

	public static function render_agenda( $m, $voters ) {
		$agenda  = FV_DB::agenda( $m->id );
		$numbers = FV_Items::numbers( $agenda );
		$current = (int) $m->current_item_id;
		$count   = count( $agenda );

		echo '<h2>' . esc_html__( 'Agenda', 'formal-voting' ) . '</h2>';
		echo '<p class="fv-toolbar">';
		printf( '<a class="button button-primary" href="%s">%s</a> ', esc_url( FV_Admin::url( array( 'view' => 'ballot', 'meeting' => $m->id ) ) ), esc_html__( 'Add agenda item', 'formal-voting' ) );
		if ( $agenda ) {
			$run_id = $current ? $current : (int) $agenda[0]->id;
			printf( '<a class="button button-primary" href="%s">%s</a> ', esc_url( self::item_url( $run_id ) ), esc_html( $current ? __( 'Run meeting: current item ›', 'formal-voting' ) : __( 'Run meeting ›', 'formal-voting' ) ) );
			self::step_buttons( $m, $agenda, $current, 'meeting' );
		}
		printf( '<a class="button" href="%s">%s</a> ', esc_url( FV_Admin::url( array( 'view' => 'turnout', 'id' => $m->id ) ) ), esc_html__( 'Turnout', 'formal-voting' ) );
		echo '<span class="fv-minutes">' . esc_html__( 'Minutes (PDF):', 'formal-voting' ) . ' ';
		foreach ( array( 'en' => 'English', 'fr' => 'Français' ) as $l => $label ) {
			printf( '<a class="button button-small" href="%s">%s</a> ', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fv_download_minutes&meeting_id=' . $m->id . '&lang=' . $l ), 'fv_download_minutes' ) ), esc_html( $label ) );
		}
		echo '</span></p>';
		if ( $count > 1 ) {
			echo '<p class="description">' . esc_html__( 'Drag the handle (or use the arrows) to change the order. Voters see the agenda in this order.', 'formal-voting' ) . ' <span id="fv-order-status" role="status"></span></p>';
		}

		echo '<table class="widefat striped fv-ballots fv-agenda"><thead><tr><th class="fv-col-order">' . esc_html__( 'Order', 'formal-voting' ) . '</th><th>' . esc_html__( 'Item', 'formal-voting' ) . '</th><th>' . esc_html__( 'Motion', 'formal-voting' ) . '</th><th>' . esc_html__( 'Vote', 'formal-voting' ) . '</th><th>' . esc_html__( 'Actions', 'formal-voting' ) . '</th></tr></thead>';
		echo '<tbody id="fv-ballot-sort" data-meeting="' . (int) $m->id . '">';
		if ( ! $agenda ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No agenda items yet.', 'formal-voting' ) . '</td></tr>';
		}
		$mn_pending = FV_Minute_Notes::pending_by_item( $m->id );
		$movable    = count( array_filter( $agenda, function ( $x ) { return ! FV_Specials::is_special( $x ); } ) );
		foreach ( $agenda as $pos => $b ) {
			$is_cur = $current === (int) $b->id;
			$pinned = FV_Specials::is_special( $b );
			echo '<tr data-id="' . (int) $b->id . '" class="' . ( $is_cur ? 'fv-current-row' : '' ) . ( FV_Items::is_done( $b ) ? ' fv-done-row' : '' ) . ( $pinned ? ' fv-pinned' : '' ) . '"><td class="fv-col-order">';
			if ( $pinned ) {
				echo '<span class="fv-pin" title="' . esc_attr__( 'Standing item: always at the end of the agenda', 'formal-voting' ) . '">&#128204;</span>';
			}
			if ( $count > 1 && ! $pinned ) {
				echo '<span class="fv-handle" title="' . esc_attr__( 'Drag to reorder', 'formal-voting' ) . '" aria-hidden="true">&#8942;&#8942;</span>';
			}
			echo '<span class="fv-pos">' . esc_html( $numbers[ $b->id ] ) . '</span>';
			if ( $count > 1 && ! $pinned ) {
				echo '<span class="fv-arrows">';
				foreach ( array( 'up' => array( '&#9650;', __( 'Move up', 'formal-voting' ), 0 === $pos ), 'down' => array( '&#9660;', __( 'Move down', 'formal-voting' ), $pos === $movable - 1 ) ) as $dir => $cfg ) {
					FV_Admin::form_open( 'move_ballot', array( 'ballot_id' => $b->id, 'dir' => $dir ), 'class="fv-inline"' );
					printf( '<button class="button-link fv-move" %s aria-label="%s" title="%s">%s</button></form>', $cfg[2] ? 'disabled' : '', esc_attr( $cfg[1] . ': ' . FV_DB::title( $b ) ), esc_attr( $cfg[1] ), $cfg[0] ); // phpcs:ignore
				}
				echo '</span>';
			}
			echo '</td><td>';
			echo '<strong><a href="' . esc_url( self::item_url( $b->id ) ) . '">' . esc_html( FV_DB::title( $b ) ) . '</a></strong>';
			if ( '' !== ( $cl = FV_Items::carry_label( $b ) ) ) {
				echo ' <span class="fv-badge fv-badge-carry fv-carry-' . esc_attr( $b->carry ) . '" title="' . esc_attr__( 'Will be added to the next meeting', 'formal-voting' ) . '">' . ( 'recurring' === $b->carry ? '&#8635; ' : '&#8594; ' ) . esc_html( $cl ) . '</span>';
			}
			if ( ! empty( $mn_pending[ (int) $b->id ] ) ) {
				/* translators: %d count */
				echo ' <a class="fv-badge fv-badge-pending" href="' . esc_url( self::item_url( $b->id ) . '#fv-mnotes' ) . '">' . esc_html( sprintf( _n( '%d minutes contribution', '%d minutes contributions', $mn_pending[ (int) $b->id ], 'formal-voting' ), $mn_pending[ (int) $b->id ] ) ) . '</a>';
			}
			if ( $is_cur ) {
				echo ' <span class="fv-badge fv-badge-current">' . esc_html__( 'Current item', 'formal-voting' ) . '</span>';
			}
			echo $b->title_fr ? '<br>' . FV_DB::other_title( $b->title, $b->title_fr ) : '';
			echo '<br><span class="description">' . esc_html( self::type_summary( $b ) ) . ( $b->title_fr ? '' : ' · ' . __( 'French title missing', 'formal-voting' ) ) . '</span>';
			foreach ( $b->children as $c ) {
				printf(
					'<div class="fv-child"><span class="fv-pos">%s</span> <a href="%s">%s</a> <span class="description">— %s</span></div>',
					esc_html( $numbers[ $c->id ] ),
					esc_url( self::item_url( $c->id ) ),
					esc_html( FV_Items::type_label( $c ) ),
					esc_html( self::motion_summary( $c ) . ( 'draft' !== $c->status ? ' · ' . self::vote_word( $c ) : '' ) )
				);
				if ( FV_Items::is_votable( $c ) ) {
					echo '<div class="fv-child-vote">' . self::vote_cell( $c, $m ) . '</div>'; // phpcs:ignore -- escaped inside.
				}
			}
			echo '</td><td>' . esc_html( self::motion_summary( $b ) ) . '</td>';
			echo '<td class="fv-vote-cell">' . self::vote_cell( $b, $m ) . '</td>'; // phpcs:ignore -- escaped inside.
			echo '<td class="fv-actions">';
			printf( '<a class="button button-primary" href="%s">%s</a> ', esc_url( self::item_url( $b->id ) ), esc_html__( 'Manage', 'formal-voting' ) );
			if ( ! $pinned ) {
				FV_Admin::form_open( 'duplicate_item', array( 'item_id' => $b->id, 'target_meeting_id' => $m->id, 'back' => 'meeting' ), 'class="fv-inline"' );
				echo '<button class="button" title="' . esc_attr__( 'Copy this item, placed right after it', 'formal-voting' ) . '">' . esc_html__( 'Duplicate', 'formal-voting' ) . '</button></form> ';
			}
			if ( ! $is_cur ) {
				FV_Admin::form_open( 'set_current', array( 'meeting_id' => $m->id, 'item_id' => $b->id ), 'class="fv-inline"' );
				echo '<button class="button">' . esc_html__( 'Make current', 'formal-voting' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $count > 1 ) {
			FV_Admin::sort_script( $m->id );
		}
		// While a vote is open, refresh the counts as votes come in.
		if ( FV_DB::ballots( $m->id, 'open' ) ) {
			echo FV_Frontend::poll_script( $m->id, FV_Results::signature( $m, null, true ), true ); // phpcs:ignore
		}
	}

	/**
	 * The meeting screen's Vote column: status, the count so far (for / against / abstain, or each choice),
	 * how many have voted and how many are still to vote, and the Open / Close / Finalize buttons.
	 */
	public static function vote_cell( $b, $m ) {
		if ( ! FV_Items::is_votable( $b ) ) {
			return '<span class="description">' . esc_html__( 'No vote', 'formal-voting' ) . '</span>';
		}
		if ( 'draft' === $b->status && ( FV_Items::is_disposed( $b ) || in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true ) ) ) {
			return '<span class="description">' . esc_html( 'acclaimed' === $b->motion_state ? __( 'Acclaimed', 'formal-voting' ) : ( 'unfilled' === $b->motion_state ? __( 'Unfilled', 'formal-voting' ) : __( 'No vote taken', 'formal-voting' ) ) ) . '</span>';
		}
		$out = FV_Admin::status_badge( $b->status );
		if ( 'draft' !== $b->status ) {
			$a     = FV_Results::analyse( $b, $m );
			$fmt   = function ( $v ) {
				return esc_html( floor( $v ) == $v ? number_format_i18n( $v ) : number_format_i18n( $v, 2 ) );
			};
			$rows  = array();
			if ( FV_Items::is_motion_vote( $b ) ) {
				$rows[] = '<span class="fv-vc fv-vc-for">' . esc_html__( 'For', 'formal-voting' ) . ' <strong>' . $fmt( $a['for'] ) . '</strong></span>';
				$rows[] = '<span class="fv-vc fv-vc-against">' . esc_html__( 'Against', 'formal-voting' ) . ' <strong>' . $fmt( $a['against'] ) . '</strong></span>';
				$rows[] = '<span class="fv-vc">' . esc_html__( 'Abstain', 'formal-voting' ) . ' <strong>' . $fmt( $a['abstain'] ) . '</strong></span>';
			} else {
				foreach ( $a['tally']['options'] as $i => $o ) {
					$rows[] = '<span class="fv-vc">' . esc_html( $o['label'] ) . ' <strong>' . $fmt( $a['weighted'] ? $o['weight'] : $o['count'] ) . '</strong></span>';
				}
				if ( $a['abstain'] > 0 ) {
					$rows[] = '<span class="fv-vc">' . esc_html__( 'Abstain', 'formal-voting' ) . ' <strong>' . $fmt( $a['abstain'] ) . '</strong></span>';
				}
			}
			$cast   = (int) FV_Voting::participation_count( $b->id );
			$units  = (int) $a['units'];
			$left   = max( 0, $units - $cast );
			$out   .= '<div class="fv-vote-counts">' . implode( ' ', $rows ) . '</div>';
			/* translators: 1: number who have voted, 2: number eligible, 3: number still to vote */
			$out   .= '<div class="fv-vote-turnout">' . esc_html( sprintf( __( 'Voted %1$d of %2$d · Outstanding %3$d', 'formal-voting' ), $cast, $units, $left ) ) . '</div>';
			if ( $a['weighted'] ) {
				$out .= '<div class="description">' . esc_html__( 'Weighted votes', 'formal-voting' ) . '</div>';
			}
		}
		ob_start();
		FV_Admin::ballot_buttons( $b, 'meeting' );
		$btns = trim( ob_get_clean() );
		return $out . ( $btns ? '<div class="fv-vote-btns">' . $btns . '</div>' : '' );
	}

	public static function type_summary( $b ) {
		$t = FV_Items::type_label( $b );
		switch ( FV_Items::vote_kind( $b ) ) {
			case 'motion':
				$t .= ' · ' . ( 'two_thirds' === $b->pass_rule ? __( 'motion, 2/3 required', 'formal-voting' ) : __( 'motion, majority', 'formal-voting' ) );
				break;
			case 'election':
				/* translators: %d seats */
				$t .= ' · ' . sprintf( _n( '%d seat', '%d seats', (int) $b->max_choices, 'formal-voting' ), (int) $b->max_choices );
				break;
			case 'question':
				$t .= FV_Items::has_motion( $b ) ? ' · ' . __( 'with motion', 'formal-voting' ) : '';
				break;
			default:
				$t .= ' · ' . __( 'no vote', 'formal-voting' );
		}
		if ( FV_Items::is_votable( $b ) ) {
			$t .= ' · ' . ( 'weighted' === $b->weighting ? __( 'Member class', 'formal-voting' ) : __( 'equal', 'formal-voting' ) ) . ' · ' . ( 'secret' === $b->secrecy ? __( 'secret', 'formal-voting' ) : __( 'recorded', 'formal-voting' ) );
		}
		return $t;
	}

	public static function motion_summary( $b ) {
		if ( ! FV_Items::has_motion( $b ) ) {
			return '—';
		}
		$s     = FV_Items::state_label( FV_Items::motion_state( $b ) );
		$who   = array();
		if ( FV_Items::has_person( $b, 'mover' ) ) {
			/* translators: %s person */
			$who[] = sprintf( __( 'moved by %s', 'formal-voting' ), FV_Items::person( $b, 'mover' ) );
		}
		if ( FV_Items::has_person( $b, 'seconder' ) ) {
			/* translators: %s person */
			$who[] = sprintf( __( 'seconded by %s', 'formal-voting' ), FV_Items::person( $b, 'seconder' ) );
		}
		return $s . ( $who ? ' — ' . implode( ', ', $who ) : '' );
	}

	private static function vote_word( $b ) {
		$l = array( 'draft' => __( 'vote not opened', 'formal-voting' ), 'open' => __( 'voting open', 'formal-voting' ), 'closed' => __( 'voting closed', 'formal-voting' ), 'finalized' => __( 'finalized', 'formal-voting' ) );
		return $l[ $b->status ] ?? $b->status;
	}

	/* ================================================================== */
	/* Person picker (voter list or typed name)                            */
	/* ================================================================== */

	private static function person_picker( $role, $label, $b, $voters, $disabled = false ) {
		$vid  = $b ? (int) $b->{$role . '_voter_id'} : 0;
		$name = $b ? (string) $b->{$role . '_name'} : '';
		$sel  = $vid ? (string) $vid : ( '' !== $name ? 'other' : '' );
		echo '<div class="fv-person"><label><span class="fv-person-label">' . esc_html( $label ) . '</span> ';
		echo '<select name="' . esc_attr( $role ) . '_pick" class="fv-person-select" ' . disabled( $disabled, true, false ) . '>';
		echo '<option value="">' . esc_html__( '— Not yet —', 'formal-voting' ) . '</option>';
		foreach ( $voters as $v ) {
			printf( '<option value="%d" %s>%s</option>', (int) $v->id, selected( $sel, (string) $v->id, false ), esc_html( ( $v->name ? $v->name : $v->email ) . ( $v->province ? ' (' . $v->province . ')' : '' ) ) );
		}
		printf( '<option value="other" %s>%s</option>', selected( $sel, 'other', false ), esc_html__( 'Someone else (type a name)…', 'formal-voting' ) );
		echo '</select></label> ';
		printf( '<input type="text" name="%s_name" value="%s" placeholder="%s" class="fv-person-name" %s>', esc_attr( $role ), esc_attr( $name ), esc_attr__( 'Name', 'formal-voting' ), disabled( $disabled, true, false ) );
		echo '</div>';
	}

	private static function person_script() {
		?>
		<script>
		document.querySelectorAll('.fv-person').forEach(function(w){
			var s=w.querySelector('select'), t=w.querySelector('.fv-person-name');
			function sync(){ t.style.display = s.value==='other' ? '' : 'none'; }
			s.addEventListener('change',function(){ sync(); if(s.value==='other'){ t.focus(); } }); sync();
		});
		</script>
		<?php
	}

	/** Read mover/seconder from a form. Returns array of columns or WP_Error. */
	private static function read_people( $mid ) {
		$out = array();
		foreach ( array( 'mover', 'seconder' ) as $role ) {
			$pick = sanitize_text_field( wp_unslash( $_POST[ $role . '_pick' ] ?? '' ) );
			$name = sanitize_text_field( wp_unslash( $_POST[ $role . '_name' ] ?? '' ) );
			$out[ $role . '_voter_id' ] = null;
			$out[ $role . '_name' ]     = '';
			if ( ctype_digit( $pick ) ) {
				$v = FV_DB::voter( (int) $pick );
				if ( ! $v || (int) $v->meeting_id !== (int) $mid ) {
					return new WP_Error( 'fv_person', __( 'Unknown voter selected.', 'formal-voting' ) );
				}
				$out[ $role . '_voter_id' ] = (int) $pick;
			} elseif ( 'other' === $pick ) {
				if ( '' === $name ) {
					/* translators: %s role */
					return new WP_Error( 'fv_person', sprintf( __( 'Type the %s\'s name, or pick a voter.', 'formal-voting' ), 'mover' === $role ? __( 'mover', 'formal-voting' ) : __( 'seconder', 'formal-voting' ) ) );
				}
				$out[ $role . '_name' ] = $name;
			}
		}
		$has = function ( $r ) use ( $out ) {
			return $out[ $r . '_voter_id' ] || '' !== $out[ $r . '_name' ];
		};
		if ( $has( 'seconder' ) && ! $has( 'mover' ) ) {
			return new WP_Error( 'fv_person', __( 'A motion must be moved before it can be seconded.', 'formal-voting' ) );
		}
		if ( $has( 'seconder' ) && ( ( $out['mover_voter_id'] && $out['mover_voter_id'] === $out['seconder_voter_id'] ) || ( '' !== $out['mover_name'] && strtolower( $out['mover_name'] ) === strtolower( $out['seconder_name'] ) ) ) ) {
			return new WP_Error( 'fv_person', __( 'The seconder must be a different person from the mover.', 'formal-voting' ) );
		}
		return $out;
	}

	/* ================================================================== */
	/* Item editor                                                         */
	/* ================================================================== */

	/**
	 * Item form. $embedded: shown inside the item page (no heading); otherwise a page of its own
	 * (new item, new amendment) with the agenda column on the left.
	 */
	public static function view_editor( $meeting_id, $id, $parent_id = 0, $embedded = false ) {
		if ( ! $embedded ) {
			$m = FV_DB::meeting( $meeting_id );
			if ( $m ) {
				$agenda = FV_DB::agenda( $m->id );
				echo '<div class="fv-run">';
				self::agenda_sidebar( $m, $agenda, FV_Items::numbers( $agenda ), (int) ( $parent_id ? $parent_id : $id ) );
				echo '<div class="fv-run-main">';
				self::editor_body( $meeting_id, $id, $parent_id, false );
				echo '</div></div>';
				return;
			}
		}
		self::editor_body( $meeting_id, $id, $parent_id, $embedded );
	}

	private static function editor_body( $meeting_id, $id, $parent_id, $embedded ) {
		$m      = FV_DB::meeting( $meeting_id );
		$b      = $id ? FV_DB::ballot( $id ) : null;
		$parent = $parent_id ? FV_DB::ballot( $parent_id ) : ( $b && $b->parent_id ? FV_DB::ballot( $b->parent_id ) : null );
		if ( ! $m || ( $b && (int) $b->meeting_id !== (int) $m->id ) || ( $parent && (int) $parent->meeting_id !== (int) $m->id ) ) {
			echo '<p>' . esc_html__( 'Not found.', 'formal-voting' ) . '</p>';
			return;
		}
		if ( $b && 'draft' !== $b->status ) {
			echo '<p>' . esc_html__( 'Items can only be edited before their vote opens.', 'formal-voting' ) . ' <a href="' . esc_url( self::item_url( $b->id ) ) . '">' . esc_html__( 'Back to the item', 'formal-voting' ) . '</a></p>';
			return;
		}
		$voters = FV_DB::voters( $m->id );
		$r      = self::restored();
		$v      = function ( $f, $default = '' ) use ( $b, $r ) {
			if ( $r ) {
				return isset( $r[ $f ] ) ? $r[ $f ] : ( in_array( $f, array( 'has_motion' ), true ) ? '' : $default );
			}
			return $b && isset( $b->$f ) ? $b->$f : $default;
		};
		// Mover/seconder pickers read from an item-like object: rebuild one from the restored form.
		$pb = $b;
		if ( $r ) {
			$pb = (object) array();
			foreach ( array( 'mover', 'seconder' ) as $role ) {
				$pick                         = (string) ( $r[ $role . '_pick' ] ?? '' );
				$pb->{$role . '_voter_id'}    = ctype_digit( $pick ) ? (int) $pick : 0;
				$pb->{$role . '_name'}        = 'other' === $pick ? (string) ( $r[ $role . '_name' ] ?? '' ) : '';
			}
		}
		$is_amd = (bool) $parent;
		$back   = $b ? self::item_url( $b->id ) : ( $parent ? self::item_url( $parent->id ) : FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) );

		if ( $embedded ) {
			// Inside the item page: no heading.
		} else {
		FV_Admin::back_link( esc_url( $back ), esc_html( FV_DB::title( $parent ? $parent : $m ) ) );
		if ( $is_amd ) {
			echo '<h1>' . esc_html( $b ? __( 'Edit amendment', 'formal-voting' ) : __( 'New amendment', 'formal-voting' ) ) . '</h1>';
			echo '<div class="fv-quote"><strong>' . esc_html__( 'Motion now before the meeting:', 'formal-voting' ) . '</strong>' . FV_Text::html( $parent->motion_text ) . '</div>';
		} else {
			echo '<h1>' . esc_html( $b ? __( 'Edit agenda item', 'formal-voting' ) : __( 'New agenda item', 'formal-voting' ) ) . '</h1>';
		}
		}

		FV_Admin::form_open( 'save_item', array( 'meeting_id' => $m->id, 'id' => $b ? $b->id : 0, 'parent_id' => $parent ? $parent->id : 0 ), 'id="fv-item-form" enctype="multipart/form-data"' );
		echo '<table class="form-table fv-ballot-form"><tbody>';

		if ( $is_amd ) {
			$kind = $v( 'amend_kind', 'substitute' === ( $_GET['kind'] ?? '' ) ? 'substitute' : 'amend' );
			echo '<tr><th>' . esc_html__( 'Kind', 'formal-voting' ) . '</th><td>';
			printf( '<label><input type="radio" name="amend_kind" value="amend" %s> %s</label><br>', checked( 'substitute' !== $kind, true, false ), esc_html__( 'Amendment — add, strike, or strike and insert words', 'formal-voting' ) );
			printf( '<label><input type="radio" name="amend_kind" value="substitute" %s> %s</label>', checked( 'substitute', $kind, false ), esc_html__( 'Substitute motion — replace the wording substantially', 'formal-voting' ) );
			echo '<p class="description">' . esc_html__( 'Needs a seconder, is open for discussion, and passes by majority. It is voted on before the main motion.', 'formal-voting' ) . '</p></td></tr>';
		} elseif ( FV_Specials::is_special( $b ) ) {
			echo '<tr><th>' . esc_html__( 'Item type', 'formal-voting' ) . '</th><td><input type="hidden" name="ballot_type" value="' . esc_attr( $b->ballot_type ) . '"><strong>' . esc_html( FV_Items::type_label( $b ) ) . '</strong> <span class="description">' . esc_html__( '(standing item)', 'formal-voting' ) . '</span></td></tr>';
		} else {
			$type = $v( 'ballot_type', 'motion' );
			echo '<tr><th>' . esc_html__( 'Item type', 'formal-voting' ) . '</th><td>';
			$types = array(
				'motion'     => __( 'Motion — a proposal the meeting decides by vote (carried or defeated)', 'formal-voting' ),
				'election'   => __( 'Election — choose up to N candidates; those with the most votes are elected', 'formal-voting' ),
				'question'   => __( 'Question — choose one of several options; the option with the most votes wins', 'formal-voting' ),
				'discussion' => __( 'Discussion — a topic for discussion; no vote unless a motion is made', 'formal-voting' ),
				'report'     => __( 'Report — presented to the meeting; may be received or adopted by motion', 'formal-voting' ),
				'minutes'    => __( 'Approval of minutes — of an earlier meeting; when carried, those minutes are approved and published', 'formal-voting' ),
			);
			foreach ( $types as $k => $label ) {
				printf( '<label><input type="radio" name="ballot_type" value="%s" %s> %s</label><br>', esc_attr( $k ), checked( $type, $k, false ), esc_html( $label ) );
			}
			echo '</td></tr>';
		}

		echo '<tr><th></th><td class="fv-langhead"><span>English</span><span>Français</span></td></tr>';
		$t_en = $v( 'title', $is_amd ? sprintf( 'Amendment to: %s', $parent->title ) : '' );
		$t_fr = $v( 'title_fr', $is_amd && $parent->title_fr ? sprintf( 'Amendement à : %s', $parent->title_fr ) : '' );
		printf( '<tr><th>%s</th><td class="fv-bi"><input required name="title" value="%s"><input name="title_fr" lang="fr" value="%s"></td></tr>', esc_html__( 'Title', 'formal-voting' ), esc_attr( $t_en ), esc_attr( $t_fr ) );
		printf(
			'<tr><th>%s<p class="description">%s</p></th><td class="fv-bi"><textarea name="description" rows="5">%s</textarea><textarea name="description_fr" lang="fr" rows="5">%s</textarea></td></tr>',
			esc_html( $is_amd ? __( 'Proposed change', 'formal-voting' ) : __( 'Text', 'formal-voting' ) ),
			esc_html( $is_amd ? __( 'E.g. "Strike \'2025\' and insert \'2026\'".', 'formal-voting' ) : __( 'Background, report summary or discussion notes shown to voters.', 'formal-voting' ) ),
			esc_textarea( $v( 'description' ) ),
			esc_textarea( $v( 'description_fr' ) )
		);

		if ( $is_amd ) {
			printf(
				'<tr><th>%s<p class="description">%s</p></th><td class="fv-bi"><textarea name="amended_text" rows="5">%s</textarea><textarea name="amended_text_fr" lang="fr" rows="5">%s</textarea></td></tr>',
				esc_html__( 'Motion as amended would read', 'formal-voting' ),
				esc_html__( 'If the amendment carries, this becomes the wording of the main motion.', 'formal-voting' ),
				esc_textarea( $v( 'amended_text', $parent->motion_text ) ),
				esc_textarea( $v( 'amended_text_fr', $parent->motion_text_fr ) )
			);
		} else {
			$earlier = array_filter( FV_Committees::meetings( $m->committee_id ), function ( $x ) use ( $m, $b ) {
				return (int) $x->id !== (int) $m->id && ( 'approved' !== $x->minutes_status || ( $b && (int) $b->approves_meeting_id === (int) $x->id ) );
			} );
			echo '<tr class="fv-if-minutes"><th>' . esc_html__( 'Minutes of', 'formal-voting' ) . '</th><td><select name="approves_meeting_id"><option value="">' . esc_html__( '— Choose the meeting —', 'formal-voting' ) . '</option>';
			foreach ( $earlier as $x ) {
				printf( '<option value="%d" %s>%s</option>', (int) $x->id, selected( (int) $v( 'approves_meeting_id' ), (int) $x->id, false ), esc_html( FV_DB::title( $x ) . ( $x->starts_at ? ' — ' . FV_DB::local( $x->starts_at, get_option( 'date_format' ) ) : '' ) ) );
			}
			echo '</select><p class="description">' . esc_html__( 'Meetings of this committee whose minutes are not yet approved. The motion wording is filled in for you if left blank.', 'formal-voting' ) . '</p></td></tr>';
			if ( ! FV_Specials::is_special( $b ) ) {
				$carry = (string) $v( 'carry', '' );
				echo '<tr><th>' . esc_html__( 'Next meeting', 'formal-voting' ) . '</th><td>';
				foreach ( array(
					''          => __( 'Only this meeting', 'formal-voting' ),
					'next'      => __( 'Add to the next meeting — once (it is not marked to continue after that)', 'formal-voting' ),
					'recurring' => __( 'Recurring — add to every following meeting', 'formal-voting' ),
				) as $k => $label ) {
					printf( '<label style="display:block;margin:2px 0"><input type="radio" name="carry" value="%s" %s> %s</label>', esc_attr( $k ), checked( $carry, $k, false ), esc_html( $label ) );
				}
				echo '<p class="description">' . esc_html__( 'Copied onto the agenda (as a new item, with its attachments) when the committee\'s next meeting is created.', 'formal-voting' ) . '</p></td></tr>';
			}
			printf( '<tr class="fv-if-optmotion"><th>%s</th><td><label><input type="checkbox" name="has_motion" value="1" %s> %s</label></td></tr>', esc_html__( 'Motion', 'formal-voting' ), checked( (bool) $v( 'has_motion' ), true, false ), esc_html__( 'This item has a motion (e.g. "That the report be received")', 'formal-voting' ) );
			printf(
				'<tr class="fv-if-motion"><th>%s<p class="description">%s</p></th><td class="fv-bi"><textarea name="motion_text" rows="4" placeholder="%s">%s</textarea><textarea name="motion_text_fr" lang="fr" rows="4" placeholder="%s">%s</textarea></td></tr>',
				esc_html__( 'Motion wording', 'formal-voting' ),
				esc_html__( 'What the meeting is asked to decide.', 'formal-voting' ),
				esc_attr__( 'BE IT RESOLVED THAT…', 'formal-voting' ),
				esc_textarea( $v( 'motion_text' ) ),
				esc_attr( 'IL EST RÉSOLU QUE…' ),
				esc_textarea( $v( 'motion_text_fr' ) )
			);
		}

		echo '<tr class="fv-if-motion"><th>' . esc_html__( 'Mover and seconder', 'formal-voting' ) . '<p class="description">' . esc_html__( 'Can also be recorded live in the Motion section of this page.', 'formal-voting' ) . '</p></th><td>';
		self::person_picker( 'mover', __( 'Moved by', 'formal-voting' ), $pb, $voters );
		self::person_picker( 'seconder', __( 'Seconded by', 'formal-voting' ), $pb, $voters );
		echo '</td></tr>';

		if ( ! $is_amd ) {
			echo '<tr class="fv-if-motionvote"><th>' . esc_html__( 'Required to carry', 'formal-voting' ) . '</th><td>';
			printf( '<label><input type="radio" name="pass_rule" value="majority" %s> %s</label><br>', checked( 'two_thirds' !== $v( 'pass_rule' ), true, false ), esc_html__( 'Majority of the votes cast (ordinary resolution)', 'formal-voting' ) );
			printf( '<label><input type="radio" name="pass_rule" value="two_thirds" %s> %s</label>', checked( 'two_thirds', $v( 'pass_rule' ), false ), esc_html__( 'Two-thirds of the votes cast (special resolution)', 'formal-voting' ) );
			echo '</td></tr>';
			$opts    = $r ? (string) ( $r['options'] ?? '' ) : ( $b && in_array( $b->ballot_type, array( 'election', 'question' ), true ) ? implode( "\n", $b->options ) : '' );
			$opts_fr = $r ? (string) ( $r['options_fr'] ?? '' ) : ( $b && in_array( $b->ballot_type, array( 'election', 'question' ), true ) ? implode( "\n", $b->options_fr ) : '' );
			printf(
				'<tr class="fv-if-options"><th>%s<p class="description">%s</p></th><td class="fv-bi"><textarea name="options" rows="5">%s</textarea><textarea name="options_fr" lang="fr" rows="5">%s</textarea></td></tr>',
				esc_html__( 'Options / candidates', 'formal-voting' ),
				esc_html__( 'One per line, same order in both languages. Leave French lines blank to reuse the English. Elections can be saved with no candidates or one candidate: add more up to the meeting, or declare an acclamation or an unfilled position from the item screen.', 'formal-voting' ),
				esc_textarea( $opts ),
				esc_textarea( $opts_fr )
			);
			printf( '<tr class="fv-if-election"><th>%s</th><td><input type="number" min="1" name="max_choices" value="%d" style="width:80px"></td></tr>', esc_html__( 'Seats to fill', 'formal-voting' ), (int) $v( 'max_choices', 1 ) );

			echo '<tr class="fv-if-vote"><th>' . esc_html__( 'Weighting', 'formal-voting' ) . '</th><td>';
			printf( '<label><input type="radio" name="weighting" value="equal" %s> %s</label><br>', checked( 'weighted' !== $v( 'weighting' ), true, false ), esc_html__( 'Equal — one vote per voter', 'formal-voting' ) );
			printf( '<label><input type="radio" name="weighting" value="weighted" %s> %s</label>', checked( 'weighted', $v( 'weighting' ), false ), esc_html__( 'Weighted by Member class — each Branch casts a block of votes', 'formal-voting' ) . ' <span class="description">(' . esc_html( FV_Admin::class_rule_text() ) . ')</span>' ); // phpcs:ignore
			echo '</td></tr>';
			echo '<tr class="fv-if-vote"><th>' . esc_html__( 'Record keeping', 'formal-voting' ) . '</th><td>';
			printf( '<label><input type="radio" name="secrecy" value="recorded" %s> <strong>%s</strong> — %s</label><br>', checked( 'secret' !== $v( 'secrecy' ), true, false ), esc_html__( 'Recorded vote', 'formal-voting' ), esc_html__( 'each vote is kept with the voter\'s name and included in the PDF record.', 'formal-voting' ) );
			printf( '<label><input type="radio" name="secrecy" value="secret" %s> <strong>%s</strong> — %s</label>', checked( 'secret', $v( 'secrecy' ), false ), esc_html__( 'Secret ballot', 'formal-voting' ), esc_html__( 'votes are never linked to voters; individual ballots are destroyed on finalization.', 'formal-voting' ) );
			echo '</td></tr>';
			printf( '<tr class="fv-if-vote"><th>%s</th><td><input type="datetime-local" name="opens_at" value="%s"> <span class="description">%s</span></td></tr>', esc_html__( 'Auto-open vote (optional)', 'formal-voting' ), esc_attr( $r ? (string) ( $r['opens_at'] ?? '' ) : ( $b ? FV_Admin::in_local( $b->opens_at ) : '' ) ), esc_html( sprintf( __( 'Site time zone: %s. Motions still need a mover and seconder first.', 'formal-voting' ), wp_timezone_string() ) ) );
			printf( '<tr class="fv-if-vote"><th>%s</th><td><input type="datetime-local" name="closes_at" value="%s"></td></tr>', esc_html__( 'Auto-close vote (optional)', 'formal-voting' ), esc_attr( $r ? (string) ( $r['closes_at'] ?? '' ) : ( $b ? FV_Admin::in_local( $b->closes_at ) : '' ) ) );
		} else {
			echo '<tr><th>' . esc_html__( 'Vote', 'formal-voting' ) . '</th><td class="description">' . esc_html( sprintf( __( 'Majority of the votes cast. Weighting and record keeping follow the main motion (%s).', 'formal-voting' ), self::type_summary( $parent ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::editor_attachments( $b, $is_amd, $r );
		if ( $embedded ) {
			echo '<p class="submit"><input type="submit" name="submit" id="submit" class="button button-primary" value="' . esc_attr( $is_amd ? __( 'Save amendment', 'formal-voting' ) : __( 'Save item', 'formal-voting' ) ) . '"> <button type="button" class="button fv-edit-cancel" onclick="var d=document.getElementById(\'fv-edit\');if(d){d.open=false;d.scrollIntoView({block:\'start\'});}">' . esc_html__( 'Cancel', 'formal-voting' ) . '</button></p>';
		} else {
			submit_button( $is_amd ? __( 'Save amendment', 'formal-voting' ) : __( 'Save item', 'formal-voting' ) );
		}
		echo '</form>';
		self::person_script();
		if ( ! $is_amd ) {
			?>
			<script>
			(function(){
				var f=document.getElementById('fv-item-form');
				function show(sel,on){ f.querySelectorAll(sel).forEach(function(r){ r.style.display = on ? '' : 'none'; }); }
				function sync(){
					var t=(f.querySelector('input[name=ballot_type]:checked')||{}).value||'motion';
					var opt=f.querySelector('input[name=has_motion]');
					var motion = t==='motion' || t==='minutes' || (t!=='election' && opt.checked);
					var vote = t==='motion' || t==='minutes' || t==='election' || t==='question' || motion;
					show('.fv-if-optmotion', t==='question' || t==='discussion' || t==='report');
					show('.fv-if-motion', motion);
					show('.fv-if-motionvote', t==='motion' || t==='minutes' || ((t==='discussion'||t==='report') && motion));
					show('.fv-if-minutes', t==='minutes');
					show('.fv-if-options', t==='election' || t==='question');
					show('.fv-if-election', t==='election');
					show('.fv-if-vote', vote);
				}
				f.addEventListener('change',sync); sync();
			})();
			</script>
			<?php
		}
	}

	/** Return to the editor with an error, keeping everything that was typed. */
	private static function fail( $back, $msg, $type = 'error' ) {
		$key = wp_generate_password( 12, false );
		set_transient( 'fv_form_' . get_current_user_id() . '_' . $key, wp_unslash( $_POST ), 15 * MINUTE_IN_SECONDS ); // Re-sanitized when saved again.
		$back['fv_restore'] = $key;
		FV_Admin::back( $back, $msg, $type );
	}

	/** Form values from a failed save (once), or null. */
	private static function restored() {
		static $data = false;
		if ( false === $data ) {
			$data = null;
			$key  = isset( $_GET['fv_restore'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $_GET['fv_restore'] ) : '';
			if ( $key ) {
				$t    = 'fv_form_' . get_current_user_id() . '_' . $key;
				$data = get_transient( $t );
				$data = is_array( $data ) ? $data : null;
				delete_transient( $t );
			}
		}
		return $data;
	}

	public static function do_save_item() {
		global $wpdb;
		FV_Admin::guard( 'save_item' );
		$mid    = absint( $_POST['meeting_id'] ?? 0 );
		$id     = absint( $_POST['id'] ?? 0 );
		$m      = FV_DB::meeting( $mid );
		$parent = absint( $_POST['parent_id'] ?? 0 ) ? FV_DB::ballot( absint( $_POST['parent_id'] ) ) : null;
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		$back = array( 'view' => 'ballot', 'meeting' => $mid, 'id' => $id, 'parent' => $parent ? $parent->id : 0 );
		if ( $id ) {
			$existing = FV_DB::ballot( $id );
			if ( ! $existing || 'draft' !== $existing->status || (int) $existing->meeting_id !== $mid ) {
				FV_Admin::back( array( 'view' => 'meeting', 'id' => $mid ), __( 'Items can only be edited before their vote opens.', 'formal-voting' ), 'error' );
			}
		}
		$people = self::read_people( $mid );
		if ( is_wp_error( $people ) ) {
			self::fail( $back, $people->get_error_message(), 'error' );
		}
		$txt = function ( $f ) {
			return wp_kses_post( wp_unslash( $_POST[ $f ] ?? '' ) );
		};
		$data = array(
			'meeting_id'     => $mid,
			'title'          => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
			'title_fr'       => sanitize_text_field( wp_unslash( $_POST['title_fr'] ?? '' ) ),
			'description'    => $txt( 'description' ),
			'description_fr' => $txt( 'description_fr' ),
		);
		if ( '' === $data['title'] ) {
			self::fail( $back, __( 'An item needs a title.', 'formal-voting' ), 'error' );
		}

		if ( $parent ) {
			// Amendment / substitute: child of a main motion, voted by majority before it.
			if ( (int) $parent->meeting_id !== $mid || ! FV_Items::has_motion( $parent ) || 'amendment' === $parent->ballot_type ) {
				FV_Admin::back( array( 'view' => 'meeting', 'id' => $mid ), __( 'Amendments can only be made to a motion.', 'formal-voting' ), 'error' );
			}
			if ( ! $id && FV_Items::pending_amendments( $parent ) ) {
				FV_Admin::back( array( 'view' => 'item', 'id' => $parent->id ), __( 'Only one amendment can be before the meeting at a time.', 'formal-voting' ), 'error' );
			}
			if ( 'draft' !== $parent->status || FV_Items::is_disposed( $parent ) || 'seconded' !== FV_Items::motion_state( $parent ) ) {
				FV_Admin::back( array( 'view' => 'item', 'id' => $parent->id ), __( 'The main motion is no longer open to amendment.', 'formal-voting' ), 'error' );
			}
			$data += array(
				'parent_id'       => $parent->id,
				'ballot_type'     => 'amendment',
				'amend_kind'      => 'substitute' === ( $_POST['amend_kind'] ?? '' ) ? 'substitute' : 'amend',
				'amended_text'    => $txt( 'amended_text' ),
				'amended_text_fr' => $txt( 'amended_text_fr' ),
				'has_motion'      => 1,
				'motion_text'     => $txt( 'description' ),
				'motion_text_fr'  => $txt( 'description_fr' ),
				'pass_rule'       => 'majority',
				'weighting'       => $parent->weighting,
				'secrecy'         => $parent->secrecy,
				'options'         => '[]',
				'options_fr'      => '[]',
				'max_choices'     => 1,
			);
			if ( '' === trim( wp_strip_all_tags( $data['amended_text'] ) ) ) {
				self::fail( $back, __( 'Enter how the motion would read if the amendment carries.', 'formal-voting' ), 'error' );
			}
		} else {
			$type = sanitize_key( $_POST['ballot_type'] ?? 'motion' );
			$prev_item = $id ? FV_DB::ballot( $id ) : null;
			if ( $prev_item && FV_Specials::is_special( $prev_item ) ) {
				$type = $prev_item->ballot_type; // Standing items keep their type.
			}
			$type = in_array( $type, array( 'motion', 'election', 'question', 'discussion', 'report', 'minutes' ), true ) ? $type : 'motion';
			$has  = in_array( $type, array( 'motion', 'minutes' ), true ) ? 1 : ( 'election' === $type ? 0 : ( empty( $_POST['has_motion'] ) ? 0 : 1 ) );
			$data['approves_meeting_id'] = null;
			if ( 'minutes' === $type ) {
				$target = FV_DB::meeting( absint( $_POST['approves_meeting_id'] ?? 0 ) );
				if ( ! $target || (int) $target->committee_id !== (int) $m->committee_id || (int) $target->id === (int) $mid ) {
					self::fail( $back, __( 'Choose the earlier meeting whose minutes are being approved.', 'formal-voting' ), 'error' );
				}
				$data['approves_meeting_id'] = $target->id;
				$when = $target->starts_at ? $target->starts_at : ( $target->meeting_date ? $target->meeting_date . ' 12:00:00' : '' );
				if ( '' === trim( wp_strip_all_tags( (string) ( $_POST['motion_text'] ?? '' ) ) ) ) {
					$_POST['motion_text']    = sprintf( 'THAT the minutes of the meeting of %s be approved as circulated.', $when ? get_date_from_gmt( $when, 'F j, Y' ) : $target->title );
					$_POST['motion_text_fr'] = sprintf( 'QUE le procès-verbal de la réunion du %s soit adopté tel que distribué.', $when ? wp_date( 'j/m/Y', strtotime( $when . ' UTC' ) ) : FV_I18n::meeting_title( $target, 'fr' ) );
				}
			}
			$data += array(
				'ballot_type'    => $type,
				'carry'          => in_array( $_POST['carry'] ?? '', array( 'next', 'recurring' ), true ) ? sanitize_key( $_POST['carry'] ) : '',
				'has_motion'     => $has,
				'motion_text'    => $has ? $txt( 'motion_text' ) : '',
				'motion_text_fr' => $has ? $txt( 'motion_text_fr' ) : '',
				'pass_rule'      => 'two_thirds' === ( $_POST['pass_rule'] ?? '' ) ? 'two_thirds' : 'majority',
				'weighting'      => 'weighted' === ( $_POST['weighting'] ?? '' ) ? 'weighted' : 'equal',
				'secrecy'        => 'secret' === ( $_POST['secrecy'] ?? '' ) ? 'secret' : 'recorded',
				'opens_at'       => FV_Admin::to_utc( sanitize_text_field( wp_unslash( $_POST['opens_at'] ?? '' ) ) ),
				'closes_at'      => FV_Admin::to_utc( sanitize_text_field( wp_unslash( $_POST['closes_at'] ?? '' ) ) ),
				'max_choices'    => 1,
				'options'        => '[]',
				'options_fr'     => '[]',
			);
			if ( $has && '' === trim( wp_strip_all_tags( $data['motion_text'] ) ) ) {
				self::fail( $back, __( 'Enter the motion wording.', 'formal-voting' ), 'error' );
			}
			if ( in_array( $type, array( 'election', 'question' ), true ) ) {
				$lines = function ( $f ) {
					return array_map( 'trim', array_map( 'sanitize_text_field', preg_split( "/\r\n|\n|\r/", rtrim( (string) wp_unslash( $_POST[ $f ] ?? '' ) ) ) ) );
				};
				$en_raw  = $lines( 'options' );
				$fr_raw  = $lines( 'options_fr' );
				$options = array_values( array_filter( $en_raw, 'strlen' ) );
				$fr      = array();
				if ( array_filter( $fr_raw, 'strlen' ) ) {
					foreach ( $en_raw as $i => $en ) {
						if ( '' !== $en ) {
							$fr[] = $fr_raw[ $i ] ?? '';
						}
					}
				}
				if ( 'question' === $type && count( $options ) < 2 ) {
					self::fail( $back, __( 'A question needs at least two options.', 'formal-voting' ), 'error' );
				}
				$data['options']     = wp_json_encode( $options );
				$data['options_fr']  = wp_json_encode( $fr );
				// Seats are the positions to fill; they are not limited by how many candidates there are yet.
				$data['max_choices'] = 'election' === $type ? max( 1, absint( $_POST['max_choices'] ?? 1 ) ) : 1;
			}
		}
		$data += FV_Items::has_motion( (object) array_merge( array( 'has_motion' => 0 ), $data ) ) ? $people : array( 'mover_voter_id' => null, 'mover_name' => '', 'seconder_voter_id' => null, 'seconder_name' => '' );

		if ( $id ) {
			$prev = FV_DB::ballot( $id );
			// A declared acclamation/unfilled result no longer stands once the candidates or seats change.
			if ( $prev && 'election' === $prev->ballot_type && in_array( $prev->motion_state, array( 'acclaimed', 'unfilled' ), true )
				&& ( ( $data['options'] ?? '' ) !== wp_json_encode( array_values( $prev->options ) ) || (int) ( $data['max_choices'] ?? 1 ) !== (int) $prev->max_choices || 'election' !== $type ) ) {
				$data['motion_state'] = '';
				$data['completed']    = 0;
			}
			$wpdb->update( FV_DB::t( 'ballots' ), $data, array( 'id' => $id ) );
		} else {
			$data['status']     = 'draft';
			$data['sort_order'] = $parent ? 0 : 10 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(sort_order) FROM ' . FV_DB::t( 'ballots' ) . ' WHERE meeting_id = %d', $mid ) );
			$wpdb->insert( FV_DB::t( 'ballots' ), $data );
			$id = (int) $wpdb->insert_id;
		}
		FV_DB::audit( $parent ? 'amendment_saved' : 'item_saved', $data['title'], $mid, $id );
		$att_errors = self::save_editor_attachments( FV_DB::ballot( $id ) );
		$msg = __( 'Saved.', 'formal-voting' );
		if ( '' === $data['title_fr'] ) {
			$msg .= ' ' . __( 'Note: the French title is missing; French-language voters will see the English.', 'formal-voting' );
		}
		if ( $att_errors ) {
			/* translators: %s errors */
			FV_Admin::back( array( 'view' => 'item', 'id' => $id ), $msg . ' ' . sprintf( __( 'Some attachments were not added: %s', 'formal-voting' ), implode( ' · ', $att_errors ) ), 'error' );
		}
		FV_Admin::back( array( 'view' => 'item', 'id' => $id ), $msg );
	}

	const EDITOR_ATT_ROWS = 5;

	/** "Attachments" section inside the item form: existing ones (with Remove) and up to 5 new ones. */
	private static function editor_attachments( $b, $is_amd, $r ) {
		echo '<h2 class="fv-editor-att-h">' . esc_html__( 'Attachments', 'formal-voting' ) . '</h2><div class="fv-editor-att">';
		$list = $b ? FV_Attachments::for_item( $b->id ) : array();
		if ( $list ) {
			echo '<table class="widefat striped fv-att-existing"><tbody>';
			foreach ( $list as $a ) {
				$what = 'file' === $a->kind ? __( 'Document', 'formal-voting' ) . ' · ' . $a->original_name : __( 'Link', 'formal-voting' ) . ' · ' . $a->url;
				$where = 'motion' === $a->scope ? ' · ' . __( 'with the motion', 'formal-voting' ) : '';
				echo '<tr><td><strong>' . esc_html( FV_Attachments::title( $a, 'en' ) ) . '</strong><br><span class="description">' . esc_html( $what . $where ) . '</span></td><td style="width:110px"><label><input type="checkbox" name="att_remove[]" value="' . (int) $a->id . '"> ' . esc_html__( 'Remove', 'formal-voting' ) . '</label></td></tr>';
			}
			echo '</tbody></table><p class="description">' . esc_html__( 'To rename, re-link or replace an attachment, or change its order, use the Attachments panel on the item\'s screen.', 'formal-voting' ) . '</p>';
		}
		$restored = 0;
		for ( $i = 0; $i < self::EDITOR_ATT_ROWS; $i++ ) {
			$val = function ( $f, $d = '' ) use ( $r, $i ) {
				return $r ? (string) ( $r[ 'att_' . $f . '_' . $i ] ?? $d ) : $d;
			};
			$has = '' !== trim( $val( 'url' ) ) || '' !== trim( $val( 'title' ) );
			$restored += $has ? 1 : 0;
			$hidden = $i > 0 && ! $has;
			$kind   = $val( 'kind', 'url' );
			echo '<div class="fv-att-row" data-i="' . (int) $i . '"' . ( $hidden ? ' hidden' : '' ) . '>';
			echo '<p class="fv-att-kind"><label><input type="radio" name="att_kind_' . (int) $i . '" value="url" ' . checked( 'file' !== $kind, true, false ) . '> ' . esc_html__( 'Link (web address)', 'formal-voting' ) . '</label> &nbsp; <label><input type="radio" name="att_kind_' . (int) $i . '" value="file" ' . checked( 'file', $kind, false ) . '> ' . esc_html__( 'Document (upload)', 'formal-voting' ) . '</label></p>';
			echo '<p class="fv-att-url"><input type="url" name="att_url_' . (int) $i . '" class="large-text" placeholder="https://" value="' . esc_attr( $val( 'url' ) ) . '"></p>';
			echo '<p class="fv-att-file" hidden><input type="file" name="att_file_' . (int) $i . '" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.txt,.csv,.jpg,.jpeg,.png"></p>';
			echo '<div class="fv-bi"><input type="text" name="att_title_' . (int) $i . '" placeholder="' . esc_attr__( 'Title (English) — optional', 'formal-voting' ) . '" value="' . esc_attr( $val( 'title' ) ) . '"><input type="text" name="att_title_' . (int) $i . '_fr" lang="fr" placeholder="' . esc_attr( 'Titre (français) — facultatif' ) . '" value="' . esc_attr( $val( 'title_fr' ) ) . '"></div>';
			echo '<p class="fv-att-opts"><label>' . esc_html__( 'Language of the content:', 'formal-voting' ) . ' <select name="att_lang_' . (int) $i . '">';
			foreach ( array( '' => __( 'Both / not language-specific', 'formal-voting' ), 'en' => __( 'English', 'formal-voting' ), 'fr' => __( 'French', 'formal-voting' ) ) as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( $val( 'lang' ), $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label>';
			if ( ! $is_amd ) {
				echo ' <label class="fv-if-motion">' . esc_html__( 'Attach to:', 'formal-voting' ) . ' <select name="att_scope_' . (int) $i . '"><option value="item">' . esc_html__( 'the item', 'formal-voting' ) . '</option><option value="motion"' . selected( $val( 'scope' ), 'motion', false ) . '>' . esc_html__( 'the motion', 'formal-voting' ) . '</option></select></label>';
			}
			echo '</p></div>';
		}
		echo '<p><button type="button" class="button fv-att-more">' . esc_html__( '+ Add another attachment', 'formal-voting' ) . '</button></p>';
		/* translators: %s size */
		echo '<p class="description">' . esc_html( sprintf( __( 'Documents: PDF, Word, Excel, PowerPoint, OpenDocument, text, CSV, JPG or PNG, up to %s each. They are attached when you save. For a closed committee, only its members, this meeting\'s guests and administrators can open them.', 'formal-voting' ), size_format( wp_max_upload_size() ) ) );
		if ( $r && $restored ) {
			echo ' <strong>' . esc_html__( 'Choose any documents again: files cannot be kept after an error.', 'formal-voting' ) . '</strong>';
		}
		echo '</p></div>';
		?>
		<script>
		(function(){
			var box=document.querySelector('.fv-editor-att'); if(!box){return;}
			function sync(row){ var file=(row.querySelector('input[type=radio]:checked')||{}).value==='file'; row.querySelector('.fv-att-file').hidden=!file; row.querySelector('.fv-att-url').hidden=file; }
			box.querySelectorAll('.fv-att-row').forEach(function(row){ row.addEventListener('change',function(){ sync(row); }); sync(row); });
			var more=box.querySelector('.fv-att-more');
			function upd(){ more.hidden=!box.querySelector('.fv-att-row[hidden]'); }
			more.addEventListener('click',function(){ var n=box.querySelector('.fv-att-row[hidden]'); if(n){ n.hidden=false; var u=n.querySelector('input[type=url]'); if(u){u.focus();} } upd(); });
			upd();
		})();
		</script>
		<?php
	}

	/** Attach the links/documents entered in the item form; remove the ticked ones. Returns error messages. */
	private static function save_editor_attachments( $b ) {
		$errors = array();
		if ( ! $b ) {
			return $errors;
		}
		foreach ( array_map( 'absint', (array) ( $_POST['att_remove'] ?? array() ) ) as $aid ) {
			$a = FV_Attachments::get( $aid );
			if ( $a && (int) $a->ballot_id === (int) $b->id ) {
				FV_Attachments::delete( $a );
			}
		}
		for ( $i = 0; $i < self::EDITOR_ATT_ROWS; $i++ ) {
			$kind  = 'file' === ( $_POST[ 'att_kind_' . $i ] ?? '' ) ? 'file' : 'url';
			$file  = $_FILES[ 'att_file_' . $i ] ?? array();
			$url   = trim( (string) wp_unslash( $_POST[ 'att_url_' . $i ] ?? '' ) );
			$title = wp_unslash( $_POST[ 'att_title_' . $i ] ?? '' );
			$tfr   = wp_unslash( $_POST[ 'att_title_' . $i . '_fr' ] ?? '' );
			$lang  = sanitize_key( $_POST[ 'att_lang_' . $i ] ?? '' );
			$scope = 'motion' === ( $_POST[ 'att_scope_' . $i ] ?? '' ) && FV_Items::has_motion( $b ) && 'amendment' !== $b->ballot_type ? 'motion' : 'item';
			if ( 'file' === $kind ) {
				if ( empty( $file['name'] ) ) {
					continue; // Nothing chosen in this row.
				}
				$res = FV_Attachments::add_file( $b, $file, $title, $tfr, $lang, false, $scope );
			} else {
				if ( '' === $url ) {
					continue;
				}
				$res = FV_Attachments::add_link( $b, $url, $title, $tfr, $lang, false, $scope );
			}
			if ( is_wp_error( $res ) ) {
				$errors[] = ( '' !== trim( $title ) ? $title : ( 'file' === $kind ? (string) $file['name'] : $url ) ) . ': ' . $res->get_error_message();
			}
		}
		return $errors;
	}

	/* ================================================================== */
	/* Chair's item screen                                                 */
	/* ================================================================== */

	public static function view_item( $id, $edit = false ) {
		$b = FV_DB::ballot( $id );
		if ( ! $b ) {
			echo '<p>' . esc_html__( 'Item not found.', 'formal-voting' ) . '</p>';
			return;
		}
		$m = FV_DB::meeting( $b->meeting_id );
		FV_Voting::apply_schedule( $m->id );
		$b       = FV_DB::ballot( $id );
		$agenda  = FV_DB::agenda( $m->id );
		$numbers = FV_Items::numbers( $agenda );
		$parent  = $b->parent_id ? FV_DB::ballot( $b->parent_id ) : null;
		$voters  = FV_DB::voters( $m->id );
		$state   = FV_Items::motion_state( $b );
		$is_cur  = (int) $m->current_item_id === (int) ( $parent ? $parent->id : $b->id );

		echo '<div class="fv-run">';
		self::agenda_sidebar( $m, $agenda, $numbers, (int) $b->id );
		echo '<div class="fv-run-main">';
		FV_Test_Mode::admin_item_banner( $m );
		printf( '<div class="fv-item-nav"><span><a href="%s">&larr; %s</a>%s</span>', esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ), esc_html( FV_DB::title( $m ) ), $parent ? ' &nbsp;/&nbsp; <a href="' . esc_url( self::item_url( $parent->id ) ) . '">' . esc_html( $numbers[ $parent->id ] . '. ' . FV_DB::title( $parent ) ) . '</a>' : '' );
		echo '<span class="fv-step">';
		self::step_buttons( $m, $agenda, (int) ( $parent ? $parent->id : $b->id ), 'item' );
		echo '</span></div>';
		echo '<h1 class="fv-item-h1"><span class="fv-num">' . esc_html( $numbers[ $b->id ] ?? '' ) . '</span> ' . esc_html( FV_DB::title( $b ) ) . ' <span class="fv-badge fv-badge-type">' . esc_html( FV_Items::type_label( $b ) ) . '</span>';
		if ( $is_cur ) {
			echo ' <span class="fv-badge fv-badge-current">' . esc_html__( 'Current item', 'formal-voting' ) . '</span>';
		}
		echo '</h1>';
		if ( $b->title_fr ) {
			$fr = 'fr' === FV_I18n::screen_lang();
			echo '<p class="description" lang="' . ( $fr ? 'en' : 'fr' ) . '">' . esc_html( $fr ? $b->title : $b->title_fr ) . '</p>';
		}
		if ( ! $parent && ! FV_Specials::is_special( $b ) ) {
			FV_Admin::form_open( 'item_carry', array( 'item_id' => $b->id ), 'class="fv-carry-form"' );
			echo '<label>' . esc_html__( 'Next meeting:', 'formal-voting' ) . ' <select name="carry" onchange="this.form.submit()">';
			foreach ( array( '' => __( 'Only this meeting', 'formal-voting' ), 'next' => __( 'Add to the next meeting (once)', 'formal-voting' ), 'recurring' => __( 'Recurring — every following meeting', 'formal-voting' ) ) as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $b->carry, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label> <noscript><button class="button button-small">' . esc_html__( 'Save', 'formal-voting' ) . '</button></noscript></form>';
		}
		echo '<p>';
		if ( ! $is_cur && ! $parent ) {
			FV_Admin::form_open( 'set_current', array( 'meeting_id' => $m->id, 'item_id' => $b->id, 'back' => 'item' ), 'class="fv-inline"' );
			echo '<button class="button button-primary">' . esc_html__( 'Make this the current item', 'formal-voting' ) . '</button></form> ';
		}
		if ( ! $parent && ! FV_Specials::is_special( $b ) ) {
			$targets = array_filter( FV_Committees::meetings( $m->committee_id ), function ( $x ) use ( $m ) {
				return 'adjourned' !== $x->status || (int) $x->id === (int) $m->id;
			} );
			FV_Admin::form_open( 'duplicate_item', array( 'item_id' => $b->id, 'back' => 'item' ), 'class="fv-inline fv-dup-form"' );
			echo '<button class="button">' . esc_html__( 'Duplicate to', 'formal-voting' ) . '</button> <select name="target_meeting_id">';
			foreach ( $targets as $x ) {
				printf( '<option value="%d" %s>%s</option>', (int) $x->id, selected( (int) $x->id, (int) $m->id, false ), esc_html( ( (int) $x->id === (int) $m->id ? __( 'this meeting', 'formal-voting' ) : FV_DB::title( $x ) ) . ( (int) $x->id !== (int) $m->id && $x->starts_at ? ' — ' . FV_DB::local( $x->starts_at, get_option( 'date_format' ) ) : '' ) ) );
			}
			echo '</select></form> ';
		}
		$editable = 'draft' === $b->status && 'next' !== $b->special;
		if ( $editable ) {
			echo '<a class="button button-primary" href="#fv-edit" onclick="var d=document.getElementById(\'fv-edit\');if(d){d.open=true;setTimeout(function(){d.scrollIntoView({block:\'start\'});},0);}return false;">' . esc_html__( 'Edit item', 'formal-voting' ) . '</a> ';
		}
		if ( FV_Specials::is_special( $b ) ) {
			echo '<span class="description">' . esc_html__( 'Standing item: always at the end of the agenda; it cannot be deleted.', 'formal-voting' ) . '</span>';
		} elseif ( 'draft' === $b->status ) {
			FV_Admin::form_open( 'ballot_action', array( 'ballot_id' => $b->id, 'do' => 'delete' ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Delete this item (and its draft amendments)?', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button-link fv-danger">' . esc_html__( 'Delete', 'formal-voting' ) . '</button></form>';
		}
		echo '</p>';

		if ( $editable ) {
			$open = $edit || ! empty( $_GET['edit'] ) || ! empty( $_GET['fv_restore'] );
			echo '<details class="fv-panel fv-edit-panel" id="fv-edit"' . ( $open ? ' open' : '' ) . '><summary><span class="fv-edit-title">' . esc_html( 'amendment' === $b->ballot_type ? __( 'Edit amendment', 'formal-voting' ) : __( 'Edit item', 'formal-voting' ) ) . '</span> <span class="description">' . esc_html__( 'title, text, motion, mover and seconder, vote settings, attachments, next meeting', 'formal-voting' ) . '</span></summary>';
			self::view_editor( $m->id, $b->id, 0, true );
			echo '</details>';
		}

		echo '<div class="fv-item-grid"><div>';

		// Text.
		if ( trim( wp_strip_all_tags( $b->description . $b->description_fr ) ) ) {
			echo '<div class="fv-panel"><h2>' . esc_html( 'amendment' === $b->ballot_type ? __( 'Proposed change', 'formal-voting' ) : __( 'Text', 'formal-voting' ) ) . '</h2><div class="fv-bi-view"><div class="fv-fmt">' . FV_Text::html( $b->description ) . '</div><div class="fv-fmt" lang="fr">' . FV_Text::html( $b->description_fr ) . '</div></div></div>';
		}

		self::attachments_panel( $b );

		// Motion.
		if ( FV_Items::has_motion( $b ) ) {
			$final = FV_Items::is_disposed( $b );
			echo '<div class="fv-panel fv-motion-panel fv-state-' . esc_attr( $state ) . '"><h2>' . esc_html( 'amendment' === $b->ballot_type ? __( 'Amendment', 'formal-voting' ) : __( 'Motion', 'formal-voting' ) ) . ' <span class="fv-badge fv-badge-state">' . esc_html( FV_Items::state_label( $state ) ) . '</span></h2>';
			if ( 'amendment' === $b->ballot_type ) {
				echo '<p><strong>' . esc_html__( 'If carried, the motion will read:', 'formal-voting' ) . '</strong></p><div class="fv-bi-view"><div class="fv-quote fv-fmt">' . FV_Text::html( $b->amended_text ) . '</div><div class="fv-quote fv-fmt" lang="fr">' . FV_Text::html( $b->amended_text_fr ) . '</div></div>';
			} else {
				echo '<div class="fv-bi-view"><div class="fv-quote fv-fmt">' . FV_Text::html( $b->motion_text ) . '</div><div class="fv-quote fv-fmt" lang="fr">' . FV_Text::html( $b->motion_text_fr ) . '</div></div>';
				if ( '' !== (string) $b->motion_text_orig ) {
					echo '<details><summary>' . esc_html__( 'Original wording (before amendment)', 'formal-voting' ) . '</summary><div class="fv-quote fv-orig fv-fmt">' . FV_Text::html( $b->motion_text_orig ) . '</div></details>';
				}
			}

			// Mover / seconder.
			$locked = $final || 'draft' !== $b->status;
			FV_Admin::form_open( 'item_people', array( 'item_id' => $b->id ), 'class="fv-people-form"' );
			self::person_picker( 'mover', __( 'Moved by', 'formal-voting' ), $b, $voters, $locked );
			self::person_picker( 'seconder', __( 'Seconded by', 'formal-voting' ), $b, $voters, $locked );
			if ( ! $locked ) {
				echo '<button class="button button-primary">' . esc_html__( 'Save mover and seconder', 'formal-voting' ) . '</button>';
			}
			echo '</form>';
			self::person_script();

			// Outcomes without a vote (not while an amendment vote is under way: one question at a time).
			$amend_voting = (bool) array_filter( FV_DB::children( $b->id ), function ( $c ) { return in_array( $c->status, array( 'open', 'closed' ), true ); } );
			if ( $amend_voting && ! $final ) {
				echo '<p class="fv-blocked">' . esc_html__( 'An amendment is being voted on. Finish that vote before recording any other outcome for this motion.', 'formal-voting' ) . '</p>';
			}
			if ( ! $final && ! $amend_voting && 'draft' === $b->status && 'pending' !== $state ) {
				echo '<h3>' . esc_html__( 'Record an outcome without a vote', 'formal-voting' ) . '</h3><div class="fv-dispose">';
				$opts = array();
				if ( 'moved' === $state ) {
					$opts['died'] = array( __( 'Died for lack of a seconder', 'formal-voting' ), '' );
				}
				$opts['consent']   = array( __( 'Carried by unanimous consent (no objection)', 'formal-voting' ), '' );
				$opts['withdrawn'] = array( __( 'Withdrawn by the mover', 'formal-voting' ), '' );
				if ( 'seconded' === $state ) {
					$opts['tabled']          = array( __( 'Tabled (majority)', 'formal-voting' ), '' );
					$opts['referred']        = array( __( 'Referred to committee (majority)', 'formal-voting' ), __( 'Committee and its charge', 'formal-voting' ) );
					$opts['postponed']       = array( __( 'Postponed to a definite time (majority)', 'formal-voting' ), __( 'To when', 'formal-voting' ) );
					$opts['postponed_indef'] = array( __( 'Postponed indefinitely (majority)', 'formal-voting' ), '' );
				}
				foreach ( $opts as $st => $cfg ) {
					FV_Admin::form_open( 'item_dispose', array( 'item_id' => $b->id, 'state' => $st ), 'class="fv-dispose-row" onsubmit="return confirm(\'' . esc_js( sprintf( __( 'Record: %s?', 'formal-voting' ), $cfg[0] ) ) . '\');"' );
					echo '<button class="button">' . esc_html( $cfg[0] ) . '</button>';
					if ( $cfg[1] ) {
						echo ' <input type="text" name="note" placeholder="' . esc_attr( $cfg[1] ) . '" required>';
					}
					echo '</form>';
				}
				echo '<p class="description">' . esc_html__( 'Unanimous consent: the chair asks whether there is any objection and, hearing none, declares the motion carried — suited to routine matters such as approving minutes. Tabling, referring and postponing are decided by a majority of the meeting (taken by show of hands or consent); record the result here. A tabled motion that is not taken from the table by the end of the next meeting dies.', 'formal-voting' ) . '</p></div>';
			}
			if ( 'consent' === $b->motion_state ) {
				echo '<p><strong>' . esc_html( FV_Items::state_label( 'consent' ) ) . '</strong></p>';
			} elseif ( in_array( $b->motion_state, FV_Items::chair_dispositions(), true ) ) {
				echo '<p><strong>' . esc_html( FV_Items::state_label( $b->motion_state ) ) . '</strong>' . ( $b->disposition_note ? ' — ' . esc_html( __( $b->disposition_note, 'formal-voting' ) ) : '' ) . '</p>';
				FV_Admin::form_open( 'item_reinstate', array( 'item_id' => $b->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Undo this outcome and put the motion back before the meeting (e.g. taken from the table)?', 'formal-voting' ) ) . '\');"' );
				echo '<button class="button">' . esc_html( 'tabled' === $b->motion_state ? __( 'Take from the table', 'formal-voting' ) : __( 'Undo outcome', 'formal-voting' ) ) . '</button></form>';
			}
			echo '</div>';

			// Attachments that belong to the motion itself.
			if ( 'amendment' !== $b->ballot_type ) {
				self::attachments_panel( $b, null, 'motion' );
			}

			// Amendments.
			if ( 'amendment' !== $b->ballot_type ) {
				$kids = FV_DB::children( $b->id );
				echo '<div class="fv-panel"><h2>' . esc_html__( 'Amendments', 'formal-voting' ) . '</h2>';
				if ( $kids ) {
					echo '<table class="widefat striped"><tbody>';
					foreach ( $kids as $c ) {
						printf(
							'<tr><td style="width:44px"><strong>%s</strong></td><td><a href="%s">%s</a><br><span class="description">%s</span></td><td>%s</td></tr>',
							esc_html( $numbers[ $c->id ] ?? '' ),
							esc_url( self::item_url( $c->id ) ),
							esc_html( FV_Items::type_label( $c ) . ': ' . wp_strip_all_tags( $c->motion_text ) ),
							esc_html( self::motion_summary( $c ) ),
							FV_Admin::status_badge( $c->status ) // phpcs:ignore
						);
					}
					echo '</tbody></table>';
				} else {
					echo '<p class="description">' . esc_html__( 'None.', 'formal-voting' ) . '</p>';
				}
				if ( 'draft' === $b->status && ! $final && 'seconded' === $state && FV_Items::pending_amendments( $b ) ) {
					echo '<p class="description">' . esc_html__( 'Only one amendment can be before the meeting at a time. Decide (or record the outcome of) the pending amendment before moving another.', 'formal-voting' ) . '</p>';
				} elseif ( 'draft' === $b->status && ! $final && 'seconded' === $state ) {
					printf( '<p><a class="button" href="%s">%s</a> <a class="button" href="%s">%s</a></p>', esc_url( FV_Admin::url( array( 'view' => 'ballot', 'meeting' => $m->id, 'parent' => $b->id ) ) ), esc_html__( 'Move an amendment', 'formal-voting' ), esc_url( FV_Admin::url( array( 'view' => 'ballot', 'meeting' => $m->id, 'parent' => $b->id, 'kind' => 'substitute' ) ) ), esc_html__( 'Move a substitute motion', 'formal-voting' ) );
				} elseif ( 'draft' === $b->status && ! $final ) {
					echo '<p class="description">' . esc_html__( 'Amendments can be moved once the motion has been seconded.', 'formal-voting' ) . '</p>';
				}
				echo '</div>';
			}
		}

		echo '</div><div>';

		// Vote panel.
		if ( FV_Items::is_votable( $b ) ) {
			echo '<div class="fv-panel"><h2>' . esc_html__( 'Vote', 'formal-voting' ) . ' ' . FV_Admin::status_badge( $b->status ) . '</h2>'; // phpcs:ignore
			echo '<p class="description">' . esc_html( self::type_summary( $b ) ) . '</p>';
			if ( 'draft' !== $b->status ) {
				echo '<p><strong>' . (int) FV_Voting::participation_count( $b->id ) . ' / ' . (int) FV_Weights::eligible_units( $b, $m ) . '</strong> ' . esc_html__( 'received', 'formal-voting' ) . '</p>';
			}
			$declared = 'election' === $b->ballot_type && in_array( $b->motion_state, array( 'acclaimed', 'unfilled' ), true );
			if ( 'election' === $b->ballot_type ) {
				$n = count( $b->options );
				/* translators: 1 candidates 2 seats */
				echo '<p>' . esc_html( sprintf( __( 'Candidates: %1$d · Seats: %2$d', 'formal-voting' ), $n, (int) $b->max_choices ) ) . '</p>';
			}
			if ( $declared ) {
				foreach ( array( 'en', 'fr' ) as $l ) {
					$d = FV_Items::election_declaration( $b, $l );
					echo '<div class="fv-declare" lang="' . esc_attr( $l ) . '"><p class="fv-declare-head">' . esc_html( $d['headline'] ) . '</p>' . ( $d['names'] ? '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $d['names'] ) ) . '</li></ul>' : '' ) . ( $d['lines'] ? '<p>' . esc_html( implode( ' ', $d['lines'] ) ) . '</p>' : '' ) . '</div>';
				}
				FV_Admin::form_open( 'item_reinstate', array( 'item_id' => $b->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Undo this declaration? You can then add candidates or hold a vote.', 'formal-voting' ) ) . '\');"' );
				echo '<p><button class="button">' . esc_html__( 'Undo declaration', 'formal-voting' ) . '</button></p></form>';
			} elseif ( 'election' === $b->ballot_type && 'draft' === $b->status && $n <= (int) $b->max_choices ) {
				echo '<p class="description">' . esc_html__( 'There are not more candidates than seats, so no vote is needed. You can still add candidates (Edit item) — for example nominations from the floor.', 'formal-voting' ) . '</p><p>';
				if ( $n > 0 ) {
					FV_Admin::form_open( 'election_declare', array( 'item_id' => $b->id, 'kind' => 'acclaimed' ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Declare the candidate(s) elected by acclamation?', 'formal-voting' ) ) . '\');"' );
					echo '<button class="button button-primary">' . esc_html( _n( 'Declare the candidate elected by acclamation', 'Declare the candidates elected by acclamation', $n, 'formal-voting' ) ) . '</button></form> ';
				} else {
					FV_Admin::form_open( 'election_declare', array( 'item_id' => $b->id, 'kind' => 'unfilled' ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Record that there are no candidates and the position(s) remain unfilled?', 'formal-voting' ) ) . '\');"' );
					echo '<button class="button button-primary">' . esc_html__( 'Record position(s) unfilled', 'formal-voting' ) . '</button></form>';
				}
				echo '</p>';
			}
			$can = ( 'draft' === $b->status && ! $declared ) ? FV_Items::can_open( $b ) : true;
			if ( is_wp_error( $can ) && 'fv_fewcands' !== $can->get_error_code() ) {
				echo '<p class="fv-blocked">' . esc_html( $can->get_error_message() ) . '</p>';
			}
			if ( ! $declared ) {
				echo '<p>';
				FV_Admin::ballot_buttons( $b, 'item' );
				echo '</p>';
			}
			if ( FV_Results::available( $b, $m ) ) {
				echo FV_Results::render( $b, $m, array( 'en', 'fr' ) ); // phpcs:ignore
			}
			echo '</div>';
		} else {
			if ( 'next' === $b->special ) {
				FV_Specials::next_panel( $b, $m );
			} else {
			echo '<div class="fv-panel"><h2>' . esc_html__( 'No vote', 'formal-voting' ) . '</h2><p class="description">' . esc_html__( 'This item is presented or discussed without a vote. To ask the meeting to decide something, edit the item and add a motion.', 'formal-voting' ) . '</p>';
			FV_Admin::form_open( 'item_complete', array( 'item_id' => $b->id, 'done' => $b->completed ? 0 : 1 ), 'class="fv-inline"' );
			echo '<button class="button' . ( $b->completed ? '' : ' button-primary' ) . '">' . esc_html( $b->completed ? __( 'Mark as not done', 'formal-voting' ) : __( 'Mark as done', 'formal-voting' ) ) . '</button></form></div>';
			}
		}

		// Minutes notes.
		echo '<div class="fv-panel"><h2>' . esc_html__( 'Minutes notes', 'formal-voting' ) . '</h2>';
		FV_Admin::form_open( 'item_notes', array( 'item_id' => $b->id ) );
		echo '<div class="fv-bi"><textarea class="fv-hold" name="notes" rows="4" placeholder="' . esc_attr__( 'Notes for the minutes (English)', 'formal-voting' ) . '">' . esc_textarea( $b->notes ) . '</textarea><textarea class="fv-hold" name="notes_fr" lang="fr" rows="4" placeholder="' . esc_attr( 'Notes pour le procès-verbal (français)' ) . '">' . esc_textarea( $b->notes_fr ) . '</textarea></div>';
		echo '<p><button class="button">' . esc_html__( 'Save notes', 'formal-voting' ) . '</button></p></form></div>';
		if ( 'amendment' !== $b->ballot_type ) {
			FV_Minute_Notes::admin_panel( $m, $b );
		}

		echo '</div></div>';
		echo '</div></div>'; // .fv-run-main, .fv-run
		if ( 'open' === $b->status || ( 'draft' !== $b->status && ! FV_Results::available( $b, $m ) ) ) {
			echo FV_Frontend::poll_script( $m->id, FV_Results::signature( $m, null, true ), true ); // phpcs:ignore
		}
	}

	/** Left column of the item screen: the whole agenda, current item and the one being viewed marked. */
	private static function agenda_sidebar( $m, $agenda, $numbers, $viewing ) {
		$current = (int) $m->current_item_id;
		$pending = FV_Minute_Notes::pending_by_item( $m->id );
		echo '<nav class="fv-run-agenda" aria-label="' . esc_attr__( 'Agenda', 'formal-voting' ) . '">';
		echo '<p class="fv-run-meeting"><a href="' . esc_url( FV_Admin::url( array( 'view' => 'meeting', 'id' => $m->id ) ) ) . '">' . esc_html( FV_DB::title( $m ) ) . '</a> <span class="fv-badge fv-mstatus-' . esc_attr( $m->status ) . '">' . esc_html( FV_Admin_Committees::status_label( $m->status ) ) . '</span></p>';
		echo '<h2>' . esc_html__( 'Agenda', 'formal-voting' ) . '</h2><ol class="fv-run-list">';
		$row = function ( $it, $child ) use ( $numbers, $current, $viewing, $pending ) {
			$cls = array( 'fv-run-item' );
			if ( $child ) {
				$cls[] = 'fv-run-child';
			}
			if ( $current === (int) $it->id ) {
				$cls[] = 'is-current';
			}
			if ( $viewing === (int) $it->id ) {
				$cls[] = 'is-viewing';
			}
			$done = FV_Items::is_done( $it );
			if ( $done ) {
				$cls[] = 'is-done';
			}
			$tags = '';
			if ( $current === (int) $it->id ) {
				$tags .= '<span class="fv-badge fv-badge-current">' . esc_html__( 'Current', 'formal-voting' ) . '</span>';
			}
			if ( '' !== ( $cl = FV_Items::carry_label( $it ) ) ) {
				$tags .= '<span class="fv-badge fv-badge-carry">' . ( 'recurring' === $it->carry ? '&#8635; ' : '&#8594; ' ) . esc_html( $cl ) . '</span>';
			}
			if ( ! empty( $pending[ (int) $it->id ] ) ) {
				/* translators: %d count */
				$tags .= '<span class="fv-badge fv-badge-pending" title="' . esc_attr__( 'Contributions to the minutes awaiting review', 'formal-voting' ) . '">' . esc_html( sprintf( __( '%d to review', 'formal-voting' ), $pending[ (int) $it->id ] ) ) . '</span>';
			}
			if ( 'open' === $it->status ) {
				$tags .= '<span class="fv-badge fv-badge-open">' . esc_html__( 'Voting', 'formal-voting' ) . '</span>';
			} elseif ( 'closed' === $it->status ) {
				$tags .= '<span class="fv-badge">' . esc_html__( 'Vote closed', 'formal-voting' ) . '</span>';
			}
			$title = $child ? FV_Items::type_label( $it ) : FV_DB::title( $it );
			echo '<li class="' . esc_attr( implode( ' ', $cls ) ) . '"><a href="' . esc_url( self::item_url( $it->id ) ) . '"' . ( $viewing === (int) $it->id ? ' aria-current="page"' : '' ) . '>'
				. '<span class="fv-run-num">' . esc_html( $numbers[ $it->id ] ?? '' ) . '</span>'
				. '<span class="fv-run-title">' . esc_html( $title ) . ( $done ? ' <span class="fv-run-done" title="' . esc_attr__( 'Done', 'formal-voting' ) . '">&#10003;</span>' : '' ) . ( $tags ? '<span class="fv-run-tags">' . $tags . '</span>' : '' ) . '</span></a></li>'; // phpcs:ignore -- escaped above.
		};
		foreach ( $agenda as $it ) {
			$row( $it, false );
			foreach ( $it->children as $c ) {
				$row( $c, true );
			}
		}
		echo '</ol>';
		printf( '<p><a class="button button-small" href="%s">%s</a></p>', esc_url( FV_Admin::url( array( 'view' => 'ballot', 'meeting' => $m->id ) ) ), esc_html__( 'Add agenda item', 'formal-voting' ) );
		echo '</nav>';
	}

	/**
	 * Attachments of an agenda item ($b) — with the item text ($scope 'item') or with its motion
	 * ('motion') — or of a committee (terms of reference) when $b is null.
	 */
	public static function attachments_panel( $b, $committee = null, $scope = 'item' ) {
		$list    = $b ? FV_Attachments::for_item( $b->id, $scope ) : FV_Attachments::for_committee( $committee->id );
		$form_id = 'fv-attach-form-' . $scope;
		$heading = 'motion' === $scope ? __( 'Motion attachments', 'formal-voting' ) : ( $b && FV_Items::has_motion( $b ) && 'amendment' !== $b->ballot_type ? __( 'Item attachments', 'formal-voting' ) : __( 'Attachments', 'formal-voting' ) );
		echo '<div class="fv-panel fv-attach-panel" id="fv-attach-' . esc_attr( $scope ) . '"><h2>' . esc_html( $heading ) . '</h2>';
		if ( 'motion' === $scope ) {
			echo '<p class="description">' . esc_html__( 'Shown with the motion — e.g. the document the motion asks the meeting to approve.', 'formal-voting' ) . '</p>';
		}
		if ( $list ) {
			echo '<table class="widefat striped"><tbody>';
			$n = count( $list );
			foreach ( $list as $i => $a ) {
				$lang = $a->lang ? ( 'fr' === $a->lang ? __( 'French only', 'formal-voting' ) : __( 'English only', 'formal-voting' ) ) : __( 'Both languages', 'formal-voting' );
				$what = 'file' === $a->kind ? sprintf( '%s · %s · %s', __( 'Document (private)', 'formal-voting' ), $a->original_name, size_format( (int) $a->size ) ) : __( 'Link', 'formal-voting' ) . ' · ' . $a->url;
				echo '<tr><td style="width:46px">';
				foreach ( array( 'up' => array( '&#9650;', 0 === $i ), 'down' => array( '&#9660;', $i === $n - 1 ) ) as $dir => $cfg ) {
					FV_Admin::form_open( 'attach_move', array( 'attachment_id' => $a->id, 'dir' => $dir ), 'class="fv-inline"' );
					echo '<button class="button-link fv-move" ' . ( $cfg[1] ? 'disabled' : '' ) . ' aria-label="' . esc_attr( 'up' === $dir ? __( 'Move up', 'formal-voting' ) : __( 'Move down', 'formal-voting' ) ) . '">' . $cfg[0] . '</button></form>'; // phpcs:ignore -- entity.
				}
				echo '</td><td><a href="' . esc_url( FV_Attachments::href( $a ) ) . '" target="_blank" rel="noopener noreferrer"><strong>' . esc_html( FV_Attachments::title( $a, 'en' ) ) . '</strong></a>';
				if ( $a->title_fr ) {
					echo '<br><span lang="fr">' . esc_html( $a->title_fr ) . '</span>';
				}
				echo '<br><span class="description">' . esc_html( $what . ' · ' . $lang ) . '</span>';
				self::attachment_edit_form( $a, $b, $scope );
				echo '</td><td style="width:70px">';
				FV_Admin::form_open( 'attach_delete', array( 'attachment_id' => $a->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Remove this attachment?', 'formal-voting' ) ) . '\');"' );
				echo '<button class="button-link fv-danger">' . esc_html__( 'Remove', 'formal-voting' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p class="description">' . esc_html__( 'No attachments yet.', 'formal-voting' ) . '</p>';
		}
		FV_Admin::form_open( 'attach_add', $b ? array( 'item_id' => $b->id, 'scope' => $scope ) : array( 'committee_id' => $committee->id ), 'enctype="multipart/form-data" class="fv-attach-form" id="' . esc_attr( $form_id ) . '"' );
		echo '<h3>' . esc_html__( 'Add an attachment', 'formal-voting' ) . '</h3>';
		echo '<p><label><input type="radio" name="kind" value="url" checked> ' . esc_html__( 'Link (web address)', 'formal-voting' ) . '</label> &nbsp; <label><input type="radio" name="kind" value="file"> ' . esc_html__( 'Document (upload)', 'formal-voting' ) . '</label></p>';
		echo '<p class="fv-if-url"><input type="url" name="url" class="large-text" placeholder="https://"></p>';
		/* translators: %s: size */
		$who = $b ? __( 'Who can open it: anyone for an open committee; for a closed committee, only its members, this meeting\'s guests and administrators.', 'formal-voting' ) : __( 'Terms of reference documents are public.', 'formal-voting' );
		echo '<p class="fv-if-file" hidden><input type="file" name="file" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.txt,.csv,.jpg,.jpeg,.png"><br><span class="description">' . esc_html( sprintf( __( 'PDF, Word, Excel, PowerPoint, OpenDocument, text, CSV, JPG or PNG, up to %s.', 'formal-voting' ), size_format( wp_max_upload_size() ) ) . ' ' . $who ) . '</span></p>';
		echo '<div class="fv-bi"><input type="text" name="title" placeholder="' . esc_attr__( 'Title (English) — optional', 'formal-voting' ) . '"><input type="text" name="title_fr" lang="fr" placeholder="' . esc_attr( 'Titre (français) — facultatif' ) . '"></div>';
		echo '<p><label>' . esc_html__( 'Language of the content:', 'formal-voting' ) . ' <select name="lang"><option value="">' . esc_html__( 'Both / not language-specific', 'formal-voting' ) . '</option><option value="en">' . esc_html__( 'English', 'formal-voting' ) . '</option><option value="fr">' . esc_html__( 'French', 'formal-voting' ) . '</option></select></label></p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Add attachment', 'formal-voting' ) . '</button></p></form>';
		?>
		<script>
		(function(f){
			function sync(){ var file=f.querySelector('input[name=kind]:checked').value==='file'; f.querySelector('.fv-if-file').hidden=!file; f.querySelector('.fv-if-url').hidden=file; f.querySelector('input[name=url]').required=!file; f.querySelector('input[name=file]').required=file; }
			f.addEventListener('change',sync); sync();
		})(document.getElementById(<?php echo wp_json_encode( $form_id ); ?>));
		</script>
		<?php
		echo '</div>';
	}

	/** "Edit" under a saved attachment: titles, language, item/motion, the link's address or a new version of the document. */
	private static function attachment_edit_form( $a, $b, $scope ) {
		$open = isset( $_GET['fv_att_edit'] ) && absint( $_GET['fv_att_edit'] ) === (int) $a->id; // phpcs:ignore
		echo '<details class="fv-att-edit"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Edit', 'formal-voting' ) . '</summary>';
		FV_Admin::form_open( 'attach_edit', array( 'attachment_id' => $a->id ), 'enctype="multipart/form-data" class="fv-att-edit-form"' );
		if ( 'url' === $a->kind ) {
			echo '<p><label>' . esc_html__( 'Web address', 'formal-voting' ) . '<br><input type="url" name="url" class="large-text" required value="' . esc_attr( $a->url ) . '"></label></p>';
		} else {
			/* translators: %s: file name */
			echo '<p><label>' . esc_html( sprintf( __( 'Replace the document (now: %s) — optional', 'formal-voting' ), $a->original_name ) ) . '<br><input type="file" name="file" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.txt,.csv,.jpg,.jpeg,.png"></label></p>';
		}
		echo '<div class="fv-bi"><input type="text" name="title" value="' . esc_attr( $a->title ) . '" placeholder="' . esc_attr__( 'Title (English) — optional', 'formal-voting' ) . '"><input type="text" name="title_fr" lang="fr" value="' . esc_attr( $a->title_fr ) . '" placeholder="' . esc_attr( 'Titre (français) — facultatif' ) . '"></div>';
		echo '<p><label>' . esc_html__( 'Language of the content:', 'formal-voting' ) . ' <select name="lang">';
		foreach ( array( '' => __( 'Both / not language-specific', 'formal-voting' ), 'en' => __( 'English', 'formal-voting' ), 'fr' => __( 'French', 'formal-voting' ) ) as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $a->lang, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		if ( $b && FV_Items::has_motion( $b ) && 'amendment' !== $b->ballot_type ) {
			echo ' <label>' . esc_html__( 'Attach to:', 'formal-voting' ) . ' <select name="scope"><option value="item">' . esc_html__( 'the item', 'formal-voting' ) . '</option><option value="motion"' . selected( $a->scope, 'motion', false ) . '>' . esc_html__( 'the motion', 'formal-voting' ) . '</option></select></label>';
		}
		echo '</p><p><button class="button button-primary">' . esc_html__( 'Save changes', 'formal-voting' ) . '</button></p></form></details>';
	}

	/* ================================================================== */
	/* Handlers                                                            */
	/* ================================================================== */

	public static function do_election_declare() {
		$b = self::load_item( 'election_declare' );
		$r = FV_Items::declare_election( $b, sanitize_key( $_POST['kind'] ?? '' ) );
		FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), is_wp_error( $r ) ? $r->get_error_message() : __( 'Result declared.', 'formal-voting' ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_duplicate_item() {
		$b      = self::load_item( 'duplicate_item' );
		$target = FV_DB::meeting( absint( $_POST['target_meeting_id'] ?? 0 ) );
		if ( $target && ! FV_Perm::can_edit( (int) $target->committee_id ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'formal-voting' ), esc_html__( 'Not allowed', 'formal-voting' ), array( 'response' => 403 ) );
		}
		$r = FV_Specials::is_special( $b ) ? new WP_Error( 'fv_special', __( 'Standing items cannot be duplicated.', 'formal-voting' ) ) : FV_Items::duplicate( $b, $target );
		if ( is_wp_error( $r ) ) {
			FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), $r->get_error_message(), 'error' );
		}
		$copy = FV_DB::ballot( $r );
		$msg  = (int) $target->id === (int) $b->meeting_id
			? __( 'Item duplicated. Review the copy below.', 'formal-voting' )
			/* translators: %s meeting */
			: sprintf( __( 'Item copied to %s.', 'formal-voting' ), FV_DB::title( $target ) );
		if ( 'minutes' === $copy->ballot_type && ! $copy->approves_meeting_id ) {
			$msg .= ' ' . __( 'Choose which meeting\'s minutes this item approves (Edit item).', 'formal-voting' );
		}
		if ( FV_Items::has_motion( $copy ) ) {
			$msg .= ' ' . __( 'Record the mover and seconder for the copy.', 'formal-voting' );
		}
		if ( 'meeting' === ( $_POST['back'] ?? '' ) ) {
			wp_safe_redirect( add_query_arg( array( 'fv_notice' => rawurlencode( $msg ), 'fv_type' => 'success' ), FV_Admin::url( array( 'view' => 'meeting', 'id' => $target->id ) ) ) . '#fv-ballot-sort' );
			exit;
		}
		FV_Admin::back( array( 'view' => 'item', 'id' => $r ), $msg );
	}

	public static function do_attach_add() {
		$cid = absint( $_POST['committee_id'] ?? 0 );
		if ( $cid ) {
			FV_Admin::guard( 'attach_add' );
			$owner = FV_Committees::get( $cid );
			$back  = array( 'view' => 'committee', 'id' => $cid );
		} else {
			$owner = self::load_item( 'attach_add' );
			$back  = array( 'view' => 'item', 'id' => $owner->id );
		}
		$b     = $owner;
		$title = wp_unslash( $_POST['title'] ?? '' );
		$tfr   = wp_unslash( $_POST['title_fr'] ?? '' );
		$lang  = sanitize_key( $_POST['lang'] ?? '' );
		$scope = 'motion' === ( $_POST['scope'] ?? '' ) && ! $cid && FV_Items::has_motion( $b ) ? 'motion' : 'item';
		if ( ! $cid ) {
			$back = array( 'view' => 'item', 'id' => $b->id );
		}
		$r     = 'file' === ( $_POST['kind'] ?? '' )
			? FV_Attachments::add_file( $b, $_FILES['file'] ?? array(), $title, $tfr, $lang, (bool) $cid, $scope )
			: FV_Attachments::add_link( $b, wp_unslash( $_POST['url'] ?? '' ), $title, $tfr, $lang, (bool) $cid, $scope );
		FV_Admin::back( $back, is_wp_error( $r ) ? $r->get_error_message() : __( 'Attachment added.', 'formal-voting' ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	private static function load_attachment( $action ) {
		FV_Admin::guard( $action );
		$a = FV_Attachments::get( absint( $_POST['attachment_id'] ?? 0 ) );
		if ( ! $a ) {
			FV_Admin::back( array(), __( 'Attachment not found.', 'formal-voting' ), 'error' );
		}
		return $a;
	}

	public static function do_attach_delete() {
		$a = self::load_attachment( 'attach_delete' );
		$b = FV_DB::ballot( $a->ballot_id );
		FV_Attachments::delete( $a );
		FV_DB::audit( 'attachment_removed', FV_Attachments::title( $a, 'en' ), $b ? $b->meeting_id : null, $a->ballot_id );
		FV_Admin::back( $a->committee_id ? array( 'view' => 'committee', 'id' => $a->committee_id ) : array( 'view' => 'item', 'id' => $a->ballot_id ), __( 'Attachment removed.', 'formal-voting' ) );
	}

	public static function do_attach_edit() {
		$a     = self::load_attachment( 'attach_edit' );
		$scope = isset( $_POST['scope'] ) ? sanitize_key( $_POST['scope'] ) : null;
		$r     = FV_Attachments::update(
			$a,
			wp_unslash( $_POST['title'] ?? '' ),
			wp_unslash( $_POST['title_fr'] ?? '' ),
			sanitize_key( $_POST['lang'] ?? '' ),
			wp_unslash( $_POST['url'] ?? '' ),
			$_FILES['file'] ?? array(), // phpcs:ignore -- checked in FV_Attachments::store_upload.
			$scope
		);
		$to = $a->committee_id ? array( 'view' => 'committee', 'id' => $a->committee_id ) : array( 'view' => 'item', 'id' => $a->ballot_id );
		if ( is_wp_error( $r ) ) {
			FV_Admin::back( array_merge( $to, array( 'fv_att_edit' => $a->id ) ), $r->get_error_message(), 'error' );
		}
		FV_Admin::back( $to, __( 'Attachment updated.', 'formal-voting' ) );
	}

	public static function do_attach_move() {
		$a = self::load_attachment( 'attach_move' );
		FV_Attachments::move( $a, 'up' === ( $_POST['dir'] ?? '' ) ? 'up' : 'down' );
		wp_safe_redirect( FV_Admin::url( $a->committee_id ? array( 'view' => 'committee', 'id' => $a->committee_id ) : array( 'view' => 'item', 'id' => $a->ballot_id ) ) . '#fv-attach-' . ( 'motion' === $a->scope ? 'motion' : 'item' ) );
		exit;
	}

	private static function load_item( $action ) {
		FV_Admin::guard( $action );
		$b = FV_DB::ballot( absint( $_POST['item_id'] ?? 0 ) );
		if ( ! $b ) {
			FV_Admin::back( array(), __( 'Item not found.', 'formal-voting' ), 'error' );
		}
		return $b;
	}

	public static function do_item_people() {
		global $wpdb;
		$b    = self::load_item( 'item_people' );
		$back = array( 'view' => 'item', 'id' => $b->id );
		if ( 'draft' !== $b->status || FV_Items::is_disposed( $b ) ) {
			FV_Admin::back( $back, __( 'The mover and seconder can no longer be changed.', 'formal-voting' ), 'error' );
		}
		$p = self::read_people( $b->meeting_id );
		if ( is_wp_error( $p ) ) {
			FV_Admin::back( $back, $p->get_error_message(), 'error' );
		}
		$wpdb->update( FV_DB::t( 'ballots' ), $p, array( 'id' => $b->id ) );
		$b = FV_DB::ballot( $b->id );
		FV_DB::audit( 'motion_people', self::motion_summary( $b ), $b->meeting_id, $b->id );
		FV_Admin::back( $back, self::motion_summary( $b ) );
	}

	public static function do_item_dispose() {
		$b = self::load_item( 'item_dispose' );
		$r = FV_Items::dispose( $b, sanitize_key( $_POST['state'] ?? '' ), wp_unslash( $_POST['note'] ?? '' ) );
		FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), is_wp_error( $r ) ? $r->get_error_message() : __( 'Outcome recorded.', 'formal-voting' ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_item_reinstate() {
		$b = self::load_item( 'item_reinstate' );
		$r = FV_Items::reinstate( $b );
		FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), is_wp_error( $r ) ? $r->get_error_message() : ( 'election' === $b->ballot_type && ! FV_Items::has_motion( $b ) ? __( 'Declaration undone. The election is back before the meeting.', 'formal-voting' ) : __( 'The motion is back before the meeting.', 'formal-voting' ) ), is_wp_error( $r ) ? 'error' : 'success' );
	}

	public static function do_item_complete() {
		global $wpdb;
		$b    = self::load_item( 'item_complete' );
		$done = ! empty( $_POST['done'] );
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'completed' => $done ? 1 : 0 ), array( 'id' => $b->id ) );
		if ( ! $done ) {
			FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), __( 'Marked as not done.', 'formal-voting' ) );
		}
		// Done: move on to the next agenda item still to be dealt with. If this item was the one under
		// consideration (or none was), it also becomes the current item on the meeting page.
		$m    = FV_DB::meeting( $b->meeting_id );
		$top  = $b->parent_id ? FV_DB::ballot( $b->parent_id ) : $b;
		$next = self::next_open_item( $m, (int) $top->id );
		$cur  = (int) $m->current_item_id;
		if ( ! $b->parent_id && ( ! $cur || $cur === (int) $b->id ) ) {
			self::set_current( $m, $next ? (int) $next->id : 0 );
		}
		if ( ! $next ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), __( 'Marked as done. All agenda items are done.', 'formal-voting' ) );
		}
		/* translators: %s title of the next item */
		FV_Admin::back( array( 'view' => 'item', 'id' => $next->id ), sprintf( __( 'Marked as done. Next item: %s', 'formal-voting' ), FV_DB::title( $next ) ) );
	}

	public static function do_item_notes() {
		global $wpdb;
		$b = self::load_item( 'item_notes' );
		$wpdb->update( FV_DB::t( 'ballots' ), array(
			'notes'    => sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
			'notes_fr' => sanitize_textarea_field( wp_unslash( $_POST['notes_fr'] ?? '' ) ),
		), array( 'id' => $b->id ) );
		FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), __( 'Notes saved.', 'formal-voting' ) );
	}

	/** First item after $after_id that is not done, else the first not-done item before it; or null. */
	private static function next_open_item( $m, $after_id ) {
		$agenda = FV_DB::agenda( $m->id );
		$ids    = array_map( 'intval', wp_list_pluck( $agenda, 'id' ) );
		$pos    = array_search( (int) $after_id, $ids, true );
		foreach ( array_merge( false === $pos ? array() : array_slice( $agenda, $pos + 1 ), $agenda ) as $item ) {
			if ( (int) $item->id !== (int) $after_id && ! FV_Items::is_done( $item ) ) {
				return $item;
			}
		}
		return null;
	}

	private static function set_current( $m, $item_id ) {
		global $wpdb;
		$wpdb->update( FV_DB::t( 'meetings' ), array( 'current_item_id' => $item_id ? $item_id : null ), array( 'id' => $m->id ) );
		FV_DB::audit( 'current_item', (string) $item_id, $m->id, $item_id ? $item_id : null );
	}

	public static function do_set_current() {
		FV_Admin::guard( 'set_current' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		$b = FV_DB::ballot( absint( $_POST['item_id'] ?? 0 ) );
		if ( ! $m || ! $b || (int) $b->meeting_id !== (int) $m->id || $b->parent_id ) {
			FV_Admin::back( array(), __( 'Item not found.', 'formal-voting' ), 'error' );
		}
		self::set_current( $m, (int) $b->id );
		/* translators: %s title */
		$msg = sprintf( __( 'Now under consideration: %s', 'formal-voting' ), FV_DB::title( $b ) );
		FV_Admin::back( 'item' === ( $_POST['back'] ?? '' ) ? array( 'view' => 'item', 'id' => $b->id ) : array( 'view' => 'meeting', 'id' => $m->id ), $msg );
	}

	/**
	 * "‹ Previous item" / "Next item ›": make the adjacent agenda item (in agenda order, done or
	 * not) the item under consideration. $from is the item the step is relative to: the current
	 * item on the meeting screen, the item being viewed on an item screen.
	 */
	private static function step_buttons( $m, $agenda, $from, $back ) {
		$ids = array_map( 'intval', wp_list_pluck( $agenda, 'id' ) );
		$pos = array_search( (int) $from, $ids, true );
		$btn = function ( $dir, $label, $target ) use ( $m, $from, $back ) {
			if ( ! $target ) {
				echo '<button class="button" disabled>' . esc_html( $label ) . '</button> ';
				return;
			}
			FV_Admin::form_open( 'step_item', array( 'meeting_id' => $m->id, 'from' => (int) $from, 'dir' => $dir, 'back' => $back ), 'class="fv-inline"' );
			/* translators: %s title of the target item */
			echo '<button class="button" title="' . esc_attr( sprintf( __( 'Make "%s" the current item', 'formal-voting' ), FV_DB::title( $target ) ) ) . '">' . esc_html( $label ) . '</button></form> ';
		};
		if ( false === $pos ) {
			// Nothing under consideration yet: start with the first item.
			$btn( 'next', __( 'Start: first item ›', 'formal-voting' ), $agenda[0] );
			return;
		}
		$btn( 'prev', __( '‹ Previous item', 'formal-voting' ), $pos > 0 ? $agenda[ $pos - 1 ] : null );
		$btn( 'next', __( 'Next item ›', 'formal-voting' ), $pos < count( $agenda ) - 1 ? $agenda[ $pos + 1 ] : null );
	}

	public static function do_item_carry() {
		global $wpdb;
		$b = self::load_item( 'item_carry' );
		if ( $b->parent_id || FV_Specials::is_special( $b ) ) {
			FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), __( 'This item cannot be carried forward.', 'formal-voting' ), 'error' );
		}
		$carry = in_array( $_POST['carry'] ?? '', array( 'next', 'recurring' ), true ) ? sanitize_key( $_POST['carry'] ) : '';
		$wpdb->update( FV_DB::t( 'ballots' ), array( 'carry' => $carry ), array( 'id' => $b->id ) );
		$msg = array( '' => __( 'This item stays with this meeting only.', 'formal-voting' ), 'next' => __( 'This item will be added to the next meeting.', 'formal-voting' ), 'recurring' => __( 'This item is recurring: it will be added to every following meeting.', 'formal-voting' ) );
		FV_Admin::back( array( 'view' => 'item', 'id' => $b->id ), $msg[ $carry ] );
	}

	public static function do_step_item() {
		FV_Admin::guard( 'step_item' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		$agenda = FV_DB::agenda( $m->id );
		$ids    = array_map( 'intval', wp_list_pluck( $agenda, 'id' ) );
		$pos    = array_search( absint( $_POST['from'] ?? 0 ), $ids, true );
		$dir    = 'prev' === ( $_POST['dir'] ?? '' ) ? -1 : 1;
		$to     = false === $pos ? ( $agenda ? 0 : null ) : $pos + $dir;
		$back   = 'item' === ( $_POST['back'] ?? '' );
		if ( null === $to || ! isset( $agenda[ $to ] ) ) {
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), $dir < 0 ? __( 'This is the first agenda item.', 'formal-voting' ) : __( 'This is the last agenda item.', 'formal-voting' ), 'error' );
		}
		$target = $agenda[ $to ];
		self::set_current( $m, (int) $target->id );
		/* translators: %s title */
		$msg = sprintf( __( 'Now under consideration: %s', 'formal-voting' ), FV_DB::title( $target ) );
		FV_Admin::back( $back ? array( 'view' => 'item', 'id' => $target->id ) : array( 'view' => 'meeting', 'id' => $m->id ), $msg );
	}

	public static function do_next_item() {
		FV_Admin::guard( 'next_item' );
		$m = FV_DB::meeting( absint( $_POST['meeting_id'] ?? 0 ) );
		if ( ! $m ) {
			FV_Admin::back( array(), __( 'Meeting not found.', 'formal-voting' ), 'error' );
		}
		$agenda = FV_DB::agenda( $m->id );
		$ids    = array_map( 'intval', wp_list_pluck( $agenda, 'id' ) );
		$cur    = array_search( (int) $m->current_item_id, $ids, true );
		$next   = null;
		// First item after the current one that is not done; otherwise the first not-done item.
		foreach ( array_merge( false === $cur ? array() : array_slice( $agenda, $cur + 1 ), $agenda ) as $item ) {
			if ( (int) $item->id !== (int) $m->current_item_id && ! FV_Items::is_done( $item ) ) {
				$next = $item;
				break;
			}
		}
		if ( ! $next ) {
			$cur_item = false === $cur ? null : $agenda[ $cur ];
			if ( $cur_item && ! FV_Items::is_done( $cur_item ) ) {
				FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), __( 'This is the last agenda item still to be dealt with.', 'formal-voting' ), 'error' );
			}
			self::set_current( $m, 0 );
			FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), __( 'All agenda items are done.', 'formal-voting' ) );
		}
		self::set_current( $m, (int) $next->id );
		/* translators: %s title */
		FV_Admin::back( array( 'view' => 'meeting', 'id' => $m->id ), sprintf( __( 'Now under consideration: %s', 'formal-voting' ), FV_DB::title( $next ) ) );
	}

	public static function do_download_minutes() {
		check_admin_referer( 'fv_download_minutes' );
		FV_Admin::require_edit( FV_Perm::committee_from_request() );
		$m    = FV_DB::meeting( absint( $_GET['meeting_id'] ?? 0 ) );
		$lang = 'fr' === ( $_GET['lang'] ?? '' ) ? 'fr' : 'en';
		if ( ! $m ) {
			wp_die( esc_html__( 'Meeting not found.', 'formal-voting' ), 404 );
		}
		$pdf = FV_Minutes::build( $m, $lang );
		FV_DB::audit( 'minutes_downloaded', $lang, $m->id );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( ( 'fr' === $lang ? 'proces-verbal-' : 'minutes-' ) . sanitize_title( $m->title ) . '.pdf' ) . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore
		exit;
	}
}
