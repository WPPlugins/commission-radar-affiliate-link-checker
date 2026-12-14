<?php
/**
 * Scans published posts and pages for links. Makes no HTTP calls.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Batch scanner driven by a cursor (last scanned post ID).
 */
class ALCHECK_Scanner {

	/**
	 * Scan up to $size published posts/pages with ID greater than $after_post_id.
	 *
	 * @param int $after_post_id Cursor.
	 * @param int $size          Batch size.
	 * @param int $count         Optional, by reference: receives how many posts were scanned.
	 * @return int Last scanned post ID, or 0 when there is nothing left (cursor reset).
	 */
	public static function scan_batch( $after_post_id, $size = 50, &$count = null ) {
		global $wpdb;
		$count = 0;
		$ids = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
			$wpdb->prepare(
				"SELECT ID, post_content FROM %i WHERE post_status = 'publish' AND post_type IN ('post','page') AND ID > %d ORDER BY ID ASC LIMIT %d",
				$wpdb->posts,
				(int) $after_post_id,
				max( 1, (int) $size )
			)
		);
		if ( ! $ids ) {
			ALCHECK_Store::delete_orphans();
			update_option( 'alcheck_scan_cursor', 0, false );
			return 0;
		}
		$last  = 0;
		$count = count( $ids );
		foreach ( $ids as $post ) {
			ALCHECK_Store::sync_post_links( (int) $post->ID, ALCHECK_Link_Extractor::extract( $post->post_content ) );
			$last = (int) $post->ID;
		}
		update_option( 'alcheck_scan_cursor', $last, false );
		return $last;
	}

	/**
	 * Re-sync a published post's links as soon as it is saved. Makes no HTTP calls.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post.
	 */
	public static function on_after_insert_post( $post_id, $post = null ) {
		if ( ! $post instanceof WP_Post ) {
			$post = get_post( (int) $post_id );
		}
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}
		ALCHECK_Store::sync_post_links( (int) $post->ID, ALCHECK_Link_Extractor::extract( $post->post_content ) );
	}

	/**
	 * Remove link rows when a post leaves "publish".
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			ALCHECK_Store::delete_post_links( (int) $post->ID );
		}
	}

	/**
	 * Remove link rows when a post is deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( $post_id ) {
		ALCHECK_Store::delete_post_links( (int) $post_id );
	}
}
