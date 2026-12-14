<?php
/**
 * Amazon Creators API regions: which marketplace belongs to which credential set and token endpoint.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Marketplace to region mapping (spec A1).
 */
class ALCHECK_Amazon_Regions {

	const REGIONS = array( 'na', 'eu', 'fe' );

	const MARKETPLACES = array(
		'na' => array( 'www.amazon.com', 'www.amazon.ca', 'www.amazon.com.mx', 'www.amazon.com.br' ),
		'eu' => array(
			'www.amazon.co.uk',
			'www.amazon.de',
			'www.amazon.fr',
			'www.amazon.it',
			'www.amazon.es',
			'www.amazon.nl',
			'www.amazon.com.be',
			'www.amazon.eg',
			'www.amazon.in',
			'www.amazon.ie',
			'www.amazon.pl',
			'www.amazon.sa',
			'www.amazon.se',
			'www.amazon.com.tr',
			'www.amazon.ae',
		),
		'fe' => array( 'www.amazon.co.jp', 'www.amazon.sg', 'www.amazon.com.au' ),
	);

	const TOKEN_HOSTS = array(
		'na' => 'https://api.amazon.com',
		'eu' => 'https://api.amazon.co.uk',
		'fe' => 'https://api.amazon.co.jp',
	);

	/**
	 * @param string $marketplace Marketplace host, e.g. www.amazon.de.
	 * @return string|null 'na', 'eu', 'fe', or null when the marketplace has no mapping.
	 */
	public static function region_for( $marketplace ) {
		$marketplace = strtolower( (string) $marketplace );
		foreach ( self::MARKETPLACES as $region => $list ) {
			if ( in_array( $marketplace, $list, true ) ) {
				return $region;
			}
		}
		return null;
	}

	/**
	 * Token endpoint for a region.
	 *
	 * @param string      $region    Region.
	 * @param string|null $auth_base Scheme and host override. Null uses the ALCHECK_CREATORS_AUTH_BASE constant, only when ALCHECK_TEST_MODE is true; '' forces the real endpoint.
	 * @param bool|null   $test_mode Whether the ALCHECK_CREATORS_AUTH_BASE constant may apply. Null reads ALCHECK_TEST_MODE.
	 * @return string
	 */
	public static function token_url( $region, $auth_base = null, $test_mode = null ) {
		if ( null === $test_mode ) {
			$test_mode = defined( 'ALCHECK_TEST_MODE' ) && ALCHECK_TEST_MODE;
		}
		if ( null === $auth_base && $test_mode && defined( 'ALCHECK_CREATORS_AUTH_BASE' ) ) {
			$auth_base = (string) ALCHECK_CREATORS_AUTH_BASE;
		}
		$host = is_string( $auth_base ) && '' !== $auth_base ? rtrim( $auth_base, '/' ) : ( isset( self::TOKEN_HOSTS[ $region ] ) ? self::TOKEN_HOSTS[ $region ] : self::TOKEN_HOSTS['na'] );
		return $host . '/auth/o2/token';
	}

	/**
	 * Settings-screen title of a region's credential block.
	 *
	 * @param string $region Region.
	 * @return string
	 */
	public static function title( $region ) {
		$titles = array(
			'na' => __( 'Amazon.com, .ca, .com.mx, .com.br (North America)', 'commission-radar-affiliate-link-checker' ),
			'eu' => __( 'Europe, India and Middle East', 'commission-radar-affiliate-link-checker' ),
			'fe' => __( 'Japan, Singapore, Australia', 'commission-radar-affiliate-link-checker' ),
		);
		return isset( $titles[ $region ] ) ? $titles[ $region ] : (string) $region;
	}
}
