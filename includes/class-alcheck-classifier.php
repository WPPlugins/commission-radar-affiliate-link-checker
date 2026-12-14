<?php
/**
 * Basic link classifier for the free local checker: HTTP status codes only.
 *
 * The cloud service does deeper checks (pages that say "not found" but return 200, parked domains,
 * redirects to the homepage, bot checks, and what it has learned about each store). This class is
 * deliberately simple so the free plugin stays useful on its own.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps an HTTP status code to a status and reason.
 */
class ALCHECK_Classifier {

	/**
	 * @param array $o status_code (other keys of the HTTP outcome are accepted and ignored).
	 * @return array array( status, reason ).
	 */
	public static function classify( array $o ) {
		$code = isset( $o['status_code'] ) ? (int) $o['status_code'] : 0;

		if ( 404 === $code || 410 === $code ) {
			return array( 'status' => 'dead', 'reason' => 'http_' . $code );
		}
		if ( 401 === $code || 403 === $code || 429 === $code ) {
			return array( 'status' => 'blocked', 'reason' => 'http_' . $code );
		}
		if ( $code >= 500 ) {
			return array( 'status' => 'unknown', 'reason' => 'http_' . $code );
		}
		if ( $code >= 200 && $code < 300 ) {
			return array( 'status' => 'live', 'reason' => 'ok' );
		}
		return array( 'status' => 'unknown', 'reason' => 'http_' . $code );
	}
}
