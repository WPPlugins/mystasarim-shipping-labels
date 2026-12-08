<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
/** Shared fulfilment preferences. External ERP mode never opens a second carrier shipment. */
final class Operations {
    public const CODE_WAIT = 'wcyk-code-wait';

    public static function defaults(): array {
        $d=['fulfilment_mode'=>'direct','entegra_code_gate'=>'no','external_notifications'=>'no','sync_dispatch'=>'yes','packing_mode'=>'combined','desi_divisor'=>'3000','label_images'=>'no','routing_rules'=>''];
        foreach(['registered','dispatched','out_for_delivery','delivery_failed','delivered','cancelled','returning','returned'] as $stage)$d['event_text_'.$stage]='';
        $d['notify_out_for_delivery']='yes';$d['notify_delivery_failed']='yes';return $d;
    }
    public static function fields(): array {
        $d=['fulfilment_mode'=>['Gönderi yönetimi',['manual'=>'Manuel kargo girişi','direct'=>'Doğrudan kargo API','entegra'=>'Entegra / harici ERP']],
            'entegra_code_gate'=>['Entegra için Yurtiçi barkodunu bekle',['no'=>'Kapalı','yes'=>'Kargo Kodu Bekleniyor → Hazırlanıyor']],
            'external_notifications'=>['Entegra güncellemelerinde bildirim kuyruğu',['no'=>'Kapalı','yes'=>'Açık']],
            'sync_dispatch'=>['Taşıma teyidinde Kargoya Verildi durumuna geçir',['yes'=>'Açık','no'=>'Kapalı']],
            'packing_mode'=>['Varsayılan paketleme',['combined'=>'Birlikte tek koli','product'=>'Her ürün satırı ayrı koli','unit'=>'Her adet ayrı koli']],
            'desi_divisor'=>['Desi böleni (cm³)',null],'label_images'=>['Hazırlık fişinde ürün görselleri',['no'=>'Kapalı','yes'=>'Açık']],
            'routing_rules'=>['Kargo yöntemi eşleştirmeleri (satır: flat_rate:1=yurtici)',null],
            'notify_out_for_delivery'=>['Dağıtıma çıktı bildirimi',['yes'=>'Açık','no'=>'Kapalı']],
            'notify_delivery_failed'=>['Teslim edilemedi bildirimi',['yes'=>'Açık','no'=>'Kapalı']]];
        foreach(['registered'=>'Kayıt oluşturuldu','dispatched'=>'Kargoya verildi','out_for_delivery'=>'Dağıtıma çıktı','delivery_failed'=>'Teslim edilemedi','delivered'=>'Teslim edildi','cancelled'=>'İptal','returning'=>'İade süreci','returned'=>'İade tamamlandı'] as $stage=>$name)$d['event_text_'.$stage]=[$name.' mesaj şablonu (boş: genel şablon)',null];return $d;
    }
    public static function validate(array $s): array {
        if (($s['entegra_code_gate']??'no')==='yes' && ($s['fulfilment_mode']!=='direct' || $s['enabled']!=='yes' || $s['environment']!=='live' || $s['trigger']!=='processing')) {
            throw new \RuntimeException('Barkod bekleme için doğrudan canlı Yurtiçi bağlantısı ve Hazırlanıyor tetikleyicisi gerekli.');
        }
        if(!ctype_digit((string)$s['desi_divisor'])||(int)$s['desi_divisor']<1000||(int)$s['desi_divisor']>10000)throw new \RuntimeException('Desi böleni 1000–10000 arasında olmalıdır.');
        foreach(self::defaults() as $key=>$value)if(str_starts_with($key,'event_text_')&&Protocol::length((string)$s[$key])>500)throw new \RuntimeException('Olay mesajı en fazla 500 karakter olmalıdır.');
        self::routes((string)$s['routing_rules']);return $s;
    }
    public static function routes(string $raw): array {
        if(strlen($raw)>4000)throw new \RuntimeException('Kargo eşleştirmesi çok uzun.');$out=[];
        foreach(preg_split('/\R/',$raw) as $line){$line=trim($line);if($line==='')continue;$pair=explode('=',$line,2);$key=trim($pair[0]);$value=trim($pair[1]??'');
            if(!preg_match('/^[a-z0-9_-]+(?::[0-9]+)?$/D',$key)||!isset(Carriers::all()[$value]))throw new \RuntimeException('Eşleştirmeyi flat_rate:1=yurtici biçiminde girin.');$out[$key]=$value;
        }return $out;
    }
    public static function carrier($order): string {
        $rules=self::routes((string)Settings::get()['routing_rules']);$items=$order->get_items('shipping');foreach(is_iterable($items)?$items:[] as $item){if(!method_exists($item,'get_method_id'))continue;$method=$item->get_method_id();$exact=$method.':'.$item->get_instance_id();if(isset($rules[$exact]))return $rules[$exact];if(isset($rules[$method]))return $rules[$method];}return '';
    }
    public static function sync($order,string $stage): void {
        if(in_array($order->get_status(),['cancelled','refunded','failed'],true))return;
        if(in_array($stage,['dispatched','out_for_delivery','delivery_failed'],true)&&Settings::get()['sync_dispatch']==='yes'&&$order->has_status('processing'))$order->update_status('kargo-verildi','Kargo taşıma bilgisi doğrulandı.');
        if($stage==='delivered'&&Settings::get()['complete']==='yes'&&$order->has_status(['processing','kargo-verildi']))$order->update_status('completed','Kargo teslim bilgisi doğrulandı.');
    }
    public static function waits_for_code($order,array $settings): bool {
        if (($settings['entegra_code_gate']??'no')!=='yes' || !$order || $order->get_type()!=='shop_order') return false;
        if (Service::campaignCode($order)!=='' || Carriers::legacy($order)) return false;
        return self::uses_yurtici_shipping($order);
    }
    public static function uses_yurtici_shipping($order): bool {
        $shipping=$order->get_items('shipping');
        if (!$shipping) return false;
        foreach ($shipping as $item) {
            if (in_array($item->get_method_id(),['local_pickup','pickup_location'],true)) return false;
        }
        return in_array(self::carrier($order),['','yurtici'],true);
    }
    public static function payment_status(string $status,$id,$order): string {
        return $status==='processing' && self::waits_for_code($order,Settings::get())?self::CODE_WAIT:$status;
    }
    public static function guard_processing($order): void {
        if ($order->has_status('processing') && self::waits_for_code($order,Settings::get())
            && (!$order->get_id() || isset($order->get_changes()['status']))) {
            $order->set_status(self::CODE_WAIT,'Entegra aktarımı Yurtiçi Kargo barkodu hazır olana kadar bekletiliyor.');
        }
    }
    public static function release_code_wait($order): void {
        if (!$order->has_status(self::CODE_WAIT) || Service::campaignCode($order)==='') return;
        $stored=wc_get_order($order->get_id());
        if ($stored && $stored->has_status(self::CODE_WAIT) && Service::campaignCode($stored)!=='') {
            $order->update_status('processing','Yurtiçi Kargo barkodu kaydedildi. Sipariş Entegra çekimine hazır.');
        }
    }
    public static function paid_order_emails(int $id): void {
        $order=wc_get_order($id);
        if (!$order || !$order->get_date_paid()) return;
        $service=new Service();
        $token=$service->lock($id,'pay-mail');
        try {
            $order->read_meta_data(true);
            $emails=WC()->mailer()->get_emails();
            foreach (['WC_Email_New_Order','WC_Email_Customer_Processing_Order'] as $name) {
                $key='_wcyk_paid_email_'.$name;
                if (!isset($emails[$name]) || !$emails[$name]->is_enabled() || $order->get_meta($key,true)==='yes') continue;
                // Reserve before sending so a replay cannot send the same email twice.
                $order->update_meta_data($key,'yes');
                $order->save_meta_data();
                $emails[$name]->trigger($id,$order);
            }
        } finally {$service->release($id,'pay-mail',$token);}
    }
    public function boot(): void {
        add_action('init',static function(){
            register_post_status('wc-kargo-verildi',['label'=>'Kargoya Verildi','public'=>true,'show_in_admin_all_list'=>true,'show_in_admin_status_list'=>true]);
            register_post_status('wc-'.self::CODE_WAIT,['label'=>'Kargo Kodu Bekleniyor','public'=>true,'show_in_admin_all_list'=>true,'show_in_admin_status_list'=>true]);
        });
        add_filter('wc_order_statuses',static function($s){$s['wc-kargo-verildi']='Kargoya Verildi';$s['wc-'.self::CODE_WAIT]='Kargo Kodu Bekleniyor';return $s;});
        add_filter('woocommerce_order_is_paid_statuses',static function($statuses){$statuses[]=self::CODE_WAIT;return $statuses;});
        add_filter('woocommerce_payment_complete_order_status',[self::class,'payment_status'],20,3);
        add_action('woocommerce_before_order_object_save',[self::class,'guard_processing'],20);
        add_action('woocommerce_order_status_'.self::CODE_WAIT,'wc_maybe_reduce_stock_levels',10);
        add_filter('woocommerce_email_actions',static function($actions){
            $actions[]='woocommerce_order_status_'.self::CODE_WAIT;
            // Fallback for orders already waiting when this version was installed.
            $actions[]='woocommerce_order_status_'.self::CODE_WAIT.'_to_processing';
            return $actions;
        });
        add_action('woocommerce_order_status_'.self::CODE_WAIT.'_notification',[self::class,'paid_order_emails']);
        add_action('woocommerce_order_status_'.self::CODE_WAIT.'_to_processing_notification',[self::class,'paid_order_emails']);
        add_action('woocommerce_order_status_'.self::CODE_WAIT,static fn($id)=>ShipmentJobs::enqueue((int)$id),20);
    }
}
