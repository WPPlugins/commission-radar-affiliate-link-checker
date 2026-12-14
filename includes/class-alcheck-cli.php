<?php
/**
 * WP-CLI commands. Registered as `wp alcheck` only when WP-CLI is running.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage affiliate link checks.
 */
class ALCHECK_CLI {

	/**
	 * Print a WP_Error as a CLI error (exits), or return the value.
	 *
	 * @param mixed $res Result.
	 * @return mixed
	 */
	private function ok( $res ) {
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_code() );
		}
		return $res;
	}

	/**
	 * Scan posts for links.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Scan every post from the start instead of one batch from the stored cursor.
	 *
	 * [--batch=<n>]
	 * : Posts per batch. Default 50.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function scan( $args, $assoc ) {
		$r = ALCHECK_CLI_Core::scan( $args, $assoc );
		WP_CLI::success( sprintf( 'Scanned %d posts; cursor %d.', $r['posts'], $r['cursor'] ) );
	}

	/**
	 * Check non-Amazon links from this server.
	 *
	 * ## OPTIONS
	 *
	 * [--max=<n>]
	 * : Maximum links to check.
	 *
	 * [--force]
	 * : Run even though local checking has not been started from the admin page.
	 *
	 * @subcommand check-local
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function check_local( $args, $assoc ) {
		$r = ALCHECK_CLI_Core::check_local( $args, $assoc );
		WP_CLI::success( wp_json_encode( $r ) );
	}

	/**
	 * Check Amazon links with the Creators API.
	 *
	 * ## OPTIONS
	 *
	 * [--max-calls=<n>]
	 * : Maximum API calls.
	 *
	 * @subcommand check-amazon
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function check_amazon( $args, $assoc ) {
		$r = ALCHECK_CLI_Core::check_amazon( $args, $assoc );
		WP_CLI::success( wp_json_encode( $r ) );
	}

	/**
	 * Sync with the cloud service (requires opt-in and connection).
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function sync( $args, $assoc ) {
		$r = $this->ok( ALCHECK_CLI_Core::sync( $args, $assoc ) );
		WP_CLI::success( wp_json_encode( $r ) );
	}

	/**
	 * List tracked links.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by status.
	 *
	 * [--per-page=<n>]
	 * : Rows to return. Default 1000.
	 *
	 * [--format=<format>]
	 * : table (default), json, csv, yaml, count, ids.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function list( $args, $assoc ) {
		$rows   = ALCHECK_CLI_Core::list_links( $args, $assoc );
		$format = isset( $assoc['format'] ) ? $assoc['format'] : 'table';
		WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'post_id', 'url', 'kind', 'status', 'observed_status', 'reason' ) );
	}

	/**
	 * Fix a link: replace its URL or remove it.
	 *
	 * ## OPTIONS
	 *
	 * <linkId>
	 * : Link row ID.
	 *
	 * [--new-url=<url>]
	 * : Replacement URL.
	 *
	 * [--remove]
	 * : Remove the link and keep its text.
	 *
	 * [--user=<id>]
	 * : Acting user. Defaults to the first administrator.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function fix( $args, $assoc ) {
		$r = $this->ok( ALCHECK_CLI_Core::fix( $args, $assoc ) );
		WP_CLI::log( 'Acting as user ' . $r['user'] . '.' );
		WP_CLI::success( 'Fix ' . $r['fix_id'] . ' applied.' );
	}

	/**
	 * Undo a fix.
	 *
	 * ## OPTIONS
	 *
	 * <fixId>
	 * : Fix ID.
	 *
	 * [--user=<id>]
	 * : Acting user. Defaults to the first administrator.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function undo( $args, $assoc ) {
		$r = $this->ok( ALCHECK_CLI_Core::undo( $args, $assoc ) );
		WP_CLI::log( 'Acting as user ' . $r['user'] . '.' );
		WP_CLI::success( 'Fix ' . $r['fix_id'] . ' undone.' );
	}

	/**
	 * Register this site with the cloud (run opt-in first).
	 *
	 * ## OPTIONS
	 *
	 * <email>
	 * : Email for digests.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function connect( $args, $assoc ) {
		$this->ok( ALCHECK_CLI_Core::connect( $args, $assoc ) );
		WP_CLI::success( 'Connected.' );
	}

	/**
	 * Turn on the cloud opt-in. Nothing is sent until you run connect.
	 *
	 * @subcommand opt-in
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Flags.
	 */
	public function opt_in( $args, $assoc ) {
		$r = $this->ok( ALCHECK_CLI_Core::opt_in( $args, $assoc ) );
		WP_CLI::log( $r );
		WP_CLI::success( 'Cloud opt-in enabled.' );
	}
}
