<?php
/**
 * Admin page: the top-level "Link Checker" menu.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu, page, notices and the admin-post handlers for link actions.
 */
class ALCHECK_Admin {

	const PAGE = 'alcheck';

	/** Submenu slug of the Settings entry (a URL into the same page). */
	const SETTINGS_SLUG = 'admin.php?page=alcheck&tab=settings';

	/** Transient holding the "need attention" count shown in the menu. */
	const COUNT_TRANSIENT = 'alcheck_attention_count';

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ALCHECK_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_post_alcheck_fix', array( __CLASS__, 'handle_fix' ) );
		add_action( 'admin_post_alcheck_remove', array( __CLASS__, 'handle_remove' ) );
		add_action( 'admin_post_alcheck_ignore', array( __CLASS__, 'handle_ignore' ) );
		add_action( 'admin_post_alcheck_undo', array( __CLASS__, 'handle_undo' ) );
		add_action( 'admin_post_alcheck_check_now', array( __CLASS__, 'handle_check_now' ) );
		add_action( 'admin_post_alcheck_start_checks', array( __CLASS__, 'handle_start_checks' ) );
		add_action( 'admin_post_alcheck_sync_now', array( __CLASS__, 'handle_sync_now' ) );
		add_action( 'admin_post_alcheck_cloud_resend', array( __CLASS__, 'handle_cloud_resend' ) );
		add_action( 'admin_post_alcheck_cloud_alerts', array( __CLASS__, 'handle_cloud_alerts' ) );
	}

	/**
	 * URL of the plugin page.
	 *
	 * @param array $args Extra query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		$base = admin_url( 'admin.php?page=' . self::PAGE );
		return $args ? add_query_arg( $args, $base ) : $base;
	}

	/**
	 * Add the top-level Link Checker menu with Links and Settings entries.
	 */
	public static function menu() {
		$title = __( 'Link Checker', 'commission-radar-affiliate-link-checker' );
		$label = $title;
		$count = self::menu_count();
		if ( $count > 0 ) {
			$label .= ' <span class="awaiting-mod count-' . absint( $count ) . '"><span class="pending-count">' . esc_html( number_format_i18n( $count ) ) . '</span></span>';
		}
		add_menu_page( $title, $label, 'edit_posts', self::PAGE, array( __CLASS__, 'render_page' ), 'dashicons-admin-links', 26 );
		add_submenu_page( self::PAGE, $title, __( 'Links', 'commission-radar-affiliate-link-checker' ), 'edit_posts', self::PAGE, array( __CLASS__, 'render_page' ) );
		add_submenu_page( self::PAGE, __( 'Link Checker settings', 'commission-radar-affiliate-link-checker' ), __( 'Settings', 'commission-radar-affiliate-link-checker' ), 'manage_options', self::SETTINGS_SLUG );
	}

	/**
	 * Links that need attention, for the menu badge. Cached for five minutes; actions on the page clear it.
	 *
	 * @return int
	 */
	private static function menu_count() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return 0;
		}
		$n = get_transient( self::COUNT_TRANSIENT );
		if ( false === $n ) {
			$counts = ALCHECK_Store::summary();
			$n      = isset( $counts['attention'] ) ? (int) $counts['attention'] : 0;
			set_transient( self::COUNT_TRANSIENT, $n, 5 * MINUTE_IN_SECONDS );
		}
		return (int) $n;
	}

	/**
	 * Highlight the Settings submenu entry on the Settings tab.
	 *
	 * @param string|null $submenu_file Current submenu file.
	 * @return string|null
	 */
	public static function submenu_file( $submenu_file ) {
		global $plugin_page;
		if ( self::PAGE === $plugin_page && 'settings' === self::current_tab() ) {
			return self::SETTINGS_SLUG;
		}
		return $submenu_file;
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( current_user_can( 'manage_options' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'commission-radar-affiliate-link-checker' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Load the stylesheet and script on the plugin page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'alcheck-admin', plugins_url( 'assets/admin.css', ALCHECK_PLUGIN_FILE ), array(), ALCHECK_VERSION );
		wp_enqueue_script( 'alcheck-admin', plugins_url( 'assets/admin.js', ALCHECK_PLUGIN_FILE ), array(), ALCHECK_VERSION, true );
	}

	/**
	 * @return string 'settings' for administrators on the Settings tab, otherwise 'links'.
	 */
	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'links'; // phpcs:ignore WordPress.Security.NonceVerification -- read-only tab switch.
		return ( 'settings' === $tab && current_user_can( 'manage_options' ) ) ? 'settings' : 'links';
	}

	/**
	 * @param string|null $marketplace Marketplace host, or null for any region.
	 * @return bool Whether Creators credentials are saved for that marketplace's region (any region when null).
	 *              A marketplace with no region mapping is never blocked on credentials, so it returns true.
	 */
	public static function has_creators_credentials( $marketplace = null ) {
		if ( null !== $marketplace && '' !== $marketplace ) {
			$region = ALCHECK_Amazon_Regions::region_for( $marketplace );
			return null === $region || null !== ALCHECK_Settings::credentials( $region );
		}
		foreach ( ALCHECK_Amazon_Regions::REGIONS as $region ) {
			if ( null !== ALCHECK_Settings::credentials( $region ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Human label for a link row.
	 *
	 * @param array $row       Link row.
	 * @param bool  $has_creds Whether Creators credentials are saved.
	 * @return string
	 */
	public static function status_label( array $row, $has_creds ) {
		$confirmed = isset( $row['confirmed_status'] ) ? (string) $row['confirmed_status'] : '';
		$observed  = isset( $row['last_observed_status'] ) ? (string) $row['last_observed_status'] : '';
		$reason    = isset( $row['reason'] ) ? (string) $row['reason'] : '';
		$amazon    = isset( $row['kind'] ) && 'amazon' === $row['kind'];

		if ( '' !== $confirmed ) {
			return self::status_name( $confirmed );
		}
		if ( $amazon && ( 'no_credentials' === $reason || ( '' === $observed && ! $has_creds ) ) ) {
			return __( 'Not checked – connect Creators API', 'commission-radar-affiliate-link-checker' );
		}
		if ( self::waiting_for_tag( $row, $observed ) ) {
			return ALCHECK_Reasons::label( 'amazon_no_tag' );
		}
		if ( 'blocked' === $observed ) {
			return __( 'Could not check (not an error)', 'commission-radar-affiliate-link-checker' );
		}
		if ( 'unknown' === $observed ) {
			return __( 'Unknown – will retry', 'commission-radar-affiliate-link-checker' );
		}
		if ( '' !== $observed ) {
			/* translators: %s: status name. */
			return sprintf( __( '%s (awaiting a second check)', 'commission-radar-affiliate-link-checker' ), self::status_name( $observed ) );
		}
		return __( 'Not checked yet', 'commission-radar-affiliate-link-checker' );
	}

	/**
	 * Short badge for a link row: array( tone, label ). Tone is danger, warn, ok, info or neutral.
	 * Follows the same order of checks as status_label().
	 *
	 * @param array $row       Link row.
	 * @param bool  $has_creds Whether Creators credentials are saved for the row's region.
	 * @return array{0:string,1:string}
	 */
	public static function status_badge( array $row, $has_creds ) {
		$confirmed = isset( $row['confirmed_status'] ) ? (string) $row['confirmed_status'] : '';
		$observed  = isset( $row['last_observed_status'] ) ? (string) $row['last_observed_status'] : '';
		$reason    = isset( $row['reason'] ) ? (string) $row['reason'] : '';
		$amazon    = isset( $row['kind'] ) && 'amazon' === $row['kind'];
		$bad       = array( 'dead', 'soft_dead', 'unavailable' );

		if ( '' !== $confirmed ) {
			if ( in_array( $confirmed, $bad, true ) ) {
				return array( 'danger', self::status_name( $confirmed ) );
			}
			if ( 'live' === $confirmed ) {
				return array( 'ok', self::status_name( 'live' ) );
			}
			return array( 'neutral', self::status_name( $confirmed ) );
		}
		if ( $amazon && ( 'no_credentials' === $reason || ( '' === $observed && ! $has_creds ) ) ) {
			return array( 'info', __( 'Needs Amazon keys', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( self::waiting_for_tag( $row, $observed ) ) {
			return array( 'info', __( 'Needs tracking ID', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( 'blocked' === $observed ) {
			return array( 'neutral', __( 'Could not check', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( 'unknown' === $observed ) {
			return array( 'neutral', __( 'Will retry', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( in_array( $observed, $bad, true ) ) {
			return array( 'warn', __( 'Checking again', 'commission-radar-affiliate-link-checker' ) );
		}
		if ( 'live' === $observed ) {
			return array( 'ok', self::status_name( 'live' ) );
		}
		return array( 'neutral', __( 'Not checked yet', 'commission-radar-affiliate-link-checker' ) );
	}

	/**
	 * Whether an unchecked Amazon row waits for its store's tracking ID.
	 *
	 * @param array  $row      Link row.
	 * @param string $observed Last observed status.
	 * @return bool
	 */
	private static function waiting_for_tag( array $row, $observed ) {
		return isset( $row['kind'] ) && 'amazon' === $row['kind'] && '' === $observed && ! empty( $row['marketplace'] )
			&& null !== ALCHECK_Amazon_Regions::region_for( (string) $row['marketplace'] ) && '' === ALCHECK_Settings::tag( (string) $row['marketplace'] );
	}

	/**
	 * @param string $status Status value.
	 * @return string
	 */
	private static function status_name( $status ) {
		return ALCHECK_Reasons::status_name( $status );
	}

	/**
	 * View keys with their labels (spec D3).
	 *
	 * @return array<string,string>
	 */
	public static function view_labels() {
		return array(
			'attention'   => __( 'Need attention', 'commission-radar-affiliate-link-checker' ),
			'rechecking'  => __( 'Waiting for a second check', 'commission-radar-affiliate-link-checker' ),
			'cant_check'  => __( 'Could not be checked', 'commission-radar-affiliate-link-checker' ),
			'working'     => __( 'Working', 'commission-radar-affiliate-link-checker' ),
			'not_checked' => __( 'Not checked yet', 'commission-radar-affiliate-link-checker' ),
			'ignored'     => __( 'Ignored', 'commission-radar-affiliate-link-checker' ),
		);
	}

	/**
	 * Map a result code to array( type, message ). Unknown codes get a generic message; raw input is never echoed.
	 *
	 * @param string $code  Code from the query string.
	 * @param int    $count Number for codes that report one.
	 * @return array
	 */
	public static function notice_for( $code, $count = 0 ) {
		$code = sanitize_key( (string) $code );
		if ( preg_match( '/^alcheck_cloud_http_\d+$/', $code ) ) {
			$code = 'alcheck_cloud_http';
		}
		$ok  = 'success';
		$err = 'error';
		$cfg = (array) get_option( 'alcheck_settings', array() );
		$to  = isset( $cfg['cloud_email'] ) ? (string) $cfg['cloud_email'] : '';
		$map = array(
			'ok'                       => array( $ok, __( 'Done.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_settings_saved'       => array( $ok, __( 'Settings saved.', 'commission-radar-affiliate-link-checker' ) ),
			/* translators: %s: email address. */
			'alcheck_connected'            => array( $ok, sprintf( __( 'Connected. We sent a confirmation email to %s. Click the link in it to turn on email alerts.', 'commission-radar-affiliate-link-checker' ), $to ) ),
			'alcheck_disconnected'         => array( $ok, __( 'Disconnected. This site\'s data was deleted from the cloud.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_synced'               => array( $ok, __( 'Synced with the cloud.', 'commission-radar-affiliate-link-checker' ) ),
			/* translators: %s: email address. */
			'alcheck_resent'               => array( $ok, sprintf( __( 'Confirmation email sent to %s.', 'commission-radar-affiliate-link-checker' ), $to ) ),
			'alcheck_alerts_on'            => array( $ok, __( 'Email alerts are on again.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_already_confirmed'    => array( 'info', __( 'Your email is already confirmed.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_resend_too_soon'      => array( 'warning', __( 'A confirmation email was sent a few minutes ago. Check your inbox and spam folder, or try again in 10 minutes.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_preview_expired'      => array( 'warning', __( 'That preview expired. Start the fix again.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_fixed'                => array( $ok, __( 'The link was replaced. You can undo it under Recent fixes.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_removed'              => array( $ok, __( 'The link was removed and its text kept. You can undo it under Recent fixes.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_ignored'              => array( $ok, __( 'The link is now ignored.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_unignored'            => array( $ok, __( 'The link is no longer ignored.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_undone'               => array( $ok, __( 'The fix was undone.', 'commission-radar-affiliate-link-checker' ) ),
			/* translators: %d: number of links. */
			'alcheck_checked'              => array( $ok, sprintf( _n( 'Checked %d link.', 'Checked %d links.', (int) $count, 'commission-radar-affiliate-link-checker' ), (int) $count ) ),
			'alcheck_check_skipped'        => array( 'info', __( 'Nothing was checked here because this site is connected to the cloud, which checks links for you.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_local_disabled'       => array( 'info', __( 'Local checking is off. Use "Start checking links" to turn it on.', 'commission-radar-affiliate-link-checker' ) ),
			/* translators: %d: number of links. */
			'alcheck_check_started'        => array( $ok, sprintf( _n( 'Local checking is on. Checked %d link so far.', 'Local checking is on. Checked %d links so far.', (int) $count, 'commission-radar-affiliate-link-checker' ), (int) $count ) ),
			'alcheck_cloud_delete_pending' => array( 'warning', __( 'Disconnected locally; the cloud copy could not be deleted yet — retry from Settings.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_conflict'             => array( $err, __( 'The post changed since this fix, or the link can no longer be found exactly as recorded. Nothing was changed.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_save_altered'         => array( $err, __( 'WordPress would have altered other parts of the post when saving it, so nothing was changed. Edit the post by hand.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_ambiguous'            => array( $err, __( 'This change could not be made safely undoable, or the post markup was unclear. Nothing was changed; edit the post by hand.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_invalid_url'          => array( $err, __( 'The new URL must be an absolute http or https address.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_no_match'             => array( $err, __( 'No matching link was found in the post. It may have been edited already.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_not_found'            => array( $err, __( 'That link, fix or post no longer exists.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_already_undone'       => array( $err, __( 'This fix was already undone.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_forbidden'            => array( $err, __( 'You are not allowed to do that.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_db_error'             => array( $err, __( 'The change could not be recorded, so it was rolled back.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_save_failed'          => array( $err, __( 'The post could not be saved. Nothing was changed.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_no_opt_in'            => array( $err, __( 'Tick "I agree to send the data described above" first, then connect.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_insecure_url'         => array( $err, __( 'The cloud address must use https.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_cloud_unreachable'    => array( $err, __( 'The cloud service could not be reached. Try again later.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_cloud_bad_response'   => array( $err, __( 'The cloud service sent an unreadable response.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_cloud_http'           => array( $err, __( 'The cloud service returned an error. Try again later.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_not_connected'        => array( $err, __( 'This site is not connected to the cloud.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_already_connected'    => array( $err, __( 'This site is already connected to the cloud.', 'commission-radar-affiliate-link-checker' ) ),
			'alcheck_invalid_email'        => array( $err, __( 'Enter a valid email address.', 'commission-radar-affiliate-link-checker' ) ),
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : array( 'info', __( 'The action finished with an unexpected result.', 'commission-radar-affiliate-link-checker' ) );
	}

	/**
	 * @return string Validated status filter from the query string, or ''.
	 */
	public static function current_status_filter() {
		$s = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $s, array( 'live', 'dead', 'soft_dead', 'unavailable', 'blocked', 'unknown' ), true ) ? $s : '';
	}

	/**
	 * @return string Validated view from the query string (one of ALCHECK_Store::VIEWS), or ''.
	 */
	public static function current_view() {
		if ( ! isset( $_GET['view'] ) || ! is_string( $_GET['view'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '';
		}
		$v = sanitize_key( wp_unslash( $_GET['view'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $v, ALCHECK_Store::VIEWS, true ) ? $v : '';
	}

	/**
	 * Echo the result notice, if any.
	 */
	private static function render_notice() {
		if ( ! isset( $_GET['alcheck_result'] ) || ! is_string( $_GET['alcheck_result'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only notice code, sanitized below.
			return;
		}
		$count = isset( $_GET['alcheck_n'] ) ? absint( wp_unslash( $_GET['alcheck_n'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$n     = self::notice_for( sanitize_key( wp_unslash( $_GET['alcheck_result'] ) ), $count ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only display flag, no state change.
		$type  = in_array( $n[0], array( 'success', 'error', 'warning', 'info' ), true ) ? $n[0] : 'info';
		$extra = 'success' === $type ? ' is-dismissible' : '';
		echo '<div class="notice notice-' . esc_attr( $type . $extra ) . '"><p>' . esc_html( $n[1] ) . '</p></div>';
	}

	/**
	 * Render the page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		$is_admin = current_user_can( 'manage_options' );
		$tab      = self::current_tab();
		?>
		<div class="wrap alcheck">
			<div class="alcheck-header">
				<h1><span class="alcheck-logo" aria-hidden="true"><span class="dashicons dashicons-admin-links"></span></span><?php echo esc_html__( 'Link Checker', 'commission-radar-affiliate-link-checker' ); ?></h1>
			</div>
			<hr class="wp-header-end" />
			<?php self::render_notice(); ?>
			<?php self::render_unconfirmed_notice( $is_admin ); ?>
			<?php self::render_alerts_paused_notice( $is_admin ); ?>
			<?php self::render_amazon_warnings( $is_admin ); ?>
			<nav class="alcheck-tabs" aria-label="<?php echo esc_attr__( 'Link Checker sections', 'commission-radar-affiliate-link-checker' ); ?>">
				<a class="<?php echo 'links' === $tab ? 'is-active' : ''; ?>" href="<?php echo esc_url( self::url() ); ?>"<?php echo 'links' === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html__( 'Links', 'commission-radar-affiliate-link-checker' ); ?></a>
				<?php if ( $is_admin ) : ?>
					<a class="<?php echo 'settings' === $tab ? 'is-active' : ''; ?>" href="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) ); ?>"<?php echo 'settings' === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html__( 'Settings', 'commission-radar-affiliate-link-checker' ); ?></a>
				<?php endif; ?>
			</nav>
			<?php
			if ( 'settings' === $tab ) {
				ALCHECK_Settings::render();
			} else {
				self::render_links_tab();
			}
			?>
		</div>
		<?php
	}

	/**
	 * A small form posting one admin-post action with a nonce and a submit button.
	 *
	 * @param string $action Action (and nonce action).
	 * @param string $label  Button text.
	 * @param string $class  Button classes.
	 * @return string
	 */
	private static function action_form( $action, $label, $class = 'button' ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '" />'
			. wp_nonce_field( $action, '_wpnonce', true, false )
			. '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Warn administrators that email alerts are off until the address is confirmed.
	 *
	 * @param bool $is_admin Whether the user has manage_options.
	 */
	private static function render_unconfirmed_notice( $is_admin ) {
		$s = (array) get_option( 'alcheck_settings', array() );
		if ( ! $is_admin || ! self::cloud_connected() || ! array_key_exists( 'cloud_email_confirmed', $s ) || ! empty( $s['cloud_email_confirmed'] ) ) {
			return;
		}
		$email = isset( $s['cloud_email'] ) ? (string) $s['cloud_email'] : '';
		echo '<div class="notice notice-warning"><p>';
		/* translators: %s: email address. */
		echo esc_html( sprintf( __( 'Email alerts are off until you confirm your email. We sent a link to %s.', 'commission-radar-affiliate-link-checker' ), $email ) );
		echo '</p><p>' . self::action_form( 'alcheck_cloud_resend', __( 'Resend email', 'commission-radar-affiliate-link-checker' ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- action_form() escapes its parts.
	}

	/**
	 * Tell administrators email alerts were turned off (unsubscribe link) and offer to turn them back on.
	 *
	 * @param bool $is_admin Whether the user has manage_options.
	 */
	private static function render_alerts_paused_notice( $is_admin ) {
		$s = (array) get_option( 'alcheck_settings', array() );
		if ( ! $is_admin || ! self::cloud_connected() || empty( $s['cloud_alerts_paused'] ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'You turned off email alerts for this site.', 'commission-radar-affiliate-link-checker' ) . '</p>';
		echo '<p>' . self::action_form( 'alcheck_cloud_alerts', __( 'Turn email alerts back on', 'commission-radar-affiliate-link-checker' ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- action_form() escapes its parts.
	}

	/**
	 * Count cards for every view; they double as the filter (spec D3).
	 *
	 * @param array<string,int> $counts View counts from ALCHECK_Store::summary().
	 * @param int               $total  All links.
	 */
	private static function render_stats( array $counts, $total ) {
		$current = self::current_view();
		$tones   = array(
			'attention'   => 'danger',
			'rechecking'  => 'warn',
			'cant_check'  => 'neutral',
			'working'     => 'ok',
			'not_checked' => 'info',
			'ignored'     => 'neutral',
		);
		$always  = array( 'attention', 'working' );
		echo '<nav class="alcheck-stats" aria-label="' . esc_attr__( 'Filter links', 'commission-radar-affiliate-link-checker' ) . '">';
		self::stat_card( self::url(), $total, __( 'All links', 'commission-radar-affiliate-link-checker' ), 'neutral', '' === $current );
		foreach ( self::view_labels() as $key => $label ) {
			$n = isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0;
			if ( $n > 0 || in_array( $key, $always, true ) || $current === $key ) {
				self::stat_card( self::url( array( 'view' => $key ) ), $n, $label, $tones[ $key ], $current === $key );
			}
		}
		echo '</nav>';
	}

	/**
	 * One count card.
	 *
	 * @param string $href   Link.
	 * @param int    $n      Count.
	 * @param string $label  Label.
	 * @param string $tone   Colour tone.
	 * @param bool   $active Whether this is the current filter.
	 */
	private static function stat_card( $href, $n, $label, $tone, $active ) {
		$class = 'alcheck-stat alcheck-stat--' . $tone . ( $active ? ' is-active' : '' ) . ( $n > 0 ? ' has-items' : '' );
		echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $href ) . '"' . ( $active ? ' aria-current="page"' : '' ) . '>'
			. '<span class="alcheck-stat__count">' . esc_html( number_format_i18n( $n ) ) . '</span>'
			. '<span class="alcheck-stat__label">' . esc_html( $label ) . '</span></a>';
	}

	/**
	 * How links are checked: cloud status, local checking, or the get-started choice.
	 *
	 * @param int $total Number of links found.
	 */
	private static function render_checking( $total ) {
		if ( self::cloud_connected() ) {
			self::render_cloud_status();
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! ALCHECK_Local_Checker::enabled() ) {
			self::render_get_started( $total );
			return;
		}
		echo '<div class="alcheck-statusbar"><p><span class="alcheck-pulse" aria-hidden="true"></span><span>'
			. esc_html__( 'Links are checked from this server, a batch every hour.', 'commission-radar-affiliate-link-checker' )
			. ' <span class="description">' . esc_html__( 'Checks one batch of non-Amazon links from this site.', 'commission-radar-affiliate-link-checker' ) . '</span></span></p>';
		echo self::action_form( 'alcheck_check_now', __( 'Check now', 'commission-radar-affiliate-link-checker' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- action_form() escapes its parts.
		echo '</div>';
	}

	/**
	 * First run: choose between the cloud (email alerts) and checking from this server.
	 *
	 * @param int $total Number of links found.
	 */
	private static function render_get_started( $total ) {
		echo '<section class="alcheck-panel" aria-labelledby="alcheck-start-title"><div class="alcheck-panel__head"><div>';
		echo '<h2 id="alcheck-start-title">' . esc_html__( 'Start checking your links', 'commission-radar-affiliate-link-checker' ) . '</h2>';
		echo '<p class="alcheck-panel__desc">';
		if ( $total > 0 ) {
			/* translators: %s: number of links. */
			echo esc_html( sprintf( _n( 'We found %s link in your posts. Choose how to check it. You can change this any time.', 'We found %s links in your posts. Choose how to check them. You can change this any time.', $total, 'commission-radar-affiliate-link-checker' ), number_format_i18n( $total ) ) );
		} else {
			echo esc_html__( 'Choose how to check the links in your posts. You can change this any time.', 'commission-radar-affiliate-link-checker' );
		}
		echo '</p></div></div><div class="alcheck-start">';

		echo '<div class="alcheck-choice"><span class="alcheck-tag alcheck-tag--accent">' . esc_html__( 'Recommended', 'commission-radar-affiliate-link-checker' ) . '</span>';
		echo '<h3>' . esc_html__( 'Daily email alerts', 'commission-radar-affiliate-link-checker' ) . '</h3>';
		echo '<p>' . esc_html__( 'Our free cloud service checks your links every day from its own servers and emails you when something breaks. Nothing extra runs on your server.', 'commission-radar-affiliate-link-checker' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) . '#alcheck-cloud' ) . '">' . esc_html__( 'Set up email alerts', 'commission-radar-affiliate-link-checker' ) . '</a></p></div>';

		echo '<div class="alcheck-choice"><h3>' . esc_html__( 'Check from this server', 'commission-radar-affiliate-link-checker' ) . '</h3>';
		echo '<p>' . esc_html__( 'Links are not being checked yet. Once started, this plugin requests each external link in your posts, and that site\'s robots.txt, from your server, with a user agent that contains your site URL. You can turn it off under Settings.', 'commission-radar-affiliate-link-checker' ) . '</p>';
		echo self::action_form( 'alcheck_start_checks', __( 'Start checking links', 'commission-radar-affiliate-link-checker' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- action_form() escapes its parts.
		echo '</div></div></section>';
	}

	/**
	 * Cloud status bar and Sync now button.
	 */
	private static function render_cloud_status() {
		$st    = ALCHECK_Cloud_Client::sync_status();
		$error = ! empty( $st['last_error'] );
		echo '<div class="alcheck-statusbar' . ( $error ? ' alcheck-statusbar--error' : '' ) . '"><p><span class="alcheck-pulse' . ( $error ? ' alcheck-pulse--error' : '' ) . '" aria-hidden="true"></span><span>';
		if ( $error ) {
			/* translators: %s: error message. */
			echo esc_html( sprintf( __( 'Last sync failed: %s', 'commission-radar-affiliate-link-checker' ), self::notice_for( $st['last_error'] )[1] ) );
		} elseif ( ! empty( $st['last_sync_at'] ) ) {
			/* translators: %s: time since the last sync, such as "5 mins". */
			echo esc_html( sprintf( __( 'Links are checked by the cloud. Last sync: %s ago.', 'commission-radar-affiliate-link-checker' ), human_time_diff( (int) $st['last_sync_at'] ) ) );
		} else {
			echo esc_html__( 'Links are checked by the cloud. Not synced yet.', 'commission-radar-affiliate-link-checker' );
		}
		echo '</span></p>';
		if ( current_user_can( 'manage_options' ) ) {
			echo self::action_form( 'alcheck_sync_now', __( 'Sync now', 'commission-radar-affiliate-link-checker' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- action_form() escapes its parts.
		}
		echo '</div>';
	}

	/**
	 * Tell administrators that Amazon links exist but no Amazon keys are saved.
	 */
	private static function render_amazon_tip() {
		if ( ! current_user_can( 'manage_options' ) || self::has_creators_credentials() || ! ALCHECK_Store::amazon_marketplaces() ) {
			return;
		}
		echo '<div class="alcheck-tip"><span class="dashicons dashicons-cart" aria-hidden="true"></span><p>'
			. esc_html__( 'Your posts link to Amazon. Add your Amazon Creators API keys to see when those products go out of stock or disappear.', 'commission-radar-affiliate-link-checker' )
			. ' <a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) . '#alcheck-amazon' ) . '">' . esc_html__( 'Add Amazon keys', 'commission-radar-affiliate-link-checker' ) . '</a></p></div>';
	}

	/**
	 * Preview token from the query string (letters and digits only), or ''.
	 *
	 * @return string
	 */
	private static function preview_token() {
		if ( ! isset( $_GET['alcheck_preview'] ) || ! is_string( $_GET['alcheck_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '';
		}
		return substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['alcheck_preview'] ) ), 0, 64 ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	}

	/**
	 * Render the pending fix preview above the table (spec D8).
	 */
	private static function render_preview() {
		$token = self::preview_token();
		if ( '' === $token ) {
			return;
		}
		$p = get_transient( 'alcheck_preview_' . get_current_user_id() . '_' . $token );
		if ( ! is_array( $p ) || empty( $p['action'] ) || empty( $p['link_id'] ) ) {
			$n = self::notice_for( 'alcheck_preview_expired' );
			echo '<div class="notice notice-' . esc_attr( $n[0] ) . '"><p>' . esc_html( $n[1] ) . '</p></div>';
			return;
		}
		$action = 'alcheck_remove' === $p['action'] ? 'alcheck_remove' : 'alcheck_fix';
		$new    = isset( $p['new_url'] ) && is_string( $p['new_url'] ) && 'alcheck_fix' === $action ? $p['new_url'] : null;
		$id     = (int) $p['link_id'];
		$title  = isset( $p['post_title'] ) ? (string) $p['post_title'] : '';
		$title  = '' === $title ? '#' . (int) $p['post_id'] : $title;
		$anchor = isset( $p['anchor_text'] ) ? (string) $p['anchor_text'] : '';
		$old    = isset( $p['old_url'] ) ? (string) $p['old_url'] : '';
		if ( null !== $new ) {
			/* translators: 1: post title, 2: link text, 3: new URL, 4: old URL. */
			$sentence = sprintf( __( 'In “%1$s”, the link “%2$s” will point to %3$s instead of %4$s.', 'commission-radar-affiliate-link-checker' ), $title, $anchor, $new, $old );
		} else {
			/* translators: 1: post title, 2: link text. */
			$sentence = sprintf( __( 'In “%1$s”, the link “%2$s” will be removed. Its text stays.', 'commission-radar-affiliate-link-checker' ), $title, $anchor );
		}
		echo '<section class="alcheck-panel alcheck-preview" aria-labelledby="alcheck-preview-title"><div class="alcheck-panel__head"><div>';
		echo '<h2 id="alcheck-preview-title">' . esc_html__( 'Check this change before it is saved', 'commission-radar-affiliate-link-checker' ) . '</h2>';
		echo '<p class="alcheck-panel__desc">' . esc_html__( 'Nothing has changed yet. After you confirm, you can still undo it under Recent fixes.', 'commission-radar-affiliate-link-checker' ) . '</p>';
		echo '</div></div>';
		echo '<p class="alcheck-preview__sentence">' . esc_html( $sentence ) . '</p>';
		echo '<dl class="alcheck-change"><dt>' . esc_html__( 'Now', 'commission-radar-affiliate-link-checker' ) . '</dt><dd class="alcheck-change__old">' . esc_html( $old ) . '</dd>';
		echo '<dt>' . esc_html__( 'After', 'commission-radar-affiliate-link-checker' ) . '</dt><dd class="alcheck-change__new">' . esc_html( null !== $new ? $new : __( 'No link; the text stays', 'commission-radar-affiliate-link-checker' ) ) . '</dd></dl>';
		echo '<details class="alcheck-diff"><summary>' . esc_html__( 'Show the HTML change', 'commission-radar-affiliate-link-checker' ) . '</summary><div class="alcheck-diff__cols">';
		echo '<div class="alcheck-diff__before"><h3>' . esc_html__( 'Before', 'commission-radar-affiliate-link-checker' ) . '</h3>';
		foreach ( (array) $p['before'] as $b ) {
			echo '<pre>' . esc_html( (string) $b ) . '</pre>';
		}
		echo '</div><div class="alcheck-diff__after"><h3>' . esc_html__( 'After', 'commission-radar-affiliate-link-checker' ) . '</h3>';
		foreach ( (array) $p['after'] as $a ) {
			echo '<pre>' . esc_html( (string) $a ) . '</pre>';
		}
		echo '</div></div></details>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />'
			. '<input type="hidden" name="link_id" value="' . esc_attr( (string) $id ) . '" />'
			. '<input type="hidden" name="confirm" value="1" />'
			. '<input type="hidden" name="alcheck_preview" value="' . esc_attr( $token ) . '" />'
			. ( null !== $new ? '<input type="hidden" name="new_url" value="' . esc_attr( $new ) . '" />' : '' )
			. wp_nonce_field( $action . '_confirm_' . $id . ( null !== $new ? '_' . md5( $new ) : '' ), '_wpnonce', false, false ) // phpcs:ignore WordPress.Security.EscapeOutput
			. '<button type="submit" class="button button-primary">' . esc_html( null !== $new ? __( 'Replace the link', 'commission-radar-affiliate-link-checker' ) : __( 'Remove the link', 'commission-radar-affiliate-link-checker' ) ) . '</button> '
			. '<a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'commission-radar-affiliate-link-checker' ) . '</a></form></section>';
	}

	/**
	 * Amazon problems: one notice listing each region or marketplace problem (spec A4).
	 *
	 * @param bool $is_admin Whether the user has manage_options.
	 */
	private static function render_amazon_warnings( $is_admin ) {
		$state    = (array) get_option( 'alcheck_amazon_state', array() );
		$warnings = array();
		foreach ( ALCHECK_Amazon_Regions::REGIONS as $region ) {
			if ( ALCHECK_Amazon_Checker::problem_active( isset( $state[ $region ] ) ? $state[ $region ] : null ) ) {
				$warnings[] = ALCHECK_Amazon_Regions::title( $region ) . ': ' . ALCHECK_Reasons::label( $state[ $region ]['code'] );
			}
		}
		$tags_state = isset( $state['tags'] ) && is_array( $state['tags'] ) ? $state['tags'] : array();
		foreach ( ALCHECK_Store::amazon_marketplaces() as $marketplace ) {
			if ( null === ALCHECK_Amazon_Regions::region_for( $marketplace ) || ! self::has_creators_credentials( $marketplace ) ) {
				continue;
			}
			$tag = ALCHECK_Settings::tag( $marketplace );
			if ( '' === $tag ) {
				$warnings[] = $marketplace . ': ' . ALCHECK_Reasons::label( 'amazon_no_tag' );
			} elseif ( isset( $tags_state[ $marketplace ] ) && ALCHECK_Amazon_Checker::problem_active( $tags_state[ $marketplace ] ) && isset( $tags_state[ $marketplace ]['tag'] ) && (string) $tags_state[ $marketplace ]['tag'] === $tag ) {
				$warnings[] = $marketplace . ': ' . ALCHECK_Reasons::label( 'amazon_bad_tag' );
			}
		}
		if ( ! $warnings ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Some Amazon links cannot be checked', 'commission-radar-affiliate-link-checker' ) . '</strong></p><ul class="ul-disc">';
		foreach ( $warnings as $warning ) {
			echo '<li>' . esc_html( $warning ) . '</li>';
		}
		echo '</ul>';
		if ( $is_admin ) {
			echo '<p><a class="button" href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) . '#alcheck-amazon' ) . '">' . esc_html__( 'Open Amazon settings', 'commission-radar-affiliate-link-checker' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Links tab: preview, how checking runs, count cards, the table and recent fixes.
	 */
	private static function render_links_tab() {
		$args = array();
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author_id'] = get_current_user_id();
		}
		$counts = ALCHECK_Store::summary( $args );
		$total  = ALCHECK_Store::count( $args );
		if ( empty( $args['author_id'] ) ) {
			set_transient( self::COUNT_TRANSIENT, (int) $counts['attention'], 5 * MINUTE_IN_SECONDS );
		}
		$list = new ALCHECK_List_Table();
		$list->prepare_items();
		$view   = self::current_view();
		$labels = self::view_labels();

		self::render_preview();
		self::render_checking( $total );
		self::render_amazon_tip();
		self::render_stats( $counts, $total );
		echo '<div class="alcheck-table-head"><h2>' . esc_html( '' !== $view ? $labels[ $view ] : __( 'All links', 'commission-radar-affiliate-link-checker' ) ) . '</h2>';
		if ( '' !== $view || '' !== self::current_status_filter() ) {
			echo '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Show all links', 'commission-radar-affiliate-link-checker' ) . '</a>';
		}
		echo '</div>';
		$list->display();
		self::render_recent_fixes();
	}

	/**
	 * Recent fixes with Undo, limited to posts the user can edit. Hidden when there are none.
	 */
	private static function render_recent_fixes() {
		global $wpdb;
		$table = $wpdb->prefix . 'alcheck_fixes';
		if ( current_user_can( 'edit_others_posts' ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, post_id, old_url, new_url, applied_at FROM %i WHERE undone_at IS NULL ORDER BY id DESC LIMIT 50', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT f.id, f.post_id, f.old_url, f.new_url, f.applied_at FROM %i f INNER JOIN %i p ON p.ID = f.post_id WHERE f.undone_at IS NULL AND p.post_author = %d ORDER BY f.id DESC LIMIT 50', $table, $wpdb->posts, get_current_user_id() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		}
		$shown = array();
		foreach ( (array) $rows as $r ) {
			if ( current_user_can( 'edit_post', (int) $r['post_id'] ) ) {
				$shown[] = $r;
			}
			if ( count( $shown ) >= 10 ) {
				break;
			}
		}
		if ( ! $shown ) {
			return;
		}
		echo '<section class="alcheck-panel" id="alcheck-recent-fixes" aria-labelledby="alcheck-fixes-title"><div class="alcheck-panel__head"><div>';
		echo '<h2 id="alcheck-fixes-title">' . esc_html__( 'Recent fixes', 'commission-radar-affiliate-link-checker' ) . '</h2>';
		echo '<p class="alcheck-panel__desc">' . esc_html__( 'Changes made here. Undo puts the old link back exactly as it was.', 'commission-radar-affiliate-link-checker' ) . '</p></div></div>';
		echo '<table class="alcheck-fixes"><thead><tr><th scope="col">' . esc_html__( 'Change', 'commission-radar-affiliate-link-checker' ) . '</th><th scope="col">' . esc_html__( 'Post', 'commission-radar-affiliate-link-checker' ) . '</th><th scope="col">' . esc_html__( 'When', 'commission-radar-affiliate-link-checker' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Undo', 'commission-radar-affiliate-link-checker' ) . '</span></th></tr></thead><tbody>';
		foreach ( $shown as $r ) {
			$id    = (int) $r['id'];
			$title = get_the_title( (int) $r['post_id'] );
			$title = '' === $title ? '#' . (int) $r['post_id'] : $title;
			$edit  = get_edit_post_link( (int) $r['post_id'], 'raw' );
			$what  = '<span class="alcheck-change__old">' . esc_html( (string) $r['old_url'] ) . '</span>';
			$what .= null === $r['new_url']
				? '<span class="description">' . esc_html__( 'Link removed, text kept', 'commission-radar-affiliate-link-checker' ) . '</span>'
				: '<span class="alcheck-change__new">' . esc_html( '→ ' . (string) $r['new_url'] ) . '</span>';
			echo '<tr><td>' . $what . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
			echo '<td>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</td>';
			echo '<td class="alcheck-when">' . self::when( (string) $r['applied_at'] ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- when() escapes.
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="alcheck_undo" /><input type="hidden" name="fix_id" value="' . esc_attr( (string) $id ) . '" />';
			echo wp_nonce_field( 'alcheck_undo_' . $id, '_wpnonce', false, false ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<button type="submit" class="button button-small">' . esc_html__( 'Undo', 'commission-radar-affiliate-link-checker' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></section>';
	}

	/**
	 * "5 mins ago" for a stored UTC time, with the exact local time on hover.
	 *
	 * @param string $gmt Stored UTC datetime (Y-m-d H:i:s).
	 * @return string Escaped HTML.
	 */
	public static function when( $gmt ) {
		$ts = strtotime( $gmt . ' UTC' );
		if ( '' === $gmt || false === $ts ) {
			return '&mdash;';
		}
		/* translators: %s: time span, such as "5 mins". */
		$ago = $ts <= time() ? sprintf( __( '%s ago', 'commission-radar-affiliate-link-checker' ), human_time_diff( $ts ) ) : __( 'just now', 'commission-radar-affiliate-link-checker' );
		return '<time datetime="' . esc_attr( gmdate( 'c', $ts ) ) . '" title="' . esc_attr( get_date_from_gmt( $gmt, 'Y-m-d H:i' ) ) . '">' . esc_html( $ago ) . '</time>';
	}

	/**
	 * Redirect back to the Links tab with a result code.
	 *
	 * @param string $code  Result code.
	 * @param array  $extra Extra query args.
	 */
	private static function back( $code, array $extra = array() ) {
		delete_transient( self::COUNT_TRANSIENT );
		$to = self::url( array_merge( array( 'alcheck_result' => sanitize_key( $code ) ), $extra ) );
		wp_safe_redirect( $to );
		exit;
	}

	/**
	 * @param string $code Error code from a WP_Error.
	 * @param mixed  $res  Result.
	 * @return string
	 */
	private static function code_of( $res, $ok_code ) {
		return is_wp_error( $res ) ? (string) $res->get_error_code() : $ok_code;
	}

	/**
	 * State-changing handlers accept POST only.
	 */
	private static function require_post() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'Invalid request method.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 405 ) );
		}
	}

	/**
	 * Verify the per-link nonce and edit_post on the row's post.
	 *
	 * @param string $action Action prefix.
	 * @param string $suffix Extra nonce suffix for the confirm step.
	 * @return array Link row.
	 */
	private static function link_for( $action, $suffix = '' ) {
		self::require_post();
		$id      = isset( $_POST['link_id'] ) ? absint( wp_unslash( $_POST['link_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$confirm = ! empty( $_POST['confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( $confirm ? $action . '_confirm_' . $id . $suffix : $action . '_' . $id );
		$row = $id ? ALCHECK_Store::get( $id ) : null;
		if ( ! $row ) {
			wp_die( esc_html__( 'Link not found.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $row['post_id'] ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this post.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		return $row;
	}

	/**
	 * Store the before/after preview for the current user and redirect to the Links tab, which renders it.
	 *
	 * @param string      $action  alcheck_fix or alcheck_remove.
	 * @param array       $row     Link row.
	 * @param string|null $new_url New URL or null for removal.
	 */
	private static function show_preview( $action, array $row, $new_url ) {
		$prev = ALCHECK_Fixer::preview( (int) $row['id'], $new_url, get_current_user_id() );
		if ( is_wp_error( $prev ) ) {
			self::back( $prev->get_error_code() );
		}
		$before = array_values( array_map( 'strval', (array) $prev['before'] ) );
		$after  = array_values( array_map( 'strval', (array) $prev['after'] ) );
		$anchor = isset( $before[0] ) ? trim( wp_strip_all_tags( $before[0] ) ) : '';
		$token  = wp_generate_password( 20, false );
		set_transient(
			'alcheck_preview_' . get_current_user_id() . '_' . $token,
			array(
				'action'      => $action,
				'link_id'     => (int) $row['id'],
				'new_url'     => $new_url,
				'post_id'     => (int) $row['post_id'],
				'post_title'  => get_the_title( (int) $row['post_id'] ),
				'anchor_text' => $anchor,
				'old_url'     => (string) $row['url'],
				'before'      => $before,
				'after'       => $after,
			),
			10 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url( array( 'alcheck_preview' => $token ) ) );
		exit;
	}

	/**
	 * Delete the stored preview named by the confirm form (current user's only).
	 */
	private static function forget_preview() {
		if ( ! isset( $_POST['alcheck_preview'] ) || ! is_string( $_POST['alcheck_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$token = substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['alcheck_preview'] ) ), 0, 64 ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $token ) {
			delete_transient( 'alcheck_preview_' . get_current_user_id() . '_' . $token );
		}
	}

	/** Replace a link's URL (preview first, apply on confirm). */
	public static function handle_fix() {
		// The raw value is only hashed for the nonce and compared with its sanitized form; $new is what is used.
		$raw = isset( $_POST['new_url'] ) && is_string( $_POST['new_url'] ) ? trim( wp_unslash( $_POST['new_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above; link_for() verifies the nonce.
		$row = self::link_for( 'alcheck_fix', '_' . md5( $raw ) );
		$new = esc_url_raw( $raw, array( 'http', 'https' ) );
		if ( $new !== $raw ) {
			$new = '';
		}
		if ( '' === $new ) {
			self::back( 'alcheck_invalid_url' );
		}
		if ( empty( $_POST['confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::show_preview( 'alcheck_fix', $row, $new );
		}
		self::forget_preview();
		$res = ALCHECK_Fixer::apply( (int) $row['id'], $new, get_current_user_id() );
		self::back( self::code_of( $res, 'alcheck_fixed' ) );
	}

	/** Remove a link but keep its text (preview first, apply on confirm). */
	public static function handle_remove() {
		$row = self::link_for( 'alcheck_remove' );
		if ( empty( $_POST['confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::show_preview( 'alcheck_remove', $row, null );
		}
		self::forget_preview();
		$res = ALCHECK_Fixer::apply( (int) $row['id'], null, get_current_user_id() );
		self::back( self::code_of( $res, 'alcheck_removed' ) );
	}

	/** Ignore or unignore a link. */
	public static function handle_ignore() {
		$row    = self::link_for( 'alcheck_ignore' );
		$ignore = ! isset( $_POST['ignore'] ) || '0' !== sanitize_text_field( wp_unslash( (string) $_POST['ignore'] ) ); // phpcs:ignore WordPress.Security.NonceVerification -- link_for() verifies the nonce.
		ALCHECK_Store::set_ignored( (int) $row['id'], $ignore );
		self::back( $ignore ? 'alcheck_ignored' : 'alcheck_unignored' );
	}

	/** Undo a fix. */
	public static function handle_undo() {
		global $wpdb;
		self::require_post();
		$id = isset( $_POST['fix_id'] ) ? absint( wp_unslash( $_POST['fix_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'alcheck_undo_' . $id );
		$table = $wpdb->prefix . 'alcheck_fixes';
		$post  = $id ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i WHERE id = %d', $table, $id ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, so no core API applies and caching does not suit these queries
		if ( ! $post ) {
			wp_die( esc_html__( 'Fix not found.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this post.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		$res = ALCHECK_Fixer::undo( $id, get_current_user_id() );
		self::back( self::code_of( $res, 'alcheck_undone' ) );
	}

	/** Run one local-checker batch. */
	public static function handle_check_now() {
		self::require_post();
		check_admin_referer( 'alcheck_check_now' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		$r = ( new ALCHECK_Local_Checker() )->run( 100 );
		if ( ! empty( $r['skipped'] ) ) {
			self::back( 'local_disabled' === $r['skipped'] ? 'alcheck_local_disabled' : 'alcheck_check_skipped' );
		}
		self::back( 'alcheck_checked', array( 'alcheck_n' => (int) $r['checked'] ) );
	}

	/** Owner action: enable local checking and run one batch. */
	public static function handle_start_checks() {
		self::require_post();
		check_admin_referer( 'alcheck_start_checks' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		$s                         = (array) get_option( 'alcheck_settings', array() );
		$s['local_checks_enabled'] = true;
		update_option( 'alcheck_settings', $s, false );
		$r = ( new ALCHECK_Local_Checker() )->run( 100 );
		if ( ! empty( $r['skipped'] ) ) {
			self::back( 'alcheck_check_skipped' );
		}
		self::back( 'alcheck_check_started', array( 'alcheck_n' => (int) $r['checked'] ) );
	}

	/** Administrator action: run a full cloud sync now. */
	public static function handle_sync_now() {
		self::require_post();
		check_admin_referer( 'alcheck_sync_now' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		$res = ALCHECK_Cloud_Client::sync();
		self::back( self::code_of( $res, 'alcheck_synced' ) );
	}

	/** Administrator action: resend the cloud confirmation email. */
	public static function handle_cloud_resend() {
		self::require_post();
		check_admin_referer( 'alcheck_cloud_resend' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		$res = ALCHECK_Cloud_Client::resend_confirmation();
		self::back( self::code_of( $res, 'alcheck_resent' ) );
	}

	/** Administrator action: turn email alerts back on. */
	public static function handle_cloud_alerts() {
		self::require_post();
		check_admin_referer( 'alcheck_cloud_alerts' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
		$res = ALCHECK_Cloud_Client::set_alerts( true );
		self::back( self::code_of( $res, 'alcheck_alerts_on' ) );
	}

	/**
	 * @return bool Whether the cloud connection is active.
	 */
	private static function cloud_connected() {
		$s = (array) get_option( 'alcheck_settings', array() );
		return ! empty( $s['cloud_opt_in'] ) && ! empty( $s['cloud_site_key'] );
	}
}
