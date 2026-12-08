<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Appearance {
    public static function defaults(): array {
        return [
            'tracking_animation' => 'yes',
            'tracking_live' => 'yes',
            'tracking_accent' => '#2563eb',
            'tracking_background' => '#ffffff',
            'tracking_border_color' => '#dbe5ed',
            'tracking_radius' => '24',
            'tracking_border_width' => '1',
            'carrier_designs' => [],
        ];
    }

    public static function fields(): array {
        return [
            'tracking_animation' => ['Kargo takip animasyonu', ['yes' => 'Açık', 'no' => 'Kapalı']],
            'tracking_live' => ['Açık takip ekranını 30 saniyede bir güncelle', ['yes' => 'Açık', 'no' => 'Kapalı']],
            'tracking_accent' => ['Varsayılan vurgu rengi (#RRGGBB)', null],
            'tracking_background' => ['Kart arka plan rengi (#RRGGBB)', null],
            'tracking_border_color' => ['Kart kenarlık rengi (#RRGGBB)', null],
            'tracking_radius' => ['Kart köşe yuvarlaklığı', [
                '0' => 'Düz', '8' => '8 px', '16' => '16 px', '24' => '24 px', '32' => '32 px',
            ]],
            'tracking_border_width' => ['Kart kenarlık kalınlığı', [
                '0' => 'Yok', '1' => '1 px', '2' => '2 px', '3' => '3 px',
            ]],
        ];
    }
    public static function validate(array $s,array $input): array {
        unset($s['tracking_custom_css']);
        foreach (['tracking_accent', 'tracking_background', 'tracking_border_color'] as $field) {
            if (!is_string($s[$field]) || !preg_match('/^#[a-f0-9]{6}$/iD', $s[$field])) {
                throw new \RuntimeException('Kart renkleri #RRGGBB biçiminde olmalıdır.');
            }
        }
        foreach (['tracking_radius', 'tracking_border_width'] as $field) {
            if (!is_scalar($s[$field]) || !array_key_exists((string) $s[$field], self::fields()[$field][1])) {
                throw new \RuntimeException('Geçersiz kart görünüm seçeneği.');
            }
        }
        if (!array_key_exists('carrier_designs', $input)) {
            $input['carrier_designs'] = $s['carrier_designs'];
        }
        if(!is_array($input['carrier_designs']))throw new \RuntimeException('Geçersiz kargo görünüm ayarı.');
        $known=Carriers::all()+['custom'=>['name'=>'Özel / diğer kargo']];$out=[];
        foreach($input['carrier_designs'] as $code=>$row){if(!isset($known[$code])||!is_array($row))throw new \RuntimeException('Geçersiz kargo firması.');
            $logo=$row['logo_id']??'0';$color=$row['accent']??'';
            if(!is_scalar($logo)||!ctype_digit((string)$logo)||!is_string($color))throw new \RuntimeException('Geçersiz kargo görünüm alanı.');
            $id=(int)$logo;if($id && (!wp_attachment_is_image($id)||!in_array(get_post_mime_type($id),['image/png','image/jpeg','image/webp','image/gif'],true)))throw new \RuntimeException('Logo için PNG, JPEG, WebP veya GIF görseli seçin.');
            if($color!==''&&!preg_match('/^#[a-f0-9]{6}$/iD',$color))throw new \RuntimeException('Kargo rengi #RRGGBB biçiminde olmalıdır.');
            $out[$code]=['logo_id'=>$id,'accent'=>$color];
        }$s['carrier_designs']=$out;return $s;
    }
    private static function fold(string $name): string {return preg_replace('/[^a-z0-9]/','',strtolower(strtr($name,['İ'=>'i','ı'=>'i','Ş'=>'s','ş'=>'s','Ç'=>'c','ç'=>'c','Ü'=>'u','ü'=>'u','Ö'=>'o','ö'=>'o','Ğ'=>'g','ğ'=>'g'])));}
    public static function defaultLogo(string $code): string {
        if (!isset(Carriers::all()[$code])) return '';
        if ($code === 'hepsijet-entegrasyon') $code = 'hepsijet';
        foreach (['webp', 'png', 'jpg'] as $extension) {
            $asset = 'assets/carrier-logos/'.$code.'.'.$extension;
            if (is_file(__DIR__.'/../'.$asset)) return plugins_url($asset, WCYK_FILE);
        }
        return '';
    }

    public static function logo(string $code, int $attachment): string {
        $custom = $attachment && function_exists('wp_get_attachment_image_url') ? wp_get_attachment_image_url($attachment, 'medium') : '';
        return $custom ?: self::defaultLogo($code);
    }

    public static function logoImage(string $url, int $width = 76, int $height = 26): string {
        if ($url === '') return '';
        return '<img src="'.esc_url($url).'" alt="" width="'.$width.'" height="'.$height.'" style="object-fit:contain;vertical-align:middle;margin-inline-end:6px">';
    }

    public static function carrierLabel(string $carrier, string $source = ''): string {
        return self::logoImage(self::profile($carrier, $source)['logo']).esc_html($carrier);
    }
    private static function cardStyle(array $settings): string {
        $defaults = self::defaults();
        foreach (['tracking_background', 'tracking_border_color'] as $field) {
            if (!is_string($settings[$field] ?? null) || !preg_match('/^#[a-f0-9]{6}$/iD', $settings[$field])) {
                $settings[$field] = $defaults[$field];
            }
        }
        foreach (['tracking_radius', 'tracking_border_width'] as $field) {
            $value = $settings[$field] ?? '';
            if (!is_scalar($value) || !array_key_exists((string) $value, self::fields()[$field][1])) {
                $settings[$field] = $defaults[$field];
            }
        }
        return sprintf(
            'background-color:%s;border-color:%s;border-radius:%dpx;border-width:%dpx',
            $settings['tracking_background'],
            $settings['tracking_border_color'],
            (int) $settings['tracking_radius'],
            (int) $settings['tracking_border_width']
        );
    }
    public static function profile(string $carrier,string $source=''): array {
        $s=Settings::get();$code='custom';$all=Carriers::all();$fold=self::fold($carrier);
        foreach($all as $id=>$data)if($fold===self::fold($id)){$code=$id;break;}
        if($code==='custom')foreach($all as $id=>$data)if($fold===self::fold($data['name'])){$code=$id;break;}
        if ($code === 'custom') $code = ['mngkargo'=>'mng','dhlexpress'=>'dhl','fedexkargo'=>'fedex','tyexpress'=>'trendyol-express'][$fold] ?? 'custom';
        if($source==='relay'&&$fold===self::fold('hepsiJET'))$code='hepsijet-entegrasyon';
        $p=(array)($s['carrier_designs'][$code]??[]);$accent=(string)($p['accent']??'');if(!preg_match('/^#[a-f0-9]{6}$/iD',$accent))$accent=(string)$s['tracking_accent'];
        if(!preg_match('/^#[a-f0-9]{6}$/iD',$accent))$accent='#2563eb';
        return ['code'=>$code,'accent'=>$accent,'logo'=>self::logo($code,(int)($p['logo_id']??0)),'style'=>self::cardStyle($s)];
    }
    public static function model($order): array {
        $info=Shipping::info($order);$stage=$info['stage'];$waiting=$info['key']===''||(!$info['ready']&&$stage!=='cancelled');$carrier=$waiting?'Kargo hazırlanıyor':$info['carrier'];
        $status=$waiting?Shipping::dispatch($order)['label']:$info['status'];
        return ['order'=>$order->get_id(),'carrier'=>$carrier,'number'=>$waiting?'':$info['number'],'url'=>$info['ready']?$info['tracking']:'','stage'=>$waiting?'waiting':$stage,
            'status'=>$status,'rules'=>Shipping::rules($order),'profile'=>self::profile($info['carrier'],$info['source']),
            'pending'=>Messages::text('tracking_pending'),'unavailable'=>Messages::text('tracking_unavailable'),'delivery_title'=>Messages::text('delivery_title'),'hint'=>Messages::text('tracking_hint')];
    }
    public static function fingerprint(array $model): string {return hash('sha256',wp_json_encode($model));}
    public static function render($order): void {
        $m=self::model($order);$s=Settings::get();$stage=$m['stage'];$exception=in_array($stage,['cancelled','returning','returned','delivery_failed'],true);$step=match($stage){'registered'=>1,'dispatched','out_for_delivery','delivery_failed','returning'=>2,'delivered','returned'=>3,default=>0};
        $animated=$s['tracking_animation']==='yes';$live=$s['tracking_live']==='yes';$p=$m['profile'];
        echo '<section class="wcyk-tracking'.($animated?' wcyk-animated':'').($exception?' wcyk-exception':'').'" data-wcyk-tracking="1" data-order="'.esc_attr($m['order']).'" data-live="'.($live?'yes':'no').'" data-url="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('wcyk_tracking_'.$m['order'])).'" data-fingerprint="'.esc_attr(self::fingerprint($m)).'" style="--wcyk-accent:'.esc_attr($p['accent']).';'.esc_attr($p['style']).'" aria-label="Kargo durumu ve takibi">';
        echo '<header class="wcyk-tracking-head"><div class="wcyk-carrier-logo">';
        if($p['logo'])echo '<img src="'.esc_url($p['logo']).'" alt="'.esc_attr($m['carrier']).' logosu">';else echo '<span aria-hidden="true">'.esc_html(strtoupper(substr(self::fold($m['carrier']),0,2))).'</span>';
        echo '</div><div><small>SİPARİŞ #'.esc_html($order->get_order_number()).'</small><h3>'.esc_html($m['carrier']).'</h3></div><span class="wcyk-status-pill"><i aria-hidden="true"></i>'.esc_html($m['status']).'</span></header>';
        if($stage!=='cancelled') {
        echo '<div class="wcyk-route" style="--wcyk-progress:'.esc_attr((string)($step/3*100)).'%" data-stage="'.esc_attr($stage).'" aria-hidden="true"><span class="wcyk-route-fill"></span><span class="wcyk-truck"><svg viewBox="0 0 64 40" fill="none"><path d="M3 5h35v25H3zM38 15h13l10 10v5H38z" fill="currentColor"/><path d="M42 18h8l6 7H42z" fill="white"/><circle cx="16" cy="31" r="7" fill="#17253d"/><circle cx="49" cy="31" r="7" fill="#17253d"/><circle cx="16" cy="31" r="3" fill="white"/><circle cx="49" cy="31" r="3" fill="white"/></svg></span></div>';
        echo '<ol class="wcyk-steps" aria-label="Kargo aşamaları">';
        $steps=in_array($stage,['returning','returned'],true)?['Sipariş alındı','Kargo kaydı','İade yolunda','İade tamamlandı']:['Sipariş alındı','Kargo kaydı','Yolda','Teslim edildi'];
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The step indicator is a fixed checkmark or an integer.
        foreach($steps as $i=>$label)echo '<li class="'.($i<$step?'done':($i===$step?'current':'')).'"'.($i===$step?' aria-current="step"':'').'><span>'.($i<$step?'✓':(string)($i+1)).'</span>'.esc_html($label).'</li>';
        echo '</ol>';
        }
        if($exception)echo '<p class="wcyk-exception-note">'.esc_html($m['status']).'</p>';
        if($stage==='waiting')echo '<p class="wcyk-tracking-copy">'.esc_html($m['pending']).'</p>';
        if($m['number']!=='')echo '<div class="wcyk-tracking-number"><div><small>TAKİP NUMARASI</small><strong>'.esc_html($m['number']).'</strong></div>'.($m['url']?'<a href="'.esc_url($m['url']).'" target="_blank" rel="noopener noreferrer">Kargomu takip et <span aria-hidden="true">↗</span></a>':'').'</div>';
        if($m['number']!==''&&!$m['url']&&!$exception)echo '<p>'.esc_html($m['unavailable']).'</p>';
        if($m['rules']!==''&&$stage!=='cancelled')echo '<aside class="wcyk-delivery-note"><strong>'.esc_html($m['delivery_title']).'</strong><p>'.nl2br(esc_html($m['rules'])).'</p></aside>';
        echo '<footer><span>'.esc_html($m['hint']).'</span>'.($live?'<small class="wcyk-live-check">● Kayıt kontrolü açık</small>':'').'</footer></section>';
    }
    public function boot(): void {
        add_action('wp_enqueue_scripts',static function(){if(!is_account_page()&&!is_checkout())return;wp_enqueue_style('wcyk-tracking',plugins_url('assets/tracking.css',WCYK_FILE),[],WCYK_VERSION);wp_enqueue_script('wcyk-tracking',plugins_url('assets/tracking.js',WCYK_FILE),[],WCYK_VERSION,true);});
        add_action('wp_ajax_wcyk_tracking_state',[$this,'ajax']);
    }
    public function ajax(): void {
        $id=absint($_POST['order_id']??0);check_ajax_referer('wcyk_tracking_'.$id,'nonce');$o=wc_get_order($id);
        if(!$o||!is_user_logged_in()||((int)$o->get_customer_id()!==get_current_user_id()&&!current_user_can('manage_woocommerce')))wp_send_json_error(['message'=>'Yetkisiz sipariş.'],403);
        if(Settings::get()['tracking_live']!=='yes')wp_send_json_error(['message'=>'Durum yenileme kapalı.'],409);
        $o->read_meta_data(true);$model=self::model($o);ob_start();self::render($o);$html=ob_get_clean();wp_send_json_success(['fingerprint'=>self::fingerprint($model),'html'=>$html]);
    }
    public static function editor(array $s, string $code): void {
        $row = (array)($s['carrier_designs'][$code] ?? []);
        $id = (int)($row['logo_id'] ?? 0);
        $url = self::logo($code, $id);
        $default = self::defaultLogo($code);
        $base = 'wcyk[carrier_designs]['.$code.']';
        echo '<div class="wcyk-carrier-design" data-carrier="'.esc_attr($code).'"><h4>Logo ve takip kartı</h4><div class="wcyk-logo-preview" data-default-logo="'.esc_url($default).'">'.($url?'<img src="'.esc_url($url).'" alt="">':'<span>Logo eklenmedi</span>').'</div><input class="wcyk-logo-id" type="hidden" name="'.esc_attr($base.'[logo_id]').'" value="'.esc_attr((string)$id).'"><p><button type="button" class="button wcyk-pick-logo">Logo seç / yükle</button> <button type="button" class="button wcyk-remove-logo">'.($default?'Varsayılan logoya dön':'Logoyu kaldır').'</button></p><p><label>Vurgu rengi <input type="text" class="regular-text" name="'.esc_attr($base.'[accent]').'" value="'.esc_attr($row['accent']??'').'" placeholder="#ef4444"></label></p>';
        self::carrierValues($code);
        echo '</div>';
    }

    public static function carrierValues(string $code): void {
        $description=match($code) {
            'yurtici'=>'Doğrudan Yurtiçi modunda eklenti CargoKey ve InvoiceKey, alıcı adı, adresi, il ve ilçe, telefon, e-posta, paket adedi, varsa kg/desi ve sevk belgesi numarasını gönderir. Varsayılan CargoKey canlıda WCYL, testte WCYT ile başlar. Sipariş numarası seçilirse benzersiz, 1–20 rakamlı numara aynen kullanılır. Entegra Kampanya Kodu için sipariş numarası aktarımı açık olmalıdır. Yurtiçi takip numarası ayrı bir değerdir.',
            'hepsijet-entegrasyon'=>'KargoKit bağlantısıyla sipariş ID, paket desisi, gönderi tipi ve tarihi, alıcı adı, telefon, e-posta, adres, mağaza adresi ve seçili depo ID gönderilir. Takip numarası servis yanıtından alınır.',
            default=>'Manuel girişte eklenti taşıyıcıya gönderi isteği yapmaz. Firma, takip numarası, takip bağlantısı ve kargo durumu siparişe kaydedilir. Takip bağlantısı, varsa firma şablonundan oluşturulabilir.',
        };
        echo '<div class="notice notice-info inline"><p><strong>Gönderilen ve kaydedilen değerler</strong></p><p>'.esc_html($description).'</p></div>';
    }
}
