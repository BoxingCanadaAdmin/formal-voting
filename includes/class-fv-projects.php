<?php
/**
 * Committee projects: alongside agenda items and documents, a committee can keep a list of its projects —
 * title, description, goal, KPI and a timeline (start date, and an estimated finish date or "ongoing").
 * Managed on the committee screen by the chair, secretary or an administrator; shown on the committee page to
 * whoever can see its members (everyone for open committees, members for closed ones).
 */
defined( 'ABSPATH' ) || exit;

class FV_Projects {

	const STATUSES = array( 'planned', 'active', 'on_hold', 'done' );

	public static function init() {
		foreach ( array( 'project_save', 'project_delete' ) as $a ) {
			add_action( 'admin_post_fv_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	public static function table_sql( $p, $c ) {
		return "CREATE TABLE {$p}projects (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  committee_id bigint(20) unsigned NOT NULL,
  title varchar(255) NOT NULL DEFAULT '',
  title_fr varchar(255) NOT NULL DEFAULT '',
  description text NULL,
  description_fr text NULL,
  goal text NULL,
  goal_fr text NULL,
  kpi text NULL,
  kpi_fr text NULL,
  start_date date NULL,
  end_date date NULL,
  ongoing tinyint(1) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'active',
  sort_order int NOT NULL DEFAULT 0,
  created_at datetime NULL,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  KEY committee_id (committee_id)
) $c;";
	}

	public static function for_committee( $cid ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'projects' ) . " WHERE committee_id = %d ORDER BY FIELD(status,'active','planned','on_hold','done'), sort_order, start_date IS NULL, start_date, id", $cid ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FV_DB::t( 'projects' ) . ' WHERE id = %d', $id ) );
	}

	public static function status_label( $s, $lang = 'en' ) {
		$l = array(
			'planned' => array( 'Planned', 'Prévu' ),
			'active'  => array( 'In progress', 'En cours' ),
			'on_hold' => array( 'On hold', 'En pause' ),
			'done'    => array( 'Completed', 'Terminé' ),
		);
		$x = $l[ $s ] ?? $l['active'];
		return 'fr' === $lang ? $x[1] : $x[0];
	}

	private static function pick( $p, $f, $lang ) {
		$fr = $f . '_fr';
		return ( 'fr' === $lang && '' !== trim( (string) $p->$fr ) ) ? $p->$fr : (string) $p->$f;
	}

	/** "1 March 2027 → 31 December 2027", "From 1 March 2027 · ongoing". */
	public static function timeline( $p, $lang = 'en' ) {
		$fmt   = function ( $d ) use ( $lang ) {
			if ( ! $d ) {
				return '';
			}
			$ts = strtotime( $d . ' 12:00:00' );
			if ( 'fr' === $lang ) {
				$months = array( '', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre' );
				return (int) gmdate( 'j', $ts ) . ( 1 === (int) gmdate( 'j', $ts ) ? 'er' : '' ) . ' ' . $months[ (int) gmdate( 'n', $ts ) ] . ' ' . gmdate( 'Y', $ts );
			}
			return gmdate( 'F j, Y', $ts );
		};
		$start = $fmt( $p->start_date );
		if ( (int) $p->ongoing ) {
			$end = 'fr' === $lang ? 'en continu (sans date de fin)' : 'ongoing (no set end)';
		} else {
			$end = $p->end_date ? ( 'done' === $p->status ? $fmt( $p->end_date ) : ( 'fr' === $lang ? 'fin prévue le ' : 'est. finish ' ) . $fmt( $p->end_date ) ) : ( 'fr' === $lang ? 'fin à déterminer' : 'finish to be set' );
		}
		return $start ? $start . ' → ' . $end : ( 'fr' === $lang ? 'Début à déterminer · ' : 'Start to be set · ' ) . $end;
	}

	/* ------------------------------------------------------------------ committee screen */

	public static function admin_panel( $c ) {
		$list = self::for_committee( $c->id );
		echo '<h2>' . esc_html__( 'Projects', 'formal-voting' ) . ' <span class="count">(' . count( $list ) . ')</span></h2>';
		echo '<p class="description">' . esc_html__( 'The committee\'s ongoing work, besides agenda items and documents. Shown on the committee page to whoever can see its members.', 'formal-voting' ) . '</p>';
		foreach ( $list as $p ) {
			echo '<details class="fv-panel fv-project-admin' . ( 'done' === $p->status ? ' is-done' : '' ) . '"' . ( isset( $_GET['fv_project'] ) && absint( $_GET['fv_project'] ) === (int) $p->id ? ' open' : '' ) . '><summary><strong>' . esc_html( $p->title ) . '</strong> <span class="fv-badge fv-proj-' . esc_attr( $p->status ) . '">' . esc_html( self::status_label( $p->status ) ) . '</span> <span class="description">' . esc_html( self::timeline( $p ) ) . '</span></summary>'; // phpcs:ignore
			self::form( $c, $p );
			FV_Admin::form_open( 'project_delete', array( 'committee_id' => $c->id, 'project_id' => $p->id ), 'class="fv-inline" onsubmit="return confirm(\'' . esc_js( __( 'Delete this project?', 'formal-voting' ) ) . '\');"' );
			echo '<button class="button-link button-link-delete">' . esc_html__( 'Delete project', 'formal-voting' ) . '</button></form></details>';
		}
		echo '<details class="fv-panel fv-project-new"' . ( $list ? '' : ' open' ) . '><summary><strong>+ ' . esc_html__( 'Add a project', 'formal-voting' ) . '</strong></summary>';
		self::form( $c, null );
		echo '</details>';
	}

	private static function form( $c, $p ) {
		$v = function ( $f ) use ( $p ) {
			return $p ? (string) $p->$f : '';
		};
		FV_Admin::form_open( 'project_save', array( 'committee_id' => $c->id, 'project_id' => $p ? $p->id : 0 ), 'class="fv-project-form"' );
		echo '<div class="fv-bi-row"><label>' . esc_html__( 'Title', 'formal-voting' ) . '</label><div class="fv-bi"><input type="text" name="title" required value="' . esc_attr( $v( 'title' ) ) . '" placeholder="English"><input type="text" name="title_fr" lang="fr" value="' . esc_attr( $v( 'title_fr' ) ) . '" placeholder="Français"></div></div>';
		foreach ( array( 'description' => __( 'Description', 'formal-voting' ), 'goal' => __( 'Goal', 'formal-voting' ), 'kpi' => __( 'KPI (how success is measured)', 'formal-voting' ) ) as $f => $label ) {
			echo '<div class="fv-bi-row"><label>' . esc_html( $label ) . '</label><div class="fv-bi"><textarea name="' . esc_attr( $f ) . '" rows="' . ( 'description' === $f ? 4 : 2 ) . '" placeholder="English">' . esc_textarea( $v( $f ) ) . '</textarea><textarea name="' . esc_attr( $f ) . '_fr" lang="fr" rows="' . ( 'description' === $f ? 4 : 2 ) . '" placeholder="Français">' . esc_textarea( $v( $f . '_fr' ) ) . '</textarea></div></div>';
		}
		$ongoing = $p && (int) $p->ongoing;
		$uid     = $p ? (int) $p->id : 'new';
		echo '<div class="fv-project-timeline"><label>' . esc_html__( 'Start date', 'formal-voting' ) . '<br><input type="date" name="start_date" value="' . esc_attr( $v( 'start_date' ) ) . '"></label>';
		echo '<fieldset><legend>' . esc_html__( 'Finish', 'formal-voting' ) . '</legend>';
		echo '<label><input type="radio" name="finish" value="date"' . checked( ! $ongoing, true, false ) . ' onchange="document.getElementById(\'fv-end-' . esc_attr( $uid ) . '\').disabled=false"> ' . esc_html__( 'Estimated finish date', 'formal-voting' ) . '</label> <input type="date" id="fv-end-' . esc_attr( $uid ) . '" name="end_date" value="' . esc_attr( $v( 'end_date' ) ) . '"' . ( $ongoing ? ' disabled' : '' ) . '><br>';
		echo '<label><input type="radio" name="finish" value="ongoing"' . checked( $ongoing, true, false ) . ' onchange="document.getElementById(\'fv-end-' . esc_attr( $uid ) . '\').disabled=true"> ' . esc_html__( 'Ongoing — continuous, no set end', 'formal-voting' ) . '</label></fieldset>';
		echo '<label>' . esc_html__( 'Status', 'formal-voting' ) . '<br><select name="status">';
		foreach ( self::STATUSES as $s ) {
			echo '<option value="' . esc_attr( $s ) . '"' . selected( $p ? $p->status : 'active', $s, false ) . '>' . esc_html( self::status_label( $s ) ) . '</option>';
		}
		echo '</select></label></div>';
		echo '<p><button class="button button-primary">' . esc_html( $p ? __( 'Save project', 'formal-voting' ) : __( 'Add project', 'formal-voting' ) ) . '</button></p></form>';
	}

	public static function do_project_save() {
		global $wpdb;
		FV_Admin::guard( 'project_save' );
		$cid = absint( $_POST['committee_id'] ?? 0 );
		$id  = absint( $_POST['project_id'] ?? 0 );
		$c   = FV_Committees::get( $cid );
		if ( ! $c || ! FV_Perm::can_edit( $cid ) ) {
			wp_die( esc_html__( 'Not allowed.', 'formal-voting' ), 403 );
		}
		if ( $id ) {
			$p = self::get( $id );
			if ( ! $p || (int) $p->committee_id !== $cid ) {
				wp_die( esc_html__( 'Not allowed.', 'formal-voting' ), 403 );
			}
		}
		$txt  = function ( $k ) {
			return sanitize_textarea_field( wp_unslash( $_POST[ $k ] ?? '' ) );
		};
		$date = function ( $k ) {
			$d = sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) );
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : null;
		};
		$ongoing = 'ongoing' === sanitize_key( $_POST['finish'] ?? '' );
		$status  = sanitize_key( $_POST['status'] ?? 'active' );
		$data    = array(
			'title'          => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
			'title_fr'       => sanitize_text_field( wp_unslash( $_POST['title_fr'] ?? '' ) ),
			'description'    => $txt( 'description' ),
			'description_fr' => $txt( 'description_fr' ),
			'goal'           => $txt( 'goal' ),
			'goal_fr'        => $txt( 'goal_fr' ),
			'kpi'            => $txt( 'kpi' ),
			'kpi_fr'         => $txt( 'kpi_fr' ),
			'start_date'     => $date( 'start_date' ),
			'end_date'       => $ongoing ? null : $date( 'end_date' ),
			'ongoing'        => $ongoing ? 1 : 0,
			'status'         => in_array( $status, self::STATUSES, true ) ? $status : 'active',
			'updated_at'     => FV_DB::now(),
		);
		$back = array( 'view' => 'committee', 'id' => $cid );
		if ( '' === $data['title'] ) {
			FV_Admin::back( $back, __( 'A project needs a title.', 'formal-voting' ), 'error' );
		}
		if ( $data['start_date'] && $data['end_date'] && $data['end_date'] < $data['start_date'] ) {
			FV_Admin::back( array_merge( $back, array( 'fv_project' => $id ) ), __( 'The finish date is before the start date.', 'formal-voting' ), 'error' );
		}
		if ( $id ) {
			$wpdb->update( FV_DB::t( 'projects' ), $data, array( 'id' => $id ) );
		} else {
			$data['committee_id'] = $cid;
			$data['created_at']   = FV_DB::now();
			$wpdb->insert( FV_DB::t( 'projects' ), $data );
			$id = (int) $wpdb->insert_id;
		}
		FV_DB::audit( 'project_saved', $c->name . ': ' . $data['title'] );
		FV_Admin::back( array_merge( $back, array( 'fv_project' => $id ) ), __( 'Project saved.', 'formal-voting' ) );
	}

	public static function do_project_delete() {
		global $wpdb;
		FV_Admin::guard( 'project_delete' );
		$cid = absint( $_POST['committee_id'] ?? 0 );
		$p   = self::get( absint( $_POST['project_id'] ?? 0 ) );
		if ( ! $p || (int) $p->committee_id !== $cid || ! FV_Perm::can_edit( $cid ) ) {
			wp_die( esc_html__( 'Not allowed.', 'formal-voting' ), 403 );
		}
		$wpdb->delete( FV_DB::t( 'projects' ), array( 'id' => $p->id ) );
		FV_DB::audit( 'project_deleted', $p->title );
		FV_Admin::back( array( 'view' => 'committee', 'id' => $cid ), __( 'Project deleted.', 'formal-voting' ) );
	}

	/* ------------------------------------------------------------------ committee page */

	public static function render( $c ) {
		$list = self::for_committee( $c->id );
		if ( ! $list ) {
			return '';
		}
		$lang = FV_I18n::lang();
		$fr   = 'fr' === $lang;
		$h    = '<div class="fv-card fv-projects"><h3>' . esc_html( $fr ? 'Projets' : 'Projects' ) . '</h3>';
		foreach ( $list as $p ) {
			$h .= '<details class="fv-project' . ( 'done' === $p->status ? ' is-done' : '' ) . '"' . ( 'done' === $p->status ? '' : ' open' ) . '><summary><span class="fv-project-title">' . esc_html( self::pick( $p, 'title', $lang ) ) . '</span> <span class="fv-badge fv-proj-' . esc_attr( $p->status ) . '">' . esc_html( self::status_label( $p->status, $lang ) ) . '</span></summary>';
			$h .= '<p class="fv-project-when">&#128197; ' . esc_html( self::timeline( $p, $lang ) ) . '</p>';
			$d  = trim( self::pick( $p, 'description', $lang ) );
			if ( '' !== $d ) {
				$h .= '<div class="fv-fmt">' . FV_Text::html( $d ) . '</div>';
			}
			$h .= '<dl class="fv-project-facts">';
			foreach ( array( 'goal' => $fr ? 'Objectif' : 'Goal', 'kpi' => $fr ? 'Indicateur de rendement (KPI)' : 'KPI' ) as $f => $label ) {
				$t = trim( self::pick( $p, $f, $lang ) );
				if ( '' !== $t ) {
					$h .= '<dt>' . esc_html( $label ) . '</dt><dd class="fv-fmt">' . FV_Text::html( $t ) . '</dd>';
				}
			}
			$h .= '</dl></details>';
		}
		return $h . '</div>';
	}
}
