<?php
/**
 * Plugin Name: VFWoo Webkul POS Bridge
 * Plugin URI: https://verifacwoo.com/
 * Description: Integraciones de Veri*Fac*WOO para WooCommerce Point of Sale de Webkul.
 * Version: 2.1.0.10
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce, woo-point-of-sale
 * Author: Veri*Fac*WOO
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: vfwoo-webkul-pos-bridge
 * Domain Path: /languages
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

defined( 'ABSPATH' ) || exit;

define( 'VFWOO_WEBKUL_VERSION', '2.1.0.10' );
define( 'VFWOO_WEBKUL_FILE', __FILE__ );
define( 'VFWOO_WEBKUL_PATH', plugin_dir_path( __FILE__ ) );
define( 'VFWOO_WEBKUL_URL', plugin_dir_url( __FILE__ ) );

require_once VFWOO_WEBKUL_PATH . 'includes/class-plugin.php';

// 22MW Admin Kit, only in the admin area. Loaded now and used later (admin_init), so that with several plugins carrying
// it the newest copy wins. That folder is a copy: it is never changed here.
if ( is_admin() ) {
	require_once VFWOO_WEBKUL_PATH . '22mw-admin-kit/admin-kit.php';
}

// The hourly task of the "Cierres" module; it is scheduled again when the plugin is back.
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( 'vfwoo_webkul_closings' );
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		VFWoo_Webkul_POS_Bridge\Plugin::boot();
	}
);
