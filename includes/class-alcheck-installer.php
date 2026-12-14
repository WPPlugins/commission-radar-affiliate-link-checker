<?php
/**
 * Database installer.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the plugin tables.
 */
class ALCHECK_Installer {

	const DB_VERSION = '4';

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::create_tables();
		self::migrate_amazon_settings();
		update_option( 'alcheck_db_version', self::DB_VERSION );
	}

	/**
	 * Re-run the installer when the stored schema version is stale.
	 */
	public static function maybe_upgrade() {
		if ( (string) get_option( 'alcheck_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * One-time move from a single credential pair and partner tag (db version 3) to credentials per
	 * region and tracking IDs per marketplace. The old pair becomes the North America pair and the
	 * old tag the www.amazon.com tag. Only acts while an old key exists, so it runs once.
	 */
	public static function migrate_amazon_settings() {
		$s   = get_option( 'alcheck_settings' );
		$old = array( 'creators_credential_id', 'creators_credential_secret', 'creators_partner_tag' );
		if ( ! is_array( $s ) || ! array_intersect( $old, array_keys( $s ) ) ) {
			return;
		}
		if ( isset( $s['creators_credential_id'] ) && empty( $s['creators_na_id'] ) ) {
			$s['creators_na_id'] = (string) $s['creators_credential_id'];
		}
		if ( isset( $s['creators_credential_secret'] ) && empty( $s['creators_na_secret'] ) ) {
			$s['creators_na_secret'] = (string) $s['creators_credential_secret'];
		}
		$tags = isset( $s['creators_tags'] ) && is_array( $s['creators_tags'] ) ? $s['creators_tags'] : array();
		if ( ! empty( $s['creators_partner_tag'] ) && empty( $tags['www.amazon.com'] ) ) {
			$tags['www.amazon.com'] = (string) $s['creators_partner_tag'];
		}
		$s['creators_tags'] = $tags;
		foreach ( $old as $k ) {
			unset( $s[ $k ] );
		}
		update_option( 'alcheck_settings', $s, false );
		delete_transient( 'alcheck_creators_token' );
	}

	/**
	 * Create or update tables with dbDelta.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$links   = $wpdb->prefix . 'alcheck_links';
		$fixes   = $wpdb->prefix . 'alcheck_fixes';

		dbDelta(
			"CREATE TABLE {$links} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  url text NOT NULL,
  url_hash char(40) NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'other',
  asin varchar(10) DEFAULT NULL,
  marketplace varchar(40) DEFAULT NULL,
  confirmed_status varchar(20) DEFAULT NULL,
  confirmed_at datetime DEFAULT NULL,
  pending_status varchar(20) DEFAULT NULL,
  pending_since datetime DEFAULT NULL,
  last_observed_status varchar(20) DEFAULT NULL,
  reason varchar(64) DEFAULT NULL,
  last_checked_at datetime DEFAULT NULL,
  ignored tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY post_url (post_id,url_hash),
  KEY asin_marketplace (asin,marketplace),
  KEY kind_checked (kind,last_checked_at)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$fixes} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  link_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  old_url text NOT NULL,
  new_url text DEFAULT NULL,
  old_anchor_html longtext NOT NULL,
  new_anchor_html longtext NOT NULL,
  revision_id bigint(20) unsigned DEFAULT NULL,
  applied_at datetime NOT NULL,
  undone_at datetime DEFAULT NULL,
  applied_by bigint(20) unsigned NOT NULL,
  link_state longtext DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY link_id (link_id),
  KEY post_id (post_id)
) {$charset};"
		);
	}
}
