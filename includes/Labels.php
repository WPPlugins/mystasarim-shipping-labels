<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Labels {
    public static function dimensions(array $s): array {
        $size=$s['layout'];$w=(int)($s['label_width']??100);$h=(int)($s['label_height']??150);
        if ($size==='custom') return ['page'=>max(40,min(300,$w)).'mm '.max(40,min(400,$h)).'mm','width'=>max(40,min(300,$w))];
        return match($size) {'A4'=>['page'=>'A4','width'=>190],'A5'=>['page'=>'A5','width'=>138],'A6'=>['page'=>'A6','width'=>100],
            '100x60'=>['page'=>'100mm 60mm','width'=>100],'100x135'=>['page'=>'100mm 135mm','width'=>100],
            '80x100'=>['page'=>'80mm 100mm','width'=>80],'100x100'=>['page'=>'100mm 100mm','width'=>100],default=>['page'=>'100mm 150mm','width'=>100]};
    }
    public static function details($order,array $s,int $limit=10): void {
        if (($s['label_details']??'yes')!=='yes') return;
        echo '<p>Sipariş #'.esc_html($order->get_order_number()).'</p><table>';$i=0;
        foreach ($order->get_items() as $item) {
            if ($i++ >= $limit) break;$parts=[];
            if (($s['label_names']??'yes')==='yes') $parts[]=$item->get_name();
            if (($s['label_sku']??'no')==='yes') {$product=$item->get_product();if ($product) $parts[]=$product->get_sku();}
            if(($s['label_images']??'no')==='yes'){$product=$item->get_product();$image=$product&&method_exists($product,'get_image_id')?$product->get_image_id():0;$url=$image?wp_get_attachment_image_url($image,'thumbnail'):'';if($url)echo '<tr><td colspan="3"><img src="'.esc_url($url).'" alt="" width="45"></td></tr>';}
            echo '<tr><td>'.esc_html(wp_html_excerpt(implode(' · ',$parts),70,'…')).'</td><td>× '.esc_html($item->get_quantity()).'</td>';
            if (($s['label_prices']??'no')==='yes') echo '<td>'.esc_html($item->get_total().' '.$order->get_currency()).'</td>';echo '</tr>';
        }echo '</table>';
        if (count($order->get_items())>$limit) echo '<p>+'.esc_html(count($order->get_items())-$limit).' ürün satırı; ayrıntılar siparişte.</p>';
        if (($s['label_prices']??'no')==='yes') echo '<p>Toplam: '.esc_html($order->get_total().' '.$order->get_currency()).'</p>';
        if (($s['label_note']??'no')==='yes' && $order->get_customer_note()!=='') echo '<p>Not: '.esc_html(wp_html_excerpt($order->get_customer_note(),250,'…')).'</p>';
    }
}
