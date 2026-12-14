<?php
/**
 * Amazon checker: resolves shortlinks, then checks due ASINs through the Creators API.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Amazon check pass.
 */
class ALCHECK_Amazon_Checker {

	/**
	 * @var string|null
	 */
	private $auth_base;

	/**
	 * @var string
	 */
	private $api_base;

	/**
	 * @var callable
	 */
	private $clock = 'microtime';

	/**
	 * @param string|null $auth_base Scheme and host replacing the token endpoints (defaults to ALCHECK_CREATORS_AUTH_BASE when defined, else Amazon's).
	 * @param string|null $api_base  API base (defaults to ALCHECK_CREATORS_API_BASE).
	 */
	public function __construct( $auth_base = null, $api_base = null ) {
		$this->auth_base = $auth_base;
		$this->api_base  = null === $api_base ? ALCHECK_CREATORS_API_BASE : $api_base;
	}

	/**
	 * Whether a stored problem is still current (younger than 24 hours).
	 *
	 * @param mixed $entry State entry with an `at` timestamp.
	 * @return bool
	 */
	public static function problem_active( $entry ) {
		return is_array( $entry ) && isset( $entry['at'] ) && ( time() - (int) $entry['at'] ) < DAY_IN_SECONDS;
	}

	/**
	 * @param int           $max_calls Max GetItems calls.
	 * @param callable|null $sleep     Called between calls; default sleeps one second.
	 * @param callable|null $clock     Returns the current time in seconds (float).
	 * @return array array( checked, newly_confirmed_bad, skipped ), plus partial => true when the time budget ran out,
	 *               and stopped => array( region => code ) for regions that stopped during this run.
	 */
	public function run( $max_calls = 50, $sleep = null, $clock = null ) {
		$result = array( 'checked' => 0, 'newly_confirmed_bad' => 0, 'skipped' => null );
		$creds  = array();
		foreach ( ALCHECK_Amazon_Regions::REGIONS as $region ) {
			$c = ALCHECK_Settings::credentials( $region );
			if ( $c ) {
				$creds[ $region ] = $c;
			}
		}
		if ( ! $creds ) {
			$result['skipped'] = 'no_credentials';
			return $result;
		}
		$state = (array) get_option( 'alcheck_amazon_state', array() );
		if ( isset( $state['throttled_until'] ) && (int) $state['throttled_until'] > time() ) {
			$result['skipped'] = 'throttled';
			return $result;
		}
		if ( null === $sleep ) {
			$sleep = function () {
				usleep( 1000000 );
			};
		}
		$this->clock = null === $clock ? 'microtime' : $clock;
		$budget      = (float) apply_filters( 'alcheck_amazon_checker_time_budget', 20 );
		$start = $this->now();
		$now   = gmdate( 'Y-m-d H:i:s' );

		if ( ! $this->resolve_shortlinks( $now, $start, $budget ) ) {
			$result['partial'] = true;
			return $result;
		}

		// Marketplaces that can be checked now: known region, saved credentials, a tracking ID, no current problem.
		$stopped  = array();
		$eligible = array();
		foreach ( ALCHECK_Store::amazon_marketplaces() as $marketplace ) {
			$region = ALCHECK_Amazon_Regions::region_for( $marketplace );
			$tag    = ALCHECK_Settings::tag( $marketplace );
			if ( null === $region || ! isset( $creds[ $region ] ) || '' === $tag || self::problem_active( isset( $state[ $region ] ) ? $state[ $region ] : null ) ) {
				continue;
			}
			$bad = isset( $state['tags'][ $marketplace ] ) ? $state['tags'][ $marketplace ] : null;
			if ( self::problem_active( $bad ) && isset( $bad['tag'] ) && (string) $bad['tag'] === $tag ) {
				continue;
			}
			$eligible[] = $marketplace;
		}

		$clients = array();
		$groups  = array();
		foreach ( ALCHECK_Store::amazon_due( $now, max( 0, (int) $max_calls ) * 10, $eligible ) as $pair ) {
			$groups[ $pair['marketplace'] ][] = $pair['asin'];
		}
		$calls   = 0;
		$changed = false;
		foreach ( $groups as $marketplace => $asins ) {
			$marketplace = (string) $marketplace;
			$region      = (string) ALCHECK_Amazon_Regions::region_for( $marketplace );
			$tag         = ALCHECK_Settings::tag( $marketplace );
			foreach ( array_chunk( $asins, 10 ) as $chunk ) {
				if ( isset( $stopped[ $region ] ) ) {
					continue 2;
				}
				if ( $calls >= $max_calls ) {
					break 2;
				}
				if ( $this->now() - $start >= $budget ) {
					$result['partial'] = true;
					break 2;
				}
				if ( $calls > 0 ) {
					call_user_func( $sleep );
				}
				++$calls;
				if ( ! isset( $clients[ $region ] ) ) {
					$clients[ $region ] = new ALCHECK_Creators_Client(
						array( 'credential_id' => $creds[ $region ]['id'], 'credential_secret' => $creds[ $region ]['secret'] ),
						ALCHECK_Amazon_Regions::token_url( $region, $this->auth_base ),
						$this->api_base,
						$region
					);
				}
				$res = $clients[ $region ]->get_items( $marketplace, $chunk, $tag );

				if ( ! $res['ok'] && in_array( $res['error'], array( 'bad_credentials', 'not_eligible' ), true ) ) {
					// Region-level stop: no observation, nothing is marked unknown silently.
					$code                = 'bad_credentials' === $res['error'] ? 'amazon_bad_credentials' : 'amazon_not_eligible';
					$stopped[ $region ]  = $code;
					$state[ $region ]    = array( 'code' => $code, 'at' => time() );
					$changed             = true;
					continue 2;
				}
				if ( ! $res['ok'] && 'bad_tag' === $res['error'] ) {
					// Marketplace-level stop: every due ASIN of the marketplace observes unknown / amazon_bad_tag.
					$obs = array( 'status' => 'unknown', 'reason' => 'amazon_bad_tag', 'at' => $now );
					foreach ( $asins as $asin ) {
						$result['newly_confirmed_bad'] += ALCHECK_Store::apply_observation_to_asin( $asin, $marketplace, $obs );
						++$result['checked'];
					}
					$state['tags'][ $marketplace ] = array( 'code' => 'amazon_bad_tag', 'at' => time(), 'tag' => $tag );
					$changed                       = true;
					continue 2;
				}
				if ( $res['ok'] ) {
					if ( isset( $state[ $region ] ) ) {
						unset( $state[ $region ] );
						$changed = true;
					}
					if ( isset( $state['tags'][ $marketplace ] ) ) {
						unset( $state['tags'][ $marketplace ] );
						$changed = true;
					}
				}
				foreach ( $chunk as $asin ) {
					$m   = $res['ok'] && isset( $res['items'][ $asin ] ) ? $res['items'][ $asin ] : array( 'status' => 'unknown', 'reason' => 'api_error' );
					$obs = array( 'status' => $m['status'], 'reason' => $m['reason'], 'at' => $now );
					$result['newly_confirmed_bad'] += ALCHECK_Store::apply_observation_to_asin( $asin, $marketplace, $obs );
					++$result['checked'];
				}
				if ( ! $res['ok'] && 'http_429' === $res['error'] ) {
					$retry                    = isset( $res['retry_after'] ) ? (int) $res['retry_after'] : 3600;
					$state['throttled_until'] = time() + max( 1, $retry );
					$changed                  = true;
					break 2;
				}
			}
		}
		if ( $changed ) {
			update_option( 'alcheck_amazon_state', $state, false );
		}
		if ( $stopped ) {
			$result['stopped'] = $stopped;
		}
		return $result;
	}

