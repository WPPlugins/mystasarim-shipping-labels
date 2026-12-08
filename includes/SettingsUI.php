<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class SettingsUI {
    public static function groups(): array {return ['general'=>'Genel','operations'=>'Kargo Operasyonu','entegra'=>'Entegra','events'=>'Olay mesajları','yurtici'=>'Yurtiçi API','address'=>'Adres ve ödeme','invoice'=>'Fatura ve TC','messages'=>'Uyarı metinleri','tracking'=>'Takip görünümü','carriers'=>'Kargo firmaları','email'=>'E-posta','sms'=>'Netgsm SMS','whatsapp'=>'WhatsApp','rules'=>'SMS kuralları','agreements'=>'Sözleşmeler','labels'=>'Etiket','relay'=>'Hepsijet / KargoKit','legacy'=>'Eski kayıtlar','system'=>'Sistem ve yardım'];}
    public static function group(string $key): string {
        if(str_starts_with($key,'entegra_')||in_array($key,['shopphp_enabled','fulfilment_mode','external_notifications','cargo_key_source'],true))return 'entegra';
        if(str_starts_with($key,'event_text_'))return 'events';
        if(in_array($key,['sync_dispatch','packing_mode','desi_divisor','routing_rules'],true))return 'operations';
        if(str_starts_with($key,'message_'))return 'messages';
        if(str_starts_with($key,'tracking_'))return 'tracking';
        if(str_starts_with($key,'netgsm_')||$key==='notify_sms')return 'sms';
        if(str_starts_with($key,'wa_')||$key==='notify_whatsapp')return 'whatsapp';
        if(str_starts_with($key,'relay_'))return 'relay';
        if(str_starts_with($key,'agreement_')||$key==='agreements')return 'agreements';
        if(str_starts_with($key,'label_')||$key==='layout'||str_starts_with($key,'sender_')&&in_array($key,['sender_name','sender_address','sender_phone'],true))return 'labels';
        if(in_array($key,['invoice_fields','show_tckn','require_tckn','tckn_limit_enabled','tckn_limit','corporate_fields','require_corporate','mask_invoice_numbers'],true))return 'invoice';
        if(in_array($key,['places','checkout_sort','checkout_hide_postcode','account_sort','account_hide_postcode','ship_different_default','address_min','address_max'],true))return 'address';
        if(in_array($key,['manual_enabled','default_carrier','disabled_carriers'],true))return 'carriers';
        if(in_array($key,['recognize','recognize_mode','recognize_status','carrier_meta','number_meta','url_meta','trackora'],true))return 'legacy';
        if($key==='sms_automation')return 'rules';
        if(in_array($key,['notify_email','defer_transactional_emails'],true))return 'email';
        if(in_array($key,['customer_column','delivery_rules','notification_text'],true)||str_starts_with($key,'notify_'))return 'general';
        return 'yurtici';
    }
    private static function field(string $key,array $field,array $s): void {
        [$label,$choices]=$field;echo '<tr><th><label for="wcyk_'.esc_attr($key).'">'.esc_html($label).'</label></th><td>';
        if($choices!==null){echo '<select id="wcyk_'.esc_attr($key).'" name="wcyk['.esc_attr($key).']">';foreach($choices as $v=>$text)echo '<option value="'.esc_attr($v).'" '.selected($s[$key],$v,false).'>'.esc_html($text).'</option>';echo '</select>';}
        elseif(str_starts_with($key,'event_text_')||$key==='routing_rules'||str_starts_with($key,'message_')||in_array($key,['notification_text','delivery_rules'],true))echo '<textarea id="wcyk_'.esc_attr($key).'" name="wcyk['.esc_attr($key).']" rows="4" cols="55" maxlength="'.($key==='notification_text'?500:600).'">'.esc_textarea($s[$key]).'</textarea>';
        elseif($key==='tckn_limit')echo '<input id="wcyk_tckn_limit" name="wcyk[tckn_limit]" type="number" min="0" max="999999999.99" step="0.01" value="'.esc_attr($s[$key]).'">';
        elseif(in_array($key,['address_min','address_max'],true))echo '<input id="wcyk_'.esc_attr($key).'" name="wcyk['.esc_attr($key).']" type="number" min="1" max="200" step="1" value="'.esc_attr($s[$key]).'">';
        else echo '<input id="wcyk_'.esc_attr($key).'" class="regular-text" type="'.(str_ends_with($key,'_password')?'password':'text').'" autocomplete="new-password" name="wcyk['.esc_attr($key).']" value="'.esc_attr($s[$key]??'').'">';
        echo '</td></tr>';
    }
    public static function render(Settings $settings): void {
        if(!current_user_can('manage_options')){echo '<p>Ayarlar yalnızca yöneticiye açıktır.</p>';return;}
        $s=Settings::get();wp_nonce_field('wcyk_settings','wcyk_settings_nonce');
        echo '<div class="wcyk-settings wcyk-suite" data-url="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('wcyk_suite')).'"><input type="hidden" name="wcyk[suite_edit]" value="1">';
        echo '<header class="wcyk-settings-hero wcyk-branded-hero"><div class="wcyk-brand-banner" aria-hidden="true"></div>';
        echo '<div class="wcyk-brand-heading"><h2>Kargo ayarları</h2><p>Taşıyıcı bağlantılarını, takip ekranını ve bildirimleri yönetin.</p><div class="wcyk-settings-shortcuts"><span class="wcyk-env-badge">'.esc_html($s['environment']==='live'?'Canlı ortam':'Test ortamı').' · '.esc_html(WCYK_VERSION).'</span><a href="'.esc_url(admin_url('admin.php?page=wcyk-operations')).'">Operasyonları aç <span aria-hidden="true">↗</span></a></div></div></header>';
        echo '<div class="wcyk-settings-layout"><nav class="wcyk-settings-tabs" role="tablist" aria-label="Kargo ayar bölümleri" aria-orientation="vertical">';
        $groups=self::groups();
        $carrierGroups=array_intersect_key($groups,array_flip(['yurtici','carriers','relay']));
        $apiCarriers = ['yurtici'=>Carriers::all()['yurtici'], 'hepsijet-entegrasyon'=>['name'=>'hepsiJET / KargoKit']]
            + Carriers::all() + ['custom'=>['name'=>'Özel / diğer kargo'], 'shared'=>['name'=>'Ortak ayarlar']];
        $tabs=array_diff_key($groups,$carrierGroups);
        $tabs=array_slice($tabs,0,3,true)+['api'=>'API Entegrasyon']+array_slice($tabs,3,null,true);
        $navigation=[
            'Gönderi yönetimi'=>['general','operations','api','entegra','tracking','labels','legacy'],
            'Müşteri ve ödeme'=>['address','invoice','messages','agreements'],
            'Bildirimler ve destek'=>['events','email','sms','whatsapp','rules','system'],
        ];
        foreach ($navigation as $label=>$ids) {
            echo '<div class="wcyk-settings-tab-group" role="presentation"><p aria-hidden="true">'.esc_html($label).'</p>';
            foreach ($ids as $id) {
                echo '<button type="button" role="tab" id="wcyk-tab-'.esc_attr($id).'" aria-controls="wcyk-panel-'.esc_attr($id).'" data-wcyk-tab="'.esc_attr($id).'">'.esc_html($tabs[$id]).'</button>';
            }
            echo '</div>';
        }
        echo '</nav><div class="wcyk-settings-content">';
        foreach($tabs as $tab=>$title){
            echo '<section id="wcyk-panel-'.esc_attr($tab).'" class="wcyk-settings-panel" role="tabpanel" aria-labelledby="wcyk-tab-'.esc_attr($tab).'" data-wcyk-panel="'.esc_attr($tab).'"><h2>'.esc_html($title).'</h2>';
            if ($tab === 'api') {
                echo '<div class="wcyk-carrier-tabs" role="tablist" aria-label="Kargo firmaları">';
                foreach ($apiCarriers as $code => $data) {
                    $logo = Appearance::logo($code, (int)($s['carrier_designs'][$code]['logo_id'] ?? 0));
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- logoImage escapes the URL and uses fixed integer dimensions.
                    echo '<button type="button" role="tab" id="wcyk-api-tab-'.esc_attr($code).'" aria-controls="wcyk-api-panel-'.esc_attr($code).'" data-wcyk-api-tab="'.esc_attr($code).'">'.Appearance::logoImage($logo, 56, 22).esc_html($data['name']).'</button>';
                }
                echo '</div>';
            }
            foreach($tab==='api'?$apiCarriers:[$tab=>['name'=>$title]] as $code=>$section){
            $id = $tab === 'api' ? match($code) {'yurtici'=>'yurtici','hepsijet-entegrasyon'=>'relay','shared'=>'carriers',default=>'manual-carrier'} : $tab;
            if($tab==='api') echo '<section role="tabpanel" id="wcyk-api-panel-'.esc_attr($code).'" aria-labelledby="wcyk-api-tab-'.esc_attr($code).'" data-wcyk-api-panel="'.esc_attr($code).'"><h3>'.esc_html($carrierGroups[$id]??$section['name']).'</h3>';
            if($id==='operations')echo '<p>Kargo yöntemi eşleştirmeleri tercih bilgisidir. Otomatik bağlantısı olmayan firmaya gönderi açılmaz. Kg ve desi değerleri ürün verilerinden hesaplanan tahminlerdir.</p><p><a class="button" href="'.esc_url(admin_url('admin.php?page=wcyk-operations')).'">Kargo operasyon paneli</a></p>';
            if ($id === 'entegra') {
                echo '<h3>Manuel sevk güncellemesi</h3><p>Canlı modda, Entegra’da eşleşen WooCommerce siparişine takip numarası, varsa takip bağlantısı ve Kargolandı durumu gönderilir. Hesabınız birden çok WooCommerce mağazasına bağlıysa mağaza bağlantı kimliğini girin.</p>';
                echo '<p>Entegra / harici ERP modu gönderi yönetimini Entegra’ya bırakır. Takip numarası tek başına sevk teyidi sayılmaz.</p>';
                echo '<p>Barkod bekleme, Yurtiçi ile gönderilecek yeni siparişleri <strong>Kargo Kodu Bekleniyor</strong> durumuna alır. Entegra yalnızca hazır sipariş durumlarını çekmelidir. Canlı otomasyondan önce Kampanya Kodu ve DİA irsaliye barkodunu pilot siparişle doğrulayın.</p>';
                echo '<h3>Entegra’dan otomatik takip kodu al (Zorem AST uyumu)</h3>';
                echo '<p>Gönderi yönetimini <strong>Entegra / harici ERP</strong> olarak kaydedin ve Entegra’nın WooCommerce sipariş ayarlarında <strong>Otomatik Kargo Takip Kodu Gönder</strong> seçeneğini açın. Entegra, WooCommerce okuma/yazma API anahtarıyla takip kodunu <code>POST /wp-json/wc/v3/orders/{sipariş_id}/shipment-trackings</code> adresine gönderir.</p>';
                echo '<p>Takip bilgisi sipariş ekranına ve müşteri takip görünümüne kaydedilir. ShopPHP üzerinden Entegra’ya gönderilen CargoKey, Kampanya Kodu alanına karşılık gelir.</p>';
            }
            if($id==='events')echo '<p>Boş alan genel şablonu kullanır. Değişkenler: {store}, {order}, {carrier}, {status}, {number}, {tracking}. WhatsApp için Meta onaylı şablon kullanımı devam eder.</p>';
            if($id==='invoice')echo '<p>TC tutar sınırı dahil uygulanır. Örneğin 12.000 TL sınırında 12.000 TL ve üzeri bireysel siparişlerde TC zorunludur. Her zaman zorunlu seçeneği açıkken tutara bakılmaz.</p>';
            if($id==='messages')echo '<p>Müşteri uyarılarını buradan düzenleyin. TC metinlerinde <code>{limit}</code>, <code>{total}</code> ve <code>{currency}</code> kullanılabilir. Metinler düz yazıdır.</p>';
            if($id==='tracking')echo '<p>Animasyon kayıtlı kargo aşamasını gösterir. Canlı yenileme mağaza kaydını okur; taşıyıcıya yeni gönderi veya sorgu isteği yapmaz. CSS örneği: <code>border-radius:24px; background-color:#ffffff;</code></p>';
            if ($id !== 'manual-carrier') {
                echo '<table class="form-table">';
                foreach ($settings->fields() as $key=>$field) {
                    if (self::group($key)===$id && !str_starts_with($key,'entegra_field_')) self::field($key,$field,$s);
                }
                echo '</table>';
            }
            if ($id==='entegra') {
                echo '<h3>WooCommerce → Entegra alan eşlemesi</h3><p>Entegra’da kullanılacak alan adlarını girin. Bu kayıtlar eşleme bilgisi olarak saklanır. Otomatik güncelleme için Entegra tarafında desteklenen bir aktarım bağlantısı gerekir.</p>';
                echo '<table class="form-table">';
                foreach ($settings->fields() as $key=>$field) {
                    if (str_starts_with($key,'entegra_field_')) self::field($key,$field,$s);
                }
                echo '</table>';
                echo '<h3>ShopPHP sipariş bağlantısı</h3>';
                ShopPhp::settings($s);
            }
            if($id==='address')Checkout::editor($s);
            if($id==='rules')Rules::editor($s['sms_rules']);
            if($id==='agreements'){echo '<p>Yayımlanmış WordPress sayfalarını şablon olarak seçin. Siparişe özel arşiv sonradan yapılan metin değişikliklerinden etkilenmez.</p>';Agreements::editor($s['contracts']);}
            if($id==='manual-carrier')echo '<p>Bu firma için takip bilgisi sipariş ekranından manuel kaydedilir.</p>';
            if($id==='yurtici')echo '<p>Onaylanmış canlı Yurtiçi gönderisinin CargoKey değeri WooCommerce sipariş API’sinde <code>cargo_code</code> ve <code>kargokodu</code> olarak sunulur. Entegra’nın WooCommerce bağlantısında Kampanya Kodu eşlemesi ayrıca doğrulanmalıdır.</p>';
            if($id==='sms')echo '<div class="wcyk-provider-tools"><p>İşlemler kaydedilmiş hesap ayarlarıyla yapılır.</p><button type="button" class="button wcyk-suite-action" data-op="netgsm_headers">Netgsm başlıklarını / bağlantıyı kontrol et</button><p><input class="wcyk-test-phone" type="tel" placeholder="Test alıcı: 5XXXXXXXXX"> <button type="button" class="button wcyk-suite-action" data-op="sms_test">Test SMS gönder</button></p><pre class="wcyk-suite-result" role="status"></pre></div>';
            if($id==='relay')echo '<div class="wcyk-provider-tools"><button type="button" class="button wcyk-suite-action" data-op="relay_warehouses">KargoKit depolarını getir</button> <button type="button" class="button wcyk-suite-action" data-op="relay_clear">Depo önbelleğini temizle</button><pre class="wcyk-suite-result" role="status"></pre></div>';
            if($id==='yurtici')echo '<p>GÖ ve AÖ ayrı hesaplardır. Test kayıtları Entegra alanlarına aktarılmaz. Sevk belgesi numarası gerçek ticari belgenizle eşleşmelidir.</p>';
            if ($id === 'yurtici') echo '<div class="wcyk-provider-tools"><h3>Yurtiçi Kargo bağlantı testi</h3><p>Test sunucudan yalnızca gönderi sorgusu yapar. Buraya girilen bilgiler kaydedilmez.</p><p><label>Test edilecek ortam <select class="wcyk-probe-environment"><option value="live">Canlı</option><option value="test">Test</option></select></label></p><p><label>Test için servis kullanıcı adı <input class="wcyk-probe-user" type="text" maxlength="128" autocomplete="off"></label></p><p><label>Test için servis şifresi <input class="wcyk-probe-password" type="password" maxlength="256" autocomplete="new-password"></label></p><button type="button" class="button wcyk-suite-action" data-op="yurtici_probe">Bağlantıyı test et</button><pre class="wcyk-suite-result" role="status"></pre></div>';
            if($id==='whatsapp')echo '<p>Meta onaylı utility şablonu ve sipariş bazlı müşteri izni gerekir. Şablon sırası: sipariş, durum, takip numarası, takip bağlantısı.</p>';
            if($id==='system')echo '<h3>Sistem raporu</h3><pre>'.esc_html(wp_json_encode(Suite::report(),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre><p>Önce test siparişi oluşturun; takip ve bildirim akışlarını doğruladıktan sonra canlı bağlantıları yapılandırın. Şifreler WordPress AUTH salt anahtarına bağlı olarak korunur.</p>';
            if($tab==='api') {
                if ($code !== 'shared') Appearance::editor($s, $code);
                echo '</section>';
            }
            }
            echo '</section>';
        }echo '</div></div><p class="wcyk-settings-save-hint">Sekmeler arasında geçiş yapmak değişiklikleri kaydetmez. Tüm sekmeler için aşağıdaki Değişiklikleri kaydet düğmesini kullanın.</p></div>';
    }
}
