<?php
/**
 * Fixer: preview, apply and undo link replacements and removals in post content.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the anchors of one link in one post, records the change, and can undo it.
 *
 * Record shape (one alcheck_fixes row per apply), both columns are JSON arrays in document order:
 * - old_anchor_html: exact outer HTML of each affected anchor before the change.
 * - new_anchor_html: replacement, the exact new outer HTML of each anchor. Removal, one object per
 *   removed anchor: {"before": ctx, "html": inner HTML that replaced the anchor, "after": ctx}.
 *
 * Undo locates each recorded fragment in the CURRENT content and requires exactly one substring
 * occurrence of it; otherwise nothing is written ("alcheck_conflict").
 */
class ALCHECK_Fixer {

	/**
	 * Characters of surrounding content recorded on each side of a removed anchor's text.
	 */
	const CONTEXT_CHARS = 40;

	/**
	 * Show each affected anchor before and after. Writes nothing. Requires edit_post for $user_id
	 * (the same check as apply, so the preview never discloses markup the user could not edit).
	 *
	 * @param int         $link_id Link row ID.
	 * @param string|null $new_url New URL, or null to remove the link and keep its text.
	 * @param int         $user_id User asking.
	 * @return array|WP_Error array( 'post_id', 'before' => string[], 'after' => string[] ).
	 */
	public static function preview( $link_id, $new_url, $user_id ) {
		$ctx = self::load( $link_id, $new_url, $user_id );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		return array(
			'post_id' => $ctx['post_id'],
			'before'  => $ctx['rewrite']['before'],
			'after'   => $ctx['rewrite']['after'],
		);
	}

	/**
	 * Apply a fix.
	 *
	 * Stored record (one alcheck_fixes row per apply), JSON arrays in document order, one entry per anchor:
	 * - old_anchor_html: exact outer HTML of each affected anchor before the change.
	 * - new_anchor_html, replacement: the exact new outer HTML of each anchor (a string).
	 *   Removal: an object {"before": ctx, "html": inner HTML that replaced the anchor, "after": ctx}.
	 * Identical new entries form a group of size k (the count created by this apply). Undo requires the
	 * current content to hold exactly k occurrences of each group's fragment and puts the i-th recorded
	 * old anchor back at the i-th occurrence; any other count is a conflict and nothing is written.
	 * Apply refuses (alcheck_ambiguous) when a fragment already occurs in the original content, because
	 * undo could then not tell the author's text from ours.
	 *
	 * @param int         $link_id Link row ID.
	 * @param string|null $new_url New URL, or null to remove the link and keep its text.
	 * @param int         $user_id User applying the fix.
	 * @return int|WP_Error Fix ID.
	 */
	public static function apply( $link_id, $new_url, $user_id ) {
		global $wpdb;
		$ctx = self::load( $link_id, $new_url, $user_id );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$post_id  = $ctx['post_id'];
		// Snapshot the link's status now, before the rewrite and resync drop its row.
		$link_row = ALCHECK_Store::get( (int) $link_id );
		$state    = array();
		foreach ( array( 'confirmed_status', 'confirmed_at', 'pending_status', 'pending_since', 'last_observed_status', 'reason', 'last_checked_at' ) as $f ) {
			$state[ $f ] = $link_row && isset( $link_row[ $f ] ) ? $link_row[ $f ] : null;
		}
		$rw       = $ctx['rewrite'];
		$original = $ctx['content'];
		$new      = $rw['content'];
		$records  = $rw['records'];

		// Each distinct fragment must occur exactly as often as we made it (k), so pre = 0.
		$groups = array();
		foreach ( $records as $rec ) {
			$needle = $rec['before'] . $rec['html'] . $rec['after'];
			if ( '' === $needle ) {
				return new WP_Error( 'alcheck_ambiguous', __( 'This change cannot be made undoable. Edit the post by hand.', 'commission-radar-affiliate-link-checker' ) );
			}
			$key = ( $rec['bs'] ? 'S' : '-' ) . ( $rec['ae'] ? 'E' : '-' ) . $needle;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array( 'needle' => $needle, 'bs' => $rec['bs'], 'ae' => $rec['ae'], 'k' => 0 );
			}
			++$groups[ $key ]['k'];
		}
		foreach ( $groups as $g ) {
			$needle = $g['needle'];
			$k      = $g['k'];
			// Occurrences in the new content = (pre-existing) + (ours), so == k means none pre-existed.
			if ( count( self::positions( $new, $needle, $g['bs'], $g['ae'] ) ) !== $k ) {
				return new WP_Error( 'alcheck_ambiguous', __( 'This change could not be made undoable because identical content already appears in the post. Edit the post by hand.', 'commission-radar-affiliate-link-checker' ) );
			}
		}

