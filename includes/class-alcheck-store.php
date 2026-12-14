<?php
/**
 * Data layer for the alcheck_links table.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes link rows. All SQL is prepared.
 */
class ALCHECK_Store {

	const STATE_COLUMNS = array( 'confirmed_status', 'confirmed_at', 'pending_status', 'pending_since', 'last_observed_status', 'reason', 'last_checked_at' );

	const ORDER_RANK = "CASE COALESCE(confirmed_status, last_observed_status) WHEN 'dead' THEN 1 WHEN 'soft_dead' THEN 2 WHEN 'unavailable' THEN 3 WHEN 'blocked' THEN 4 WHEN 'unknown' THEN 5 WHEN 'live' THEN 7 ELSE 6 END";

	const VIEWS = array( 'attention', 'rechecking', 'cant_check', 'working', 'not_checked', 'ignored' );

	/**
	 * Per-request memoised results: 'marketplaces' and 'tags'. Reset by flush_cache().
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'alcheck_links';
	}

	/**
	 * Cast numeric columns.
	 *
	 * @param array|null $row Row.
	 * @return array|null
	 */
	private static function cast( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		foreach ( array( 'id', 'post_id', 'ignored' ) as $k ) {
			if ( isset( $row[ $k ] ) ) {
				$row[ $k ] = (int) $row[ $k ];
			}
		}
		return $row;
	}

	/**
	 * Arguments for a prepared statement whose first placeholder is the %i for this table.
	 *
	 * @param array $args Arguments after the table.
	 * @return array
	 */
	private static function with_table( array $args ) {
		return array_merge( array( self::table() ), $args );
	}

