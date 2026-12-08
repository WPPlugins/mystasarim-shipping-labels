<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Variables {
    public static function values($o): array {
        $created=$o->get_date_created();$date=is_object($created)?$created->format('d/m/Y'):wp_date('d/m/Y');$time=is_object($created)?$created->format('H:i:s'):wp_date('H:i:s');
        $info=Shipping::info($o);$items=[];$orderItems=$o->get_items();if (is_iterable($orderItems)) foreach ($orderItems as $item) $items[]=$item->get_name().' × '.$item->get_quantity();
        $values=['store'=>wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES),'site_adi'=>wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES),'site_url'=>home_url(),
            'order_number'=>$o->get_order_number(),'siparis_no'=>$o->get_order_number(),'customer_name'=>trim($o->get_billing_first_name().' '.$o->get_billing_last_name()),
            'order_status'=>wc_get_order_status_name($o->get_status()),'order_total'=>$o->get_total().' '.$o->get_currency(),
            'order_date'=>$date,'order_time'=>$time,'siparis_tarihi'=>$date,'siparis_saati'=>$time,'bugunun_tarihi'=>wp_date('d/m/Y'),'su_an'=>wp_date('d/m/Y H:i:s'),
            'date'=>wp_date('d.m.Y H:i'),'products'=>implode(', ',$items),'urunler'=>implode(', ',$items),'carrier'=>$info['carrier'],'number'=>$info['number'],'tracking'=>$info['tracking'],
            'toplam_tutar'=>$o->get_total().' '.$o->get_currency(),'ara_toplam'=>$o->get_subtotal().' '.$o->get_currency(),
            'toplam_vergi_tutar'=>$o->get_total_tax().' '.$o->get_currency(),'kargo_ucreti'=>$o->get_shipping_total().' '.$o->get_currency(),
            'indirim_toplami'=>$o->get_discount_total().' '.$o->get_currency(),'odeme_yontemi'=>$o->get_payment_method_title()];
        $fieldNames=['first_name'=>'adi','last_name'=>'soyadi','company'=>'sirket','address_1'=>'adres_1','address_2'=>'adres_2','city'=>'ilce','state'=>'sehir','postcode'=>'posta_kodu','country'=>'ulke','phone'=>'telefon','email'=>'eposta'];
        foreach (['billing'=>'fatura','shipping'=>'teslimat'] as $prefix=>$tr) {
            foreach ($fieldNames as $key=>$local) {
                $v=$prefix==='shipping' && $key==='email'?(string)$o->get_billing_email():(string)$o->{'get_'.$prefix.'_'.$key}();
                if ($prefix==='shipping' && $v==='') $v=(string)$o->{'get_billing_'.$key}();
                if ($key==='state') {$states=WC()->countries->get_states('TR');$v=$states[$v]??$v;}
                $values[$prefix.'_'.$key]=$v;$values[$tr.'_'.$local]=$v;
            }
            $values[$prefix.'_address']=wp_strip_all_tags((string)$o->{'get_formatted_'.$prefix.'_address'}());
        }
        $aliases=['uye_telefonu'=>'billing_phone','uye_epostasi'=>'billing_email','kullanici_adi'=>'customer_name','tarih'=>'order_date','saat'=>'order_time',
            'kargo_firmasi'=>'carrier','takip_kodu'=>'number','takip_linki'=>'tracking','siparis_durumu'=>'order_status','siparis_toplami'=>'order_total',
            'fatura_telefonu'=>'billing_phone','fatura_epostasi'=>'billing_email','fatura_adresi'=>'billing_address',
            'kargo_adi'=>'shipping_first_name','kargo_soyadi'=>'shipping_last_name','kargo_telefonu'=>'shipping_phone','kargo_sirket'=>'shipping_company','kargo_adresi'=>'shipping_address','kargo_sehir'=>'shipping_state','kargo_ulke'=>'shipping_country'];
        foreach ($aliases as $key=>$target) $values[$key]=$values[$target];return array_map(fn($v)=>is_scalar($v)?(string)$v:'',$values);
    }
    public static function replace(string $template,$o,bool $html): string {
        $pairs=[];foreach (self::values($o) as $key=>$value) {$value=$html?esc_html($value):sanitize_text_field($value);$pairs['{'.$key.'}']=$value;$pairs['{{'.$key.'}}']=$value;}
        return strtr($template,$pairs);
    }
}
