<?php
/**
 * WP-Cron wiring.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hourly background work and the daily cursor reset.
 */
class ALCHECK_Cron {

	/**
	 * Register the cron callbacks.
	 */
	public static function register() {
		add_action( 'alcheck_hourly', array( __CLASS__, 'run_hourly' ) );
		add_action( 'alcheck_daily', array( __CLASS__, 'run_daily' ) );
	}

	/**
	 * Schedule both events if they are not scheduled yet.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( 'alcheck_hourly' ) ) {
			wp_schedule_event( time() + 60, 'hourly', 'alcheck_hourly' );
		}
		if ( ! wp_next_scheduled( 'alcheck_daily' ) ) {
			wp_schedule_event( time() + 300, 'daily', 'alcheck_daily' );
		}
	}

	/**
	 * Clear both events.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( 'alcheck_hourly' );
		wp_clear_scheduled_hook( 'alcheck_daily' );
	}

	/**
	 * Daily: intentionally leaves the scan cursor alone. A pass that is still in progress must
	 * finish (scan_batch resets the cursor itself when it runs out of posts), otherwise sites with
	 * more posts than one daily budget of batches would never cover their later posts.
	 */
	/**
	 * Note a failed background step, only when the site has turned on debug logging.
	 *
	 * @param string $message Step name and error code; no user data.
	 */
	private static function log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'alcheck cron ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only with WP_DEBUG_LOG on.
		}
	}

	public static function run_daily() {
		if ( (int) get_option( 'alcheck_scan_cursor', 0 ) < 0 ) {
			update_option( 'alcheck_scan_cursor', 0, false );
		}
	}

	/**
	 * Whether the cloud connection is active (opted in with a site key).
	 *
	 * @return bool
	 */
	private static function connected() {
		$s = (array) get_option( 'alcheck_settings', array() );
		return ! empty( $s['cloud_opt_in'] ) && ! empty( $s['cloud_site_key'] );
	}

	/**
	 * Hourly: scan a batch, cloud sync (connected), local check (not connected, once enabled), Amazon check.
	 * Amazon runs last so its time budget cannot starve the sync.
	 * Each step is isolated: a failure is logged by code and the next step still runs.
	 *
	 * @param array $overrides Optional step callables keyed scan|local|amazon|sync (for tests).
	 * @return array Step results; null when a step did not apply, 'error:<code>' on failure.
	 */
	public static function run_hourly( array $overrides = array() ) {
		$steps = array(
			'scan'   => static function () {
				return ALCHECK_Scanner::scan_batch( (int) get_option( 'alcheck_scan_cursor', 0 ), 50 );
			},
			'sync'   => static function () {
				if ( ! self::connected() ) {
					return null;
				}
				return ALCHECK_Cloud_Client::sync();
			},
			'local'  => static function () {
				if ( self::connected() ) {
					return null;
				}
				$c = new ALCHECK_Local_Checker();
				return $c->run( 100 );
			},
			'amazon' => static function () {
				$c = new ALCHECK_Amazon_Checker();
				return $c->run( 50 );
			},
		);
		$steps = array_merge( $steps, $overrides );

		$out = array();
		foreach ( $steps as $name => $fn ) {
			try {
				$res = $fn();
				if ( is_wp_error( $res ) ) {
					$code = $res->get_error_code();
					self::log( $name . ' failed: ' . $code );
					$res = 'error:' . $code;
				}
			} catch ( \Throwable $e ) {
				self::log( $name . ' failed: exception' );
				$res = 'error:exception';
			}
			$out[ $name ] = $res;
		}
		return $out;
	}
}
