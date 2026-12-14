<?php
/**
 * Amazon host detection, ASIN parsing and shortlink resolution.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parses Amazon URLs. Host rule mirrors cloud/src/classify/hosts.ts.
 */
class ALCHECK_Amazon_Parser {

	/**
	 * Amazon shortlink hosts (and their subdomains).
	 *
	 * @var string[]
	 */
	const SHORTLINKS = array( 'amzn.to', 'amzn.eu', 'amzn.asia', 'amzn.com', 'a.co' );

	/**
	 * Known marketplace TLD suffixes (the part after "amazon.").
	 *
	 * @var string[]
	 */
	const MARKETPLACE_TLDS = array(
		'com',
		'co.uk',
		'de',
		'fr',
		'it',
		'es',
		'nl',
		'se',
		'pl',
		'ie',
		'ca',
		'com.au',
		'co.jp',
		'in',
		'com.br',
		'com.mx',
		'sg',
		'ae',
		'sa',
		'com.tr',
		'com.be',
		'eg',
	);

	/**
	 * True for Amazon store hosts (any subdomain) and Amazon shortlink hosts.
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function is_amazon_host( $host ) {
		return null !== self::amazon_tld( $host ) || self::is_shortlink_host( $host );
	}

	/**
	 * Parse an Amazon URL.
	 *
	 * @param string $url URL.
	 * @return array|null Null for non-Amazon URLs.
	 */
	public static function parse( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$host = $parts['host'];

		if ( self::is_shortlink_host( $host ) ) {
			return array(
				'asin'        => null,
				'marketplace' => null,
				'is_short'    => true,
			);
		}

		$tld = self::amazon_tld( $host );
		if ( null === $tld ) {
			return null;
		}

		$asin = null;
		$path = isset( $parts['path'] ) ? $parts['path'] : '';
		if ( preg_match( '~/(?:dp|gp/product|gp/aw/d|exec/obidos/ASIN)/([A-Za-z0-9]{10})(?=[/?#]|$)~i', $path, $m ) ) {
			$asin = strtoupper( $m[1] );
		}

		return array(
			'asin'        => $asin,
			'marketplace' => in_array( $tld, self::MARKETPLACE_TLDS, true ) ? 'www.amazon.' . $tld : null,
			'is_short'    => false,
		);
	}

	/**
	 * Resolve a shortlink with a single HEAD request, never following redirects.
	 *
	 * @param string $url Shortlink URL.
	 * @return string|null Absolute http(s) Location, or null (also null for non-shortlink hosts, with no request made).
	 */
	public static function resolve_short( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || ! self::is_shortlink_host( $host ) ) {
			return null;
		}
		$response = wp_safe_remote_head(
			$url,
			array(
				'redirection' => 0,
				'timeout'     => 10,
				'user-agent'  => 'CommissionRadar/0.1',
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( is_array( $location ) ) {
			$location = reset( $location );
		}
		if ( ! is_string( $location ) ) {
			return null;
		}
		$location = trim( $location );
		$parts    = wp_parse_url( $location );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return null;
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		return $location;
	}

	/**
	 * Normalise a host: trim, lowercase, strip one trailing dot.
	 *
	 * @param string $host Host.
	 * @return string
	 */
	private static function normalise_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( '.' === substr( $host, -1 ) ) {
			$host = substr( $host, 0, -1 );
		}
		return $host;
	}

	/**
	 * Whether the host is a shortlink host or a subdomain of one.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	private static function is_shortlink_host( $host ) {
		$host = self::normalise_host( $host );
		if ( '' === $host ) {
			return false;
		}
		foreach ( self::SHORTLINKS as $s ) {
			if ( $host === $s || substr( $host, -strlen( $s ) - 1 ) === '.' . $s ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The TLD part after "amazon." for an Amazon store host, or null.
	 *
	 * @param string $host Host.
	 * @return string|null
	 */
	private static function amazon_tld( $host ) {
		$host = self::normalise_host( $host );
		if ( '' === $host ) {
			return null;
		}
		$labels = explode( '.', $host );
		if ( in_array( '', $labels, true ) ) {
			return null;
		}
		$n = count( $labels );
		if ( $n >= 3 && 'amazon' === $labels[ $n - 3 ] && in_array( $labels[ $n - 2 ], array( 'co', 'com' ), true ) && preg_match( '/^[a-z]{2}$/', $labels[ $n - 1 ] ) ) {
			return $labels[ $n - 2 ] . '.' . $labels[ $n - 1 ];
		}
		if ( $n >= 2 && 'amazon' === $labels[ $n - 2 ] && preg_match( '/^[a-z]{2,}$/', $labels[ $n - 1 ] ) ) {
			return $labels[ $n - 1 ];
		}
		return null;
	}
}
