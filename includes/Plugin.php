<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Plugin {
    private static ?self $instance=null;
    public static function instance(): self { return self::$instance ??= new self(); }
    private function __construct() {
        if (get_option('wcyk_schema')!=='3') self::install();
        $service=new Service();
        (new ShipmentJobs($service))->boot();
        (new Settings())->boot(); (new Invoice())->boot(); (new Notifications())->boot(); (new Hooks($service))->boot(); (new Cron($service))->boot(); (new Admin($service))->boot();
        (new Suite())->boot();(new Appearance())->boot();(new Operations())->boot();(new Packaging())->boot();(new Bridge())->boot();(new Reports())->boot();
        (new ShopPhp())->boot();
        (new EntegraPush())->boot();
        (new Setup($service))->boot();
        add_action('admin_enqueue_scripts', static function (string $screen): void {
            if ($screen === 'plugins.php') {
                wp_enqueue_style('wcyk-settings', plugins_url('assets/settings.css', WCYK_FILE), [], WCYK_VERSION);
            }
        });
        add_action('admin_notices', static function () {
            if (Settings::isSettingsTab() && current_user_can('manage_woocommerce') && Settings::get()['enabled'] === 'yes' && !class_exists('SoapClient')) {
                echo '<div class="notice notice-error"><p>'.esc_html__('Yurtiçi entegrasyonu için PHP SOAP uzantısı gereklidir.', 'mystasarim-shipping-labels').'</p></div>';
            }
        });
        add_action('admin_init', [self::class, 'privacyPolicy']);
    }
    public static function privacyPolicy(): void {
        if (!function_exists('wp_add_privacy_policy_content')) return;
        $paragraphs = [
            __('MYS Tasarım Shipping and Labels stores shipment references and tracking history with the WooCommerce order. If enabled, it also stores invoice type, tax or identity details, address fields, and records of checkout agreement acceptance.', 'mystasarim-shipping-labels'),
            __('If the store enables a carrier connection, the carrier or its integration provider receives the shipment reference and the delivery and contact details needed to fulfill the order. If the store enables the private Entegra feed, authorized requests can receive order lines, shipping and billing information, and shipment references.', 'mystasarim-shipping-labels'),
            __('If enabled, SMS and WhatsApp services receive the recipient’s phone number and the configured message or template data. The automated WhatsApp channel requires the order’s WhatsApp opt-in. Email uses the store’s WordPress mail service. Administrators may also open a separate WhatsApp conversation link containing the customer’s number.', 'mystasarim-shipping-labels'),
            __('Shipment and invoice records follow the store’s WooCommerce order retention settings. Pending notifications contain an encrypted copy of recipient data needed to send the message. Notification history records the event and provider result.', 'mystasarim-shipping-labels'),
        ];
        wp_add_privacy_policy_content('MYS Tasarım Shipping and Labels', '<p>'.implode('</p><p>', array_map('esc_html', $paragraphs)).'</p>');
    }
    public static function table(): string { global $wpdb; return $wpdb->prefix.'wcyk_operations'; }
    public static function install(): void {
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table=self::table(); $charset=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            order_id bigint(20) unsigned NOT NULL,
            environment varchar(8) NOT NULL,
            token varchar(64) NOT NULL DEFAULT '',
            expires bigint NOT NULL DEFAULT 0,
            next_poll bigint NOT NULL DEFAULT 0,
            PRIMARY KEY  (order_id,environment),
            KEY due (environment,next_poll)
        ) $charset;");
        $notices=Notifications::table();
        dbDelta("CREATE TABLE $notices (
            event_key varchar(64) NOT NULL,
            order_id bigint(20) unsigned NOT NULL,
            cargo_key varchar(20) NOT NULL,
            source varchar(12) NOT NULL DEFAULT 'yurtici',
            stage varchar(20) NOT NULL,
            channel varchar(12) NOT NULL,
            state varchar(16) NOT NULL DEFAULT 'pending',
            payload longtext NOT NULL,
            result_code varchar(80) NOT NULL DEFAULT '',
            provider_id varchar(255) NOT NULL DEFAULT '',
            created_at bigint NOT NULL DEFAULT 0,
            updated_at bigint NOT NULL DEFAULT 0,
            PRIMARY KEY  (event_key),
            KEY pending_queue (state,created_at),
            KEY order_id (order_id)
        ) $charset;");
        update_option('wcyk_schema','3',false);
    }
}
