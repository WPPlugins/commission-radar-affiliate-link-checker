<?php
/**
 * Two-failure status rule. Mirrors cloud/src/status/decide.ts.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decides confirmed/pending status from observations. Times are UTC "Y-m-d H:i:s" strings.
 */
class ALCHECK_Status {

	/**
	 * Bad statuses.
	 *
	 * @param string|null $s Status.
	 * @return bool
	 */
	public static function is_bad( $s ) {
		return in_array( $s, array( 'dead', 'soft_dead', 'unavailable' ), true );
	}

	/**
	 * Neutral statuses.
	 *
	 * @param string|null $s Status.
	 * @return bool
	 */
	public static function is_neutral( $s ) {
		return in_array( $s, array( 'blocked', 'unknown' ), true );
	}

	/**
	 * Empty state with every key present.
	 *
	 * @return array
	 */
	public static function empty_state() {
		return array(
			'confirmed_status'     => null,
			'confirmed_at'         => null,
			'pending_status'       => null,
			'pending_since'        => null,
			'last_observed_status' => null,
			'reason'               => null,
			'last_checked_at'      => null,
		);
	}

	/**
	 * Apply an observation to the previous state.
	 *
	 * @param array $prev         Previous state (snake_case keys, missing keys treated as null).
	 * @param array $obs          Observation: status, reason, at.
	 * @param int   $min_interval Minimum seconds between the two bad observations.
	 * @return array { state: array, newly_confirmed_bad: bool }
	 */
	public static function decide( array $prev, array $obs, $min_interval ) {
		$prev  = array_merge( self::empty_state(), array_intersect_key( $prev, self::empty_state() ) );
		$next  = $prev;
		$newly = false;

		$status = $obs['status'];
		$at     = $obs['at'];

		$next['last_observed_status'] = $status;
		$next['reason']               = isset( $obs['reason'] ) ? $obs['reason'] : null;
		$next['last_checked_at']      = $at;

		if ( 'live' === $status ) {
			$next['confirmed_status'] = 'live';
			$next['confirmed_at']     = $at;
			$next['pending_status']   = null;
			$next['pending_since']    = null;
		} elseif ( self::is_bad( $status ) ) {
			if ( self::is_bad( $prev['confirmed_status'] ) ) {
				if ( $prev['confirmed_status'] !== $status ) {
					$next['confirmed_status'] = $status;
					$next['confirmed_at']     = $at;
				}
				$next['pending_status'] = null;
				$next['pending_since']  = null;
			} elseif ( self::is_bad( $prev['pending_status'] ) && $prev['pending_since'] ) {
				$elapsed = strtotime( $at . ' UTC' ) - strtotime( $prev['pending_since'] . ' UTC' );
				if ( $elapsed >= $min_interval ) {
					$next['confirmed_status'] = $status;
					$next['confirmed_at']     = $at;
					$next['pending_status']   = null;
					$next['pending_since']    = null;
					$newly                    = true;
				}
				// Otherwise keep the original pending state and pending_since.
			} else {
				$next['pending_status'] = $status;
				$next['pending_since']  = $at;
			}
		}
		// Neutral: confirmed and pending untouched.

		return array(
			'state'               => $next,
			'newly_confirmed_bad' => $newly,
		);
	}
}
