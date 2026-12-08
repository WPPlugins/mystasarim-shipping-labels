<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Packaging {
    private array $forms=[];
    public static function plan($order): array {
        $override=$order->get_meta('_wcyk_package_plan',true);if(is_array($override)){$override=self::validate($override);return $override+['estimated'=>false,'missing_dimensions'=>false];}
        $s=Settings::get();$count=0;$combined=false;$kg=0.0;$desi=0.0;$missing=false;
        $items=$order->get_items();foreach(is_iterable($items)?$items:[] as $item){$p=$item->get_product();$qty=max(0,(float)$item->get_quantity());if($qty<=0||($p&&$p->is_virtual()))continue;
            $mode=$p?(string)$p->get_meta('_wcyk_pack_mode',true):'';if(!in_array($mode,['combined','product','unit'],true))$mode=$s['packing_mode'];
            if($mode==='combined')$combined=true;else $count+=$mode==='unit'?(int)ceil($qty):1;
            if($p){$weight=(float)$p->get_weight();$l=(float)$p->get_length();$w=(float)$p->get_width();$h=(float)$p->get_height();
                if(function_exists('wc_get_weight'))$weight=(float)wc_get_weight($weight,'kg');
                if(function_exists('wc_get_dimension')){$l=(float)wc_get_dimension($l,'cm');$w=(float)wc_get_dimension($w,'cm');$h=(float)wc_get_dimension($h,'cm');}
                $kg+=$weight*$qty;if($l>0&&$w>0&&$h>0)$desi+=($l*$w*$h/(int)$s['desi_divisor'])*$qty;else $missing=true;
            }else $missing=true;
        }$count=max(1,$count+($combined?1:0));if($count>100)throw new \RuntimeException('Paket tahmini 100 koliyi aşıyor; paketleme tercihini düzenleyin.');$override=$order->get_meta('_wcyk_package_plan',true);
        if(is_array($override)){self::validate($override);$count=(int)$override['count'];$kg=(float)$override['kg'];$desi=(float)$override['desi'];}
        return ['count'=>$count,'kg'=>round($kg,3),'desi'=>round($desi,3),'estimated'=>!is_array($override),'missing_dimensions'=>$missing];
    }
    public static function validate(array $input): array {
        $count=(string)($input['count']??'');if(!ctype_digit($count)||(int)$count<1||(int)$count>100)throw new \RuntimeException('Koli adedi 1–100 arasında olmalıdır.');
        $out=['count'=>(int)$count];foreach(['kg','desi'] as $k){$v=(string)($input[$k]??'');if(!preg_match('/^(?:0|[1-9][0-9]{0,4})(?:\.[0-9]{1,3})?$/D',$v)||(float)$v>9999)throw new \RuntimeException('Kg/desi için 0–9999 arasında en fazla üç ondalık basamak girin.');$out[$k]=(float)$v;}return $out;
    }
    public function boot(): void {
        add_action('woocommerce_product_options_shipping',static function(){global $product_object;if(!$product_object)return;wp_nonce_field('wcyk_product_pack','wcyk_product_pack_nonce');woocommerce_wp_select(['id'=>'_wcyk_pack_mode','label'=>'Kargo paketleme','value'=>$product_object->get_meta('_wcyk_pack_mode',true),'options'=>[''=>'Genel ayarı kullan','combined'=>'Birlikte tek koli','product'=>'Ürün satırı ayrı koli','unit'=>'Her adet ayrı koli']]);});
        add_action('woocommerce_admin_process_product_object',static function($p){if(!current_user_can('edit_post',$p->get_id())||!isset($_POST['wcyk_product_pack_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wcyk_product_pack_nonce'])),'wcyk_product_pack'))return;$mode=sanitize_text_field(wp_unslash($_POST['_wcyk_pack_mode']??''));if(in_array($mode,['','combined','product','unit'],true))$p->update_meta_data('_wcyk_pack_mode',$mode);});
        add_action('add_meta_boxes',function(){foreach(['shop_order','woocommerce_page_wc-orders'] as $screen)add_meta_box('wcyk_packing','Koli / desi ve hazırlık fişi',[$this,'box'],$screen,'normal');});
        add_action('admin_footer',function(){foreach($this->forms as $id=>$url)echo '<form id="wcyk-pack-form-'.esc_attr($id).'" action="'.esc_url($url).'" method="post"></form>';});
        add_action('admin_post_wcyk_package_save',[$this,'save']);add_action('admin_post_wcyk_packing_slip',[$this,'print_slip']);
    }
    public function box($object): void {
        $o=$object instanceof \WC_Order?$object:wc_get_order($object->ID);if(!$o||!current_user_can('edit_shop_order',$o->get_id()))return;$p=self::plan($o);$id=$o->get_id();
        echo '<p>'.esc_html($p['estimated']?'Ürünlerden hesaplanan tahmin; gerçek paket ölçüsünü doğrulayın.':'Siparişe özel paket bilgisi.').'</p><p>Koli: <b>'.esc_html($p['count']).'</b> · Kg: '.esc_html($p['kg']).' · Desi: '.esc_html($p['desi']).'</p>';
        $print=wp_nonce_url(add_query_arg(['action'=>'wcyk_packing_slip','order_ids'=>$id],admin_url('admin-post.php')),'wcyk_packing_slip');echo '<p><a class="button" target="_blank" rel="noopener" href="'.esc_url($print).'">Hazırlık fişi / koli listesi yazdır</a></p>';
        // A separate form would nest inside WooCommerce's order form; use associated controls instead.
        $target=wp_nonce_url(add_query_arg(['action'=>'wcyk_package_save','order_id'=>$id],admin_url('admin-post.php')),'wcyk_package_'.$id);
        $this->forms[$id]=$target;$form=' form="wcyk-pack-form-'.esc_attr($id).'"';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The form attribute is built from an escaped ID.
        echo '<p><label>Koli <input type="number" min="1" max="100" name="wcyk_pack[count]"'.$form.' value="'.esc_attr($p['count']).'"></label> <label>Kg <input type="number" min="0" max="9999" step="0.001" name="wcyk_pack[kg]"'.$form.' value="'.esc_attr($p['kg']).'"></label> <label>Desi <input type="number" min="0" max="9999" step="0.001" name="wcyk_pack[desi]"'.$form.' value="'.esc_attr($p['desi']).'"></label></p><button class="button" type="submit"'.$form.'>Paket bilgisini kaydet</button>';
    }
    public function save(): void {
        $id=absint($_GET['order_id']??0);if(!current_user_can('manage_woocommerce')||!current_user_can('edit_shop_order',$id))wp_die('Yetkisiz işlem.',403);check_admin_referer('wcyk_package_'.$id);
        try {
            $plan=self::validate([
                'count'=>sanitize_text_field(wp_unslash($_POST['wcyk_pack']['count']??'')),
                'kg'=>sanitize_text_field(wp_unslash($_POST['wcyk_pack']['kg']??'')),
                'desi'=>sanitize_text_field(wp_unslash($_POST['wcyk_pack']['desi']??'')),
            ]);
            $service=new Service();
            $token=$service->lock($id,'live');
            try {
                $order=wc_get_order($id);
                if (!$order instanceof \WC_Order || $order->get_type()!=='shop_order') throw new \RuntimeException('Sipariş bulunamadı.');
                if (Shipping::manual($order) || Service::meta($order,'state','live')!=='' || Service::meta($order,'state','test')!=='') {
                    throw new \RuntimeException('Kargo kaydı oluşturulduktan sonra paket bilgisi değiştirilemez.');
                }
                $order->update_meta_data('_wcyk_package_plan',$plan);
                $order->save();
            } finally {
                $service->release($id,'live',$token);
            }
            wp_safe_redirect($order->get_edit_order_url());
            exit;
        } catch (\Throwable $e) {
            wp_die(esc_html($e->getMessage()));
        }
    }
    public function print_slip(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Yetkisiz işlem.','',['response'=>403]);
        check_admin_referer('wcyk_packing_slip');
        $requested=sanitize_text_field(wp_unslash($_GET['order_ids']??''));
        if (!preg_match('/^[1-9][0-9]{0,18}(?:,[1-9][0-9]{0,18}){0,49}$/D',$requested)) wp_die('En fazla 50 geçerli sipariş seçin.','',['response'=>400]);
        $ids=array_values(array_unique(array_map('absint',explode(',',$requested))));
        $s=Settings::get();
        $dim=Labels::dimensions($s);
        nocache_headers();header('Content-Type: text/html; charset=utf-8');header('X-Robots-Tag: noindex, nofollow');header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'self'");
        echo '<!doctype html><html lang="tr"><meta charset="utf-8"><title>Koli hazırlık fişleri</title><style>@page{size:'.esc_html($dim['page']).';margin:6mm}body{font:12px Arial;color:#17253d}article{break-after:page}article:last-child{break-after:auto}table{width:100%;border-collapse:collapse}td{padding:4px;border-bottom:1px solid #ddd}img{max-width:45px;max-height:45px}h1{font-size:20px}.note{padding:8px;border:1px solid #aaa}@media print{.help{display:none}}</style><p class="help">Yazdır / PDF: Ctrl+P. Bu belge hazırlık fişidir; taşıyıcının koli etiketini ayrıca kullanın.</p>';
        foreach($ids as $id){if(!current_user_can('edit_shop_order',$id))continue;$o=wc_get_order($id);if(!$o instanceof \WC_Order || $o->get_type() !== 'shop_order')continue;$p=self::plan($o);$info=Shipping::info($o);for($n=1;$n<=$p['count'];$n++){echo '<article><h1>Sipariş #'.esc_html($o->get_order_number()).' · Koli '.esc_html($n).'/'.esc_html($p['count']).'</h1><p class="note">Hazırlık fişi · Kargo taşıma etiketi değildir.</p><p>'.esc_html($info['carrier'].' · '.$info['number']).'</p><p>Toplam kg: '.esc_html($p['kg']).' · Tahmini toplam desi: '.esc_html($p['desi']).'</p>';Labels::details($o,$s,100);echo '<p>Bu liste siparişin tamamıdır; ürünleri ilgili kolilere hazırlama sırasında dağıtın.</p></article>';}}echo '</html>';exit;
    }
}