	/**
	 * Make the stored link set of a post equal to $urls. State of kept URLs is preserved.
	 * Matching is by (post_id, url_hash). No network calls.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $urls    URLs.
	 */
	public static function sync_post_links( $post_id, array $urls ) {
		global $wpdb;
		self::flush_cache();
		$table   = self::table();
		$post_id = (int) $post_id;

		$by_hash = array();
		foreach ( $urls as $url ) {
			$by_hash[ sha1( $url ) ] = $url;
		}

		// Delete rows no longer present (one query).
		if ( $by_hash ) {
			$ph = implode( ',', array_fill( 0, count( $by_hash ), '%s' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE post_id = %d AND url_hash NOT IN ({$ph})", self::with_table( array_merge( array( $post_id ), array_keys( $by_hash ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
		} else {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d', $table, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
			return;
		}

		// Insert new rows (one query); existing (post_id, url_hash) rows are left untouched.
		$tuples = array();
		$args   = array();
		foreach ( $by_hash as $hash => $url ) {
			$parsed = ALCHECK_Amazon_Parser::parse( $url );
			$kind   = null === $parsed ? 'other' : 'amazon';
			$asin   = null === $parsed ? null : $parsed['asin'];
			$mp     = null === $parsed ? null : $parsed['marketplace'];

			$tuples[] = '(%d, %s, %s, %s, ' . ( null === $asin ? 'NULL' : '%s' ) . ', ' . ( null === $mp ? 'NULL' : '%s' ) . ')';
			array_push( $args, $post_id, $url, $hash, $kind );
			if ( null !== $asin ) {
				$args[] = $asin;
			}
			if ( null !== $mp ) {
				$args[] = $mp;
			}
		}
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (post_id, url, url_hash, kind, asin, marketplace) VALUES ' . implode( ', ', $tuples ), self::with_table( $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
	}

	/**
	 * Fetch one row.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		return self::cast( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
	}

	/**
	 * SQL predicate of each view (constants only, no user input).
	 *
	 * @return array<string,string>
	 */
	private static function view_predicates() {
		$bad = "('dead','soft_dead','unavailable')";
		return array(
			'attention'   => "(ignored = 0 AND confirmed_status IN {$bad})",
			'rechecking'  => "(ignored = 0 AND confirmed_status IS NULL AND last_observed_status IN {$bad})",
			'cant_check'  => "(ignored = 0 AND COALESCE(confirmed_status, last_observed_status) IN ('blocked','unknown'))",
			'working'     => "(ignored = 0 AND COALESCE(confirmed_status, last_observed_status) = 'live')",
			'not_checked' => '(ignored = 0 AND confirmed_status IS NULL AND last_observed_status IS NULL)',
			'ignored'     => '(ignored = 1)',
		);
	}

	/**
	 * Row count of every view from one query.
	 *
	 * @param array $args Optional author_id.
	 * @return array<string,int> All six views.
	 */
	public static function summary( array $args = array() ) {
		global $wpdb;
		$cols  = array();
		foreach ( self::view_predicates() as $view => $pred ) {
			$cols[] = "SUM(CASE WHEN {$pred} THEN 1 ELSE 0 END) AS {$view}";
		}
		list( $where, $vals ) = self::where( array_intersect_key( $args, array( 'author_id' => 1 ) ) );
		$sql                  = 'SELECT ' . implode( ', ', $cols ) . " FROM %i WHERE " . implode( ' AND ', $where );
		$row                  = $wpdb->get_row( $wpdb->prepare( $sql, self::with_table( $vals ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
		$out                  = array();
		foreach ( self::VIEWS as $view ) {
			$out[ $view ] = is_array( $row ) && isset( $row[ $view ] ) ? (int) $row[ $view ] : 0;
		}
		return $out;
	}

	/**
	 * Build the WHERE parts shared by list() and count().
	 *
	 * @param array $args Filter arguments (status, view, kind, post_id, author_id: only rows on posts by this author).
	 * @return array array( string[] $where, array $vals ).
	 */
	private static function where( array $args ) {
		global $wpdb;
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['status'] ) ) {
			$where[] = 'COALESCE(confirmed_status, last_observed_status) = %s';
			$vals[]  = $args['status'];
		}
		if ( ! empty( $args['view'] ) && isset( self::view_predicates()[ $args['view'] ] ) ) {
			$where[] = self::view_predicates()[ $args['view'] ];
		}
		if ( ! empty( $args['kind'] ) ) {
			$where[] = 'kind = %s';
			$vals[]  = $args['kind'];
		}
		if ( ! empty( $args['post_id'] ) ) {
			$where[] = 'post_id = %d';
			$vals[]  = (int) $args['post_id'];
		}
		if ( ! empty( $args['author_id'] ) ) {
			$where[] = 'post_id IN (SELECT ID FROM ' . $wpdb->posts . ' WHERE post_author = %d)';
			$vals[]  = (int) $args['author_id'];
		}
		return array( $where, $vals );
	}

	/**
	 * Count rows matching the list() filters.
	 *
	 * @param array $args Arguments (status, kind, post_id).
	 * @return int
	 */
	public static function count( array $args = array() ) {
		global $wpdb;
		list( $where, $vals ) = self::where( $args );
		$sql                  = 'SELECT COUNT(*) FROM %i WHERE ' . implode( ' AND ', $where );
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, self::with_table( $vals ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
	}

	/**
	 * List rows. Args: status, kind, post_id, per_page (50), page (1). Ignored rows last, then dead, soft_dead, unavailable, blocked, unknown, not checked, live, then id.
	 * The status filter matches confirmed_status or, when that is null, last_observed_status.
	 *
	 * @param array $args Arguments.
	 * @return array[]
	 */
	public static function list( array $args = array() ) {
		global $wpdb;
		list( $where, $vals ) = self::where( $args );
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 50;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$vals[]   = $per_page;
		$vals[]   = ( $page - 1 ) * $per_page;

		$sql  = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY ignored ASC, ' . self::ORDER_RANK . ', id ASC LIMIT %d OFFSET %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, self::with_table( $vals ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
		return array_map( array( __CLASS__, 'cast' ), (array) $rows );
	}

	/**
	 * Run the status rule for a row and write the new state.
	 *
	 * @param array $row Row.
	 * @param array $obs Observation.
	 * @return bool True when the observation newly confirmed a bad status.
	 */
	private static function observe_row( array $row, array $obs ) {
		global $wpdb;
		$result = ALCHECK_Status::decide( $row, $obs, (int) ALCHECK_MIN_CONFIRM_INTERVAL );
		$state  = $result['state'];

		$sets = array();
		$vals = array();
		foreach ( self::STATE_COLUMNS as $col ) {
			if ( null === $state[ $col ] ) {
				$sets[] = "{$col} = NULL";
			} else {
				$sets[] = "{$col} = %s";
				$vals[] = $state[ $col ];
			}
		}
		$vals[] = (int) $row['id'];
		$res = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d', self::with_table( $vals ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
		return false !== $res && $result['newly_confirmed_bad'];
	}

	/**
	 * Apply an observation (status, reason, at) to one row.
	 *
	 * @param int   $id  Row ID.
	 * @param array $obs Observation.
	 * @return bool True when this observation newly confirmed a bad status; false otherwise, including a missing row.
	 */
	public static function apply_observation( $id, array $obs ) {
		$row = self::get( $id );
		if ( ! $row ) {
			return false;
		}
		return self::observe_row( $row, $obs );
	}

	/**
	 * Apply an observation to every row with this ASIN and marketplace.
	 *
	 * @param string $asin        ASIN.
	 * @param string $marketplace Marketplace.
	 * @param array  $obs         Observation.
	 * @return int Rows that became newly confirmed bad.
	 */
	public static function apply_observation_to_asin( $asin, $marketplace, array $obs ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE asin = %s AND marketplace = %s ORDER BY id ASC', $table, $asin, $marketplace ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		$n     = 0;
		foreach ( (array) $rows as $row ) {
			if ( self::observe_row( self::cast( $row ), $obs ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Distinct (asin, marketplace) pairs with no row checked within 24 h of $now. Ignored rows excluded.
	 *
	 * @param string $now   UTC "Y-m-d H:i:s".
	 * @param int    $limit Max pairs.
	 * @return array[] Each array( 'asin' => ..., 'marketplace' => ... ).
	 */
	public static function amazon_due( $now, $limit, ?array $marketplaces = null ) {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) - DAY_IN_SECONDS );
		$args   = array();
		$in     = '';
		if ( null !== $marketplaces ) {
			if ( ! $marketplaces ) {
				return array();
			}
			$in   = ' AND marketplace IN (' . implode( ',', array_fill( 0, count( $marketplaces ), '%s' ) ) . ')';
			$args = array_values( $marketplaces );
		}
		$sql    = "SELECT asin, marketplace FROM %i
			WHERE asin IS NOT NULL AND marketplace IS NOT NULL AND ignored = 0{$in}
			GROUP BY asin, marketplace
			HAVING SUM(CASE WHEN last_checked_at IS NOT NULL AND last_checked_at > %s THEN 1 ELSE 0 END) = 0
			ORDER BY MIN(id) ASC
			LIMIT %d";
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, self::with_table( array_merge( $args, array( $cutoff, (int) $limit ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
	}

	/**
	 * Distinct marketplaces that appear in the site's Amazon links, sorted.
	 *
	 * @return string[]
	 */
	public static function amazon_marketplaces() {
		global $wpdb;
		if ( isset( self::$cache['marketplaces'] ) ) {
			return self::$cache['marketplaces'];
		}
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT marketplace FROM %i WHERE kind = 'amazon' AND marketplace IS NOT NULL AND marketplace <> ''", self::table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		$rows = array_map( 'strval', (array) $rows );
		sort( $rows );
		self::$cache['marketplaces'] = $rows;
		return $rows;
	}

	/**
	 * Most common non-empty `tag` query value per marketplace, from the stored Amazon link URLs.
	 * Ties go to the alphabetically first tag. Never saved automatically.
	 *
	 * @return array<string,string> marketplace => tag.
	 */
	public static function suggested_tags() {
		global $wpdb;
		if ( isset( self::$cache['tags'] ) ) {
			return self::$cache['tags'];
		}
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT marketplace, url FROM %i WHERE kind = 'amazon' AND marketplace IS NOT NULL AND marketplace <> '' AND url LIKE %s", self::table(), '%' . $wpdb->esc_like( 'tag=' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		$counts = array();
		foreach ( $rows as $row ) {
			$query = (string) wp_parse_url( (string) $row['url'], PHP_URL_QUERY );
			if ( '' === $query ) {
				continue;
			}
			parse_str( $query, $params );
			$tag = isset( $params['tag'] ) && is_string( $params['tag'] ) ? trim( $params['tag'] ) : '';
			if ( '' === $tag ) {
				continue;
			}
			$mp = (string) $row['marketplace'];
			$counts[ $mp ][ $tag ] = isset( $counts[ $mp ][ $tag ] ) ? $counts[ $mp ][ $tag ] + 1 : 1;
		}
		$out = array();
		foreach ( $counts as $mp => $tags ) {
			$names = array_keys( $tags );
			usort(
				$names,
				function ( $a, $b ) use ( $tags ) {
					return $tags[ $b ] <=> $tags[ $a ] ?: strcmp( (string) $a, (string) $b );
				}
			);
			$out[ $mp ] = (string) $names[0];
		}
		ksort( $out );
		self::$cache['tags'] = $out;
		return $out;
	}

	/**
	 * Forget the per-request memoised results (marketplaces, suggested tags). Called after any change to stored links.
	 */
	public static function flush_cache() {
		self::$cache = array();
	}

	/**
	 * Amazon rows with no ASIN whose host is a shortlink host. Decided in PHP through
	 * ALCHECK_Amazon_Parser::parse()['is_short'] so the host list lives in one place.
	 *
	 * @param int $limit Max rows.
	 * @return array[]
	 */
	public static function amazon_unresolved_short( $limit ) {
		global $wpdb;
		$out    = array();
		$offset = 0;
		$chunk  = 200;

		$likes = array();
		$vals  = array();
		foreach ( ALCHECK_Amazon_Parser::SHORTLINKS as $host ) {
			foreach ( array( $host, 'www.' . $host ) as $h ) {
				foreach ( array( '%://' . $h . '/%', '%://' . $h ) as $pattern ) {
					$likes[] = 'url LIKE %s';
					$vals[]  = $pattern;
				}
			}
		}
		$sql_where = "kind = 'amazon' AND asin IS NULL AND ignored = 0 AND (" . implode( ' OR ', $likes ) . ')';

		while ( count( $out ) < $limit ) {
			$args   = array_merge( $vals, array( $chunk, $offset ) );
			$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$sql_where} ORDER BY last_checked_at IS NOT NULL, last_checked_at ASC, id ASC LIMIT %d OFFSET %d", self::with_table( $args ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$parsed = ALCHECK_Amazon_Parser::parse( $row['url'] );
				if ( $parsed && $parsed['is_short'] ) {
					$out[] = self::cast( $row );
					if ( count( $out ) >= $limit ) {
						break;
					}
				}
			}
			$offset += $chunk;
		}
		return $out;
	}

	/**
	 * Record a resolved ASIN and marketplace for a row.
	 *
	 * @param int    $id          Row ID.
	 * @param string $asin        ASIN.
	 * @param string $marketplace Marketplace.
	 */
	public static function set_asin( $id, $asin, $marketplace ) {
		global $wpdb;
		self::flush_cache();
		$table = self::table();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET asin = %s, marketplace = %s WHERE id = %d', $table, $asin, $marketplace, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
	}

	/**
	 * Non-Amazon rows never checked or last checked 24 h or more before $now. Ignored rows excluded.
	 * Oldest (never checked first) first.
	 *
	 * @param string $now   UTC "Y-m-d H:i:s".
	 * @param int    $limit Max rows.
	 * @return array[]
	 */
	public static function other_due( $now, $limit ) {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) - DAY_IN_SECONDS );
		$sql    = "SELECT * FROM %i WHERE kind = 'other' AND ignored = 0 AND (last_checked_at IS NULL OR last_checked_at <= %s) ORDER BY last_checked_at IS NOT NULL, last_checked_at ASC, id ASC LIMIT %d";
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, self::with_table( array( $cutoff, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
		return array_map( array( __CLASS__, 'cast' ), (array) $rows );
	}

	/**
	 * Map of URL to post IDs for non-ignored non-Amazon links.
	 *
	 * @return array<string,int[]>
	 */
	public static function other_urls() {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT url, post_id FROM %i WHERE kind = 'other' AND ignored = 0 ORDER BY id ASC", self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		$map   = array();
		foreach ( (array) $rows as $row ) {
			$map[ $row['url'] ][] = (int) $row['post_id'];
		}
		return $map;
	}

	/**
	 * Convert ISO 8601 to UTC "Y-m-d H:i:s".
	 *
	 * @param string|null $iso ISO time.
	 * @return string|null|false Null for empty input, false when unparseable.
	 */
	private static function iso_to_utc( $iso ) {
		if ( null === $iso || '' === $iso ) {
			return null;
		}
		$ts = strtotime( $iso );
		return false === $ts ? false : gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Apply a cloud result (camelCase) to every non-Amazon row with this URL.
	 *
	 * @param string $url URL.
	 * @param array  $r   confirmedStatus, confirmedAt, lastObservedStatus, reason, lastCheckedAt.
	 * @return int Rows updated.
	 */
	public static function apply_cloud_result( $url, array $r ) {
		global $wpdb;
		$map   = array(
			'confirmedStatus'    => array( 'confirmed_status', false ),
			'confirmedAt'        => array( 'confirmed_at', true ),
			'lastObservedStatus' => array( 'last_observed_status', false ),
			'reason'             => array( 'reason', false ),
			'lastCheckedAt'      => array( 'last_checked_at', true ),
		);
		$sets  = array();
		$vals  = array();
		foreach ( $map as $key => $def ) {
			if ( ! array_key_exists( $key, $r ) ) {
				continue;
			}
			$v = $def[1] ? self::iso_to_utc( $r[ $key ] ) : $r[ $key ];
			if ( false === $v ) {
				continue; // Unparseable date: leave the column alone.
			}
			if ( null === $v ) {
				$sets[] = "{$def[0]} = NULL";
			} else {
				$sets[] = "{$def[0]} = %s";
				$vals[] = $v;
			}
		}
		if ( ! $sets ) {
			return 0;
		}
		// A non-null cloud verdict supersedes any local pending state.
		if ( isset( $r['confirmedStatus'] ) && null !== $r['confirmedStatus'] ) {
			$sets[] = 'pending_status = NULL';
			$sets[] = 'pending_since = NULL';
		}
		$vals[] = sha1( $url );
		$res    = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $sets ) . " WHERE kind = 'other' AND url_hash = %s", self::with_table( $vals ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
		return false === $res ? 0 : (int) $res;
	}

	/**
	 * Non-ignored Amazon rows that have an ASIN and a confirmed status.
	 *
	 * @return array[]
	 */
	public static function confirmed_amazon() {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE kind = 'amazon' AND asin IS NOT NULL AND confirmed_status IS NOT NULL AND ignored = 0 ORDER BY id ASC", self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		return array_map( array( __CLASS__, 'cast' ), (array) $rows );
	}

	/**
	 * Put a saved status back on rows of a post and URL that have none (confirmed and last observed both NULL).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Normalised link URL.
	 * @param array  $state   Values for the seven status fields; missing or null values are written as NULL.
	 * @return int Rows updated.
	 */
	public static function restore_state( $post_id, $url, array $state ) {
		global $wpdb;
		$sets  = array();
		$args  = array();
		foreach ( array( 'confirmed_status', 'confirmed_at', 'pending_status', 'pending_since', 'last_observed_status', 'reason', 'last_checked_at' ) as $f ) {
			if ( isset( $state[ $f ] ) && is_scalar( $state[ $f ] ) ) {
				$sets[] = "{$f} = %s";
				$args[] = (string) $state[ $f ];
			} else {
				$sets[] = "{$f} = NULL";
			}
		}
		$args[] = (int) $post_id;
		$args[] = sha1( $url );
		$n      = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE post_id = %d AND url_hash = %s AND confirmed_status IS NULL AND last_observed_status IS NULL', self::with_table( $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, so no core API applies and caching does not suit these queries; the SQL is assembled from fixed fragments and placeholders only
		return (int) $n;
	}

	/**
	 * Set or clear the ignored flag.
	 *
	 * @param int  $id Row ID.
	 * @param bool $v  Ignored.
	 */
	public static function set_ignored( $id, $v ) {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ignored = %d WHERE id = %d', $table, $v ? 1 : 0, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
	}

	/**
	 * Delete all link rows of a post (alcheck_fixes history is kept).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function delete_post_links( $post_id ) {
		global $wpdb;
		self::flush_cache();
		$table = self::table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d', $table, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
	}

	/**
	 * Delete rows whose post is not a published post or page.
	 */
	public static function delete_orphans() {
		global $wpdb;
		self::flush_cache();
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE l FROM %i l LEFT JOIN %i p ON p.ID = l.post_id AND p.post_status = 'publish' AND p.post_type IN ('post','page') WHERE p.ID IS NULL", $table, $wpdb->posts ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
	}
}
