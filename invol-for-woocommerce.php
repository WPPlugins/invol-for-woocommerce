<?php
/**
 * Plugin Name: Invol for WooCommerce
 * Plugin URI: https://invol.gr/integrations/
 * Description: Issue receipts and invoices transmitted to AADE myDATA for every WooCommerce order, through Invol.
 * Version: 1.3.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * Author: Invol
 * Author URI: https://invol.gr
 * Text Domain: invol-for-woocommerce
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined('ABSPATH') || exit;

define('INVOL_WC_VERSION', '1.3.0');
define('INVOL_WC_FILE', __FILE__);

require_once __DIR__.'/includes/class-invol-mapper.php';
require_once __DIR__.'/includes/class-invol-client.php';
require_once __DIR__.'/includes/class-invol-plugin.php';
require_once __DIR__.'/includes/class-invol-orders-list.php';
require_once __DIR__.'/includes/class-invol-sync.php';
require_once __DIR__.'/includes/class-invol-skroutz.php';

// Συμβατότητα με HPOS (πίνακες παραγγελιών) και checkout blocks
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', INVOL_WC_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', INVOL_WC_FILE, true);
    }
});

add_action('plugins_loaded', function () {
    if (class_exists('WooCommerce')) {
        Invol_Plugin::instance();
        Invol_Sync::register(); // πριν το Invol_Plugin: τα hooks παραγγελιών του συγχρονισμού τρέχουν μετά την έκδοση
        Invol_Skroutz::register();
        Invol_Orders_List::register(); // η ουρά μαζικών πιστωτικών (invol_credit_order) τρέχει και εκτός διαχείρισης
    }
});
