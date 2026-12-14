<?php
/**
 * Free local checker for non-Amazon links.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks due non-Amazon links from the site itself.
 */
class ALCHECK_Local_Checker {

	const HOST_GAP_US = 2000000;
	const MAX_BYTES   = 262144;

	/**
	 * @var array Hosts requested during the current run.
	 */
	private $seen_hosts = array();

	/**
	 * @var array Origin => robots.txt body ('' when allowed-by-default).
	 */
	private $robots = array();

	/**
	 * @var callable
	 */
	private $sleep;

	/**
	 * @var callable
	 */
	private $clock;

	/**
	 * @return bool
	 */
	private function cloud_connected() {
		$s = (array) get_option( 'alcheck_settings', array() );
		return ! empty( $s['cloud_opt_in'] ) && ! empty( $s['cloud_site_key'] );
	}

	/**
	 * Whether the owner has explicitly started local checking (alcheck_settings[local_checks_enabled]).
	 *
	 * @return bool
	 */
	public static function enabled() {
		$s = (array) get_option( 'alcheck_settings', array() );
		return ! empty( $s['local_checks_enabled'] );
	}

	/**
	 * @param int           $max   Max rows.
	 * @param callable|null $sleep Receives microseconds.
	 * @param callable|null $clock Returns the current time in seconds (float).
	 * @param bool          $force Run even though local checking has not been enabled (WP-CLI --force).
	 * @return array array( checked, newly_confirmed_bad, skipped ), plus partial => true when the time budget ran out.
	 */
	public function run( $max = 100, $sleep = null, $clock = null, $force = false ) {
		$result = array( 'checked' => 0, 'newly_confirmed_bad' => 0, 'skipped' => null );
		if ( $this->cloud_connected() ) {
			$result['skipped'] = 'cloud_connected';
			return $result;
		}
		if ( ! $force && ! self::enabled() ) {
			$result['skipped'] = 'local_disabled';
			return $result;
		}
		$this->sleep      = null === $sleep ? 'usleep' : $sleep;
		$this->clock      = null === $clock ? 'microtime' : $clock;
		$this->seen_hosts = array();
		$this->robots     = array();
		$max              = max( 0, (int) $max );
		$budget           = (float) apply_filters( 'alcheck_local_checker_time_budget', 20 );
		$start = $this->now();

		$groups = array();
		foreach ( ALCHECK_Store::other_due( gmdate( 'Y-m-d H:i:s' ), $max ) as $i => $row ) {
			if ( $i >= $max ) {
				break;
			}
			$groups[ (string) $row['url'] ][] = $row;
		}

		foreach ( $groups as $url => $rows ) {
			if ( $this->now() - $start >= $budget ) {
				$result['partial'] = true;
				break;
			}
			$url   = (string) $url;
			$parts = wp_parse_url( $url );
			if ( is_array( $parts ) && ! empty( $parts['host'] ) && ALCHECK_Amazon_Parser::is_amazon_host( $parts['host'] ) ) {
				continue;
			}
			if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] )
				|| ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
				$obs = array( 'status' => 'unknown', 'reason' => 'unsupported_scheme', 'at' => gmdate( 'Y-m-d H:i:s' ) );
			} else {
				$obs = $this->check( $url, $parts );
			}
			foreach ( $rows as $row ) {
				if ( ALCHECK_Store::apply_observation( (int) $row['id'], $obs ) ) {
					++$result['newly_confirmed_bad'];
				}
				++$result['checked'];
			}
		}
		return $result;
	}

	/**
	 * @return float Seconds.
	 */
	private function now() {
		return (float) call_user_func( $this->clock, true );
	}

	/**
	 * Wait out the remainder of the per-host gap, then GET.
	 */
	private function get( $url, $host ) {
		if ( isset( $this->seen_hosts[ $host ] ) ) {
			$remaining = (int) round( self::HOST_GAP_US - ( $this->now() - $this->seen_hosts[ $host ] ) * 1000000 );
			if ( $remaining > 0 ) {
				call_user_func( $this->sleep, $remaining );
			}
		}
		$res                       = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 5,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'CommissionRadar/0.1 (+' . home_url() . ')',
			)
		);
		$this->seen_hosts[ $host ] = $this->now();
		return $res;
	}

	private function robots_allows( array $parts ) {
		$host   = strtolower( $parts['host'] );
		$origin = strtolower( $parts['scheme'] ) . '://' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( ! isset( $this->robots[ $origin ] ) ) {
			$res                    = $this->get( $origin . '/robots.txt', $host );
			$this->robots[ $origin ] = ( is_wp_error( $res ) || (int) wp_remote_retrieve_response_code( $res ) >= 400 )
				? ''
				: substr( (string) wp_remote_retrieve_body( $res ), 0, self::MAX_BYTES );
		}
		$path = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		return ALCHECK_Robots::allowed( $this->robots[ $origin ], $path );
	}

	/**
	 * @return array Observation.
	 */
	private function check( $url, array $parts ) {
		$at = gmdate( 'Y-m-d H:i:s' );
		if ( ! $this->robots_allows( $parts ) ) {
			return array( 'status' => 'blocked', 'reason' => 'robots_disallowed', 'at' => $at );
		}
		$res = $this->get( $url, strtolower( $parts['host'] ) );
		if ( is_wp_error( $res ) ) {
			$m = self::map_error( $res );
			return array( 'status' => $m[0], 'reason' => $m[1], 'at' => $at );
		}

		$final = $url;
		if ( isset( $res['http_response'] ) && is_object( $res['http_response'] ) && method_exists( $res['http_response'], 'get_response_object' ) ) {
			$obj = $res['http_response']->get_response_object();
			if ( is_object( $obj ) && ! empty( $obj->url ) ) {
				$final = (string) $obj->url;
			}
		}
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $res ) as $k => $v ) {
			$headers[ strtolower( (string) $k ) ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
		}
		$c = ALCHECK_Classifier::classify(
			array(
				'original_url' => $url,
				'final_url'    => $final,
				'status_code'  => (int) wp_remote_retrieve_response_code( $res ),
				'headers'      => $headers,
				'content_type' => isset( $headers['content-type'] ) ? $headers['content-type'] : null,
				'body_snippet' => substr( (string) wp_remote_retrieve_body( $res ), 0, self::MAX_BYTES ),
			)
		);
		return array( 'status' => $c['status'], 'reason' => $c['reason'], 'at' => $at );
	}

	/**
	 * @param WP_Error $e Error.
	 * @return array array( status, reason ).
	 */
	private static function map_error( WP_Error $e ) {
		$msg = strtolower( $e->get_error_message() );
		if ( false !== strpos( $msg, 'too many redirects' ) ) {
			return array( 'unknown', 'too_many_redirects' );
		}
		if ( false !== strpos( $msg, 'a valid url was not provided' ) ) {
			return array( 'blocked', 'private_address' );
		}
		foreach ( array( 'could not resolve host', 'name or service not known', 'name resolution', 'getaddrinfo', 'no address associated' ) as $m ) {
			if ( false !== strpos( $msg, $m ) ) {
				return array( 'dead', 'dns_nxdomain' );
			}
		}
		if ( false !== strpos( $msg, 'timed out' ) || false !== strpos( $msg, 'timeout' ) ) {
			return array( 'unknown', 'timeout' );
		}
		return array( 'unknown', 'connection_error' );
	}
}
