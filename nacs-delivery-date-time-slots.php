<?php
/**
 * Plugin Name: NACSTech Delivery and Pickup Date Time Scheduler for WooCommerce
 * Plugin URI: https://www.nacstech.in/delivery-pickup-date-scheduler
 * Description: Adds delivery and pickup date/time scheduling with advanced rules, notifications, analytics, exports, and calendar sync for WooCommerce checkout.
 * Version: 1.0.27
 * Author: NACS Tech
 * Author URI: https://www.nacstech.in
 * Text Domain: nacstech-delivery-and-pickup-date-time-scheduler
 * Domain Path: /languages
 * Requires at least: 5.8
 * Tested up to: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 6.0
 * WC tested up to: 10.5.3
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (! defined('ABSPATH')) {
    exit;
}

if (
    defined('NACS_DDTS_FILE')
    && plugin_basename((string) NACS_DDTS_FILE) !== plugin_basename(__FILE__)
) {
    add_action('admin_notices', static function (): void {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__('NACSTech scheduler cannot run together with another active NACSTech scheduler build. Please keep only one active plugin.', 'nacstech-delivery-and-pickup-date-time-scheduler');
        echo '</p></div>';
    });

    return;
}

define('NACS_DDTS_VERSION', '1.0.27');
define('NACS_DDTS_FILE', __FILE__);
define('NACS_DDTS_DIR', plugin_dir_path(__FILE__));
define('NACS_DDTS_URL', plugin_dir_url(__FILE__));
require_once NACS_DDTS_DIR . 'includes/class-nacs-plugin.php';

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function () {
    \NACS\DeliverySlots\NACS_Plugin::NACS_get_instance()->NACS_boot();
});
