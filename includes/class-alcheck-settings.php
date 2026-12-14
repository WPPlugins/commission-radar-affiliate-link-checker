<?php
/**
 * Settings: Amazon Creators credentials per region, tracking IDs per marketplace, and cloud opt-in.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Saves and renders the settings. Secrets are never echoed.
 */
class ALCHECK_Settings {

	const MASK = '********';

	/**
	 * Saved credentials of a region.
	 *
	 * @param string $region na, eu or fe.
	 * @return array|null array( id, secret ), or null when either is missing.
	 */
	public static function credentials( $region ) {
		$s      = (array) get_option( 'alcheck_settings', array() );
		$id     = isset( $s[ 'creators_' . $region . '_id' ] ) ? trim( (string) $s[ 'creators_' . $region . '_id' ] ) : '';
		$secret = isset( $s[ 'creators_' . $region . '_secret' ] ) ? (string) $s[ 'creators_' . $region . '_secret' ] : '';
		if ( ! in_array( $region, ALCHECK_Amazon_Regions::REGIONS, true ) || '' === $id || '' === $secret ) {
			return null;
		}
		return array( 'id' => $id, 'secret' => $secret );
	}

	/**
	 * Saved tracking ID of a marketplace.
	 *
	 * @param string $marketplace Marketplace host.
	 * @return string '' when none.
	 */
	public static function tag( $marketplace ) {
		$s    = (array) get_option( 'alcheck_settings', array() );
		$tags = isset( $s['creators_tags'] ) && is_array( $s['creators_tags'] ) ? $s['creators_tags'] : array();
		return isset( $tags[ $marketplace ] ) ? trim( (string) $tags[ $marketplace ] ) : '';
	}

