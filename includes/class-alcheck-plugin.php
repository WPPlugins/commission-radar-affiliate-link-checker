<?php
/**
 * Plugin bootstrap.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress. Later tasks add hooks here.
 */
class ALCHECK_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var ALCHECK_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return ALCHECK_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'plugins_loaded', array( 'ALCHECK_Installer', 'maybe_upgrade' ) );
		add_action( 'transition_post_status', array( 'ALCHECK_Scanner', 'on_transition' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( 'ALCHECK_Scanner', 'on_after_insert_post' ), 10, 2 );
		add_action( 'delete_post', array( 'ALCHECK_Scanner', 'on_delete' ) );
		ALCHECK_Settings::register();
		ALCHECK_Admin::register();
		ALCHECK_Cron::register();
		add_action( 'init', array( 'ALCHECK_Cron', 'schedule' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'alcheck', 'ALCHECK_CLI' );
		}
	}
}
