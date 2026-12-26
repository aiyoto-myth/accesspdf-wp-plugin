<?php
/**
 * Plugin Name:       AccessPDF — Media Library PDF Accessibility Auditor
 * Plugin URI:        https://samsbench.com/pdf-accessibility-checker/
 * Description:       Free, local pure-PHP Media Library PDF accessibility pre-checker with batched AJAX scanning, CSV export, and printable HTML reports.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Sam's Bench
 * Author URI:        https://samsbench.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       accesspdf-auditor
 *
 * @package AccessPDF_Auditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ACCESSPDF_VERSION', '1.0.2' );
define( 'ACCESSPDF_INSPECTOR_VER', '1.0.2' );
define( 'ACCESSPDF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ACCESSPDF_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once ACCESSPDF_PLUGIN_DIR . 'includes/config.php';
require_once ACCESSPDF_PLUGIN_DIR . 'includes/class-accesspdf-inspector.php';
require_once ACCESSPDF_PLUGIN_DIR . 'includes/class-accesspdf-admin.php';

/**
 * Bootstrap the plugin inside WordPress admin.
 */
function accesspdf_auditor_init() {
	if ( is_admin() ) {
		$admin = new AccessPDF_Admin();
		$admin->register_hooks();
	}
}
add_action( 'plugins_loaded', 'accesspdf_auditor_init' );
