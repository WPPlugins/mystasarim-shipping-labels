<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Carriers {
    public const IMPORT_META = '_wcyk_imported_tracking';
    public function boot(): void {
        $s=Settings::get();if ($s['recognize']!=='yes') return;
        $ids=$s['recognize_mode']==='supported'?['shipping-progress','kargo-verildi']:array_filter([preg_replace('/^wc-/','',$s['recognize_status'])]);
        foreach ($ids as $id) {
            if (!preg_match('/^[a-z][a-z0-9-]{0,16}$/D',$id) || in_array($id,['pending','processing','on-hold','completed','cancelled','refunded','failed','checkout-draft'],true)) continue;
            add_action('init',static function () use ($id) {register_post_status('wc-'.$id,['label'=>'Kargoya verildi (önceki kayıt)','public'=>true,'exclude_from_search'=>false,'show_in_admin_all_list'=>true,'show_in_admin_status_list'=>true]);});
            add_filter('wc_order_statuses',static function ($statuses) use ($id) {if (!isset($statuses['wc-'.$id])) $statuses['wc-'.$id]='Kargoya verildi (önceki kayıt)';return $statuses;});
        }
    }
    public static function all(): array {
        static $data=null;return $data??=json_decode(file_get_contents(__DIR__.'/../data/carriers.json'),true);
    }
    public static function visible(): array {
        $disabled=array_map('trim',explode(',',Settings::get()['disabled_carriers']??''));
        return array_diff_key(self::all(),array_flip($disabled));
    }
    public static function url(string $carrier,string $number): string {
        foreach (self::all() as $id=>$data) if ($id===$carrier || $data['name']===$carrier) return str_replace('{number}',rawurlencode($number),$data['url']);
        return '';
    }
    /** Read-only compatibility view; never imports/sends messages or creates cargo. */
    public static function legacy($order): array {
        $s=Settings::get();if (($s['recognize']??'no')!=='yes') return [];
        if (self::has_current_shipment($order)) return [];
        if ($s['recognize_status']!=='' && !$order->has_status(preg_replace('/^wc-/','',$s['recognize_status']))) return [];
        $tracking=self::read_legacy($order,$s);
        if (!$tracking) {
            $saved=$order->get_meta(self::IMPORT_META,true);
            if (is_array($saved)) $tracking=self::tracking_record($saved['carrier']??'', $saved['number']??'', $saved['tracking']??'');
        }
        return $tracking;
    }
    public static function has_current_shipment($order): bool {
        foreach (['_yurtici_request_key','_yurtici_cargo_key','_wcyk_manual','_wcyk_relay','_wcyk_external'] as $key)
            if ($order->get_meta($key,true)) return true;
        return false;
    }
    public static function read_legacy($order,array $s): array {
        $carrier='';$number='';$url='';
        if ($s['recognize_mode']==='custom') {
            $carrier=$order->get_meta($s['carrier_meta'],true);$number=$order->get_meta($s['number_meta'],true);
            $url=$s['url_meta']!==''?$order->get_meta($s['url_meta'],true):'';
        } else {
            $items=$order->get_meta('_wc_shipment_tracking_items',true);
            if (is_array($items) && $items) {
                $last=end($items);if (is_array($last)) {$carrier=($last['custom_tracking_provider']??'')?:($last['tracking_provider']??'');$number=$last['tracking_number']??'';$url=$last['custom_tracking_link']??'';}
            }
            foreach ([['_codela_cargo_company','_codela_cargo_tracking_no'],['shipping_company','shipping_number'],['tracking_company','tracking_code'],['_shipping_provider','_shipping_tracking_number']] as [$c,$n])
                if ($number==='') {$carrier=$order->get_meta($c,true);$number=$order->get_meta($n,true);}
            if ($url==='') $url=$order->get_meta('in_kargotakip_tracking_url',true);
            if ($number==='') {
                $records=$order->get_meta('_hezarfen_mst_shipment_data',false);
                $last=is_array($records) && $records ? end($records) : null;
                $legacy=$last->value ?? $order->get_meta('_hezarfen_mst_shipment_data',true);
                if (is_array($legacy)) {$carrier=$legacy['courier_title']??$legacy['courier_company']??'';$number=$legacy['tracking_num']??'';$url=$legacy['tracking_url']??'';}
                elseif (is_string($legacy) && $legacy!=='') {$parts=explode('||',$legacy);$carrier=($parts[3]??'')?:($parts[2]??'');$number=$parts[4]??'';$url=$parts[5]??'';}
            }
            if ($number==='') {
                $number=$order->get_meta('_aras_cargo_tracking_no',true);
                $carrier='Aras Kargo';
                $url='';
            }
        }
        return self::tracking_record($carrier,$number,$url);
    }
    private static function tracking_record($carrier,$number,$url): array {
        if (!is_scalar($number) || !is_scalar($carrier) || (string)$number==='') return [];
        $carrier=sanitize_text_field((string)$carrier);$number=sanitize_text_field((string)$number);
        if ($number==='' || Protocol::length($number)>100 || Protocol::length($carrier)>100) return [];
        if ($url==='') $url=self::url($carrier,$number);
        try {$url=Shipping::url(is_scalar($url)?(string)$url:'');} catch (\Throwable $e) {$url='';}
        return ['source'=>'legacy','key'=>'LEGACY','carrier'=>$carrier?:'Kargo','number'=>$number,'tracking'=>$url,
            'stage'=>'','status'=>'Takip kaydı var; sevk durumu teyit edilmedi','ready'=>true];
    }
}
