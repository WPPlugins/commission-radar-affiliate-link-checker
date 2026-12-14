<?php
/**
 * Extracts external http(s) links from post HTML.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Link extractor.
 */
class ALCHECK_Link_Extractor {

	/**
	 * Extract absolute external http(s) URLs from HTML, deduped, in order.
	 *
	 * @param string $html Post content.
	 * @return string[]
	 */
	public static function extract( $html ) {
		$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$seen = array();
		$out  = array();

		$p = new WP_HTML_Tag_Processor( (string) $html );
		while ( $p->next_tag( 'a' ) ) {
			$href = $p->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			$url = self::normalise( trim( $href ), $own );
			if ( null === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$out[]        = $url;
		}
		return $out;
	}

	/**
	 * Normalise one decoded href exactly as extract() does (trim, own host excluded).
	 * Used by the fixer so an anchor matches a link row iff extract() would yield the row's URL.
	 *
	 * @param string $href Decoded href attribute value.
	 * @return string|null Normalised URL, or null when extract() would skip it.
	 */
	public static function normalise_href( $href ) {
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return self::normalise( trim( (string) $href ), $own );
	}

	/**
	 * Validate and normalise (scheme and host lowercase only).
	 *
	 * @param string $href Decoded href.
	 * @param string $own  Lowercase own host.
	 * @return string|null
	 */
	private static function normalise( $href, $own ) {
		if ( ! preg_match( '~^(https?)://([^/?#]*)(.*)$~is', $href, $m ) ) {
			return null;
		}
		$parts = wp_parse_url( $href );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] );
		if ( '' !== $own && $host === $own ) {
			return null;
		}
		$authority = $m[2];
		$at        = strrpos( $authority, '@' );
		$userinfo  = false === $at ? '' : substr( $authority, 0, $at + 1 );
		$hostport  = false === $at ? $authority : substr( $authority, $at + 1 );
		return strtolower( $m[1] ) . '://' . $userinfo . strtolower( $hostport ) . $m[3];
	}
}
