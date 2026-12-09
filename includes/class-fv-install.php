<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FV_Install {

	public static function activate() {
		self::create_tables();
		self::create_records_dir();
		if ( ! wp_next_scheduled( 'fv_cron' ) ) {
			wp_schedule_event( time() + 60, 'hourly', 'fv_cron' );
		}
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( 'fv_manage' );
		}
		self::add_roles();
	}

	/** WordPress role for committee members who sign in with email + password. */
	public static function add_roles() {
		if ( ! get_role( 'fv_committee_member' ) ) {
			add_role( 'fv_committee_member', 'Committee member', array( 'read' => true ) );
		}
		if ( ! get_role( 'fv_provincial_admin' ) ) {
			add_role( 'fv_provincial_admin', 'Provincial administrator', array( 'read' => true ) );
		}
	}

	public static function maybe_upgrade() {
		if ( get_option( 'fv_db_version' ) !== FV_DB_VERSION ) {
			self::add_roles();
			$from = (int) get_option( 'fv_db_version' );
			self::migrate_block_key();
			self::create_tables();
			if ( $from && $from < 4 ) {
				self::migrate_agenda();
			}
			if ( $from && $from < 6 ) {
				self::migrate_committees();
			}
			if ( $from && $from < 11 ) {
				FV_Specials::migrate();
			}
			if ( $from && $from < 17 ) {
				// Tag earlier contributions with the contributor's branch / province.
				global $wpdb;
				$p = $wpdb->prefix . 'fv_';
				$wpdb->query( "UPDATE {$p}minute_notes n JOIN {$p}voters v ON v.id = n.voter_id SET n.author_province = v.province WHERE n.author_province = '' AND v.province <> ''" ); // phpcs:ignore
			}
			if ( $from && $from < 16 ) {
				FV_Account::link_all();
			}
			self::create_records_dir();
		}
	}

	/** v2: fill block_key on existing participation rows before the unique key is added. */
	private static function migrate_block_key() {
		global $wpdb;
		$t = $wpdb->prefix . 'fv_participation';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return;
		}
		if ( ! $wpdb->get_var( "SHOW COLUMNS FROM {$t} LIKE 'block_key'" ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN block_key varchar(40) NOT NULL DEFAULT '' AFTER voter_id" ); // phpcs:ignore
		}
		$wpdb->query( "UPDATE {$t} SET block_key = CONCAT('V:', voter_id) WHERE block_key = ''" ); // phpcs:ignore
	}

	/**
	 * v4 (agenda): a motion's wording moves from the item text to the motion field, and items
	 * already voted on get their outcome recorded.
	 */
	private static function migrate_agenda() {
		global $wpdb;
		$t = $wpdb->prefix . 'fv_ballots';
		$wpdb->query( "UPDATE {$t} SET motion_text = description, motion_text_fr = description_fr, description = '', description_fr = '' WHERE ballot_type = 'motion' AND (motion_text IS NULL OR motion_text = '')" ); // phpcs:ignore
		$wpdb->query( "UPDATE {$t} SET completed = 1 WHERE status = 'finalized'" ); // phpcs:ignore
		foreach ( $wpdb->get_results( "SELECT id, results FROM {$t} WHERE ballot_type = 'motion' AND status = 'finalized' AND motion_state = ''" ) as $row ) { // phpcs:ignore
			$b = FV_DB::ballot( $row->id );
			if ( $b && class_exists( 'FV_Results' ) ) {
				$a = FV_Results::analyse( $b, FV_DB::meeting( $b->meeting_id ) );
				$wpdb->update( $t, array( 'motion_state' => 'carried' === $a['outcome'] ? 'carried' : 'defeated' ), array( 'id' => $b->id ) );
			}
		}
	}

	/**
	 * v6 (committees): meetings that existed before committees are placed in a closed committee
	 * called "Members' Meetings"; their voters become its members, and are marked present so
	 * their past votes stay valid.
	 */
	private static function migrate_committees() {
		global $wpdb;
		$p        = $wpdb->prefix . 'fv_';
		$orphans  = $wpdb->get_col( "SELECT id FROM {$p}meetings WHERE committee_id IS NULL" ); // phpcs:ignore
		if ( ! $orphans ) {
			return;
		}
		$wpdb->insert( $p . 'committees', array(
			'name'       => "Members' Meetings",
			'name_fr'    => 'Assemblées des membres',
			'slug'       => 'members-meetings',
			'visibility' => 'closed',
			'created_at' => current_time( 'mysql', true ),
		) );
		$cid = (int) $wpdb->insert_id;
		foreach ( $orphans as $mid ) {
			$m = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}meetings WHERE id = %d", $mid ) ); // phpcs:ignore
			$wpdb->update( $p . 'meetings', array(
				'committee_id'     => $cid,
				'starts_at'        => $m->meeting_date ? get_gmt_from_date( $m->meeting_date . ' 12:00:00' ) : null,
				'agenda_published' => 1,
				'status'           => 'adjourned',
			), array( 'id' => $mid ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}voters WHERE meeting_id = %d", $mid ) ) as $v ) { // phpcs:ignore
				$member = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}members WHERE committee_id = %d AND email = %s", $cid, $v->email ) ); // phpcs:ignore
				if ( ! $member ) {
					$wpdb->insert( $p . 'members', array( 'committee_id' => $cid, 'email' => $v->email, 'name' => $v->name, 'province' => $v->province, 'role' => 'member', 'created_at' => current_time( 'mysql', true ) ) );
					$member = $wpdb->insert_id;
				}
				$wpdb->update( $p . 'voters', array( 'member_id' => $member, 'kind' => 'member', 'role' => 'member', 'present' => 1 ), array( 'id' => $v->id ) );
			}
		}
		// The old per-meeting voting page becomes the committee page.
		$page = $wpdb->get_var( "SELECT vote_page_id FROM {$p}meetings WHERE vote_page_id IS NOT NULL ORDER BY id DESC LIMIT 1" ); // phpcs:ignore
		if ( $page ) {
			$wpdb->update( $p . 'committees', array( 'page_id' => (int) $page ), array( 'id' => $cid ) );
		}
	}

	public static function records_dir() {
		$up = wp_upload_dir();
		return trailingslashit( $up['basedir'] ) . 'formal-voting-records';
	}

	/** Records directory is outside public reach: deny-all .htaccess + index, files served only through an admin handler. */
	public static function create_records_dir() {
		$dir = self::records_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
		}
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'fv_';

		$sql = array();

		$sql[] = "CREATE TABLE {$p}committees (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(255) NOT NULL,
  name_fr varchar(255) NOT NULL DEFAULT '',
  slug varchar(190) NOT NULL DEFAULT '',
  visibility varchar(10) NOT NULL DEFAULT 'closed',
  description text NULL,
  description_fr text NULL,
  tor_text longtext NULL,
  tor_text_fr longtext NULL,
  page_id bigint(20) unsigned NULL,
  suggestions tinyint(1) NOT NULL DEFAULT 1,
  card_signin tinyint(1) NOT NULL DEFAULT 1,
  province varchar(10) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY slug (slug),
  KEY province (province)
) $c;";

		$sql[] = "CREATE TABLE {$p}members (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  committee_id bigint(20) unsigned NOT NULL,
  email varchar(190) NOT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  province varchar(10) NOT NULL DEFAULT '',
  role varchar(20) NOT NULL DEFAULT 'member',
  title varchar(190) NOT NULL DEFAULT '',
  term_ends date NULL,
  user_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  last_link_signin datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY committee_email (committee_id,email),
  KEY user_id (user_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}meetings (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  committee_id bigint(20) unsigned NULL,
  starts_at datetime NULL,
  location varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'scheduled',
  agenda_published tinyint(1) NOT NULL DEFAULT 0,
  presence_required tinyint(1) NOT NULL DEFAULT 1,
  attendance_mode varchar(10) NOT NULL DEFAULT 'auto',
  is_async tinyint(1) NOT NULL DEFAULT 0,
  async_closes_at datetime NULL,
  async_reminded_at datetime NULL,
  quorum int(10) unsigned NOT NULL DEFAULT 0,
  minutes_status varchar(20) NOT NULL DEFAULT 'draft',
  minutes_approved_at datetime NULL,
  minutes_approved_item bigint(20) unsigned NULL,
  minutes_file_en varchar(255) NOT NULL DEFAULT '',
  minutes_file_fr varchar(255) NOT NULL DEFAULT '',
  ends_at datetime NULL,
  calendar tinyint(1) NOT NULL DEFAULT 0,
  calendar_event_id bigint(20) unsigned NULL,
  calendar_url varchar(255) NOT NULL DEFAULT '',
  calendar_status varchar(255) NOT NULL DEFAULT '',
  ics_sequence int(10) unsigned NOT NULL DEFAULT 0,
  ics_sent_at datetime NULL,
  ics_sent_key varchar(32) NOT NULL DEFAULT '',
  test_mode tinyint(1) NOT NULL DEFAULT 0,
  test_started_at datetime NULL,
  test_snapshot longtext NULL,
  title varchar(255) NOT NULL,
  title_fr varchar(255) NOT NULL DEFAULT '',
  meeting_type varchar(20) NOT NULL DEFAULT 'agm',
  meeting_date date NULL,
  description text NULL,
  weight_split tinyint(1) NOT NULL DEFAULT 1,
  vote_page_id bigint(20) unsigned NULL,
  current_item_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;";

		$sql[] = "CREATE TABLE {$p}voters (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  meeting_id bigint(20) unsigned NOT NULL,
  email varchar(190) NOT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  province varchar(10) NOT NULL DEFAULT '',
  weight_override decimal(14,4) NULL,
  invited_at datetime NULL,
  member_id bigint(20) unsigned NULL,
  kind varchar(10) NOT NULL DEFAULT 'member',
  role varchar(20) NOT NULL DEFAULT 'member',
  present tinyint(1) NOT NULL DEFAULT 0,
  present_at datetime NULL,
  ics_sent tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY meeting_email (meeting_id,email),
  KEY meeting_id (meeting_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}provinces (
  meeting_id bigint(20) unsigned NOT NULL,
  code varchar(10) NOT NULL,
  name varchar(100) NOT NULL,
  members int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (meeting_id,code)
) $c;";

		$sql[] = "CREATE TABLE {$p}ballots (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  meeting_id bigint(20) unsigned NOT NULL,
  title varchar(255) NOT NULL,
  title_fr varchar(255) NOT NULL DEFAULT '',
  description text NULL,
  description_fr text NULL,
  ballot_type varchar(20) NOT NULL DEFAULT 'motion',
  pass_rule varchar(20) NOT NULL DEFAULT 'majority',
  options longtext NOT NULL,
  options_fr longtext NULL,
  parent_id bigint(20) unsigned NULL,
  amend_kind varchar(20) NOT NULL DEFAULT '',
  has_motion tinyint(1) NOT NULL DEFAULT 0,
  motion_text text NULL,
  motion_text_fr text NULL,
  motion_text_orig text NULL,
  motion_text_fr_orig text NULL,
  amended_text text NULL,
  amended_text_fr text NULL,
  mover_voter_id bigint(20) unsigned NULL,
  mover_name varchar(255) NOT NULL DEFAULT '',
  seconder_voter_id bigint(20) unsigned NULL,
  seconder_name varchar(255) NOT NULL DEFAULT '',
  motion_state varchar(20) NOT NULL DEFAULT '',
  disposition_note varchar(255) NOT NULL DEFAULT '',
  completed tinyint(1) NOT NULL DEFAULT 0,
  notes text NULL,
  notes_fr text NULL,
  approves_meeting_id bigint(20) unsigned NULL,
  special varchar(20) NOT NULL DEFAULT '',
  carry varchar(10) NOT NULL DEFAULT '',
  special_data text NULL,
  next_meeting_id bigint(20) unsigned NULL,
  max_choices int(10) unsigned NOT NULL DEFAULT 1,
  weighting varchar(20) NOT NULL DEFAULT 'equal',
  secrecy varchar(20) NOT NULL DEFAULT 'recorded',
  status varchar(20) NOT NULL DEFAULT 'draft',
  opens_at datetime NULL,
  closes_at datetime NULL,
  opened_at datetime NULL,
  closed_at datetime NULL,
  finalized_at datetime NULL,
  results longtext NULL,
  record_file varchar(255) NULL,
  record_hash char(64) NULL,
  sort_order int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY meeting_id (meeting_id),
  KEY parent_id (parent_id)
) $c;";

		// Who has voted (never how, for secret ballots). block_key is "V:<voter>" for equal ballots
		// and "P:<province>" for weighted block votes; its unique key prevents double voting.
		$sql[] = "CREATE TABLE {$p}participation (
  ballot_id bigint(20) unsigned NOT NULL,
  voter_id bigint(20) unsigned NOT NULL,
  block_key varchar(40) NOT NULL DEFAULT '',
  weight decimal(14,4) NOT NULL DEFAULT 1,
  voted_at datetime NOT NULL,
  PRIMARY KEY  (ballot_id,voter_id),
  UNIQUE KEY ballot_block (ballot_id,block_key)
) $c;";

		// Recorded ballots: vote linked to voter.
		$sql[] = "CREATE TABLE {$p}votes (
  ballot_id bigint(20) unsigned NOT NULL,
  voter_id bigint(20) unsigned NOT NULL,
  choices text NOT NULL,
  weight decimal(14,4) NOT NULL DEFAULT 1,
  cast_at datetime NOT NULL,
  PRIMARY KEY  (ballot_id,voter_id)
) $c;";

		// Secret ballots: random id, no voter link, no timestamp. Purged on finalization.
		$sql[] = "CREATE TABLE {$p}secret_votes (
  id char(32) NOT NULL,
  ballot_id bigint(20) unsigned NOT NULL,
  choices text NOT NULL,
  weight decimal(14,4) NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY ballot_id (ballot_id)
) $c;";

		// Email magic links and voting sessions (only SHA-256 hashes stored).
		$sql[] = "CREATE TABLE {$p}auth (
  token_hash char(64) NOT NULL,
  voter_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL,
  expires_at datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (token_hash),
  KEY voter_id (voter_id),
  KEY expires_at (expires_at)
) $c;";

		// Links and privately stored documents attached to agenda items.
		$sql[] = FV_Projects::table_sql( $p, $c );
		$sql[] = FV_Projects::updates_sql( $p, $c );

		$sql[] = "CREATE TABLE {$p}attachments (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ballot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  committee_id bigint(20) unsigned NOT NULL DEFAULT 0,
  scope varchar(10) NOT NULL DEFAULT 'item',
  kind varchar(10) NOT NULL DEFAULT 'url',
  url text NULL,
  file varchar(255) NOT NULL DEFAULT '',
  original_name varchar(255) NOT NULL DEFAULT '',
  mime varchar(120) NOT NULL DEFAULT '',
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(255) NOT NULL DEFAULT '',
  title_fr varchar(255) NOT NULL DEFAULT '',
  lang varchar(5) NOT NULL DEFAULT '',
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ballot_id (ballot_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}item_suggestions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  meeting_id bigint(20) unsigned NOT NULL,
  voter_id bigint(20) unsigned NULL,
  author_name varchar(190) NOT NULL DEFAULT '',
  author_email varchar(190) NOT NULL DEFAULT '',
  lang varchar(5) NOT NULL DEFAULT 'en',
  kind varchar(20) NOT NULL DEFAULT 'discussion',
  title varchar(255) NOT NULL DEFAULT '',
  body text NULL,
  motion_text text NULL,
  url varchar(500) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'pending',
  reply varchar(500) NOT NULL DEFAULT '',
  ballot_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  reviewed_by bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY meeting_id (meeting_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}minute_notes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  meeting_id bigint(20) unsigned NOT NULL,
  ballot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  voter_id bigint(20) unsigned NULL,
  author_name varchar(190) NOT NULL DEFAULT '',
  author_email varchar(190) NOT NULL DEFAULT '',
  author_province varchar(20) NOT NULL DEFAULT '',
  lang varchar(5) NOT NULL DEFAULT 'en',
  body text NULL,
  body_fr text NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  reviewed_by bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY meeting_id (meeting_id),
  KEY ballot_id (ballot_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}audit (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  meeting_id bigint(20) unsigned NULL,
  ballot_id bigint(20) unsigned NULL,
  user_id bigint(20) unsigned NULL,
  action varchar(50) NOT NULL,
  detail text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ballot_id (ballot_id)
) $c;";

		foreach ( $sql as $q ) {
			dbDelta( $q );
		}
		update_option( 'fv_db_version', FV_DB_VERSION );
	}
}
