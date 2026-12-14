<?php
/**
 * Plugin Name:       LinkPulse - Broken Link Checker
 * Description:       Finds broken links, redirects and problem URLs in your posts and pages, and lets you fix them from one dashboard without opening the editor.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Ashhad Ahmed Siddiqi
 * Author URI:        https://www.linkedin.com/in/ashhad-ahmed-siddiqi
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       linkpulse
 *
 * @package LinkPulse
 */

// Stop if this file is opened directly in the browser.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LINKPULSE_VERSION', '1.0.0' );
define( 'LINKPULSE_DB_VERSION', '1' );
define( 'LINKPULSE_FILE', __FILE__ );
define( 'LINKPULSE_DIR', plugin_dir_path( __FILE__ ) );
define( 'LINKPULSE_URL', plugin_dir_url( __FILE__ ) );

require_once LINKPULSE_DIR . 'includes/class-linkpulse-settings.php';
require_once LINKPULSE_DIR . 'includes/class-linkpulse-installer.php';
require_once LINKPULSE_DIR . 'includes/class-linkpulse-links.php';
require_once LINKPULSE_DIR . 'includes/class-linkpulse-extractor.php';
require_once LINKPULSE_DIR . 'includes/class-linkpulse-checker.php';
require_once LINKPULSE_DIR . 'includes/class-linkpulse-fixer.php';
require_once LINKPULSE_DIR . 'includes/class-linkpulse-scanner.php';

register_activation_hook( __FILE__, array( 'LinkPulse_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'LinkPulse_Installer', 'deactivate' ) );

/**
 * Boots the plugin once all plugins are loaded.
 */
function linkpulse_init() {
	LinkPulse_Installer::maybe_upgrade();
	LinkPulse_Scanner::init();

	if ( is_admin() ) {
		require_once LINKPULSE_DIR . 'admin/class-linkpulse-admin.php';
		LinkPulse_Admin::init();
	}
}
add_action( 'plugins_loaded', 'linkpulse_init' );
