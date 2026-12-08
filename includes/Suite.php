<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

/** Settings shared by checkout, tracking, notifications and agreements. */
final class Suite {
    public static function defaults(): array {
        return array_merge(['field_priorities'=>[],'ship_different_default'=>'no','places'=>'no','checkout_sort'=>'no','checkout_hide_postcode'=>'no','account_sort'=>'no','account_hide_postcode'=>'no',
            'show_tckn'=>'yes','require_tckn'=>'no','tckn_limit_enabled'=>'yes','tckn_limit'=>'12000.00','corporate_fields'=>'yes','require_corporate'=>'no','mask_invoice_numbers'=>'yes',
            'manual_enabled'=>'yes','customer_column'=>'yes','default_carrier'=>'','disabled_carriers'=>'',
            'recognize'=>'no','recognize_mode'=>'supported','recognize_status'=>'','carrier_meta'=>'','number_meta'=>'','url_meta'=>'',
            'label_width'=>'100','label_height'=>'150','label_details'=>'yes','label_prices'=>'no','label_names'=>'yes','label_sku'=>'no','label_note'=>'no',
            'sms_automation'=>'no','sms_rules'=>[],'agreements'=>'no','agreement_timing'=>'processing','agreement_display'=>'inline','contracts'=>[],
            'relay_enabled'=>'no','relay_user'=>'','relay_secret'=>'','relay_hook_secret'=>'','relay_warehouse'=>''],Messages::defaults(),Appearance::defaults(),Operations::defaults());
    }
    public static function fields(): array {
        $yn=['no'=>'Kapalı','yes'=>'Açık'];
        return array_merge(['ship_different_default'=>['Farklı bir adrese gönderilsin seçeneği varsayılanı',['no'=>'Kapalı (fatura adresine gönder)','yes'=>'Açık']],
            'places'=>['Türkiye ilçe / mahalle seçimi (klasik ödeme ve adresler)',$yn],
            'checkout_sort'=>['Ödeme adres alanlarını sırala (klasik)',$yn],
            'checkout_hide_postcode'=>['Ödemede Türkiye posta kodunu gizle',$yn],
            'account_sort'=>['Hesabım adres alanlarını sırala',$yn],'account_hide_postcode'=>['Hesabım Türkiye posta kodunu gizle',$yn],
            'show_tckn'=>['TC kimlik alanını göster',$yn],'require_tckn'=>['Bireysel faturada TC alanını her zaman zorunlu yap',$yn],
            'tckn_limit_enabled'=>['Tutar sınırına ulaşınca bireysel TC zorunlu olsun',$yn],
            'tckn_limit'=>['Bireysel TC zorunluluk sınırı (TL, KDV/kargo dahil; sınır dahil)',null],
            'corporate_fields'=>['Kurumsal vergi no / vergi dairesi alanları',$yn],'require_corporate'=>['Kurumsal fatura alanlarını zorunlu yap',$yn],
            'mask_invoice_numbers'=>['Hesabım ve müşteri e-postalarında TC / vergi numarasını maskele',$yn],
            'manual_enabled'=>['Manuel kargo girişini etkinleştir',$yn],'customer_column'=>['Hesabım sipariş listesinde kargo sütunu',$yn],
            'default_carrier'=>['Varsayılan manuel kargo firması (firma kodu)',null],
            'disabled_carriers'=>['Gizlenecek firma kodları (virgülle ayırın)',null],
            'recognize'=>['Eski kargo eklentilerinin kayıtlarını göster',$yn],
            'recognize_mode'=>['Eski kayıt tanıma yöntemi',['supported'=>'Trackora / Codela / Hezarfen / Intense / Kargo Takip Türkiye','custom'=>'Özel sipariş metaları']],
            'recognize_status'=>['Tanımada gerekli sipariş durumu (isteğe bağlı, örn. processing)',null],
            'carrier_meta'=>['Özel firma meta anahtarı',null],'number_meta'=>['Özel takip no meta anahtarı',null],'url_meta'=>['Özel takip URL meta anahtarı (isteğe bağlı)',null],
            'label_width'=>['Özel etiket genişliği (40–300 mm)',null],'label_height'=>['Özel etiket yüksekliği (40–400 mm)',null],
            'label_details'=>['Etikette sipariş / ürün detayları',$yn],'label_prices'=>['Etikette tutarlar',$yn],
            'label_names'=>['Etikette ürün adları',$yn],'label_sku'=>['Etikette ürün stok kodları',$yn],'label_note'=>['Etikette müşteri sipariş notu',$yn],
            'sms_automation'=>['Sipariş durumu SMS otomasyonu',$yn],
            'agreements'=>['Sözleşmeler / ön bilgilendirme formları',$yn],
            'agreement_timing'=>['Sözleşme arşivi oluşturma zamanı',['processing'=>'İşleniyor durumunda','new_order'=>'Sipariş oluştuğunda']],
            'agreement_display'=>['Ödeme sözleşme görünümü',['inline'=>'Sayfa içinde','modal'=>'Açılır pencere']],
            'relay_enabled'=>['Hepsijet / KargoKit bağlantısı',$yn],
            'relay_user'=>['KargoKit Consumer Key',null],'relay_password'=>['KargoKit Consumer Secret (boş: koru)',null],
            'relay_hook_password'=>['KargoKit Webhook Secret (boş: koru; ilk bağlantıda otomatik)',null],
            'relay_warehouse'=>['Varsayılan depo ID',null]],Messages::fields(),Appearance::fields(),Operations::fields());
    }
    public static function heading(string $key): string {
        return ['places'=>'Adres ve ödeme','show_tckn'=>'Fatura alanları','manual_enabled'=>'Manuel kargo ve eski kayıtlar',
            'label_width'=>'Etiket detayları','sms_automation'=>'SMS kuralları','agreements'=>'Sözleşmeler',
            'relay_enabled'=>'Hepsijet / KargoKit'][$key]??'';
    }
    public static function validate(array $s,array $input): array {
        foreach (['label_width'=>[40,300],'label_height'=>[40,400]] as $key=>[$min,$max])
            if (!ctype_digit($s[$key]) || (int)$s[$key]<$min || (int)$s[$key]>$max) throw new \RuntimeException('Geçersiz etiket ölçüsü.');
        foreach (['carrier_meta','number_meta','url_meta'] as $key)
            if ($s[$key]!=='' && !preg_match('/^[A-Za-z0-9_\/-]{1,100}$/D',$s[$key])) throw new \RuntimeException('Geçersiz meta anahtarı.');
        if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,2})?$/D',(string)$s['tckn_limit'])) throw new \RuntimeException('TC tutar sınırını binlik ayırıcı olmadan, en fazla iki ondalık basamakla girin (örn. 12000.00).');
        $s['tckn_limit']=number_format((float)$s['tckn_limit'],2,'.','');
        if ($s['tckn_limit_enabled']==='yes' && ($s['show_tckn']!=='yes' || $s['invoice_fields']!=='yes')) throw new \RuntimeException('Tutar kuralı için fatura alanları ve TC kimlik alanı açık olmalıdır.');
        if ($s['require_tckn']==='yes' && $s['show_tckn']!=='yes') throw new \RuntimeException('Gizli TC alanı zorunlu olamaz.');
        if ($s['require_corporate']==='yes' && $s['corporate_fields']!=='yes') throw new \RuntimeException('Gizli kurumsal alanlar zorunlu olamaz.');
        if ($s['relay_enabled']==='yes' && ($s['relay_user']==='' || $s['relay_secret']==='')) throw new \RuntimeException('Hepsijet bağlantısı için Consumer Key ve Secret girin.');
        if ($s['recognize']==='yes' && $s['recognize_mode']==='custom' && ($s['carrier_meta']==='' || $s['number_meta']==='')) throw new \RuntimeException('Özel tanımada firma ve numara meta anahtarlarını girin.');
        if ($s['recognize_status']!=='' && !preg_match('/^(?:wc-)?[a-z][a-z0-9-]{0,16}$/D',$s['recognize_status'])) throw new \RuntimeException('Tanıma sipariş durumu en fazla 17 küçük harf/rakam/tire olmalıdır.');
        $known=Carriers::all();
        if ($s['default_carrier']!=='' && !isset($known[$s['default_carrier']])) throw new \RuntimeException('Varsayılan kargo firma kodu geçersiz.');
        foreach (array_filter(array_map('trim',explode(',',$s['disabled_carriers']))) as $id) if (!isset($known[$id])) throw new \RuntimeException('Gizlenen kargo firma kodu geçersiz.');
        if ($s['default_carrier']!=='' && in_array($s['default_carrier'],array_map('trim',explode(',',$s['disabled_carriers'])),true)) throw new \RuntimeException('Varsayılan kargo firması gizlenemez.');
        if (!empty($input['suite_edit'])) {
            $s['sms_rules']=Rules::sanitize($input['rules']??[]);
            $s['contracts']=Agreements::sanitize($input['contracts']??[]);
        }
        if ($s['agreements']==='yes' && !array_filter($s['contracts'],fn($r)=>$r['enabled']==='yes')) throw new \RuntimeException('En az bir sözleşme sayfası seçin.');
        $s['field_priorities']=Checkout::validate_priorities($input['field_priorities']??($s['field_priorities']??[]));
        $s=Operations::validate($s);$s=Messages::validate($s);$s=Appearance::validate($s,$input);
        return $s;
    }
    public static function panels(): void {
        $s=Settings::get();
        echo '<div class="wcyk-suite" data-url="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('wcyk_suite')).'"><input type="hidden" name="wcyk[suite_edit]" value="1">';
        echo '<h2>SMS otomasyon kuralları</h2><p>Sipariş başına aynı kural/aşama bir kez işlenir. Netgsm doğrudan API veya kurulu sağlayıcı eklentisi kullanılabilir. Kargo aşaması SMS bildirimleri ayrıca açıksa iki farklı mesaj oluşabilir.</p>';
        Rules::editor($s['sms_rules']);
        echo '<h2>Sözleşme şablonları</h2><p>Yayımlanmış WordPress sayfalarını şablon olarak seçin. Metinleri mağazanıza göre hazırlayın. Değişkenler: {store}, {order_number}, {customer_name}, {billing_address}, {shipping_address}, {order_total}, {products}, {date}. Arşiv siparişe özel saklanır; sonradan sayfa değişse de korunur.</p>';
        Agreements::editor($s['contracts']);
        echo '<h2>Sağlayıcı işlemleri</h2><p>Önce ayarları kaydedin. Test SMS’i yalnızca düğmeyle gönderilir.</p><p><button type="button" class="button wcyk-suite-action" data-op="netgsm_headers">Netgsm başlıklarını / bağlantıyı kontrol et</button></p><p><input class="wcyk-test-phone" type="tel" placeholder="Test alıcı: 5XXXXXXXXX"> <button type="button" class="button wcyk-suite-action" data-op="sms_test">Test SMS gönder</button></p>';
        echo '<p><button type="button" class="button wcyk-suite-action" data-op="relay_warehouses">KargoKit depolarını getir</button> <button type="button" class="button wcyk-suite-action" data-op="relay_clear">Depo önbelleğini temizle</button></p><pre class="wcyk-suite-result" role="status" style="white-space:pre-wrap"></pre>';
        echo '<h2>Kargo firma kodları</h2><p>';
        foreach (Carriers::all() as $id=>$data) echo '<code>'.esc_html($id).'</code> '.esc_html($data['name']).' · ';
        echo '</p><h2>Sistem raporu</h2><pre>'.esc_html(wp_json_encode(self::report(),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre><h2>Kullanım yardımı</h2><ol><li>Önce adres ve fatura alanlarını test siparişiyle doğrulayın.</li><li>Kargo şirketini siparişin Kargo Yönetimi kutusundan seçin.</li><li>SMS kuralları ve sözleşmeler ayrı açılıp kapatılır; eski siparişlere topluca bildirim gönderilmez.</li><li>Hepsijet için KargoKit hesabı, Consumer Key/Secret ve aktif depo gerekir.</li><li>Etiket ve sözleşme HTML ekranlarında tarayıcıdan Yazdır → PDF olarak kaydet kullanılabilir.</li></ol></div>';
    }
    public static function report(): array {
        return ['plugin'=>defined('WCYK_VERSION')?WCYK_VERSION:'development','php'=>PHP_VERSION,'woocommerce'=>defined('WC_VERSION')?WC_VERSION:'not_loaded',
            'soap'=>class_exists('SoapClient'),'openssl'=>extension_loaded('openssl'),'cron_poll'=>function_exists('wp_next_scheduled')?(bool)wp_next_scheduled('wcyk_poll'):false,
            'cron_notifications'=>function_exists('wp_next_scheduled')?(bool)wp_next_scheduled('wcyk_notifications'):false,
            'pandasms'=>function_exists('pandasms_wc_siparis_bildirimi'),'netgsm_legacy'=>function_exists('netgsm_order_status_changed_sendSMS')];
    }
    public function boot(): void {
        (new Carriers())->boot();(new Checkout())->boot();(new Rules())->boot();(new Agreements())->boot();(new Relay())->boot();
        add_action('admin_enqueue_scripts',static function () {
            if (Settings::isSettingsTab()) {wp_enqueue_media();wp_enqueue_style('wcyk-settings',plugins_url('assets/settings.css',WCYK_FILE),[],WCYK_VERSION);wp_enqueue_script('wcyk-suite',plugins_url('assets/suite.js',WCYK_FILE),[],WCYK_VERSION,true);}
        });
        add_action('wp_ajax_wcyk_suite',[$this,'ajax']);
    }
    public function ajax(): void {
        if (!current_user_can('manage_options')) wp_send_json_error(['message'=>'Yetkisiz işlem.'],403);
        check_ajax_referer('wcyk_suite','nonce');
        try {
            $op=sanitize_key(wp_unslash($_POST['op']??''));
            $r=match($op) {
                'yurtici_probe'=>['message'=>API::probe(
                    sanitize_key(wp_unslash($_POST['probe_environment'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['probe_user'] ?? '')),
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- SOAP credentials are passed as data and must retain provider-defined characters.
                    wp_unslash($_POST['probe_password'] ?? '')
                )],
                'netgsm_headers'=>Rules::headers(),
                'sms_test'=>Rules::test_sms(sanitize_text_field(wp_unslash($_POST['phone']??''))),
                'relay_warehouses'=>(new Relay())->warehouses(),
                'relay_clear'=>['cleared'=>delete_transient('wcyk_warehouses')],
                default=>throw new \RuntimeException('Geçersiz işlem.')
            };
            if ($op === 'yurtici_probe') wp_send_json_success($r);
            wp_send_json_success(['message'=>wp_json_encode($r,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)]);
        } catch (\Throwable $e) {wp_send_json_error(['message'=>$e->getMessage()],400);}
    }
}