		// Never write content that WordPress would alter on save (kses, other filters).
		if ( self::would_alter( $post_id, $new ) ) {
			return new WP_Error( 'alcheck_save_altered', __( 'WordPress would change other parts of this post when saving (for example for users without the unfiltered_html capability). Nothing was changed.', 'commission-radar-affiliate-link-checker' ) );
		}

		$revision_id = self::revision_before_write( $post_id, $original );
		$res         = self::write( $post_id, $new );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		// Safety net only: the dry run should have caught alteration.
		if ( self::saved_content( $post_id ) !== $new ) {
			self::restore_exact( $post_id, $original );
			self::resync( $post_id, $original );
			return new WP_Error( 'alcheck_save_altered', __( 'WordPress changed the content while saving, so the fix was rolled back.', 'commission-radar-affiliate-link-checker' ) );
		}

		$flags    = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$old_json = wp_json_encode( $rw['before'], $flags );
		$new_json = wp_json_encode( null === $new_url ? $records : array_column( $records, 'html' ), $flags );
		if ( null === $new_url && false !== $new_json ) {
			$new_json = wp_json_encode(
				array_map(
					static function ( $r ) {
						$o = array( 'before' => $r['before'], 'html' => $r['html'], 'after' => $r['after'] );
						if ( $r['bs'] ) {
							$o['start'] = true; // Context was cut by the document start: match only there.
						}
						if ( $r['ae'] ) {
							$o['end'] = true; // Context was cut by the document end: match only there.
						}
						return $o;
					},
					$records
				),
				$flags
			);
		}
		$ok = ( false !== $old_json && false !== $new_json ) && $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
			$wpdb->prefix . 'alcheck_fixes',
			array(
				'link_id'         => (int) $link_id,
				'post_id'         => $post_id,
				'old_url'         => $ctx['url'],
				'new_url'         => $new_url,
				'old_anchor_html' => $old_json,
				'new_anchor_html' => $new_json,
				'revision_id'     => $revision_id ? (int) $revision_id : null,
				'applied_at'      => gmdate( 'Y-m-d H:i:s' ),
				'applied_by'      => (int) $user_id,
				'link_state'      => wp_json_encode( $state ),
			)
		);
		if ( ! $ok ) {
			self::restore_exact( $post_id, $original );
			self::resync( $post_id, $original );
			return new WP_Error( 'alcheck_db_error', __( 'The fix could not be recorded, so it was rolled back.', 'commission-radar-affiliate-link-checker' ) );
		}
		$fix_id = (int) $wpdb->insert_id;

		self::resync( $post_id, $new );
		return $fix_id;
	}

	/**
	 * Undo a fix.
	 *
	 * @param int $fix_id  Fix ID.
	 * @param int $user_id User undoing it.
	 * @return true|WP_Error
	 */
	public static function undo( $fix_id, $user_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'alcheck_fixes';
		$fix   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $fix_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		if ( ! $fix ) {
			return new WP_Error( 'alcheck_not_found', __( 'Fix not found.', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( ! empty( $fix['undone_at'] ) ) {
			return new WP_Error( 'alcheck_already_undone', __( 'This fix was already undone.', 'commission-radar-affiliate-link-checker' ) );
		}
		$post_id = (int) $fix['post_id'];
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'alcheck_not_found', __( 'Post not found.', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( ! user_can( (int) $user_id, 'edit_post', $post_id ) ) {
			return new WP_Error( 'alcheck_forbidden', __( 'You are not allowed to edit this post.', 'commission-radar-affiliate-link-checker' ) );
		}

		$conflict = new WP_Error( 'alcheck_conflict', __( 'The fixed link was changed or can no longer be found as recorded. Nothing was changed.', 'commission-radar-affiliate-link-checker' ) );
		$old      = json_decode( (string) $fix['old_anchor_html'], true );
		$new      = json_decode( (string) $fix['new_anchor_html'], true );
		if ( ! is_array( $old ) || ! is_array( $new ) || count( $old ) !== count( $new ) || ! $old ) {
			return $conflict;
		}
		$old = array_values( $old );
		$new = array_values( $new );

		// Group identical records; each group must occur in the current content exactly k times.
		$content = self::saved_content( $post_id );
		$groups  = array();
		foreach ( $new as $i => $rec ) {
			if ( is_array( $rec ) ) {
				$before = (string) ( isset( $rec['before'] ) ? $rec['before'] : '' );
				$html   = (string) ( isset( $rec['html'] ) ? $rec['html'] : '' );
				$after  = (string) ( isset( $rec['after'] ) ? $rec['after'] : '' );
				$bs     = ! empty( $rec['start'] );
				$ae     = ! empty( $rec['end'] );
			} else {
				$bs     = false;
				$ae     = false;
				$before = '';
				$html   = (string) $rec;
				$after  = '';
			}
			$needle = $before . $html . $after;
			if ( '' === $needle ) {
				return $conflict;
			}
			$key                       = ( $bs ? 'S' : '-' ) . ( $ae ? 'E' : '-' ) . $needle;
			$groups[ $key ]['needle']  = $needle;
			$groups[ $key ]['bs']      = $bs;
			$groups[ $key ]['ae']      = $ae;
			$groups[ $key ]['before']  = strlen( $before );
			$groups[ $key ]['len']     = strlen( $html );
			$groups[ $key ]['olds'][]  = (string) $old[ $i ];
		}
		$edits = array(); // Each: array( start, length, replacement ).
		foreach ( $groups as $g ) {
			$pos = self::positions( $content, $g['needle'], $g['bs'], $g['ae'] );
			if ( count( $pos ) !== count( $g['olds'] ) ) {
				return $conflict;
			}
			foreach ( $pos as $j => $at ) {
				$edits[] = array( $at + $g['before'], $g['len'], $g['olds'][ $j ] );
			}
		}

		usort(
			$edits,
			static function ( $a, $b ) {
				return $b[0] <=> $a[0];
			}
		);
		$prev_start = null;
		foreach ( $edits as $e ) {
			if ( null !== $prev_start && $e[0] + $e[1] > $prev_start ) {
				return $conflict;
			}
			$prev_start = $e[0];
		}
		$restored = $content;
		foreach ( $edits as $e ) {
			$restored = substr_replace( $restored, $e[2], $e[0], $e[1] );
		}

		if ( self::would_alter( $post_id, $restored ) ) {
			return new WP_Error( 'alcheck_save_altered', __( 'WordPress would change other parts of this post when saving. Nothing was changed.', 'commission-radar-affiliate-link-checker' ) );
		}

		// Claim the undo first (guards against a concurrent undo), then write.
		$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET undone_at = %s WHERE id = %d AND undone_at IS NULL', $table, gmdate( 'Y-m-d H:i:s' ), (int) $fix_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		if ( 1 !== $claimed ) {
			return new WP_Error( 'alcheck_already_undone', __( 'This fix was already undone.', 'commission-radar-affiliate-link-checker' ) );
		}
		wp_save_post_revision( $post_id );
		$res = self::write( $post_id, $restored );
		if ( is_wp_error( $res ) || self::saved_content( $post_id ) !== $restored ) {
			if ( ! is_wp_error( $res ) ) {
				self::restore_exact( $post_id, $content );
				$res = new WP_Error( 'alcheck_save_altered', __( 'WordPress changed the content while saving, so the undo was rolled back.', 'commission-radar-affiliate-link-checker' ) );
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET undone_at = NULL WHERE id = %d', $table, (int) $fix_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
			return $res;
		}
		self::resync( $post_id, $restored );
		$state = json_decode( (string) $fix['link_state'], true );
		if ( is_array( $state ) && ! empty( $fix['old_url'] ) ) {
			ALCHECK_Store::restore_state( $post_id, $fix['old_url'], $state );
		}
		return true;
	}

	/**
	 * Byte offsets of every (possibly overlapping) occurrence of a non-empty needle.
	 *
	 * @param string $hay    Haystack.
	 * @param string $needle Needle.
	 * @param bool   $at_start Match only at the very start of $hay (context was cut by the document start).
	 * @param bool   $at_end   Match only at the very end of $hay (context was cut by the document end).
	 * @return int[]
	 */
	private static function positions( $hay, $needle, $at_start = false, $at_end = false ) {
		$out = array();
		if ( '' === $needle ) {
			return $out;
		}
		$at = 0;
		while ( false !== ( $at = strpos( $hay, $needle, $at ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			$ok = ( ! $at_start || 0 === $at ) && ( ! $at_end || $at + strlen( $needle ) === strlen( $hay ) );
			if ( $ok ) {
				$out[] = $at;
			}
			++$at;
		}
		return $out;
	}

	/**
	 * Run a callback with WordPress's wp_targeted_link_rel filters removed (they add rel="noopener" to
	 * target="_blank" anchors on every save). Safe here: we only change href values or unwrap anchors.
	 * Only the hooks that currently carry the filter are touched, and each gets it back at its old priority,
	 * even if the callback throws. WordPress 6.7 and later no longer adds these filters by default.
	 *
	 * @param callable $fn Callback.
	 * @return mixed
	 */
	private static function without_link_rel_filters( $fn ) {
		$removed = array();
		foreach ( array( 'content_save_pre', 'content_filtered_save_pre', 'excerpt_save_pre', 'title_save_pre' ) as $hook ) {
			$priority = has_filter( $hook, 'wp_targeted_link_rel' );
			if ( false !== $priority ) {
				$removed[ $hook ] = (int) $priority;
				remove_filter( $hook, 'wp_targeted_link_rel', (int) $priority );
			}
		}
		try {
			return $fn();
		} finally {
			foreach ( $removed as $hook => $priority ) {
				add_filter( $hook, 'wp_targeted_link_rel', $priority );
			}
		}
	}

	/**
	 * Dry run: would saving $content change it (kses for users without unfiltered_html, other filters)?
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content Unslashed content.
	 * @return bool
	 */
	private static function would_alter( $post_id, $content ) {
		return self::without_link_rel_filters(
			static function () use ( $post_id, $content ) {
				$filtered = sanitize_post_field( 'post_content', wp_slash( $content ), $post_id, 'db' );
				return wp_unslash( $filtered ) !== $content;
			}
		);
	}

	/**
	 * Put exact bytes back, bypassing content filters (used only to undo our own write).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $bytes   Content.
	 * @return bool True when the stored content equals $bytes afterwards.
	 */
	private static function restore_exact( $post_id, $bytes ) {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $bytes ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		clean_post_cache( $post_id );
		return self::saved_content( $post_id ) === $bytes;
	}

	/**
	 * Validate input and compute the rewrite for a link row.
	 *
	 * @param int         $link_id Link row ID.
	 * @param string|null $new_url New URL or null.
	 * @param int         $user_id User.
	 * @return array|WP_Error
	 */
	private static function load( $link_id, $new_url, $user_id ) {
		$link = ALCHECK_Store::get( (int) $link_id );
		if ( ! $link ) {
			return new WP_Error( 'alcheck_not_found', __( 'Link not found.', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( ! user_can( (int) $user_id, 'edit_post', (int) $link['post_id'] ) ) {
			return new WP_Error( 'alcheck_forbidden', __( 'You are not allowed to edit this post.', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( null !== $new_url && ! self::valid_url( $new_url ) ) {
			return new WP_Error( 'alcheck_invalid_url', __( 'The new URL must be an absolute http or https address.', 'commission-radar-affiliate-link-checker' ) );
		}
		$post = get_post( (int) $link['post_id'] );
		if ( ! $post ) {
			return new WP_Error( 'alcheck_not_found', __( 'Post not found.', 'commission-radar-affiliate-link-checker' ) );
		}
		$rewrite = self::rewrite( $post->post_content, $link['url'], $new_url );
		if ( is_wp_error( $rewrite ) ) {
			return $rewrite;
		}
		return array(
			'post_id' => (int) $post->ID,
			'url'     => $link['url'],
			'content' => $post->post_content,
			'rewrite' => $rewrite,
		);
	}

	/**
	 * Absolute http(s) URL with a host, no whitespace or control characters.
	 *
	 * @param mixed $url URL.
	 * @return bool
	 */
	private static function valid_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			return false;
		}
		if ( ! preg_match( '~^https?://~i', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && ! empty( $parts['host'] );
	}

	/**
	 * Rewrite the anchors of $url in $html.
	 *
	 * Approach: a first pass with WP_HTML_Tag_Processor adds a unique marker attribute to every matching
	 * <a> (and, for a replacement, sets href; set_attribute keeps all other attributes untouched). The
	 * marker lets us find each anchor in the updated string; anchors cannot nest, so a span runs from
	 * the marked opening tag to the next </a> (or to the next <a, which the HTML parser treats as an
	 * implicit close). Marker text is then stripped from the outputs. Removal unwraps an anchor by
	 * replacing its span with its inner HTML. A marker-only pass reproduces the original outer HTML and
	 * must equal the input once stripped, else we refuse.
	 *
	 * @param string      $html    Content.
	 * @param string      $url     Normalised link URL.
	 * @param string|null $new_url New URL or null (remove).
	 * @return array|WP_Error array( content, before[], after[], records[] ), records each before/html/after.
	 */
	private static function rewrite( $html, $url, $new_url ) {
		$token = 'data-alcheck-' . strtolower( wp_generate_password( 12, false ) );
		if ( false !== strpos( $html, $token ) ) {
			return new WP_Error( 'alcheck_ambiguous', __( 'Unexpected content, try again.', 'commission-radar-affiliate-link-checker' ) );
		}
		$marker_only = self::mark( $html, $url, $token, null );
		if ( is_wp_error( $marker_only ) ) {
			return $marker_only;
		}
		$old_spans = self::spans( $marker_only, $token );
		if ( is_wp_error( $old_spans ) ) {
			return $old_spans;
		}
		if ( ! $old_spans ) {
			return new WP_Error( 'alcheck_no_match', __( 'No anchor with this link was found in the post.', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( self::strip( $marker_only, $token ) !== $html ) {
			return new WP_Error( 'alcheck_ambiguous', __( 'The post markup could not be processed safely.', 'commission-radar-affiliate-link-checker' ) );
		}
		$before = array();
		foreach ( $old_spans as $s ) {
			$before[] = self::strip( self::sub( $marker_only, $s['start'], $s['end'] - $s['start'] ), $token );
		}

		$out = '';
		$pos = 0;
		if ( null !== $new_url ) {
			$marked = self::mark( $html, $url, $token, $new_url );
			if ( is_wp_error( $marked ) ) {
				return $marked;
			}
			$spans = self::spans( $marked, $token );
			if ( is_wp_error( $spans ) ) {
				return $spans;
			}
			$after = array();
			foreach ( $spans as $s ) {
				$out    .= self::sub( $marked, $pos, $s['start'] - $pos );
				$outer   = self::sub( $marked, $s['start'], $s['end'] - $s['start'] );
				$after[] = self::strip( $outer, $token );
				$out    .= $outer;
				$pos     = $s['end'];
			}
			$out .= self::sub( $marked, $pos );
			$out  = self::strip( $out, $token );
			$recs = array();
			foreach ( $after as $a ) {
				$recs[] = array( 'before' => '', 'html' => $a, 'after' => '', 'bs' => false, 'ae' => false );
			}
			return array( 'content' => $out, 'before' => $before, 'after' => $after, 'records' => $recs );
		}

		// Removal: unwrap each span to its inner HTML, tracking where each inner lands in the new content.
		$inners  = array();
		$offsets = array(); // Byte offset of each inner in $out (marker-free; spans only touch tags).
		foreach ( $old_spans as $s ) {
			$outer = self::sub( $marker_only, $s['start'], $s['end'] - $s['start'] );
			$out  .= self::strip( self::sub( $marker_only, $pos, $s['start'] - $pos ), $token );
			// Tag end: the opening tag ends at the first '>' not inside a quoted attribute value.
			$gt    = self::tag_end( $outer );
			$inner = self::strip( self::sub( $outer, $gt + 1 ), $token );
			if ( 0 === strcasecmp( self::sub( $inner, -4 ), '</a>' ) ) {
				$inner = self::sub( $inner, 0, -4 );
			}
			$offsets[] = strlen( $out );
			$inners[]  = $inner;
			$out      .= $inner;
			$pos       = $s['end'];
		}
		$out .= self::strip( self::sub( $marker_only, $pos ), $token );

		// Context makes each text fragment unique, about CONTEXT_CHARS before and after, taken from the
		// new content. Undo matches before + html + after exactly once, so identical text elsewhere in
		// the post cannot be mistaken for the removed anchor's text.
		$recs = array();
		foreach ( $inners as $i => $inner ) {
			$start  = $offsets[ $i ];
			$end    = $start + strlen( $inner );
			$recs[] = array(
				'before' => self::context( self::sub( $out, 0, $start ), false ),
				'html'   => $inner,
				'after'  => self::context( self::sub( $out, $end ), true ),
			);
			$last = count( $recs ) - 1;
			$recs[ $last ]['bs'] = strlen( $recs[ $last ]['before'] ) === $start;
			$recs[ $last ]['ae'] = strlen( $recs[ $last ]['after'] ) === strlen( $out ) - $end;
		}
		return array( 'content' => $out, 'before' => $before, 'after' => $inners, 'records' => $recs );
	}

	/**
	 * Up to CONTEXT_CHARS characters from the end (or start) of a string, never splitting a UTF-8 character.
	 *
	 * @param string $text  Text.
	 * @param bool   $start True to take from the start.
	 * @return string
	 */
	private static function context( $text, $start ) {
		$n = self::CONTEXT_CHARS;
		if ( $start ) {
			$cut = self::sub( $text, 0, $n * 4 );
			$out = function_exists( 'mb_substr' ) ? mb_substr( $cut, 0, $n, 'UTF-8' ) : self::sub( $text, 0, $n );
		} else {
			$cut = self::sub( $text, -$n * 4 );
			$out = function_exists( 'mb_substr' ) ? mb_substr( $cut, -$n, null, 'UTF-8' ) : self::sub( $text, -$n );
		}
		// Drop bytes of a split multibyte char at the cut edge so the value is valid UTF-8 for JSON.
		return self::valid_utf8_edge( $out, $start );
	}

	/**
	 * Trim broken leading/trailing UTF-8 bytes.
	 *
	 * @param string $s     String.
	 * @param bool   $start Whether it was cut at its end (taken from the start of the text).
	 * @return string
	 */
	private static function valid_utf8_edge( $s, $start ) {
		if ( '' === $s || 1 === preg_match( '//u', $s ) ) {
			return $s;
		}
		for ( $i = 0; $i < 4 && '' !== $s && 1 !== preg_match( '//u', $s ); $i++ ) {
			$s = $start ? self::sub( $s, 0, -1 ) : self::sub( $s, 1 );
		}
		return $s;
	}

	/**
	 * Index of the '>' that ends the opening tag at the start of $outer, skipping quoted values.
	 *
	 * @param string $outer Outer HTML starting with '<a'.
	 * @return int
	 */
	private static function tag_end( $outer ) {
		$quote = '';
		$len   = strlen( $outer );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $outer[ $i ];
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				}
			} elseif ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( '>' === $c ) {
				return $i;
			}
		}
		return $len - 1;
	}

	/**
	 * Mark matching anchors; optionally set their href.
	 *
	 * @param string      $html    Content.
	 * @param string      $url     Link URL.
	 * @param string      $token   Marker attribute name.
	 * @param string|null $new_url New href, or null to only mark.
	 * @return string|WP_Error
	 */
	private static function mark( $html, $url, $token, $new_url ) {
		$p = new WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag( 'a' ) ) {
			$href = $p->get_attribute( 'href' );
			if ( ! is_string( $href ) || ALCHECK_Link_Extractor::normalise_href( $href ) !== $url ) {
				continue;
			}
			$p->set_attribute( $token, '1' );
			if ( null !== $new_url ) {
				$p->set_attribute( 'href', $new_url );
			}
		}
		$out = $p->get_updated_html();
		if ( null !== $new_url ) {
			// Re-read the rewritten anchors: the decoded href must be exactly what was submitted.
			$v = new WP_HTML_Tag_Processor( $out );
			while ( $v->next_tag( 'a' ) ) {
				if ( null !== $v->get_attribute( $token ) && $v->get_attribute( 'href' ) !== $new_url ) {
					return new WP_Error( 'alcheck_invalid_url', __( 'The new URL could not be written safely into the link.', 'commission-radar-affiliate-link-checker' ) );
				}
			}
		}
		return $out;
	}

	/**
	 * substr() that always returns a string (PHP 7.4 returns false at the string end).
	 *
	 * @param string   $s     String.
	 * @param int      $start Start.
	 * @param int|null $len   Length.
	 * @return string
	 */
	private static function sub( $s, $start, $len = null ) {
		$r = null === $len ? substr( $s, $start ) : substr( $s, $start, $len );
		return false === $r ? '' : $r;
	}

	/**
	 * Remove marker attributes.
	 *
	 * @param string $html  HTML.
	 * @param string $token Marker name.
	 * @return string
	 */
	private static function strip( $html, $token ) {
		return str_replace( ' ' . $token . '="1"', '', $html );
	}

	/**
	 * Locate marked anchor spans (start inclusive, end exclusive) in marked HTML, in document order.
	 *
	 * @param string $marked Marked HTML.
	 * @param string $token  Marker name.
	 * @return array[]|WP_Error
	 */
	private static function spans( $marked, $token ) {
		$spans  = array();
		$offset = 0;
		$needle = ' ' . $token . '="1"';
		while ( false !== ( $m = strpos( $marked, $needle, $offset ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			$start = strrpos( self::sub( $marked, 0, $m ), '<' );
			if ( false === $start ) {
				return new WP_Error( 'alcheck_ambiguous', __( 'The post markup could not be processed safely.', 'commission-radar-affiliate-link-checker' ) );
			}
			$tag_end = $start + self::tag_end( self::sub( $marked, $start ) );
			$close   = stripos( $marked, '</a>', $tag_end );
			$next    = self::next_anchor_open( $marked, $tag_end + 1 );
			if ( false !== $next && ( false === $close || $next < $close ) ) {
				$end = $next; // Implicit close by the next <a.
			} elseif ( false !== $close ) {
				$end = $close + 4;
			} else {
				return new WP_Error( 'alcheck_ambiguous', __( 'An anchor is not closed, so it cannot be changed safely.', 'commission-radar-affiliate-link-checker' ) );
			}
			$spans[] = array( 'start' => $start, 'end' => $end );
			$offset  = $end;
		}
		return $spans;
	}

	/**
	 * Position of the next '<a' start tag (not '<abbr', etc.).
	 *
	 * @param string $s      HTML.
	 * @param int    $offset Offset.
	 * @return int|false
	 */
	private static function next_anchor_open( $s, $offset ) {
		if ( preg_match( '~<a[\s/>]~i', $s, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			return $m[0][1];
		}
		return false;
	}

	/**
	 * Save a revision of the current content before writing. wp_save_post_revision() returns null when the
	 * latest revision already holds identical content (or revisions are off); then that latest revision
	 * is recorded if, and only if, its content equals what we are about to overwrite.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $original Current content.
	 * @return int|null
	 */
	private static function revision_before_write( $post_id, $original ) {
		$id = wp_save_post_revision( $post_id );
		if ( $id && ! is_wp_error( $id ) ) {
			return (int) $id;
		}
		$latest = wp_get_post_revisions( $post_id, array( 'numberposts' => 1, 'order' => 'DESC' ) );
		$rev    = $latest ? reset( $latest ) : null;
		return ( $rev && $rev->post_content === $original ) ? (int) $rev->ID : null;
	}

	/**
	 * Read current post content from the database (not the object cache).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function saved_content( $post_id ) {
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		return $post ? (string) $post->post_content : '';
	}

	/**
	 * Save content.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content Content.
	 * @return true|WP_Error
	 */
	private static function write( $post_id, $content ) {
		$res = self::without_link_rel_filters(
			static function () use ( $post_id, $content ) {
				return wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $content ) ), true );
			}
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $res ? true : new WP_Error( 'alcheck_save_failed', __( 'The post could not be saved.', 'commission-radar-affiliate-link-checker' ) );
	}

	/**
	 * Re-sync the post's stored links with its content.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content Content.
	 */
	private static function resync( $post_id, $content ) {
		ALCHECK_Store::sync_post_links( $post_id, ALCHECK_Link_Extractor::extract( $content ) );
	}
}
