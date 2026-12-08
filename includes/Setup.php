<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

final class Setup {
    private const PAGE = 'wcyk-setup';
    private const CAPABILITY = 'manage_options';

    public function __construct(private Service $service) {}

    public static function url(): string {
        return admin_url('admin.php?page='.self::PAGE);
    }

    public function boot(): void {
        add_action('admin_menu', function (): void {
            $screen = add_submenu_page(Reports::PAGE, 'MYS Kargo Takip ve Etiket Kurulumu', 'Kurulum', self::CAPABILITY, self::PAGE, [$this, 'render']);
            if ($screen) add_action('load-'.$screen, static function (): void {
                wp_enqueue_script('wcyk-setup', plugins_url('assets/setup.js', WCYK_FILE), [], WCYK_VERSION, true);
            });
        }, 90);
        add_action('admin_post_wcyk_finish_setup', [$this, 'finish']);
        add_action('wp_ajax_wcyk_import_tracking', [$this, 'import']);
        add_filter('plugin_action_links_'.plugin_basename(WCYK_FILE), static function (array $links): array {
            if (current_user_can(self::CAPABILITY)) $links[] = '<a href="'.esc_url(self::url()).'">Kurulum</a>';
            return $links;
        });
    }

    private static function detected(): array {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
        $known = [
            'trackora' => 'Trackora',
            'woo-advanced-shipment-tracking' => 'Advanced Shipment Tracking',
            'advanced-shipment-tracking' => 'Advanced Shipment Tracking',
            'woocommerce-shipment-tracking' => 'WooCommerce Shipment Tracking',
            'hezarfen-for-woocommerce' => 'Hezarfen',
            'codela-commerce-toolkit' => 'Codela Commerce Toolkit',
            'wc-aras-kargo' => 'WooCommerce Aras Kargo',
        ];
        $found = [];
        foreach (get_plugins() as $file => $plugin) {
            $folder = dirname($file);
            $name = $known[$folder] ?? null;
            if (!$name && preg_match('/advanced shipment tracking|trackora|hezarfen|codela commerce toolkit|woocommerce aras kargo|intense.*kargo|kargo takip türkiye/iu', $plugin['Name'])) {
                $name = $plugin['Name'];
            }
            if ($name) $found[$name] = ($found[$name] ?? false) || is_plugin_active($file);
        }
        return $found;
    }

