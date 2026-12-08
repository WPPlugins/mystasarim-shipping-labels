<?php
/**
 * Plugin Name: MYS Tasarım Shipping and Labels for WooCommerce
 * Description: WooCommerce için kargo takibi, etiket, operasyon raporu, Türkiye adres ve fatura alanları ve isteğe bağlı taşıyıcı bağlantıları.
 * Version: 2.4.34
 * Author: MYS Tasarım
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * Text Domain: mystasarim-shipping-labels
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */
defined('ABSPATH') || exit;
define('WCYK_FILE', __FILE__);
define('WCYK_VERSION', '2.4.34');
require_once __DIR__.'/includes/ShopPhp.php';
foreach (['Operations','Packaging','Bridge','Reports','Messages','Appearance','SettingsUI','Protocol','Settings','API','Service','ShipmentJobs','Shipping','Hooks','Cron','Notifications','Invoice','Carriers','Checkout','Variables','Rules','Agreements','Labels','Relay','Suite','Setup','Admin','EntegraPush','Plugin'] as $wcyk_class) require_once __DIR__.'/includes/'.$wcyk_class.'.php';
unset($wcyk_class);
require_once __DIR__.'/vendor/autoload.php';
if (\WCYurtici\Settings::get()['defer_transactional_emails']==='yes') {
    add_filter('woocommerce_defer_transactional_emails','__return_true');
}
add_action('before_woocommerce_init', static function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});
register_activation_hook(__FILE__, static function ($networkWide): void {
    \WCYurtici\Plugin::install();
});
register_deactivation_hook(__FILE__, static function () {
    wp_unschedule_hook('wcyk_poll'); wp_unschedule_hook('wcyk_poll_batch'); wp_unschedule_hook('wcyk_create_job');
    wp_unschedule_hook('wcyk_notifications'); wp_unschedule_hook('wcyk_create_shipment');
    wp_unschedule_hook(\WCYurtici\EntegraPush::HOOK);
    if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(\WCYurtici\EntegraPush::HOOK,[], 'wcyk');
});
add_action('plugins_loaded', static function () {
    if (class_exists('WooCommerce')) \WCYurtici\Plugin::instance();
});
