<?php
/**
 * Plugin Name:       Commission Radar – Affiliate Link Checker
 * Description:       Finds broken, out-of-stock and dead affiliate links in your posts and helps you fix them.
 * Plugin URI:        https://affiliatelinkcheck.com/
 * Author:            Cofount Labs
 * Author URI:        https://cofount.com/
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       commission-radar-affiliate-link-checker
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

define( 'ALCHECK_VERSION', '0.1.0' );
define( 'ALCHECK_PLUGIN_FILE', __FILE__ );
define( 'ALCHECK_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

// Production defaults. Test environments (wp-env) override these in wp-config.
if ( ! defined( 'ALCHECK_TEST_MODE' ) ) {
	define( 'ALCHECK_TEST_MODE', false );
}
if ( ! defined( 'ALCHECK_CLOUD_URL' ) ) {
	// Replaced by scripts/release-plugin.mjs. Left as is in development, the https check rejects it and cloud features report not connected.
	define( 'ALCHECK_CLOUD_URL', 'https://api.affiliatelinkcheck.com' );
}
// Amazon Creators API. ALCHECK_CREATORS_AUTH_BASE (scheme and host) may replace the three token endpoints in tests.
if ( ! defined( 'ALCHECK_CREATORS_API_BASE' ) ) {
	define( 'ALCHECK_CREATORS_API_BASE', 'https://creatorsapi.amazon' );
}
if ( ! defined( 'ALCHECK_MIN_CONFIRM_INTERVAL' ) ) {
	// Seconds that must pass between the two failing checks that confirm a bad link.
	define( 'ALCHECK_MIN_CONFIRM_INTERVAL', 72000 );
}

/**
 * Autoloader: ALCHECK_Foo_Bar maps to includes/class-alcheck-foo-bar.php.
 *
 * @param string $class_name Class name.
 */
function alcheck_autoload( $class_name ) {
	if ( 0 !== strpos( $class_name, 'ALCHECK_' ) ) {
		return;
	}
	$file = ALCHECK_PLUGIN_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';
	if ( is_readable( $file ) ) {
		require_once $file;
	}
}
spl_autoload_register( 'alcheck_autoload' );

register_activation_hook( ALCHECK_PLUGIN_FILE, array( 'ALCHECK_Installer', 'activate' ) );
register_activation_hook( ALCHECK_PLUGIN_FILE, array( 'ALCHECK_Cron', 'schedule' ) );
register_deactivation_hook( ALCHECK_PLUGIN_FILE, array( 'ALCHECK_Cron', 'unschedule' ) );

ALCHECK_Plugin::instance()->init();