    public function render(): void {
        if (!current_user_can(self::CAPABILITY)) return;
        $settings = Settings::get();
        $fresh = !get_option('wcyk_settings');
        $detected = self::detected();
        ?>
        <div class="wrap" id="wcyk-setup">
            <h1>MYS Kargo Takip ve Etiket Kurulumu</h1>
            <h2>Gönderi yönetimi</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="wcyk_finish_setup">
                <?php wp_nonce_field('wcyk_finish_setup'); ?>
                <label for="wcyk-setup-mode">Gönderileri nasıl yöneteceksiniz?</label>
                <select name="mode" id="wcyk-setup-mode">
                    <?php foreach (Operations::fields()['fulfilment_mode'][1] as $value => $name): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($fresh ? 'manual' : $settings['fulfilment_mode'], $value); ?>><?php echo esc_html($name); ?></option>
                    <?php endforeach; ?>
                </select>
                <p>Taşıyıcı ve Entegra bağlantılarını kurulumdan sonra MYS Kargo Takip ve Etiket ayarlarında yapılandırabilirsiniz.</p>
                <h2>Mevcut kargo kayıtları</h2>
                <?php if ($detected): ?>
                    <ul class="ul-disc">
                        <?php foreach ($detected as $name => $active): ?>
                            <li><?php echo esc_html($name.($active ? ' (etkin)' : ' (kurulu)')); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p>Desteklenen bir kargo eklentisi saptanmadı. Daha önce kaldırılan eklentilerden kalan kayıtları da tarayabilirsiniz.</p>
                <?php endif; ?>
                <p><label><input type="checkbox" name="recognize" value="yes" <?php checked($fresh || $settings['recognize']==='yes'); ?>> Mevcut takip kayıtlarını MYS Kargo Takip ve Etiket içinde göster</label></p>
                <p>İçe aktarma, sipariş başına son okunabilen takip kaydının bir kopyasını saklar. Firma, numara ve HTTPS takip bağlantısı alınır.</p>
                <p><button type="button" class="button" id="wcyk-import-tracking" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('wcyk_import_tracking')); ?>">Takip kayıtlarını içe aktar</button></p>
                <p id="wcyk-import-status" role="status" aria-live="polite"></p>
                <?php submit_button('Kaydet ve kargo ayarlarına geç'); ?>
            </form>
        </div>
        <?php
    }

    public function finish(): void {
        if (!current_user_can(self::CAPABILITY)) wp_die('Bu işlem için yetkiniz yok.', '', ['response'=>403]);
        check_admin_referer('wcyk_finish_setup');
        $mode = sanitize_key(wp_unslash($_POST['mode'] ?? ''));
        if (!in_array($mode, ['manual','direct','entegra'], true)) wp_die('Geçerli bir gönderi yönetimi seçin.', '', ['response'=>400]);
        $settings = (array)get_option('wcyk_settings', []);
        if ($mode !== ($settings['fulfilment_mode'] ?? 'direct')) {
            $settings['enabled'] = $settings['relay_enabled'] = $settings['entegra_code_gate'] = 'no';
        }
        $settings['fulfilment_mode'] = $mode;
        $settings['recognize'] = sanitize_key(wp_unslash($_POST['recognize'] ?? '')) === 'yes' ? 'yes' : 'no';
        update_option('wcyk_settings', $settings);
        update_option('wcyk_setup_complete', 'yes', false);
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=wcyk'));
        exit;
    }

    public function import(): void {
        if (!current_user_can(self::CAPABILITY)) wp_send_json_error(['message'=>'Bu işlem için yetkiniz yok.'], 403);
        check_ajax_referer('wcyk_import_tracking', 'nonce');
        $page = filter_var(wp_unslash($_POST['page'] ?? '1'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>intdiv(PHP_INT_MAX,50)]]);
        if ($page===false) wp_send_json_error(['message'=>'Geçersiz tarama sayfası.'], 400);
        $statuses = array_unique(array_merge(array_keys(wc_get_order_statuses()), ['wc-shipping-progress','wc-shipped']));
        $batch = wc_get_orders(['status'=>$statuses, 'limit'=>50, 'offset'=>($page-1)*50, 'paginate'=>true, 'return'=>'ids', 'orderby'=>'ID', 'order'=>'ASC']);
        $settings = Settings::get();
        $imported = 0;
        $retry = 0;
        foreach ($batch->orders as $id) {
            $order = wc_get_order($id);
            if (!$order || $order->get_type()!=='shop_order' || Carriers::has_current_shipment($order)
                || $order->get_meta(Carriers::IMPORT_META,true) || !Carriers::read_legacy($order,$settings)) continue;
            try {
                $token = $this->service->lock((int)$id, 'live');
                try {
                    $order->read_meta_data(true);
                    if (Carriers::has_current_shipment($order) || $order->get_meta(Carriers::IMPORT_META,true)) continue;
                    $record = Carriers::read_legacy($order,$settings);
                    if (!$record) continue;
                    $order->update_meta_data(Carriers::IMPORT_META, array_intersect_key($record, array_flip(['carrier','number','tracking'])));
                    $order->save_meta_data();
                    $imported++;
                } finally {
                    $this->service->release((int)$id, 'live', $token);
                }
            } catch (\Throwable $e) {
                $retry++;
            }
        }
        wp_send_json_success(['imported'=>$imported, 'retry'=>$retry, 'scanned'=>count($batch->orders), 'next'=>$page < $batch->max_num_pages ? $page+1 : 0]);
    }
}
