<?php
/**
 * Removes all plugin data on uninstall.
 *
 * @package CommissionRadar
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Load what the cloud delete needs; the plugin file may not be loaded during uninstall.
if ( ! defined( 'ALCHECK_VERSION' ) ) {
	require_once __DIR__ . '/commission-radar-affiliate-link-checker.php';
}
require_once __DIR__ . '/includes/class-alcheck-store.php';
require_once __DIR__ . '/includes/class-alcheck-cloud-client.php';

// If connected, delete the cloud site first (short timeout, failures ignored), then clean up locally.
ALCHECK_Cloud_Client::delete_site_for_uninstall();

foreach ( array( 'alcheck_hourly', 'alcheck_daily' ) as $alcheck_hook ) {
	wp_clear_scheduled_hook( $alcheck_hook );
}

$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'alcheck_links' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own table on uninstall.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'alcheck_fixes' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own table on uninstall.

foreach ( array( 'alcheck_db_version', 'alcheck_settings', 'alcheck_scan_cursor', 'alcheck_cloud_sync', 'alcheck_amazon_state' ) as $alcheck_option ) {
	delete_option( $alcheck_option );
}
delete_transient( 'alcheck_creators_token' );
delete_transient( 'alcheck_attention_count' );
foreach ( array( 'na', 'eu', 'fe' ) as $alcheck_region ) {
	delete_transient( 'alcheck_creators_token_' . $alcheck_region );
}

// Preview transients (alcheck_preview_{user}_{token}) and their timeouts.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->esc_like( '_transient_alcheck_preview_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_alcheck_preview_' ) . '%'
	)
);
