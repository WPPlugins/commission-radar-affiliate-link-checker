<?php
/**
 * Minimal robots.txt parser (User-agent: * and CommissionRadar groups).
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Robots rules.
 */
class ALCHECK_Robots {

	const AGENT = 'commissionradar';

	/**
	 * @param string $txt  robots.txt contents ('' means allowed).
	 * @param string $path Path plus query of the URL.
	 * @return bool
	 */
	public static function allowed( $txt, $path ) {
		$rules = self::rules( (string) $txt );
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		$best_len   = -1;
		$best_allow = true;
		foreach ( $rules as $rule ) {
			list( $allow, $pattern ) = $rule;
			if ( '' === $pattern || ! self::matches( $pattern, $path ) ) {
				continue;
			}
			$len = strlen( $pattern );
			if ( $len > $best_len || ( $len === $best_len && $allow ) ) {
				$best_len   = $len;
				$best_allow = $allow;
			}
		}
		return $best_allow;
	}

	/**
	 * Rules of the most specific matching group (RFC 9309): groups naming our agent, else '*'.
	 *
	 * @return array List of array( bool allow, string pattern ).
	 */
	private static function rules( $txt ) {
		if ( 0 === strpos( $txt, "\xEF\xBB\xBF" ) ) {
			$txt = substr( $txt, 3 );
		}
		$groups   = array();
		$agents   = array();
		$in_rules = false;
		$cur      = -1;
		foreach ( preg_split( '/\r\n|\r|\n/', $txt ) as $line ) {
			$hash = strpos( $line, '#' );
			if ( false !== $hash ) {
				$line = substr( $line, 0, $hash );
			}
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			$field = strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );
			if ( 'user-agent' === $field ) {
				if ( $in_rules || $cur < 0 ) {
					$groups[] = array( 'agents' => array(), 'rules' => array() );
					$cur      = count( $groups ) - 1;
					$in_rules = false;
				}
				$groups[ $cur ]['agents'][] = strtolower( $value );
			} elseif ( ( 'allow' === $field || 'disallow' === $field ) && $cur >= 0 ) {
				$in_rules                 = true;
				$groups[ $cur ]['rules'][] = array( 'allow' === $field, $value );
			}
		}
		$own   = array();
		$star  = array();
		foreach ( $groups as $g ) {
			if ( in_array( self::AGENT, $g['agents'], true ) ) {
				$own = array_merge( $own, $g['rules'] );
				$has_own = true;
			}
			if ( in_array( '*', $g['agents'], true ) ) {
				$star = array_merge( $star, $g['rules'] );
			}
		}
		return isset( $has_own ) ? $own : $star;
	}

	private static function matches( $pattern, $path ) {
		$anchored = '$' === substr( $pattern, -1 );
		if ( $anchored ) {
			$pattern = substr( $pattern, 0, -1 );
		}
		$re = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . ( $anchored ? '$' : '' ) . '#';
		return 1 === preg_match( $re, $path );
	}
}
