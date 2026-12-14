<?php
/**
 * Client for the optional cloud API. Every call requires the explicit opt-in.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the cloud API. Error messages never contain response bodies or the site key.
 */
class ALCHECK_Cloud_Client {

	const MAX_LINKS = 20000;
	const MAX_FIXES = 500;

	const SYNC_OPTION = 'alcheck_cloud_sync';

	/**
	 * Saved settings.
	 *
	 * @return array
	 */
	private static function settings() {
		return (array) get_option( 'alcheck_settings', array() );
	}

	/**
	 * Whether the user opted in.
	 *
	 * @return bool
	 */
	private static function opted_in() {
		$s = self::settings();
		return ! empty( $s['cloud_opt_in'] );
	}

	/**
	 * @return WP_Error
	 */
	private static function no_opt_in() {
		return new WP_Error( 'alcheck_no_opt_in', __( 'Cloud connection is not enabled.', 'commission-radar-affiliate-link-checker' ) );
	}

	const STATUSES = array( 'live', 'dead', 'soft_dead', 'unavailable', 'blocked', 'unknown' );

	/**
	 * Check a candidate cloud URL: https, or http only when $test_mode.
	 *
	 * @param string $url       URL.
	 * @param bool   $test_mode Whether test mode is on.
	 * @return string|WP_Error Normalised base URL.
	 */
	public static function validate_url( $url, $test_mode ) {
		$url = is_string( $url ) ? $url : '';
		$ok  = 0 === strpos( $url, 'https://' ) || ( $test_mode && 0 === strpos( $url, 'http://' ) );
		if ( ! $ok ) {
			return new WP_Error( 'alcheck_insecure_url', __( 'The cloud URL must use https.', 'commission-radar-affiliate-link-checker' ) );
		}
		return rtrim( $url, '/' );
	}

	/**
	 * Cloud base URL without trailing slash. https only, unless the ALCHECK_TEST_MODE constant is true.
	 * The `alcheck_cloud_url` filter may change the URL but never relaxes the guard.
	 *
	 * @return string|WP_Error
	 */
	public static function base_url() {
		$url  = apply_filters( 'alcheck_cloud_url', defined( 'ALCHECK_CLOUD_URL' ) ? (string) ALCHECK_CLOUD_URL : '' );
		$test = defined( 'ALCHECK_TEST_MODE' ) && ALCHECK_TEST_MODE;
		return self::validate_url( $url, $test );
	}

