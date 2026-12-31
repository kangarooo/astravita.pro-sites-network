<?php
/**
 * Plugin Name:       AstraVita Sites Network
 * Plugin URI:        https://github.com/kangarooo/astravita.pro-sites-network
 * Network:           true
 * Description:       My Site: every member chooses what their subdomain shows - their profile, a WordPress site or their own GitHub Pages site.
 * Version:           0.7.1
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            AstraVita
 * License:           GPL-2.0-or-later
 * Text Domain:       astravita-sites-network
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

const AVSN_VERSION = '0.7.1';
const AVSN_FILE    = __FILE__;
define( 'AVSN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AVSN_URL', plugin_dir_url( __FILE__ ) );

require_once AVSN_DIR . 'includes/class-settings.php';
require_once AVSN_DIR . 'includes/class-names.php';
require_once AVSN_DIR . 'includes/class-dns.php';
require_once AVSN_DIR . 'includes/class-github.php';
require_once AVSN_DIR . 'includes/class-switcher.php';
require_once AVSN_DIR . 'includes/class-router.php';
require_once AVSN_DIR . 'includes/class-my-site.php';
require_once AVSN_DIR . 'includes/class-guide.php';
require_once AVSN_DIR . 'includes/class-websites.php';
require_once AVSN_DIR . 'includes/class-network-admin.php';

register_activation_hook( __FILE__, 'avsn_activate' );
register_deactivation_hook( __FILE__, 'avsn_deactivate' );

function avsn_activate(): void {
	AVSN_Names::install();
}

/** DNS records and hidden sites stay as they are; only the checks stop. */
function avsn_deactivate(): void {
	if ( is_multisite() ) {
		switch_to_blog( get_main_site_id() );
	}
	wp_clear_scheduled_hook( 'avsn_tick' );
	wp_clear_scheduled_hook( 'avsn_menu_day' );
	if ( is_multisite() ) {
		restore_current_blog();
	}
}

add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'astravita-sites-network', false, dirname( plugin_basename( AVSN_FILE ) ) . '/languages' );
	},
	1
);

if ( is_multisite() ) {
	AVSN_Names::init();
	AVSN_Switcher::init();
	AVSN_Router::init();
	AVSN_My_Site::init();
	AVSN_Guide::init();
	AVSN_Websites::init();
	AVSN_Network_Admin::init();
} else {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'AstraVita Sites Network needs WordPress Multisite.', 'astravita-sites-network' ) . '</p></div>';
		}
	);
}