	/**
	 * Resolve up to 20 unresolved shortlinks. A failure is recorded as a neutral observation,
	 * which also stamps last_checked_at so failing rows rotate to the back.
	 *
	 * @param string $now    UTC time.
	 * @param float  $start  Run start (seconds).
	 * @param float  $budget Time budget (seconds).
	 * @return bool False when the budget ran out before all were attempted.
	 */
	private function resolve_shortlinks( $now, $start, $budget ) {
		foreach ( ALCHECK_Store::amazon_unresolved_short( 20 ) as $row ) {
			if ( $this->now() - $start >= $budget ) {
				return false;
			}
			$location = ALCHECK_Amazon_Parser::resolve_short( $row['url'] );
			$parsed   = null === $location ? null : ALCHECK_Amazon_Parser::parse( $location );
			if ( $parsed && ! $parsed['is_short'] && $parsed['asin'] && $parsed['marketplace'] ) {
				ALCHECK_Store::set_asin( $row['id'], $parsed['asin'], $parsed['marketplace'] );
				continue;
			}
			ALCHECK_Store::apply_observation( $row['id'], array( 'status' => 'unknown', 'reason' => 'short_unresolved', 'at' => $now ) );
		}
		return true;
	}

	/**
	 * @return float Seconds.
	 */
	private function now() {
		return (float) call_user_func( $this->clock, true );
	}
}
