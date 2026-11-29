<?php
/**
 * Plugin Name:       Boxing Canada Meetings
 * Description:       Bilingual meeting agendas, motions under simplified Robert's Rules, secure online voting (equal or Member-class block votes, recorded or secret ballots), PDF records and minutes for AGMs, board and committee meetings.
 * Version:           3.1.0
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

define( 'FV_VERSION', '3.1.0' );
define( 'FV_DB_VERSION', '5' );
define( 'FV_FILE', __FILE__ );
define( 'FV_DIR', plugin_dir_path( __FILE__ ) );
define( 'FV_URL', plugin_dir_url( __FILE__ ) );

require_once FV_DIR . 'includes/class-fv-install.php';
require_once FV_DIR . 'includes/class-fv-i18n.php';
require_once FV_DIR . 'includes/class-fv-results.php';
require_once FV_DIR . 'includes/class-fv-items.php';
require_once FV_DIR . 'includes/class-fv-attachments.php';
require_once FV_DIR . 'includes/class-fv-db.php';
require_once FV_DIR . 'includes/class-fv-weights.php';
require_once FV_DIR . 'includes/class-fv-auth.php';
require_once FV_DIR . 'includes/class-fv-voting.php';
require_once FV_DIR . 'includes/class-fv-pdf.php';
require_once FV_DIR . 'includes/class-fv-records.php';
require_once FV_DIR . 'includes/class-fv-frontend.php';
require_once FV_DIR . 'includes/class-fv-admin.php';
require_once FV_DIR . 'includes/class-fv-admin-agenda.php';
require_once FV_DIR . 'includes/class-fv-minutes.php';
require_once FV_DIR . 'includes/class-fv-updater.php';

register_activation_hook( __FILE__, array( 'FV_Install', 'activate' ) );

add_action( 'plugins_loaded', function () {
	FV_Install::maybe_upgrade();
	FV_Frontend::init();
	FV_Attachments::init();
	FV_Updater::init();
	if ( is_admin() ) {
		FV_Admin::init();
	}
} );

// Hourly housekeeping: expire auth tokens, auto-open / auto-close scheduled ballots.
add_action( 'fv_cron', array( 'FV_Voting', 'cron' ) );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'fv_cron' );
} );
