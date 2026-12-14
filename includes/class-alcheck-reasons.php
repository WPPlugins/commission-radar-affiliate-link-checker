<?php
/**
 * Plain-language labels for check reasons and statuses.
 *
 * Keep identical to the cloud twin (cloud/src/email/reasons.ts), spec D2.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps stored reason codes and status values to text people can read.
 */
class ALCHECK_Reasons {

	/**
	 * Label for a reason code.
	 *
	 * @param string|null $code Stored reason code.
	 * @return string
	 */
	public static function label( $code ) {
		if ( null === $code || '' === $code ) {
			return '—';
		}
		$code   = (string) $code;
		$labels = array(
			'ok'                          => __( 'Working', 'commission-radar-affiliate-link-checker' ),
			'http_404'                    => __( 'Page not found (404)', 'commission-radar-affiliate-link-checker' ),
			'http_410'                    => __( 'Page removed (410)', 'commission-radar-affiliate-link-checker' ),
			'http_403'                    => __( 'Access denied (403)', 'commission-radar-affiliate-link-checker' ),
			'http_429'                    => __( 'Too many requests (429), will retry', 'commission-radar-affiliate-link-checker' ),
			'soft_404_title'              => __( 'Page says "not found"', 'commission-radar-affiliate-link-checker' ),
			'redirect_to_home'            => __( 'Redirects to the homepage', 'commission-radar-affiliate-link-checker' ),
			'parked_domain'               => __( 'Domain is parked or for sale', 'commission-radar-affiliate-link-checker' ),
			'cloudflare_challenge'        => __( 'Blocked by a bot check', 'commission-radar-affiliate-link-checker' ),
			'bot_challenge'               => __( 'Blocked by a bot check', 'commission-radar-affiliate-link-checker' ),
			'robots_disallowed'           => __( 'Site asks checkers to stay away (robots.txt)', 'commission-radar-affiliate-link-checker' ),
			'timeout'                     => __( 'Took too long to respond', 'commission-radar-affiliate-link-checker' ),
			'dns_nxdomain'                => __( 'Domain does not exist', 'commission-radar-affiliate-link-checker' ),
			'too_many_redirects'          => __( 'Too many redirects', 'commission-radar-affiliate-link-checker' ),
			'private_address'             => __( 'Points to a private network address', 'commission-radar-affiliate-link-checker' ),
			'unsupported_scheme'          => __( 'Not a web link', 'commission-radar-affiliate-link-checker' ),
			'check_error'                 => __( 'Check failed, will retry', 'commission-radar-affiliate-link-checker' ),
			'out_of_stock'                => __( 'Out of stock at the store', 'commission-radar-affiliate-link-checker' ),
			'affiliate_network_link'      => __( 'Network tracking link: connect the network to check', 'commission-radar-affiliate-link-checker' ),
			'site_refused'                => __( 'The whole site refused our check (often blocks other countries or bots)', 'commission-radar-affiliate-link-checker' ),
			'discontinued'                => __( 'Discontinued at the store', 'commission-radar-affiliate-link-checker' ),
			'amazon_available'            => __( 'In stock on Amazon', 'commission-radar-affiliate-link-checker' ),
			'amazon_out_of_stock'         => __( 'Out of stock on Amazon', 'commission-radar-affiliate-link-checker' ),
			'amazon_item_not_accessible'  => __( 'Not found on Amazon', 'commission-radar-affiliate-link-checker' ),
			'amazon_no_tag'               => __( 'Add your Amazon tracking ID for this store to check it', 'commission-radar-affiliate-link-checker' ),
			'amazon_bad_tag'              => __( 'Amazon rejected the tracking ID for this store', 'commission-radar-affiliate-link-checker' ),
			'amazon_not_eligible'         => __( 'Amazon paused API access (needs 10 sales in 30 days)', 'commission-radar-affiliate-link-checker' ),
			'amazon_bad_credentials'      => __( 'Amazon rejected the API keys for this region', 'commission-radar-affiliate-link-checker' ),
			'amazon_availability_unknown' => __( 'Amazon did not say if it is in stock', 'commission-radar-affiliate-link-checker' ),
			'api_error'                   => __( 'Amazon API error, will retry', 'commission-radar-affiliate-link-checker' ),
			'short_unresolved'            => __( 'Short link could not be opened', 'commission-radar-affiliate-link-checker' ),
			'no_credentials'              => __( 'Connect the Amazon Creators API to check', 'commission-radar-affiliate-link-checker' ),
		);
		if ( isset( $labels[ $code ] ) ) {
			return $labels[ $code ];
		}
		if ( preg_match( '/\Ahttp_(\d+)\z/', $code, $m ) ) {
			$n = (int) $m[1];
			if ( $n >= 500 && $n <= 599 ) {
				/* translators: %s: HTTP status code. */
				return sprintf( __( 'Server error (%s)', 'commission-radar-affiliate-link-checker' ), $m[1] );
			}
			/* translators: %s: HTTP status code. */
			return sprintf( __( 'HTTP error %s', 'commission-radar-affiliate-link-checker' ), $m[1] );
		}
		/* translators: %s: raw reason code. */
		return sprintf( __( 'Other (%s)', 'commission-radar-affiliate-link-checker' ), $code );
	}

	/**
	 * Name shown to people for a stored status.
	 *
	 * @param string|null $status Stored status.
	 * @return string
	 */
	public static function status_name( $status ) {
		$names = array(
			'live'        => __( 'Working', 'commission-radar-affiliate-link-checker' ),
			'dead'        => __( 'Broken', 'commission-radar-affiliate-link-checker' ),
			'soft_dead'   => __( 'Looks broken', 'commission-radar-affiliate-link-checker' ),
			'unavailable' => __( 'Unavailable', 'commission-radar-affiliate-link-checker' ),
			'blocked'     => __( 'Could not check', 'commission-radar-affiliate-link-checker' ),
			'unknown'     => __( 'Unknown', 'commission-radar-affiliate-link-checker' ),
		);
		return is_string( $status ) && isset( $names[ $status ] ) ? $names[ $status ] : $names['unknown'];
	}
}
