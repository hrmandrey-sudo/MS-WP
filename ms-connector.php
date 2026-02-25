<?php
/**
 * Plugin Name: MS Connector — МойСклад для WooCommerce
 * Description: Импорт каталога/остатков из МойСклад, коробочные продажи, контрагенты, экспорт заказов (CustomerOrder), скидки%, валюта USD.
 * Version: 1.0.0
 * Author: Developer
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Text Domain: ms-connector
 * Domain Path: /languages
 * WC requires at least: 5.0
 */

defined('ABSPATH') || exit;

define('MSC_VERSION', '1.0.0');
define('MSC_PLUGIN_FILE', __FILE__);
define('MSC_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('MSC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('MSC_PLUGIN_BASENAME', plugin_basename(__FILE__));

/**
 * Check WooCommerce dependency.
 */
function msc_check_woocommerce() {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="error"><p><strong>MS Connector</strong> требует установленный и активированный WooCommerce.</p></div>';
        });
        return false;
    }
    return true;
}

/**
 * Autoload plugin classes.
 */
spl_autoload_register(function ($class) {
    $prefix = 'MSC_';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = MSC_PLUGIN_DIR . 'includes/class-' . strtolower(str_replace('_', '-', $relative)) . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
});

/**
 * Plugin activation.
 */
register_activation_hook(__FILE__, function () {
    if (!msc_check_woocommerce()) {
        deactivate_plugins(MSC_PLUGIN_BASENAME);
        wp_die('MS Connector требует WooCommerce.');
    }
    // Create log table
    MSC_Logger::create_table();
    // Schedule cron
    if (!wp_next_scheduled('msc_stock_sync_cron')) {
        wp_schedule_event(time(), 'hourly', 'msc_stock_sync_cron');
    }
    flush_rewrite_rules();
});

/**
 * Plugin deactivation.
 */
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('msc_stock_sync_cron');
    flush_rewrite_rules();
});

/**
 * Initialize the plugin.
 */
add_action('plugins_loaded', function () {
    if (!msc_check_woocommerce()) {
        return;
    }

    // Core
    MSC_Logger::instance();
    MSC_Api::instance();

    // Admin
    if (is_admin()) {
        MSC_Admin::instance();
        MSC_Admin_Product::instance();
        MSC_Admin_User::instance();
    }

    // Import
    MSC_Brands::instance();
    MSC_Import_Catalog::instance();
    MSC_Import_Stock::instance();

    // Commerce
    MSC_Boxes::instance();
    MSC_Counterparty::instance();
    MSC_Order_Export::instance();
    MSC_Discount::instance();
    MSC_Currency::instance();
}, 20);
