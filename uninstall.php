<?php
/**
 * Uninstall. Vote data and PDF records are KEPT by default, because deleting the plugin
 * should never silently destroy an organization's voting records.
 * To remove everything, add  define( 'FV_REMOVE_ALL_DATA', true );  to wp-config.php first.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
if ( ! defined( 'FV_REMOVE_ALL_DATA' ) || ! FV_REMOVE_ALL_DATA ) {
	return;
}
global $wpdb;
foreach ( array( 'meetings', 'voters', 'provinces', 'ballots', 'participation', 'votes', 'secret_votes', 'auth', 'audit' ) as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fv_{$t}" ); // phpcs:ignore
}
delete_option( 'fv_db_version' );
