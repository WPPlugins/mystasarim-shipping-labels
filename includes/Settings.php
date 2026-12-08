<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Settings {
    public static function get(): array {
        $settings=array_merge(['enabled'=>'no','environment'=>'test','payor'=>'1','trigger'=>'processing','complete'=>'yes','live_confirmed'=>'no',
            'sender_user'=>'','sender_secret'=>'','receiver_user'=>'','receiver_secret'=>'','test_user'=>'YKTEST','test_secret'=>'',
            'customer_code'=>'','language'=>'TR','layout'=>'100x150','sender_name'=>'','sender_address'=>'','sender_phone'=>'',
            'cargo_key_source'=>'random','allow_missing_waybill'=>'no','waybill_prefix'=>'','test_waybill'=>'TEST','allow_unpaid'=>'no','trackora'=>'no',
            'shopphp_enabled'=>'no','shopphp_key'=>'','shopphp_since'=>0,
            'entegra_field_status'=>'','entegra_field_cargo_code2'=>'','entegra_field_cargo_follow_url'=>'',
            'entegra_push_enabled'=>'no','entegra_api_user'=>'','entegra_api_secret'=>'','entegra_api_supplier_id'=>'',
            'notify_email'=>'no','notify_sms'=>'no','notify_whatsapp'=>'no','defer_transactional_emails'=>'yes',
            'notify_registered'=>'no','notify_dispatched'=>'yes','notify_delivered'=>'yes','notify_cancelled'=>'yes','notify_returning'=>'yes','notify_returned'=>'yes',
            'delivery_rules'=>'','invoice_fields'=>'yes','address_min'=>'10','address_max'=>'200',
            'notification_text'=>'{store}: #{order} siparişinizin {carrier} kargo durumu: {status}. Takip: {tracking}',
            'netgsm_user'=>'','netgsm_secret'=>'','netgsm_header'=>'',
            'wa_phone_id'=>'','wa_secret'=>'','wa_version'=>'','wa_template'=>'kargo_durumu','wa_language'=>'tr'],class_exists(Suite::class)?Suite::defaults():[],(array)get_option('wcyk_settings',[]));
        if (($settings['message_tckn_format']??'')==='TC kimlik numarası girildiğinde 11 rakam olmalıdır.') $settings['message_tckn_format']=Messages::defaults()['message_tckn_format'];
        if (in_array($settings['fulfilment_mode']??'direct',['manual','entegra'],true)) {$settings['enabled']='no';$settings['relay_enabled']='no';}
        return $settings;
    }
    public static function environment(): string { return self::get()['environment']; }
    public static function address_limits(?array $s=null): array {
        $s??=self::get();$min=(int)($s['address_min']??10);$max=(int)($s['address_max']??200);
        return $min>=1 && $max<=200 && $min<$max?[$min,$max]:[10,200];
    }
    public static function seal(string $value): string {
        $iv=random_bytes(12);$tag='';
        $cipher=openssl_encrypt($value,'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,$iv,$tag);
        if ($cipher===false) throw new \RuntimeException('Şifre kaydedilemedi.');
        return base64_encode($iv.$tag.$cipher);
    }
    public static function unseal(string $value): string {
        $raw=base64_decode($value,true);
        if ($raw===false || strlen($raw)<28) throw new \RuntimeException('Şifre kaydı geçersiz.');
        $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
        if ($plain===false) throw new \RuntimeException('WordPress şifreleme anahtarı değişmiş; servis şifresini yeniden girin.');
        return $plain;
    }
    public static function credentials(array $s): array {
        if ($s['enabled']!=='yes') throw new \RuntimeException('Kargo bağlantısı kapalı.');
        if (!in_array($s['environment'],['test','live'],true) || !in_array($s['payor'],['1','2'],true)) throw new \RuntimeException('Geçersiz ortam veya ödeme tipi.');
        if ($s['environment']==='live' && $s['live_confirmed']!=='yes') throw new \RuntimeException('Canlı kullanım için IP, hesap ve şube testi onayı gerekli.');
        $prefix=$s['environment']==='test'?'test':($s['payor']==='1'?'sender':'receiver');
        $user=trim($s[$prefix.'_user']);
        $pass=$s[$prefix.'_secret']!==''?self::unseal($s[$prefix.'_secret']):($prefix==='test' && $user==='YKTEST'?'YK':'');
        if ($user==='' || $pass==='' || ($prefix!=='test' && strcasecmp($user,'YKTEST')===0)) throw new \RuntimeException('Seçilen ödeme tipinin servis kullanıcı bilgileri eksik/geçersiz.');
        return ['wsUserName'=>$user,'wsPassword'=>$pass];
    }
    public function boot(): void {
        add_action('admin_menu', static function (): void {
            $redirect = static function (): void {
                wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=wcyk'));
                exit;
            };
            $screen = add_submenu_page(Reports::PAGE, 'MYS Tasarım Shipping and Labels Ayarları', 'Ayarlar', 'manage_options', 'wcyk-settings', $redirect);
            if ($screen) add_action('load-'.$screen, $redirect);
        }, 91);
        add_filter('parent_file', static function ($parent) {
            return self::isSettingsTab() ? Reports::PAGE : $parent;
        });
        add_filter('submenu_file', static function ($submenu) {
            return self::isSettingsTab() ? 'wcyk-settings' : $submenu;
        });
        add_filter('woocommerce_settings_tabs_array',static function ($tabs) {$tabs['wcyk']=__('MYS Tasarım Shipping and Labels','mystasarim-shipping-labels');return $tabs;},50);
        add_action('woocommerce_settings_tabs_wcyk',[$this,'render']);
        add_action('woocommerce_update_options_wcyk',[$this,'save']);
    }
    public static function isSettingsTab(): bool {
        global $plugin_page;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin menu selection.
        return $plugin_page === 'wc-settings' && sanitize_key(wp_unslash($_GET['tab'] ?? '')) === 'wcyk' && current_user_can('manage_options');
    }
    public function fields(): array {
        return array_merge(['enabled'=>['Bağlantıyı etkinleştir',['no'=>'Kapalı','yes'=>'Açık']],
            'invoice_fields'=>['Ödemede fatura tipi ve kimlik alanlarını göster',['yes'=>'Göster','no'=>'Gizle']],
            'address_min'=>['Adres en az karakter',null], 'address_max'=>['Adres en fazla karakter',null],
            'environment'=>['Ortam',['test'=>'Test','live'=>'Canlı']], 'payor'=>['Kargo ücretini ödeyen',['1'=>'Gönderici (GÖ hesabı)','2'=>'Alıcı (AÖ hesabı)']],
            'trigger'=>['Otomatik oluşturma durumu',array_combine(array_map(static fn($v)=>substr($v,3),array_keys(wc_get_order_statuses())),array_values(wc_get_order_statuses()))],
            'allow_unpaid'=>['Ödenmemiş siparişe izin (örn. on-hold)',['no'=>'Hayır','yes'=>'Evet, bu durum için açık onay veriyorum']],
            'complete'=>['Teslimde tamamla',['yes'=>'Evet','no'=>'Hayır']], 'live_confirmed'=>['IP erişimi, hesap ve şube testi onayı',['no'=>'Henüz onaylanmadı','yes'=>'Teyit edildi']],
            'test_user'=>['Test hesabı kullanıcı adı',null], 'test_password'=>['Test şifresi (boş: koru)',null],
            'sender_user'=>['Canlı GÖ kullanıcı adı',null], 'sender_password'=>['Canlı GÖ şifresi (boş: koru)',null],
            'receiver_user'=>['Canlı AÖ kullanıcı adı',null], 'receiver_password'=>['Canlı AÖ şifresi (boş: koru)',null],
            'customer_code'=>['Müşteri kodu (bilgi amaçlı)',null], 'language'=>['Servis dili',['TR'=>'TR']],
            'layout'=>['Etiket boyutu',['100x150'=>'100 × 150 mm','100x100'=>'100 × 100 mm','80x100'=>'80 × 100 mm','100x60'=>'100 × 60 mm','100x135'=>'100 × 135 mm','A4'=>'A4','A5'=>'A5','A6'=>'A6','custom'=>'Özel ölçü']],
            'sender_name'=>['Gönderici unvanı',null], 'sender_address'=>['Gönderici adresi',null], 'sender_phone'=>['Gönderici telefonu',null],
            'cargo_key_source'=>['CargoKey kaynağı',['random'=>'Benzersiz rastgele kod','order_number'=>'WooCommerce sipariş numarası (Entegra Kampanya Kodu)']],
            'allow_missing_waybill'=>['Sevk belgesi oluşmadan Yurtiçi ön kaydı',['no'=>'Sevk belgesi numarası gerekli','yes'=>'Numara boşsa alanı göndermeden ön kayıt aç']],
            'waybill_prefix'=>['Sevk belgesi no ön eki (yalnızca gerçek belge numaranızla eşleşiyorsa)',null],
            'test_waybill'=>['Test sevk belgesi ön eki',null], 'trackora'=>['Trackora alanına da yaz',['no'=>'Hayır','yes'=>'Evet (takip sunumu tekrarlanabilir)']],
            'shopphp_enabled'=>['ShopPHP sipariş bağlantısı',['no'=>'Kapalı','pilot'=>'Pilot (tek sentetik sipariş)','yes'=>'Açık (gerçek siparişler)']],
            'entegra_field_status'=>['status — Entegra sipariş durumu alanı',null],
            'entegra_field_cargo_code2'=>['cargo_code2 — Entegra kargo takip numarası alanı',null],
            'entegra_field_cargo_follow_url'=>['cargo_follow_url — Entegra kargo takip bağlantısı alanı',null],
            'entegra_push_enabled'=>['Manuel sevk bilgilerini Entegra’ya gönder',['no'=>'Kapalı','yes'=>'Açık']],
            'entegra_api_user'=>['Entegra Web API e-posta adresi',null],
            'entegra_api_password'=>['Entegra Web API şifresi',null],
            'entegra_api_supplier_id'=>['Entegra mağaza bağlantı kimliği (supplier_id)',null],
            'notify_email'=>['Kargo durumunda e-posta',['no'=>'Kapalı','yes'=>'Açık']],
            'defer_transactional_emails'=>['E-postaları arka planda gönder',['yes'=>'Açık','no'=>'Kapalı']],
            'notify_sms'=>['Netgsm SMS',['no'=>'Kapalı','yes'=>'Açık']],
            'notify_whatsapp'=>['WhatsApp (Meta Cloud API)',['no'=>'Kapalı','yes'=>'Açık']],
            'notify_registered'=>['Gönderi kaydı oluşturulunca bildir',['no'=>'Hayır','yes'=>'Evet']],
            'notify_dispatched'=>['Taşımaya geçince bildir',['no'=>'Hayır','yes'=>'Evet']],
            'notify_delivered'=>['Teslim edilince bildir',['no'=>'Hayır','yes'=>'Evet']],
            'notify_cancelled'=>['Kargo iptalinde bildir',['no'=>'Hayır','yes'=>'Evet']],
            'notify_returning'=>['İade süreci başlayınca bildir',['no'=>'Hayır','yes'=>'Evet']],
            'notify_returned'=>['Göndericiye iade edilince bildir',['no'=>'Hayır','yes'=>'Evet']],
            'delivery_rules'=>['Kargo teslimatında dikkat edilecekler (takip bağlantısıyla paylaşılır; en fazla 600 karakter)',null],
            'notification_text'=>['SMS / e-posta metni: {store}, {order}, {status}, {tracking}, {number}, {carrier}',null],
            'netgsm_user'=>['Netgsm API kullanıcı adı',null], 'netgsm_password'=>['Netgsm API şifresi (boş: koru)',null],
            'netgsm_header'=>['Netgsm onaylı SMS başlığı',null],
            'wa_phone_id'=>['WhatsApp Phone Number ID',null], 'wa_password'=>['Meta erişim tokeni (boş: koru)',null],
            'wa_version'=>['Meta uygulamanızın desteklediği Graph API sürümü (örn. vXX.0)',null],
            'wa_template'=>['WhatsApp onaylı utility şablon adı (4 gövde değişkeni)',null],
            'wa_language'=>['WhatsApp şablon dil kodu (örn. tr)',null]],class_exists(Suite::class)?Suite::fields():[]);
    }
    public function render(): void { SettingsUI::render($this); }
    public function save(): void {
        if (!current_user_can('manage_options')) return;
        check_admin_referer('wcyk_settings','wcyk_settings_nonce');
        try {
            $s=self::get(); $previousShopPhpMode=$s['shopphp_enabled'];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The nonce-protected settings map is validated field-by-field below and in Suite::validate(); credentials retain their original bytes.
            $input=isset($_POST['wcyk']) && is_array($_POST['wcyk'])?wp_unslash($_POST['wcyk']):[];
            foreach ($this->fields() as $key=>[$label,$choices]) {
                if (str_ends_with($key,'_password')) continue;
                $raw=is_scalar($input[$key]??'')?(string)($input[$key]??''):'';
                $value=($key==='delivery_rules'||$key==='routing_rules'||str_starts_with($key,'event_text_')||str_starts_with($key,'message_'))?sanitize_textarea_field($raw):sanitize_text_field($raw);
                if ($choices!==null && !array_key_exists($value,$choices)) throw new \RuntimeException('Geçersiz ayar: '.$key);
                if (str_ends_with($key,'_user') && $value!==$s[$key]) $s[str_replace('_user','_secret',$key)]='';
                if ($key==='relay_user' && $value!==$s[$key]) $s['relay_hook_secret']='';
                if ($key==='wa_phone_id' && $value!==$s[$key]) $s['wa_secret']='';
                $s[$key]=$value;
            }
            foreach (['test','sender','receiver','netgsm','wa','relay','relay_hook','entegra_api'] as $p) {
                $pass=$input[$p.'_password']??'';
                if (!is_string($pass)) throw new \RuntimeException('Geçersiz şifre.');
                if ($pass!=='') $s[$p.'_secret']=self::seal($pass);
            }
            if ($s['entegra_api_supplier_id']!=='' && !preg_match('/^[1-9][0-9]{0,14}$/D',$s['entegra_api_supplier_id'])) throw new \RuntimeException('Geçerli bir Entegra mağaza bağlantı kimliği girin.');
            if ($s['entegra_push_enabled']==='yes' && (!is_email($s['entegra_api_user']) || $s['entegra_api_secret']==='')) throw new \RuntimeException('Manuel sevk aktarımı için Entegra Web API hesabı gerekir.');
            if(in_array($s['fulfilment_mode'],['manual','entegra'],true)){$s['enabled']='no';$s['relay_enabled']='no';}
            if ($s['enabled']==='yes') self::credentials($s);
            if (class_exists(Suite::class)) $s=Suite::validate($s,$input);
            if (!ctype_digit($s['address_min']) || !ctype_digit($s['address_max']) || self::address_limits($s)!==[(int)$s['address_min'],(int)$s['address_max']]) {
                throw new \RuntimeException('Adres sınırlarını 1–200 karakter içinde girin. En az değer en fazla değerden küçük olmalı.');
            }
            if ($s['shopphp_enabled']!=='no') {
                if (!str_starts_with(rest_url(), 'https://')) throw new \RuntimeException('ShopPHP bağlantısı için WordPress REST adresi HTTPS olmalı.');
                $modeChanged=$previousShopPhpMode!==$s['shopphp_enabled'];
                if ($modeChanged || $s['shopphp_key']==='' || ($input['shopphp_rotate']??'')==='1') $s['shopphp_key']=bin2hex(random_bytes(32));
                if ($modeChanged || !(int)$s['shopphp_since']) $s['shopphp_since']=time();
            } else {
                $s['shopphp_key']='';
                $s['shopphp_since']=0;
            }
            if (Protocol::length($s['delivery_rules'])>600) throw new \RuntimeException('Teslimat notu en fazla 600 karakter olmalı.');
            if (Protocol::length($s['notification_text'])>500 || trim($s['notification_text'])==='') throw new \RuntimeException('Bildirim şablonu 1–500 karakter olmalı.');
            if ($s['notify_sms']==='yes' && ($s['netgsm_user']==='' || $s['netgsm_secret']==='' || !preg_match('/^[A-Za-z0-9 ]{3,11}$/D',$s['netgsm_header']))) throw new \RuntimeException('Netgsm kullanıcı/şifre ve 3–11 karakter onaylı başlık gerekli.');
            if ($s['notify_whatsapp']==='yes' && (!preg_match('/^v[0-9]{1,3}\.[0-9]{1,2}$/D',$s['wa_version']) || !preg_match('/^[0-9]{5,30}$/D',$s['wa_phone_id'])
                || $s['wa_secret']==='' || !preg_match('/^[a-z0-9_]{1,512}$/D',$s['wa_template']) || !preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D',$s['wa_language']))) throw new \RuntimeException('WhatsApp Phone Number ID, token, sürüm ve onaylı şablon bilgileri gerekli.');
            update_option('wcyk_settings',$s,false);
        } catch (\Throwable $e) {\WC_Admin_Settings::add_error($e->getMessage());}
    }
}