	/**
	 * Register admin-post handlers.
	 */
	public static function register() {
		add_action( 'admin_post_alcheck_save_settings', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_alcheck_cloud_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_alcheck_cloud_disconnect', array( __CLASS__, 'handle_disconnect' ) );
	}

	/**
	 * Save settings from a form submission.
	 *
	 * @param array $input   Raw form input (unslashed).
	 * @param int   $user_id Acting user.
	 * @return true|WP_Error
	 */
	public static function save( array $input, $user_id ) {
		if ( ! user_can( (int) $user_id, 'manage_options' ) ) {
			return new WP_Error( 'alcheck_forbidden', __( 'You are not allowed to change these settings.', 'commission-radar-affiliate-link-checker' ) );
		}
		$old = (array) get_option( 'alcheck_settings', array() );
		$new = $old;

		$was_in      = ! empty( $old['cloud_opt_in'] );
		$pending     = ! empty( $old['cloud_delete_pending'] );
		$want        = ! empty( $input['cloud_opt_in'] ) && ! $pending;
		$cloud_error = null;
		if ( $was_in && ! $want ) {
			// Withdrawing consent always stops sending; the cloud copy is deleted when possible.
			$res = ALCHECK_Cloud_Client::disconnect();
			if ( is_wp_error( $res ) ) {
				$cloud_error = $res;
			}
			$old = (array) get_option( 'alcheck_settings', array() );
			$new = $old;
		}

		foreach ( ALCHECK_Amazon_Regions::REGIONS as $region ) {
			$id_key  = 'creators_' . $region . '_id';
			$sec_key = 'creators_' . $region . '_secret';
			if ( isset( $input[ $id_key ] ) ) {
				$new[ $id_key ] = sanitize_text_field( (string) $input[ $id_key ] );
			}
			$secret = isset( $input[ $sec_key ] ) ? trim( (string) $input[ $sec_key ] ) : '';
			if ( '' !== $secret && self::MASK !== $secret ) {
				$new[ $sec_key ] = $secret;
			} elseif ( ! empty( $input[ 'clear_creators_' . $region . '_secret' ] ) ) {
				$new[ $sec_key ] = '';
			}
		}

		// Tracking IDs: only marketplaces that are submitted change; unknown marketplaces are ignored.
		$tags = isset( $new['creators_tags'] ) && is_array( $new['creators_tags'] ) ? $new['creators_tags'] : array();
		if ( isset( $input['creators_tags'] ) && is_array( $input['creators_tags'] ) ) {
			foreach ( $input['creators_tags'] as $marketplace => $tag ) {
				if ( ! is_string( $marketplace ) || null === ALCHECK_Amazon_Regions::region_for( $marketplace ) || ! is_scalar( $tag ) ) {
					continue;
				}
				$tag = sanitize_text_field( (string) $tag );
				if ( '' === $tag ) {
					unset( $tags[ $marketplace ] );
				} else {
					$tags[ $marketplace ] = $tag;
				}
			}
		}
		$new['creators_tags'] = $tags;

		if ( array_key_exists( 'local_checks_enabled', $input ) ) {
			$new['local_checks_enabled'] = ! empty( $input['local_checks_enabled'] );
		}
		if ( array_key_exists( 'share_fixes', $input ) ) {
			$new['share_fixes'] = ! empty( $input['share_fixes'] );
		}

		$new['cloud_opt_in'] = $want;
		if ( isset( $input['cloud_email'] ) ) {
			$new['cloud_email'] = sanitize_email( (string) $input['cloud_email'] );
		}
		// cloud_site_id and cloud_site_key are only ever set by ALCHECK_Cloud_Client::connect().

		// A changed or cleared credential pair drops that region's token and its stored problem.
		$state = (array) get_option( 'alcheck_amazon_state', array() );
		$dirty = false;
		foreach ( ALCHECK_Amazon_Regions::REGIONS as $region ) {
			foreach ( array( 'creators_' . $region . '_id', 'creators_' . $region . '_secret' ) as $k ) {
				$a = isset( $old[ $k ] ) ? (string) $old[ $k ] : '';
				$b = isset( $new[ $k ] ) ? (string) $new[ $k ] : '';
				if ( $a !== $b ) {
					delete_transient( ALCHECK_Creators_Client::TOKEN_TRANSIENT_PREFIX . $region );
					if ( isset( $state[ $region ] ) ) {
						unset( $state[ $region ] );
						$dirty = true;
					}
					break;
				}
			}
		}
		// A changed tag drops that marketplace's stored problem.
		$old_tags = isset( $old['creators_tags'] ) && is_array( $old['creators_tags'] ) ? $old['creators_tags'] : array();
		foreach ( array_keys( array_merge( $old_tags, $tags ) ) as $marketplace ) {
			$a = isset( $old_tags[ $marketplace ] ) ? (string) $old_tags[ $marketplace ] : '';
			$b = isset( $tags[ $marketplace ] ) ? (string) $tags[ $marketplace ] : '';
			if ( $a !== $b && isset( $state['tags'][ $marketplace ] ) ) {
				unset( $state['tags'][ $marketplace ] );
				$dirty = true;
			}
		}
		if ( $dirty ) {
			update_option( 'alcheck_amazon_state', $state, false );
		}

		update_option( 'alcheck_settings', $new, false );
		return null === $cloud_error ? true : $cloud_error;
	}

	/**
	 * Echo the settings screen: email alerts (cloud), Amazon product checks, and checking from this server.
	 */
	public static function render() {
		$s          = (array) get_option( 'alcheck_settings', array() );
		$opted      = ! empty( $s['cloud_opt_in'] );
		$pending    = ! empty( $s['cloud_delete_pending'] );
		$connected  = $opted && ! empty( $s['cloud_site_id'] ) && ! empty( $s['cloud_site_key'] );
		$confirming = isset( $_GET['confirm_disconnect'] ) && is_string( $_GET['confirm_disconnect'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['confirm_disconnect'] ) ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only display flag, no state change.
		$action     = admin_url( 'admin-post.php' );
		?>
		<div class="alcheck-settings">
			<form method="post" action="<?php echo esc_url( $action ); ?>" id="alcheck-settings-form">
				<input type="hidden" name="action" value="alcheck_save_settings" />
				<?php self::render_cloud_section( $s, $opted, $pending, $connected, $confirming ); ?>
				<?php self::render_amazon_section( $s ); ?>
				<?php self::render_local_section( $s, $connected ); ?>
				<div class="alcheck-savebar">
					<?php wp_nonce_field( 'alcheck_save_settings' ); ?>
					<?php submit_button( __( 'Save settings', 'commission-radar-affiliate-link-checker' ), 'primary', 'submit', false ); ?>
				</div>
			</form>
			<?php if ( $pending || ( $connected && $confirming ) ) : ?>
				<form method="post" action="<?php echo esc_url( $action ); ?>" id="alcheck-disconnect-form">
					<input type="hidden" name="action" value="alcheck_cloud_disconnect" />
					<?php wp_nonce_field( 'alcheck_cloud_disconnect_confirm' ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Email alerts: connect in one step, see the state, or disconnect.
	 *
	 * @param array $s          Settings.
	 * @param bool  $opted      Opted in.
	 * @param bool  $pending    Cloud delete pending.
	 * @param bool  $connected  Connected.
	 * @param bool  $confirming Disconnect confirmation step.
	 */
	private static function render_cloud_section( array $s, $opted, $pending, $connected, $confirming ) {
		$email     = isset( $s['cloud_email'] ) ? (string) $s['cloud_email'] : '';
		$confirmed = ! array_key_exists( 'cloud_email_confirmed', $s ) || ! empty( $s['cloud_email_confirmed'] );
		if ( $pending ) {
			$pill = array( 'danger', __( 'Deleting cloud data', 'commission-radar-affiliate-link-checker' ) );
		} elseif ( $connected && ! empty( $s['cloud_alerts_paused'] ) ) {
			$pill = array( 'warn', __( 'Paused', 'commission-radar-affiliate-link-checker' ) );
		} elseif ( $connected && ! $confirmed ) {
			$pill = array( 'warn', __( 'Confirm your email', 'commission-radar-affiliate-link-checker' ) );
		} elseif ( $connected ) {
			$pill = array( 'ok', __( 'On', 'commission-radar-affiliate-link-checker' ) );
		} else {
			$pill = array( 'neutral', __( 'Off', 'commission-radar-affiliate-link-checker' ) );
		}
		$disclosure = __( 'Connecting sends the following to the Commission Radar cloud:', 'commission-radar-affiliate-link-checker' ) . ' '
			. __( "this site's URL and its admin address (used for links in emails), the email you enter (to register and send digests), the addresses of non-Amazon links in published posts, the IDs and titles of those posts, and the product IDs (ASINs) and stores (marketplaces) of your Amazon links, their status, and the IDs of the posts that contain them; never credentials, product details or post content.", 'commission-radar-affiliate-link-checker' ) . ' '
			. __( 'Check results are kept without your site, email or post details, also after you disconnect.', 'commission-radar-affiliate-link-checker' );
		// Sharing fixes is a separate choice, off until the admin ticks it.
		$share      = ! empty( $s['share_fixes'] );
		$share_help = __( 'Optional. Sends the links you fix here (the old and the new address, the reason the old one failed, and when) to improve checks and suggestions for everyone. Never post content, titles or who made the fix. Fix records are kept without your site, email or post details, also after you disconnect.', 'commission-radar-affiliate-link-checker' );
		$settings_url = ALCHECK_Admin::url( array( 'tab' => 'settings' ) );
		?>
		<section class="alcheck-panel" id="alcheck-cloud" aria-labelledby="alcheck-cloud-title">
			<div class="alcheck-panel__head">
				<div>
					<h2 id="alcheck-cloud-title"><?php echo esc_html__( 'Email alerts', 'commission-radar-affiliate-link-checker' ); ?></h2>
					<p class="alcheck-panel__desc"><?php echo esc_html__( 'Our free cloud service checks your links every day from its own servers and emails you a short list when something breaks.', 'commission-radar-affiliate-link-checker' ); ?></p>
				</div>
				<span class="alcheck-pill alcheck-pill--<?php echo esc_attr( $pill[0] ); ?>"><?php echo esc_html( $pill[1] ); ?></span>
			</div>

			<?php if ( $pending ) : ?>
				<p><?php echo esc_html__( 'Sending is off, but the cloud copy has not been deleted yet.', 'commission-radar-affiliate-link-checker' ); ?></p>
				<p><button type="submit" form="alcheck-disconnect-form" class="button"><?php echo esc_html__( 'Retry deleting cloud data', 'commission-radar-affiliate-link-checker' ); ?></button></p>
			<?php elseif ( $connected ) : ?>
				<input type="hidden" name="cloud_opt_in" value="1" />
				<div class="alcheck-field">
					<label for="alcheck-email"><?php echo esc_html__( 'Send alerts to', 'commission-radar-affiliate-link-checker' ); ?></label>
					<div><input type="email" id="alcheck-email" name="cloud_email" value="<?php echo esc_attr( $email ); ?>" /></div>
				</div>
				<div class="alcheck-field">
					<span class="alcheck-field__label"><?php echo esc_html__( 'Share fixes', 'commission-radar-affiliate-link-checker' ); ?></span>
					<div>
						<input type="hidden" name="share_fixes" value="0" />
						<label class="alcheck-field__check"><input type="checkbox" name="share_fixes" value="1" <?php checked( $share ); ?> /> <?php echo esc_html__( 'Share the links I fix (old and new address) to improve checks and suggestions.', 'commission-radar-affiliate-link-checker' ); ?></label>
						<p class="description"><?php echo esc_html( $share_help ); ?></p>
					</div>
				</div>
				<p class="alcheck-fine"><?php echo esc_html( $disclosure ); ?></p>
				<?php if ( $confirming ) : ?>
					<div class="alcheck-danger-zone" role="alert">
						<p><?php echo esc_html__( 'This deletes this site\'s data from the cloud and stops email alerts. Your posts are not changed.', 'commission-radar-affiliate-link-checker' ); ?></p>
						<button type="submit" form="alcheck-disconnect-form" class="button alcheck-button-danger"><?php echo esc_html__( 'Disconnect and delete', 'commission-radar-affiliate-link-checker' ); ?></button>
						<a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php echo esc_html__( 'Cancel', 'commission-radar-affiliate-link-checker' ); ?></a>
					</div>
				<?php else : ?>
					<div class="alcheck-panel__foot">
						<a class="button-link alcheck-danger-link" href="<?php echo esc_url( add_query_arg( 'confirm_disconnect', '1', $settings_url ) . '#alcheck-cloud' ); ?>"><?php echo esc_html__( 'Disconnect and delete cloud data', 'commission-radar-affiliate-link-checker' ); ?></a>
					</div>
				<?php endif; ?>
			<?php else : ?>
				<div class="alcheck-field">
					<label for="alcheck-email"><?php echo esc_html__( 'Send alerts to', 'commission-radar-affiliate-link-checker' ); ?></label>
					<div><input type="email" id="alcheck-email" name="cloud_email" value="<?php echo esc_attr( $email ); ?>" placeholder="<?php echo esc_attr__( 'you@example.com', 'commission-radar-affiliate-link-checker' ); ?>" /></div>
				</div>
				<div class="alcheck-field">
					<span class="alcheck-field__label"><?php echo esc_html__( 'Your consent', 'commission-radar-affiliate-link-checker' ); ?></span>
					<div>
						<p class="alcheck-fine alcheck-fine--first"><?php echo esc_html( $disclosure ); ?></p>
						<label class="alcheck-field__check"><input type="checkbox" name="cloud_opt_in" value="1" <?php checked( $opted ); ?> /> <?php echo esc_html__( 'I agree to send the data described above.', 'commission-radar-affiliate-link-checker' ); ?></label>
					</div>
				</div>
				<div class="alcheck-field">
					<span class="alcheck-field__label"><?php echo esc_html__( 'Share fixes', 'commission-radar-affiliate-link-checker' ); ?></span>
					<div>
						<input type="hidden" name="share_fixes" value="0" />
						<label class="alcheck-field__check"><input type="checkbox" name="share_fixes" value="1" <?php checked( $share ); ?> /> <?php echo esc_html__( 'Also share the links I fix (old and new address) to improve checks and suggestions.', 'commission-radar-affiliate-link-checker' ); ?></label>
						<p class="description"><?php echo esc_html( $share_help ); ?></p>
					</div>
				</div>
				<div class="alcheck-panel__foot">
					<button type="submit" name="alcheck_connect" value="1" class="button button-primary"><?php echo esc_html__( 'Connect and turn on alerts', 'commission-radar-affiliate-link-checker' ); ?></button>
					<span class="description"><?php echo esc_html__( "Free. You can disconnect any time, and your site's data is deleted.", 'commission-radar-affiliate-link-checker' ); ?></span>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Amazon product checks: one block per region with its tracking IDs; regions not in use are folded away.
	 *
	 * @param array $s Settings.
	 */
	private static function render_amazon_section( array $s ) {
		$tags      = isset( $s['creators_tags'] ) && is_array( $s['creators_tags'] ) ? $s['creators_tags'] : array();
		$suggested = ALCHECK_Store::suggested_tags();
		$present   = array_values( array_filter( ALCHECK_Store::amazon_marketplaces(), array( 'ALCHECK_Amazon_Regions', 'region_for' ) ) );
		$state     = (array) get_option( 'alcheck_amazon_state', array() );
		$by_region = array_fill_keys( ALCHECK_Amazon_Regions::REGIONS, array() );
		foreach ( $present as $marketplace ) {
			$by_region[ ALCHECK_Amazon_Regions::region_for( $marketplace ) ][] = $marketplace;
		}
		$main = array();
		$rest = array();
		$keys = 0;
		foreach ( ALCHECK_Amazon_Regions::REGIONS as $region ) {
			$has = null !== self::credentials( $region );
			$keys += $has ? 1 : 0;
			if ( $has || $by_region[ $region ] ) {
				$main[] = $region;
			} else {
				$rest[] = $region;
			}
		}
		if ( ! $main ) {
			$main = array( 'na' );
			$rest = array_values( array_diff( $rest, $main ) );
		}
		?>
		<section class="alcheck-panel" id="alcheck-amazon" aria-labelledby="alcheck-amazon-title">
			<div class="alcheck-panel__head">
				<div>
					<h2 id="alcheck-amazon-title"><?php echo esc_html__( 'Amazon product checks', 'commission-radar-affiliate-link-checker' ); ?></h2>
					<p class="alcheck-panel__desc"><?php echo esc_html__( 'See when Amazon products you link to go out of stock or disappear. Checks use your own Amazon Creators API keys, which stay on this site.', 'commission-radar-affiliate-link-checker' ); ?></p>
				</div>
				<?php if ( $keys > 0 ) : ?>
					<span class="alcheck-pill alcheck-pill--ok">
						<?php
						/* translators: %d: number of Amazon regions with saved keys. */
						echo esc_html( sprintf( _n( '%d region connected', '%d regions connected', $keys, 'commission-radar-affiliate-link-checker' ), $keys ) );
						?>
					</span>
				<?php else : ?>
					<span class="alcheck-pill"><?php echo esc_html__( 'Not set up', 'commission-radar-affiliate-link-checker' ); ?></span>
				<?php endif; ?>
			</div>
			<details class="alcheck-more"<?php echo 0 === $keys ? ' open' : ''; ?>>
				<summary><?php echo esc_html__( 'How to get your keys', 'commission-radar-affiliate-link-checker' ); ?></summary>
				<ol class="alcheck-steps">
					<li><?php echo esc_html__( 'Sign in to Amazon Associates Central with the main account of your store.', 'commission-radar-affiliate-link-checker' ); ?></li>
					<li><?php echo esc_html__( 'Open Tools, then Creators API, and create a credential for each region you earn in.', 'commission-radar-affiliate-link-checker' ); ?></li>
					<li><?php echo esc_html__( 'Paste the Credential ID and secret below, add your tracking ID for each store, and save.', 'commission-radar-affiliate-link-checker' ); ?></li>
					<li><?php echo esc_html__( 'Amazon only gives API access to accounts with at least 10 qualifying sales in the last 30 days.', 'commission-radar-affiliate-link-checker' ); ?></li>
				</ol>
			</details>
			<?php
			foreach ( $main as $region ) {
				self::render_region( $s, $region, $by_region[ $region ], $tags, $suggested, $state );
			}
			if ( ! $present ) {
				echo '<p class="description">' . esc_html__( 'Tracking ID fields appear here for each Amazon store your posts link to, once the site has been scanned.', 'commission-radar-affiliate-link-checker' ) . '</p>';
			}
			?>
			<?php if ( $rest ) : ?>
				<details class="alcheck-more">
					<summary><?php echo esc_html__( 'Other Amazon regions', 'commission-radar-affiliate-link-checker' ); ?></summary>
					<?php
					foreach ( $rest as $region ) {
						self::render_region( $s, $region, $by_region[ $region ], $tags, $suggested, $state );
					}
					?>
				</details>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * One Amazon region: credential pair, its state, and tracking IDs for its stores found in the links.
	 *
	 * @param array    $s            Settings.
	 * @param string   $region       na, eu or fe.
	 * @param string[] $marketplaces Marketplaces of this region found in links.
	 * @param array    $tags         Saved tags.
	 * @param array    $suggested    Suggested tags.
	 * @param array    $state        alcheck_amazon_state.
	 */
	private static function render_region( array $s, $region, array $marketplaces, array $tags, array $suggested, array $state ) {
		$rid     = isset( $s[ 'creators_' . $region . '_id' ] ) ? (string) $s[ 'creators_' . $region . '_id' ] : '';
		$has_sec = ! empty( $s[ 'creators_' . $region . '_secret' ] );
		if ( ALCHECK_Amazon_Checker::problem_active( isset( $state[ $region ] ) ? $state[ $region ] : null ) ) {
			$pill = array( 'danger', ALCHECK_Reasons::label( $state[ $region ]['code'] ) );
		} elseif ( null !== self::credentials( $region ) ) {
			$pill = array( 'ok', __( 'Keys saved', 'commission-radar-affiliate-link-checker' ) );
		} else {
			$pill = array( 'neutral', __( 'No keys yet', 'commission-radar-affiliate-link-checker' ) );
		}
		$tags_state = isset( $state['tags'] ) && is_array( $state['tags'] ) ? $state['tags'] : array();
		?>
		<div class="alcheck-region">
			<div class="alcheck-region__head">
				<h3><?php echo esc_html( ALCHECK_Amazon_Regions::title( $region ) ); ?></h3>
				<span class="alcheck-pill alcheck-pill--<?php echo esc_attr( $pill[0] ); ?>"><?php echo esc_html( $pill[1] ); ?></span>
			</div>
			<div class="alcheck-field">
				<label for="alcheck-<?php echo esc_attr( $region ); ?>-id"><?php echo esc_html__( 'Credential ID', 'commission-radar-affiliate-link-checker' ); ?></label>
				<div><input type="text" id="alcheck-<?php echo esc_attr( $region ); ?>-id" name="creators_<?php echo esc_attr( $region ); ?>_id" value="<?php echo esc_attr( $rid ); ?>" autocomplete="off" spellcheck="false" /></div>
			</div>
			<div class="alcheck-field">
				<label for="alcheck-<?php echo esc_attr( $region ); ?>-secret"><?php echo esc_html__( 'Credential secret', 'commission-radar-affiliate-link-checker' ); ?></label>
				<div>
					<input type="password" id="alcheck-<?php echo esc_attr( $region ); ?>-secret" name="creators_<?php echo esc_attr( $region ); ?>_secret" value="" placeholder="<?php echo esc_attr( $has_sec ? self::MASK : '' ); ?>" autocomplete="new-password" />
					<?php if ( $has_sec ) : ?>
						<p class="description"><?php echo esc_html__( 'Saved. Leave blank to keep the saved secret.', 'commission-radar-affiliate-link-checker' ); ?></p>
						<label class="alcheck-field__check"><input type="checkbox" name="clear_creators_<?php echo esc_attr( $region ); ?>_secret" value="1" /> <?php echo esc_html__( 'Remove the saved secret', 'commission-radar-affiliate-link-checker' ); ?></label>
					<?php endif; ?>
				</div>
			</div>
			<?php if ( $marketplaces ) : ?>
				<div class="alcheck-region__tags">
					<h4><?php echo esc_html__( 'Tracking IDs', 'commission-radar-affiliate-link-checker' ); ?></h4>
					<p class="description"><?php echo esc_html__( 'Your Associates tracking ID for each Amazon store your posts link to.', 'commission-radar-affiliate-link-checker' ); ?></p>
					<?php foreach ( $marketplaces as $marketplace ) : ?>
						<?php
						$saved = isset( $tags[ $marketplace ] ) ? (string) $tags[ $marketplace ] : '';
						$fid   = 'alcheck-tag-' . $marketplace;
						$bad   = '' !== $saved && isset( $tags_state[ $marketplace ]['tag'] ) && (string) $tags_state[ $marketplace ]['tag'] === $saved && ALCHECK_Amazon_Checker::problem_active( $tags_state[ $marketplace ] );
						?>
						<div class="alcheck-field">
							<label for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $marketplace ); ?></label>
							<div>
								<input type="text" id="<?php echo esc_attr( $fid ); ?>" name="creators_tags[<?php echo esc_attr( $marketplace ); ?>]" value="<?php echo esc_attr( $saved ); ?>" autocomplete="off" spellcheck="false" />
								<?php if ( $bad ) : ?>
									<p class="description alcheck-error-text"><?php echo esc_html( ALCHECK_Reasons::label( 'amazon_bad_tag' ) ); ?></p>
								<?php endif; ?>
								<?php if ( '' === $saved && isset( $suggested[ $marketplace ] ) ) : ?>
									<div class="alcheck-suggest">
										<span class="description">
											<?php
											/* translators: %s: tracking ID found in the site's links. */
											echo esc_html( sprintf( __( 'Found in your links: %s', 'commission-radar-affiliate-link-checker' ), $suggested[ $marketplace ] ) );
											?>
										</span>
										<button type="button" class="button button-small" data-alcheck-fill="<?php echo esc_attr( $fid ); ?>" data-alcheck-value="<?php echo esc_attr( $suggested[ $marketplace ] ); ?>"><?php echo esc_html__( 'Use this', 'commission-radar-affiliate-link-checker' ); ?></button>
									</div>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Checking from this server (non-Amazon links).
	 *
	 * @param array $s         Settings.
	 * @param bool  $connected Connected to the cloud.
	 */
	private static function render_local_section( array $s, $connected ) {
		$on = ! empty( $s['local_checks_enabled'] );
		if ( $connected ) {
			$pill = array( 'neutral', __( 'Not used', 'commission-radar-affiliate-link-checker' ) );
		} else {
			$pill = $on ? array( 'ok', __( 'On', 'commission-radar-affiliate-link-checker' ) ) : array( 'neutral', __( 'Off', 'commission-radar-affiliate-link-checker' ) );
		}
		?>
		<section class="alcheck-panel" id="alcheck-local" aria-labelledby="alcheck-local-title">
			<div class="alcheck-panel__head">
				<div>
					<h2 id="alcheck-local-title"><?php echo esc_html__( 'Checking from this server', 'commission-radar-affiliate-link-checker' ); ?></h2>
					<p class="alcheck-panel__desc"><?php echo esc_html__( 'Without the cloud, this site can check its own non-Amazon links, a batch every hour. These are basic checks (missing pages, removed pages, domains that no longer exist), with no email alerts. The cloud also catches products that are out of stock or discontinued at the store, pages that say "not found", parked domains, redirects to the homepage and bot checks.', 'commission-radar-affiliate-link-checker' ); ?></p>
				</div>
				<span class="alcheck-pill alcheck-pill--<?php echo esc_attr( $pill[0] ); ?>"><?php echo esc_html( $pill[1] ); ?></span>
			</div>
			<div class="alcheck-field">
				<span class="alcheck-field__label"><?php echo esc_html__( 'Local checking', 'commission-radar-affiliate-link-checker' ); ?></span>
				<div>
					<input type="hidden" name="local_checks_enabled" value="0" />
					<label class="alcheck-field__check"><input type="checkbox" name="local_checks_enabled" value="1" <?php checked( $on ); ?> /> <?php echo esc_html__( 'Check non-Amazon links from this server.', 'commission-radar-affiliate-link-checker' ); ?></label>
					<p class="description"><?php echo esc_html__( 'When on, this plugin requests each external link in your posts, and that site\'s robots.txt, from your server. Requests use a user agent that contains your site URL. Untick to stop.', 'commission-radar-affiliate-link-checker' ); ?></p>
					<?php if ( $connected ) : ?>
						<p class="description"><strong><?php echo esc_html__( 'Not used while this site is connected to the cloud.', 'commission-radar-affiliate-link-checker' ); ?></strong></p>
					<?php endif; ?>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Verify nonce and capability for a handler.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		check_admin_referer( $action );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'commission-radar-affiliate-link-checker' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Redirect back with a result code.
	 *
	 * @param true|WP_Error $res     Result.
	 * @param string        $ok_code Result code to report on success.
	 */
	private static function back( $res, $ok_code ) {
		$to = wp_get_referer();
		if ( ! $to ) {
			$to = ALCHECK_Admin::url();
		}
		$to = remove_query_arg( array( 'confirm_disconnect', 'alcheck_n' ), $to );
		$to = add_query_arg( 'alcheck_result', is_wp_error( $res ) ? sanitize_key( $res->get_error_code() ) : sanitize_key( $ok_code ), $to );
		wp_safe_redirect( $to );
		exit;
	}

	/**
	 * The settings form's own fields from the request, unslashed. Values are sanitized in save().
	 * Only known keys are read; nothing else from the request is passed on.
	 *
	 * @return array
	 */
	private static function posted_fields() {
		$keys = array( 'cloud_opt_in', 'cloud_email', 'share_fixes', 'local_checks_enabled', 'alcheck_connect' );
		foreach ( ALCHECK_Amazon_Regions::REGIONS as $region ) {
			$keys[] = 'creators_' . $region . '_id';
			$keys[] = 'creators_' . $region . '_secret';
			$keys[] = 'clear_creators_' . $region . '_secret';
		}
		$input = array();
		foreach ( $keys as $key ) {
			if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- guard() verified the nonce.
				$input[ $key ] = wp_unslash( (string) $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field in save().
			}
		}
		if ( isset( $_POST['creators_tags'] ) && is_array( $_POST['creators_tags'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- guard() verified the nonce.
			$input['creators_tags'] = array();
			foreach ( wp_unslash( $_POST['creators_tags'] ) as $marketplace => $tag ) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each tag is sanitized in save().
				if ( is_scalar( $tag ) ) {
					$input['creators_tags'][ sanitize_text_field( (string) $marketplace ) ] = (string) $tag;
				}
			}
		}
		return $input;
	}

	/** Handle the save form. */
	public static function handle_save() {
		self::guard( 'alcheck_save_settings' );
		$input = self::posted_fields();
		$res   = self::save( $input, get_current_user_id() );
		if ( true === $res && ! empty( $input['alcheck_connect'] ) ) {
			// "Connect and turn on alerts": save, then connect with the saved email in the same step.
			$s = (array) get_option( 'alcheck_settings', array() );
			self::back( ALCHECK_Cloud_Client::connect( isset( $s['cloud_email'] ) ? $s['cloud_email'] : '' ), 'alcheck_connected' );
		}
		self::back( $res, 'alcheck_settings_saved' );
	}

	/** Handle connect. */
	public static function handle_connect() {
		self::guard( 'alcheck_cloud_connect' );
		$s = (array) get_option( 'alcheck_settings', array() );
		self::back( ALCHECK_Cloud_Client::connect( isset( $s['cloud_email'] ) ? $s['cloud_email'] : '' ), 'alcheck_connected' );
	}

	/** Handle disconnect. */
	public static function handle_disconnect() {
		self::guard( 'alcheck_cloud_disconnect_confirm' );
		self::back( ALCHECK_Cloud_Client::disconnect(), 'alcheck_disconnected' );
	}
}
