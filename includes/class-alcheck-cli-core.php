<?php
/**
 * WP-CLI command logic. Plain static methods taking ($args, $assoc_args) and returning data or WP_Error,
 * so they are testable without WP-CLI. ALCHECK_CLI wraps them for output.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * CLI logic.
 */
class ALCHECK_CLI_Core {

	/**
	 * Scan one batch from the stored cursor, or every post with --all.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags: all, batch (batch size, default 50).
	 * @return array array( posts, cursor ).
	 */
	public static function scan( $args, $assoc ) {
		$size = isset( $assoc['batch'] ) ? max( 1, (int) $assoc['batch'] ) : 50;
		if ( empty( $assoc['all'] ) ) {
			$count = 0;
			$last  = ALCHECK_Scanner::scan_batch( (int) get_option( 'alcheck_scan_cursor', 0 ), $size, $count );
			return array( 'posts' => $count, 'cursor' => $last );
		}
		$total  = 0;
		$cursor = 0;
		while ( true ) {
			$count = 0;
			$last  = ALCHECK_Scanner::scan_batch( $cursor, $size, $count );
			if ( 0 === $last ) {
				break;
			}
			$total += $count;
			$cursor = $last;
		}
		return array( 'posts' => $total, 'cursor' => 0 );
	}

	/**
	 * @param array $args  Positional args.
	 * @param array $assoc Flags: max.
	 * @return array
	 */
	public static function check_local( $args, $assoc ) {
		$c = new ALCHECK_Local_Checker();
		return $c->run( isset( $assoc['max'] ) ? max( 1, (int) $assoc['max'] ) : 100, null, null, ! empty( $assoc['force'] ) );
	}

	/**
	 * @param array $args  Positional args.
	 * @param array $assoc Flags: max-calls.
	 * @return array
	 */
	public static function check_amazon( $args, $assoc ) {
		$c = new ALCHECK_Amazon_Checker();
		return $c->run( isset( $assoc['max-calls'] ) ? max( 1, (int) $assoc['max-calls'] ) : 50 );
	}

	/**
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 * @return array|WP_Error
	 */
	public static function sync( $args, $assoc ) {
		return ALCHECK_Cloud_Client::sync();
	}

	/**
	 * Rows with the fields id, post_id, url, kind, status, observed_status, reason.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags: status, per-page (default 1000).
	 * @return array[]
	 */
	public static function list_links( $args, $assoc ) {
		$q = array( 'per_page' => isset( $assoc['per-page'] ) ? max( 1, (int) $assoc['per-page'] ) : 1000 );
		if ( ! empty( $assoc['status'] ) ) {
			$q['status'] = (string) $assoc['status'];
		}
		$out = array();
		foreach ( ALCHECK_Store::list( $q ) as $r ) {
			$out[] = array(
				'id'              => (int) $r['id'],
				'post_id'         => (int) $r['post_id'],
				'url'             => (string) $r['url'],
				'kind'            => (string) $r['kind'],
				'status'          => isset( $r['confirmed_status'] ) ? (string) $r['confirmed_status'] : '',
				'observed_status' => isset( $r['last_observed_status'] ) ? (string) $r['last_observed_status'] : '',
				'reason'          => isset( $r['reason'] ) ? (string) $r['reason'] : '',
			);
		}
		return $out;
	}

	/**
	 * Resolve --user. 0 or missing means the first administrator.
	 *
	 * @param array $assoc Flags.
	 * @return int|WP_Error User ID.
	 */
	private static function user( $assoc ) {
		$id = isset( $assoc['user'] ) ? (int) $assoc['user'] : 0;
		if ( $id > 0 ) {
			return $id;
		}
		$admins = get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) );
		if ( ! $admins ) {
			return new WP_Error( 'alcheck_no_admin', __( 'No administrator user found; pass --user=<id>.', 'commission-radar-affiliate-link-checker' ) );
		}
		return (int) $admins[0];
	}

	/**
	 * Apply a fix. Args: <linkId>; flags: new-url or remove, user.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 * @return array|WP_Error array( fix_id, user ).
	 */
	public static function fix( $args, $assoc ) {
		$has_url = isset( $assoc['new-url'] ) && '' !== (string) $assoc['new-url'];
		$remove  = ! empty( $assoc['remove'] );
		if ( empty( $args[0] ) || $has_url === $remove ) {
			return new WP_Error( 'alcheck_bad_args', __( 'Usage: wp alcheck fix <linkId> (--new-url=<url>|--remove) [--user=<id>]', 'commission-radar-affiliate-link-checker' ) );
		}
		$user = self::user( $assoc );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$res = ALCHECK_Fixer::apply( (int) $args[0], $remove ? null : (string) $assoc['new-url'], $user );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'fix_id' => (int) $res, 'user' => $user );
	}

	/**
	 * Undo a fix. Args: <fixId>; flags: user.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 * @return array|WP_Error array( fix_id, user ).
	 */
	public static function undo( $args, $assoc ) {
		if ( empty( $args[0] ) ) {
			return new WP_Error( 'alcheck_bad_args', __( 'Usage: wp alcheck undo <fixId> [--user=<id>]', 'commission-radar-affiliate-link-checker' ) );
		}
		$user = self::user( $assoc );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$res = ALCHECK_Fixer::undo( (int) $args[0], $user );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'fix_id' => (int) $args[0], 'user' => $user );
	}

	/**
	 * Register with the cloud. Requires opt-in first.
	 *
	 * @param array $args  Positional args: email.
	 * @param array $assoc Flags.
	 * @return true|WP_Error
	 */
	public static function connect( $args, $assoc ) {
		return ALCHECK_Cloud_Client::connect( isset( $args[0] ) ? (string) $args[0] : '' );
	}

	/**
	 * Record cloud consent (cloud_opt_in = true) directly in the settings option. For admins and test
	 * setup: running this command is the explicit user action; nothing is sent until `connect`.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 * @return string|WP_Error Disclosure text on success.
	 */
	public static function opt_in( $args, $assoc ) {
		$s = (array) get_option( 'alcheck_settings', array() );
		if ( ! empty( $s['cloud_delete_pending'] ) ) {
			return new WP_Error( 'alcheck_cloud_delete_pending', __( 'A previous cloud deletion is still pending. Disconnect first.', 'commission-radar-affiliate-link-checker' ) );
		}
		$s['cloud_opt_in'] = true;
		update_option( 'alcheck_settings', $s, false );
		return __( "Connecting sends: this site's URL and the email you enter (to register and send digests), the addresses of non-Amazon links in published posts, the IDs and titles of those posts, and the product IDs (ASINs) and stores (marketplaces) of your Amazon links, their status, and the IDs of the posts that contain them; never credentials, product details or post content.", 'commission-radar-affiliate-link-checker' );
	}
}
