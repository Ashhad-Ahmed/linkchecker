<?php
/**
 * Creates the database table and handles activation / deactivation.
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activation, deactivation and database setup.
 */
class LinkPulse_Installer {

	/**
	 * Runs when the plugin is activated.
	 */
	public static function activate() {
		self::create_table();

		if ( false === get_option( LinkPulse_Settings::OPTION ) ) {
			add_option( LinkPulse_Settings::OPTION, LinkPulse_Settings::defaults() );
		}

		LinkPulse_Scanner::schedule_auto_scan();
	}

	/**
	 * Runs when the plugin is deactivated. Data stays; only scheduled jobs stop.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( LinkPulse_Scanner::CRON_AUTO_SCAN );
		wp_clear_scheduled_hook( LinkPulse_Scanner::CRON_BATCH );
		wp_clear_scheduled_hook( LinkPulse_Scanner::CRON_NEW_LINKS );
	}

	/**
	 * Creates the table again if the stored version is old or missing
	 * (also covers sites in a multisite network).
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'linkpulse_db_version' ) !== LINKPULSE_DB_VERSION ) {
			self::create_table();
		}
	}

	/**
	 * Creates (or updates) the links table with dbDelta.
	 */
	public static function create_table() {
		global $wpdb;

		$table   = LinkPulse_Links::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			url text NOT NULL,
			url_hash char(32) NOT NULL DEFAULT '',
			link_text text NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			status_code smallint(5) NOT NULL DEFAULT 0,
			message varchar(255) NOT NULL DEFAULT '',
			final_url text NULL,
			dismissed tinyint(1) NOT NULL DEFAULT 0,
			last_checked datetime NULL DEFAULT NULL,
			created_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY post_url (post_id,url_hash),
			KEY url_hash (url_hash),
			KEY status (status)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'linkpulse_db_version', LINKPULSE_DB_VERSION );
	}
}