	/**
	 * Send one request. Returns decoded JSON (array), or an empty array for an empty body.
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $path    Path starting with /v1.
	 * @param array|null  $body    JSON body.
	 * @param string|null $key     Site key for the Bearer header.
	 * @param int         $timeout Timeout in seconds.
	 * @return array|WP_Error
	 */
	private static function request( $method, $path, $body = null, $key = null, $timeout = 30 ) {
		$base = self::base_url();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);
		if ( null !== $key && '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$args = array(
			'method'      => $method,
			'timeout'     => (int) $timeout,
			'redirection' => 0,
			'headers'     => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'alcheck_cloud_unreachable', __( 'The cloud service could not be reached.', 'commission-radar-affiliate-link-checker' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code < 200 || $code > 299 ) {
			return new WP_Error(
				'alcheck_cloud_http_' . $code,
				/* translators: %d: HTTP status code. */
				sprintf( __( 'The cloud service returned HTTP %d.', 'commission-radar-affiliate-link-checker' ), $code )
			);
		}
		$raw = (string) wp_remote_retrieve_body( $res );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'alcheck_cloud_bad_response', __( 'The cloud service sent an unreadable response.', 'commission-radar-affiliate-link-checker' ) );
		}
		return $data;
	}

	/**
	 * Site credentials.
	 *
	 * @return array array( id, key ).
	 */
	private static function creds() {
		$s = self::settings();
		return array(
			isset( $s['cloud_site_id'] ) ? (string) $s['cloud_site_id'] : '',
			isset( $s['cloud_site_key'] ) ? (string) $s['cloud_site_key'] : '',
		);
	}

	/**
	 * Authenticated request for the connected site. Requires the opt-in.
	 *
	 * @param string     $method Method.
	 * @param string     $suffix Path after /v1/sites/{id}.
	 * @param array|null $body   Body.
	 * @return array|WP_Error
	 */
	private static function site_request( $method, $suffix, $body = null ) {
		if ( ! self::opted_in() ) {
			return self::no_opt_in();
		}
		list( $id, $key ) = self::creds();
		if ( '' === $id || '' === $key ) {
			return new WP_Error( 'alcheck_not_connected', __( 'This site is not connected to the cloud.', 'commission-radar-affiliate-link-checker' ) );
		}
		return self::request( $method, '/v1/sites/' . rawurlencode( $id ) . $suffix, $body, $key );
	}

	/**
	 * DELETE the site in the cloud. Does not require the opt-in (used for withdrawal and retry).
	 *
	 * @param int $timeout Timeout.
	 * @return array|WP_Error
	 */
	private static function delete_remote( $timeout = 30 ) {
		list( $id, $key ) = self::creds();
		if ( '' === $id || '' === $key ) {
			return array();
		}
		return self::request( 'DELETE', '/v1/sites/' . rawurlencode( $id ), null, $key, $timeout );
	}

	/**
	 * Register this site. Stores the site id and key.
	 *
	 * @param string $email Email for digests.
	 * @return true|WP_Error
	 */
	public static function connect( $email ) {
		if ( ! self::opted_in() ) {
			return self::no_opt_in();
		}
		list( $id, $key ) = self::creds();
		if ( '' !== $id && '' !== $key ) {
			return new WP_Error( 'alcheck_already_connected', __( 'This site is already connected to the cloud.', 'commission-radar-affiliate-link-checker' ) );
		}
		$email = sanitize_email( (string) $email );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'alcheck_invalid_email', __( 'Enter a valid email address.', 'commission-radar-affiliate-link-checker' ) );
		}
		$res = self::request( 'POST', '/v1/sites', array(
				'siteUrl'  => home_url(),
				'email'    => $email,
				'adminUrl' => admin_url(),
			) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['siteId'] ) || empty( $res['siteKey'] ) || ! is_string( $res['siteId'] ) || ! is_string( $res['siteKey'] ) ) {
			return new WP_Error( 'alcheck_cloud_bad_response', __( 'The cloud service sent an unreadable response.', 'commission-radar-affiliate-link-checker' ) );
		}
		$s                   = self::settings();
		$s['cloud_site_id']  = $res['siteId'];
		$s['cloud_site_key'] = $res['siteKey'];
		$s['cloud_email']    = $email;
		$s['cloud_email_confirmed'] = false;
		update_option( 'alcheck_settings', $s, false );
		delete_option( self::SYNC_OPTION );
		return true;
	}

	/**
	 * Withdraw consent. Always turns sending off locally. The site id and key are cleared when the
	 * cloud DELETE succeeds or answers 401/404 (the site is gone or the key is dead). Any other failure
	 * keeps them and sets cloud_delete_pending so this can be called again to retry, even while opted out.
	 *
	 * @return true|WP_Error
	 */
	public static function disconnect() {
		$s = self::settings();
		if ( empty( $s['cloud_opt_in'] ) && empty( $s['cloud_delete_pending'] ) ) {
			return self::no_opt_in();
		}
		$s['cloud_opt_in'] = false;
		delete_option( self::SYNC_OPTION );
		$res               = self::delete_remote();
		$gone              = ! is_wp_error( $res ) || in_array( $res->get_error_code(), array( 'alcheck_cloud_http_401', 'alcheck_cloud_http_404' ), true );
		if ( $gone ) {
			unset( $s['cloud_site_id'], $s['cloud_site_key'], $s['cloud_delete_pending'], $s['cloud_alerts_paused'], $s['cloud_email_confirmed'] );
			update_option( 'alcheck_settings', $s, false );
			return true;
		}
		$s['cloud_delete_pending'] = true;
		update_option( 'alcheck_settings', $s, false );
		return new WP_Error( 'alcheck_cloud_delete_pending', __( 'Sending is turned off, but the cloud copy could not be deleted yet. Try disconnecting again.', 'commission-radar-affiliate-link-checker' ), array( 'cause' => $res->get_error_code() ) );
	}

	/**
	 * Uninstall helper: delete the cloud site if connected. Short timeout, failures ignored.
	 */
	public static function delete_site_for_uninstall() {
		$s = self::settings();
		if ( ( empty( $s['cloud_opt_in'] ) && empty( $s['cloud_delete_pending'] ) ) || empty( $s['cloud_site_id'] ) || empty( $s['cloud_site_key'] ) ) {
			return;
		}
		self::delete_remote( 5 );
	}

	/**
	 * Whether a URL may be sent: http(s), at most 2048 chars, no userinfo.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function sendable_url( $url ) {
		if ( strlen( $url ) > 2048 ) {
			return false;
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		return ! isset( $p['user'] ) && ! isset( $p['pass'] );
	}

	/**
	 * Build the non-Amazon link list that would be sent.
	 *
	 * @return array[] Each array( 'url' => string, 'postIds' => int[] ).
	 */
	private static function collect_links() {
		$links = array();
		foreach ( ALCHECK_Store::other_urls() as $url => $post_ids ) {
			if ( count( $links ) >= self::MAX_LINKS ) {
				break;
			}
			if ( ! self::sendable_url( (string) $url ) ) {
				continue;
			}
			$ids     = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
			$links[] = array(
				'url'     => (string) $url,
				'postIds' => array_slice( $ids, 0, 10000 ),
			);
		}
		return $links;
	}

	/**
	 * Plain-text title: no tags or entities, collapsed whitespace, at most 200 characters.
	 *
	 * @param string $raw_title Raw post title.
	 * @return string
	 */
	private static function plain_title( $raw_title ) {
		$t = wp_strip_all_tags( (string) $raw_title );
		$t = html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
		return mb_substr( $t, 0, 200 );
	}

	/**
	 * Raw titles for many posts with one query per 1000 IDs.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,string> Post ID => raw title. Missing posts are absent.
	 */
	private static function titles_for( array $ids ) {
		global $wpdb;
		$titles = array();
		foreach ( array_chunk( array_values( $ids ), 1000 ) as $chunk ) {
			$ph   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_title FROM %i WHERE ID IN (' . $ph . ')', array_merge( array( $wpdb->posts ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
			foreach ( (array) $rows as $row ) {
				$titles[ (int) $row['ID'] ] = (string) $row['post_title'];
			}
		}
		return $titles;
	}

	/**
	 * Confirmed Amazon statuses to send, one per ASIN and marketplace, with the posts that contain them.
	 *
	 * @return array[] Items without the postIds key trimmed: each has the cloud fields plus postIds.
	 */
	private static function collect_amazon() {
		$by_key = array();
		$ids    = array();
		foreach ( ALCHECK_Store::confirmed_amazon() as $row ) {
			if ( empty( $row['asin'] ) || empty( $row['marketplace'] ) || empty( $row['confirmed_status'] ) ) {
				continue;
			}
			// Cloud schema limits; one bad item would reject the whole batch.
			if ( ! preg_match( '/^[A-Z0-9]{10}$/', $row['asin'] ) || strlen( $row['marketplace'] ) > 32 ) {
				continue;
			}
			$k = $row['asin'] . '|' . $row['marketplace'];
			if ( ! empty( $row['post_id'] ) ) {
				$ids[ $k ][ (int) $row['post_id'] ] = true;
			}
			if ( isset( $by_key[ $k ] ) && (string) $by_key[ $k ]['confirmed_at'] >= (string) $row['confirmed_at'] ) {
				continue;
			}
			$by_key[ $k ] = $row;
		}
		$items = array();
		foreach ( $by_key as $k => $row ) {
			$items[] = array(
				'asin'        => $row['asin'],
				'marketplace' => $row['marketplace'],
				'status'      => $row['confirmed_status'],
				'reason'      => isset( $row['reason'] ) ? substr( (string) $row['reason'], 0, 500 ) : null,
				'checkedAt'   => self::iso( isset( $row['last_checked_at'] ) ? $row['last_checked_at'] : null ),
				'confirmedAt' => self::iso( isset( $row['confirmed_at'] ) ? $row['confirmed_at'] : null ),
				'postIds'     => isset( $ids[ $k ] ) ? array_slice( array_keys( $ids[ $k ] ), 0, 10000 ) : array(),
			);
		}
		return array_slice( $items, 0, self::MAX_LINKS );
	}

	/**
	 * The full PUT /links payload: non-Amazon links, and a plain title for every post that appears
	 * in those links or in the Amazon statuses.
	 *
	 * @param array[]|null $amazon Result of collect_amazon() when the caller already has it.
	 * @return array array( 'links' => array[], 'posts' => array[] ).
	 */
	private static function collect_payload( $amazon = null ) {
		if ( null === $amazon ) {
			$amazon = self::collect_amazon();
		}
		$links = self::collect_links();
		$ids   = array();
		foreach ( $links as $l ) {
			foreach ( $l['postIds'] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		foreach ( $amazon as $item ) {
			foreach ( $item['postIds'] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		$ids    = array_slice( array_keys( $ids ), 0, self::MAX_LINKS );
		$titles = self::titles_for( $ids );
		$posts  = array();
		foreach ( $ids as $id ) {
			$posts[] = array(
				'id'    => $id,
				'title' => self::plain_title( isset( $titles[ $id ] ) ? $titles[ $id ] : '' ),
			);
		}
		return array(
			'links' => $links,
			'posts' => $posts,
		);
	}

	/**
	 * PUT a link list with post titles.
	 *
	 * @param array $payload From collect_payload().
	 * @return int|WP_Error Accepted count.
	 */
	private static function send_links( array $payload ) {
		$res = self::site_request( 'PUT', '/links', $payload );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return isset( $res['accepted'] ) ? (int) $res['accepted'] : 0;
	}

	/**
	 * Send non-Amazon links with their post IDs.
	 *
	 * @return int|WP_Error Accepted count.
	 */
	public static function push_links() {
		if ( ! self::opted_in() ) {
			return self::no_opt_in();
		}
		return self::send_links( self::collect_payload() );
	}

	/**
	 * ISO 8601 UTC with Z from a stored UTC "Y-m-d H:i:s".
	 *
	 * @param string|null $db Stored time.
	 * @return string|null
	 */
	private static function iso( $db ) {
		if ( empty( $db ) ) {
			return null;
		}
		$ts = strtotime( $db . ' UTC' );
		return false === $ts ? null : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}

	/**
	 * Send confirmed Amazon statuses only. No titles, prices or URLs.
	 *
	 * @return int|WP_Error Stored count.
	 */
	public static function push_amazon_statuses() {
		if ( ! self::opted_in() ) {
			return self::no_opt_in();
		}
		return self::send_amazon_items( self::collect_amazon() );
	}

	/**
	 * POST already collected Amazon items.
	 *
	 * @param array[] $items From collect_amazon().
	 * @return int|WP_Error Stored count.
	 */
	private static function send_amazon_items( array $items ) {
		if ( ! $items ) {
			return 0;
		}
		$res = self::site_request( 'POST', '/amazon-statuses', array( 'items' => $items ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return isset( $res['stored'] ) ? (int) $res['stored'] : 0;
	}

	/**
	 * Fetch results (optionally only those changed since a cursor) and apply them to local rows.
	 *
	 * @param string|null $since Cursor (the cloud asOf of an earlier pull).
	 * @return array|WP_Error array( int $applied, string|null $as_of ).
	 */
	private static function pull( $since = null ) {
		if ( ! self::opted_in() ) {
			return self::no_opt_in();
		}
		$path = '/results';
		if ( null !== $since && '' !== $since ) {
			$path .= '?since=' . rawurlencode( (string) $since );
		}
		$res = self::site_request( 'GET', $path );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$n = 0;
		foreach ( isset( $res['results'] ) && is_array( $res['results'] ) ? $res['results'] : array() as $r ) {
			if ( ! is_array( $r ) || empty( $r['url'] ) || ! is_string( $r['url'] ) ) {
				continue;
			}
			// The cloud has not checked this URL yet: it has nothing to say.
			if ( empty( $r['lastCheckedAt'] ) || ! is_string( $r['lastCheckedAt'] ) ) {
				continue;
			}
			$clean = array();
			foreach ( array( 'confirmedStatus', 'lastObservedStatus' ) as $k ) {
				if ( array_key_exists( $k, $r ) && ( null === $r[ $k ] || ( is_string( $r[ $k ] ) && in_array( $r[ $k ], self::STATUSES, true ) ) ) ) {
					$clean[ $k ] = $r[ $k ];
				}
			}
			if ( array_key_exists( 'reason', $r ) && ( null === $r['reason'] || is_string( $r['reason'] ) ) ) {
				$clean['reason'] = null === $r['reason'] ? null : substr( $r['reason'], 0, 64 );
			}
			foreach ( array( 'confirmedAt', 'lastCheckedAt' ) as $k ) {
				if ( array_key_exists( $k, $r ) && ( null === $r[ $k ] || is_string( $r[ $k ] ) ) ) {
					$clean[ $k ] = $r[ $k ];
				}
			}
			ALCHECK_Store::apply_cloud_result( $r['url'], $clean );
			++$n;
		}
		if ( isset( $res['emailConfirmed'] ) && is_bool( $res['emailConfirmed'] ) ) {
			$s                          = self::settings();
			$s['cloud_email_confirmed'] = $res['emailConfirmed'];
			update_option( 'alcheck_settings', $s, false );
		}
		if ( isset( $res['alertsPaused'] ) && is_bool( $res['alertsPaused'] ) ) {
			$s                        = self::settings();
			$s['cloud_alerts_paused'] = $res['alertsPaused'];
			update_option( 'alcheck_settings', $s, false );
		}
		return array( $n, isset( $res['asOf'] ) && is_string( $res['asOf'] ) && '' !== $res['asOf'] ? $res['asOf'] : null );
	}

	/**
	 * Fetch all results and apply them to local rows.
	 *
	 * @return int|WP_Error Number of results applied.
	 */
	public static function pull_results() {
		$r = self::pull();
		return is_wp_error( $r ) ? $r : $r[0];
	}

	/**
	 * Whether fixes are shared with the cloud (alcheck_settings[share_fixes]): a separate opt-in, off until ticked.
	 *
	 * @return bool
	 */
	public static function sharing_fixes() {
		$s = self::settings();
		return self::opted_in() && ! empty( $s['share_fixes'] );
	}

	/**
	 * The latest fixes as POST /fixes items: old and new link, action, the link's reason at fix time,
	 * and when it was applied or undone. Never post content, titles or who made the fix.
	 *
	 * @return array[]
	 */
	private static function collect_fixes() {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, old_url, new_url, applied_at, undone_at, link_state FROM %i ORDER BY id DESC LIMIT %d', $wpdb->prefix . 'alcheck_fixes', self::MAX_FIXES ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		$web   = function ( $url ) {
			$scheme = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_SCHEME ) );
			return ( 'http' === $scheme || 'https' === $scheme ) && strlen( (string) $url ) <= 2048;
		};
		$items = array();
		foreach ( array_reverse( (array) $rows ) as $r ) {
			$new = null === $r['new_url'] ? null : (string) $r['new_url'];
			if ( ! $web( $r['old_url'] ) || ( null !== $new && ! $web( $new ) ) ) {
				continue;
			}
			$state   = json_decode( (string) $r['link_state'], true );
			$reason  = is_array( $state ) && isset( $state['reason'] ) && is_string( $state['reason'] ) ? substr( $state['reason'], 0, 64 ) : null;
			$items[] = array(
				'fixId'     => (int) $r['id'],
				'oldUrl'    => (string) $r['old_url'],
				'newUrl'    => $new,
				'action'    => null === $new ? 'remove' : 'replace',
				'reason'    => $reason,
				'appliedAt' => self::iso( $r['applied_at'] ),
				'undoneAt'  => self::iso( $r['undone_at'] ),
			);
		}
		return $items;
	}

	/**
	 * Send fixes when sharing is on and they changed since the last upload. Best effort: a failure
	 * is left for the next sync and never fails the rest of it.
	 *
	 * @param array $state Sync state; fixes_hash is updated on success.
	 * @return array Updated state.
	 */
	private static function share_fixes( array $state ) {
		if ( ! self::sharing_fixes() ) {
			return $state;
		}
		$items = self::collect_fixes();
		$hash  = sha1( (string) wp_json_encode( $items ) );
		if ( ! $items || ( isset( $state['fixes_hash'] ) && $state['fixes_hash'] === $hash ) ) {
			return $state;
		}
		$res = self::site_request( 'POST', '/fixes', array( 'items' => $items ) );
		if ( ! is_wp_error( $res ) ) {
			$state['fixes_hash'] = $hash;
		}
		return $state;
	}

	/**
	 * Stored sync state.
	 *
	 * @return array
	 */
	private static function sync_state() {
		return (array) get_option( self::SYNC_OPTION, array() );
	}

	/**
	 * Record a failed sync, keeping hash, pushed_at, cursor and last_sync_at.
	 *
	 * @param WP_Error $e Error.
	 * @return WP_Error
	 */
	private static function sync_failed( WP_Error $e ) {
		$state               = self::sync_state();
		$state['last_error'] = $e->get_error_code();
		update_option( self::SYNC_OPTION, $state, false );
		return $e;
	}

	/**
	 * Last sync time and error for display.
	 *
	 * @return array array( 'last_sync_at' => int|null, 'last_error' => string|null ).
	 */
	public static function sync_status() {
		$state = self::sync_state();
		return array(
			'last_sync_at' => isset( $state['last_sync_at'] ) ? (int) $state['last_sync_at'] : null,
			'last_error'   => isset( $state['last_error'] ) && is_string( $state['last_error'] ) ? $state['last_error'] : null,
		);
	}

	/**
	 * Ask the cloud to send the confirmation email again.
	 *
	 * @return true|WP_Error
	 */
	public static function resend_confirmation() {
		$res = self::site_request( 'POST', '/resend-confirmation' );
		if ( ! is_wp_error( $res ) ) {
			return true;
		}
		switch ( $res->get_error_code() ) {
			case 'alcheck_cloud_http_409':
				$s                          = self::settings();
				$s['cloud_email_confirmed'] = true;
				update_option( 'alcheck_settings', $s, false );
				return new WP_Error( 'alcheck_already_confirmed', __( 'Your email is already confirmed.', 'commission-radar-affiliate-link-checker' ) );
			case 'alcheck_cloud_http_429':
				return new WP_Error( 'alcheck_resend_too_soon', __( 'A confirmation email was sent a few minutes ago. Check your inbox and spam folder, or try again in 10 minutes.', 'commission-radar-affiliate-link-checker' ) );
		}
		return $res;
	}

	/**
	 * Turn email alerts on or off for this site.
	 *
	 * @param bool $enabled Whether alerts should be on.
	 * @return true|WP_Error
	 */
	public static function set_alerts( $enabled ) {
		if ( ! self::opted_in() ) {
			return self::no_opt_in();
		}
		$res = self::site_request( 'POST', '/alerts', array( 'enabled' => (bool) $enabled ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$s                        = self::settings();
		$s['cloud_alerts_paused'] = isset( $res['alertsPaused'] ) && is_bool( $res['alertsPaused'] ) ? $res['alertsPaused'] : ! $enabled;
		update_option( 'alcheck_settings', $s, false );
		return true;
	}

	/**
	 * Push links (unless unchanged within 24 hours), push Amazon statuses, pull results
	 * (only changes since the last cursor when the push was skipped). Stops at the first error.
	 *
	 * @return array|WP_Error
	 */
	public static function sync() {
		if ( ! self::opted_in() ) {
			return self::no_opt_in();
		}
		$state        = self::sync_state();
		$amazon_items = self::collect_amazon();
		$list         = self::collect_payload( $amazon_items );
		$hash         = sha1( (string) wp_json_encode( $list ) );
		$unchanged    = isset( $state['hash'], $state['pushed_at'] )
			&& $state['hash'] === $hash
			&& ( time() - (int) $state['pushed_at'] ) < DAY_IN_SECONDS;

		if ( $unchanged ) {
			$links     = count( $list['links'] );
			$pushed_at = (int) $state['pushed_at'];
		} else {
			$links = self::send_links( $list );
			if ( is_wp_error( $links ) ) {
				return self::sync_failed( $links );
			}
			$pushed_at = time();
		}
		$amazon = self::send_amazon_items( $amazon_items );
		if ( is_wp_error( $amazon ) ) {
			return self::sync_failed( $amazon );
		}
		$since = $unchanged && ! empty( $state['cursor'] ) && is_string( $state['cursor'] ) ? $state['cursor'] : null;
		$pull  = self::pull( $since );
		if ( is_wp_error( $pull ) ) {
			return self::sync_failed( $pull );
		}
		$fixes = self::share_fixes( $state );
		update_option(
			self::SYNC_OPTION,
			array(
				'hash'         => $hash,
				'pushed_at'    => $pushed_at,
				'cursor'       => $pull[1],
				'last_sync_at' => time(),
				'last_error'   => null,
				'fixes_hash'   => isset( $fixes['fixes_hash'] ) ? $fixes['fixes_hash'] : null,
			),
			false
		);
		return array(
			'links'           => $links,
			'links_unchanged' => $unchanged,
			'amazon'          => $amazon,
			'results'         => $pull[0],
		);
	}
}
