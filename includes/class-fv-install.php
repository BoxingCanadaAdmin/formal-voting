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
	}

	public static function maybe_upgrade() {
		if ( get_option( 'fv_db_version' ) !== FV_DB_VERSION ) {
			$from = (int) get_option( 'fv_db_version' );
			self::migrate_block_key();
			self::create_tables();
			if ( $from && $from < 4 ) {
				self::migrate_agenda();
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

		$sql[] = "CREATE TABLE {$p}meetings (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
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
		$sql[] = "CREATE TABLE {$p}attachments (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ballot_id bigint(20) unsigned NOT NULL,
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
