<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

/** Shared presentation of automatic Yurtiçi and explicitly recorded manual shipments. */
final class Shipping {
    public const STATUSES=['registered'=>'Kargo kaydı oluşturuldu','dispatched'=>'Kargoya verildi','out_for_delivery'=>'Dağıtıma çıktı','delivery_failed'=>'Teslim edilemedi','delivered'=>'Teslim edildi','returning'=>'İade sürecinde','returned'=>'Göndericiye iade edildi','cancelled'=>'İptal edildi'];
    public const DISPATCHED_STAGES=['dispatched','out_for_delivery','delivery_failed','delivered'];
    public static function manual($order): array {
        $data=$order->get_meta('_wcyk_manual',true);
        return is_array($data)&&$data?$data:Bridge::external($order);
    }
    public static function info($order): array {
        $m=self::manual($order);
        if ($m) return ['source'=>Bridge::external($order)?'entegra':($order->get_meta('_wcyk_relay',true)?'relay':'manual'),'key'=>$m['id'],'carrier'=>$m['carrier'],'number'=>$m['number'],'tracking'=>$m['status']==='cancelled'?'':$m['url'],
            'stage'=>$m['status'],'status'=>self::STATUSES[$m['status']]??$m['status'],'ready'=>$m['status']!=='cancelled'];
        $status=(string)Service::meta($order,'state','live');
        if ($status==='' && class_exists(Carriers::class) && ($legacy=Carriers::legacy($order))) return $legacy;
        $stage=match($status) {'IND'=>'dispatched','DLV'=>'delivered','returning'=>'returning','returned'=>'returned','CNL','ISC','BI'=>'cancelled','registered','NOP','ISR'=>'registered',default=>''};
        return ['source'=>'yurtici','key'=>(string)Service::meta($order,'cargo_key','live'),'carrier'=>'Yurtiçi Kargo',
            'number'=>(string)Service::meta($order,'tracking_number','live'),'tracking'=>Service::tracking($order),
            'stage'=>$stage,'status'=>Protocol::STATES[$status]??$status,'ready'=>Service::meta($order,'cargo_key','live')!=='' && $stage!=='cancelled'];
    }
    public static function rules($order): string {
        $custom=(string)$order->get_meta('_wcyk_delivery_rules',true);
        return $custom!==''?$custom:Settings::get()['delivery_rules'];
    }
    public static function dispatch($order): array {
        $manual=self::manual($order);
        $state=$manual?match($manual['status']) {'dispatched'=>'IND','delivered'=>'DLV','cancelled'=>'CNL',default=>$manual['status']}:(string)Service::meta($order,'state','live');
        return match($state) {
            'out_for_delivery'=>['label'=>'Dağıtıma çıktı','color'=>'#155b28','background'=>'#e3f3e6'],
            'delivery_failed'=>['label'=>'Teslim edilemedi','color'=>'#9b1c1c','background'=>'#fde8e8'],
            'IND'=>['label'=>'Kargoya verildi','color'=>'#155b28','background'=>'#e3f3e6'],
            'DLV'=>['label'=>'Teslim edildi','color'=>'#155b28','background'=>'#e3f3e6'],
            'returning'=>['label'=>'İade sürecinde','color'=>'#754900','background'=>'#fff1cc'],
            'returned'=>['label'=>'Göndericiye iade','color'=>'#754900','background'=>'#fff1cc'],
            'CNL','ISC','BI'=>['label'=>'Kargo kaydı iptal','color'=>'#9b1c1c','background'=>'#fde8e8'],
            'ISR'=>['label'=>'Şubede işlemde','color'=>'#135e96','background'=>'#e5eff8'],
            'unknown','submitting'=>['label'=>'Teyit bekleniyor','color'=>'#754900','background'=>'#fff1cc'],
            'rejected'=>['label'=>'Gönderi oluşturulamadı','color'=>'#9b1c1c','background'=>'#fde8e8'],
            default=>($state==='' && ($order->get_meta('_shipping_tracking_number',true)!=='' || (class_exists(Carriers::class) && Carriers::legacy($order))))
                ?['label'=>'Takip var, sevk teyidi yok','color'=>'#754900','background'=>'#fff1cc']
                :['label'=>'Henüz verilmedi','color'=>'#50575e','background'=>'#e9eaeb'],
        };
    }
    public static function url(string $url): string {
        if ($url==='') return '';
        $p=wp_parse_url($url);
        if (!filter_var($url,FILTER_VALIDATE_URL) || !$p || ($p['scheme']??'')!=='https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])
            || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/iD',$p['host']??'') || strlen($url)>1000) throw new \RuntimeException('Geçerli HTTPS kargo takip bağlantısı girin.');
        return esc_url_raw($url, ['https']);
    }
    public static function save(int $id,array $input,bool $notify=false): void {
        $service=new Service();$token=$service->lock($id,'live');
        try {
            $order=wc_get_order($id);
            if (!$order || $order->get_type()!=='shop_order') throw new \RuntimeException('Sipariş bulunamadı.');
            $order->read_meta_data(true);if(Bridge::external($order))throw new \RuntimeException('ERP kaydı manuel ekrandan değiştirilemez; Entegra güncellemesini kullanın.');
            if ((Settings::get()['manual_enabled']??'yes')!=='yes') throw new \RuntimeException('Manuel kargo girişi kapalı.');
            if ($order->get_meta('_wcyk_relay',true)) throw new \RuntimeException('Hepsijet bağlantı kaydı manuel değiştirilemez; bağlantı işlemlerini kullanın.');
            $state=(string)Service::meta($order,'state','live');
            if ($state!=='' && !in_array($state,['CNL','ISC','BI'],true)) throw new \RuntimeException('Önce mevcut Yurtiçi gönderisini doğrulayın/iptal edin. Belirsiz kayıt üzerine başka kargo açılamaz.');
            $carrier=sanitize_text_field((string)($input['carrier']??''));$number=sanitize_text_field((string)($input['number']??''));
            if (class_exists(Carriers::class)) foreach (Carriers::all() as $code=>$data) if ($carrier===$data['name'] && !isset(Carriers::visible()[$code])) throw new \RuntimeException('Bu kargo firması ayarlarda gizlenmiş.');
            $url=self::url(trim((string)($input['url']??'')));$status=(string)($input['status']??'dispatched');
            $rules=sanitize_textarea_field((string)($input['rules']??''));
            if ($carrier==='' || Protocol::length($carrier)>80 || !preg_match('/^[A-Za-z0-9._\/-]{1,80}$/D',$number)
                || !isset(self::STATUSES[$status]) || Protocol::length($rules)>600) throw new \RuntimeException('Firma, takip numarası, durum ve en fazla 600 karakter teslimat notunu kontrol edin.');
            $old=self::manual($order);
            if (!$old && $order->get_meta('_shipping_tracking_number',true)!=='') throw new \RuntimeException('Siparişte başka entegrasyonun takip kaydı var. Önce mevcut kaydı kontrol edin.');
            $identity=$old && $old['carrier']===$carrier && $old['number']===$number && $old['url']===$url?$old['id']:'MNL'.strtoupper(bin2hex(random_bytes(8)));
            $manual=['id'=>$identity,'carrier'=>$carrier,'number'=>$number,'url'=>$url,'status'=>$status];
            $order->update_meta_data('_wcyk_manual',$manual);$order->update_meta_data('_wcyk_delivery_rules',$rules);
            if ($status!=='cancelled') {$order->update_meta_data('_shipping_tracking_number',$number);$order->update_meta_data('_shipping_provider',$carrier);}
            elseif ($old && $order->get_meta('_shipping_provider',true)===$old['carrier'] && $order->get_meta('_shipping_tracking_number',true)===$old['number']) {
                $order->delete_meta_data('_shipping_tracking_number');$order->delete_meta_data('_shipping_provider');
            }
            if (Settings::get()['trackora']==='yes') {
                $items=(array)$order->get_meta('_wc_shipment_tracking_items',true);
                $items=array_values(array_filter($items,static fn($v)=>is_array($v) && !in_array($v['tracking_id']??'',['wcyk-manual-'.($old['id']??''),'wcyk-manual-'.$identity],true)));
                if ($status!=='cancelled') $items[]=['tracking_id'=>'wcyk-manual-'.$identity,'tracking_provider'=>'','custom_tracking_provider'=>$carrier,
                    'tracking_number'=>$number,'custom_tracking_link'=>$url,'date_shipped'=>time()];
                $order->update_meta_data('_wc_shipment_tracking_items',$items);
            }
            $order->save();
            if ($old!==$manual) $order->add_order_note('Manuel kargo kaydı: '.$carrier.' — '.$number.' — '.self::STATUSES[$status]);
            if (in_array($status,self::DISPATCHED_STAGES,true)
                && $order->has_status(['processing','on-hold',Operations::CODE_WAIT])) {
                if ($order->update_status('kargo-verildi','Manuel kargo kaydıyla sevk bildirildi.')===false) {
                    throw new \RuntimeException('Takip bilgisi kaydedildi, ancak sipariş durumu güncellenemedi. Tekrar deneyin.');
                }
            }
            if ($order->has_status('kargo-verildi') && in_array($status,self::DISPATCHED_STAGES,true)) {
                do_action('wcyk_manual_dispatch_saved',$id);
            }
            if ($notify) {try {do_action('wcyk_shipment_updated',$id,'manual');} catch (\Throwable $e) {wc_get_logger()->error('Manuel kargo kaydedildi; bildirim kuyruğu kontrol edilmeli.',['source'=>'wc-yurtici-kargo','order_id'=>$id]);}}
        } finally {$service->release($id,'live',$token);}
    }
}
