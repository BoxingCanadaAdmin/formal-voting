<?php
/**
 * Plugin Name:       Boxing Canada Committees
 * Description:       Committees with members, meetings and bilingual agendas; public committee pages (open or closed); motions under simplified Robert's Rules; secure online voting; PDF records; minutes published on approval. Includes motions under simplified Robert's Rules, secure online voting (equal or Member-class block votes, recorded or secret ballots), PDF records and minutes for AGMs, board and committee meetings.
 * Version:           4.64.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Boxing Canada
 * Plugin URI:        https://github.com/BoxingCanadaAdmin/formal-voting
 * Update URI:        https://github.com/BoxingCanadaAdmin/formal-voting
 * License:           GPL-2.0-or-later
 * Text Domain:       formal-voting
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FV_VERSION', '4.64.0' );
define( 'FV_DB_VERSION', '24' );
define( 'FV_FILE', __FILE__ );
define( 'FV_DIR', plugin_dir_path( __FILE__ ) );
define( 'FV_URL', plugin_dir_url( __FILE__ ) );

require_once FV_DIR . 'includes/class-fv-install.php';
require_once FV_DIR . 'includes/class-fv-i18n.php';
require_once FV_DIR . 'includes/class-fv-results.php';
require_once FV_DIR . 'includes/class-fv-items.php';
require_once FV_DIR . 'includes/class-fv-attachments.php';
require_once FV_DIR . 'includes/class-fv-committees.php';
require_once FV_DIR . 'includes/class-fv-committee-page.php';
require_once FV_DIR . 'includes/class-fv-db.php';
require_once FV_DIR . 'includes/class-fv-weights.php';
require_once FV_DIR . 'includes/class-fv-auth.php';
require_once FV_DIR . 'includes/class-fv-voting.php';
require_once FV_DIR . 'includes/class-fv-pdf.php';
require_once FV_DIR . 'includes/class-fv-records.php';
require_once FV_DIR . 'includes/class-fv-frontend.php';
require_once FV_DIR . 'includes/class-fv-admin.php';
require_once FV_DIR . 'includes/class-fv-admin-agenda.php';
require_once FV_DIR . 'includes/class-fv-admin-committees.php';
require_once FV_DIR . 'includes/class-fv-minutes.php';
require_once FV_DIR . 'includes/class-fv-minute-notes.php';
require_once FV_DIR . 'includes/class-fv-test-mode.php';
require_once FV_DIR . 'includes/class-fv-translate.php';
require_once FV_DIR . 'includes/class-fv-calendar.php';
require_once FV_DIR . 'includes/class-fv-cards.php';
require_once FV_DIR . 'includes/class-fv-specials.php';
require_once FV_DIR . 'includes/class-fv-async.php';
require_once FV_DIR . 'includes/class-fv-suggestions.php';
require_once FV_DIR . 'includes/class-fv-ics.php';
require_once FV_DIR . 'includes/class-fv-text.php';
require_once FV_DIR . 'includes/class-fv-account.php';
require_once FV_DIR . 'includes/class-fv-governance.php';
require_once FV_DIR . 'includes/class-fv-preview.php';
require_once FV_DIR . 'includes/class-fv-leaderboard.php';
require_once FV_DIR . 'includes/class-fv-durations.php';
require_once FV_DIR . 'includes/class-fv-site-admin.php';
require_once FV_DIR . 'includes/class-fv-ui.php';
require_once FV_DIR . 'includes/class-fv-provinces.php';
require_once FV_DIR . 'includes/class-fv-overview.php';
require_once FV_DIR . 'includes/class-fv-projects.php';
require_once FV_DIR . 'includes/class-fv-mine.php';
require_once FV_DIR . 'includes/class-fv-notify.php';
require_once FV_DIR . 'includes/class-fv-updater.php';

register_activation_hook( __FILE__, array( 'FV_Install', 'activate' ) );

add_action( 'plugins_loaded', function () {
	FV_I18n::init_screens();
	FV_Install::maybe_upgrade();
	FV_Frontend::init();
	FV_Attachments::init();
	FV_Committee_Page::init();
	FV_Account::init();
	FV_Governance::init();
	FV_Site_Admin::init();
	FV_UI::init();
	FV_Provinces::init();
	add_action( 'template_redirect', array( 'FV_Ics', 'maybe_serve' ), 0 );
	add_action( 'admin_init', array( 'FV_Admin', 'keep_out_of_backend' ), 0 );
	add_action( 'wp_login', array( 'FV_Committees', 'record_login' ), 10, 2 );
	add_action( 'after_password_reset', array( 'FV_Committees', 'record_password_set' ) );
	add_filter( 'show_admin_bar', function ( $show ) { return FV_Admin::website_only_user() ? false : $show; } );
	FV_Updater::init();
	FV_Async::init();
	if ( is_admin() ) {
		FV_Admin::init();
		FV_Minute_Notes::init();
		FV_Test_Mode::init();
		FV_Translate::init();
		FV_Calendar::init();
		FV_Cards::init();
		FV_Specials::init();
		FV_Suggestions::init();
		FV_Ics::init();
		FV_Projects::init();
	}
} );

// Chairs and secretaries land on their committees after signing in (wp-login.php is not an admin screen).
add_filter( 'login_redirect', array( 'FV_Admin', 'login_redirect' ), 10, 3 );

// Hourly housekeeping: expire auth tokens, auto-open / auto-close scheduled ballots.
add_action( 'fv_cron', array( 'FV_Voting', 'cron' ) );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'fv_cron' );
	wp_clear_scheduled_hook( 'fv_async_cron' );
} );
