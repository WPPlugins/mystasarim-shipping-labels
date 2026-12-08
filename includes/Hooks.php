<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Hooks {
    public function __construct(private Service $service) {}
    public function boot(): void {
        add_action('woocommerce_privacy_remove_order_personal_data',static function ($o) {
            foreach (['test','live'] as $env) {foreach (['payload_secret','tracking_url','tracking_number'] as $name) $o->delete_meta_data(Service::key($name,$env));}
            $o->delete_meta_data('_wcyk_manual');$o->delete_meta_data('_wcyk_delivery_rules');$o->delete_meta_data(Carriers::IMPORT_META);
            $o->save();
        });
        add_action('woocommerce_thankyou',[$this,'create'],1);
        add_action('woocommerce_payment_complete',[$this,'create'],1);
        add_action('woocommerce_order_status_processing',[$this,'create'],1);
        add_action('woocommerce_order_status_changed',function ($id,$from,$to) {if ($to===Settings::get()['trigger']) $this->create($id);},1,3);
        add_action('woocommerce_checkout_order_created',function ($o) {$this->create($o->get_id());},1);
        add_action('woocommerce_store_api_checkout_order_processed',function ($o) {$this->create($o->get_id());},1);
        add_action('woocommerce_rest_insert_shop_order_object',function ($o,$r,$creating) {$this->create($o->get_id());},1,3);
        add_filter('woocommerce_rest_prepare_shop_order_object',[$this,'rest'],20,3);
        add_filter('woocommerce_rest_shop_order_schema',static function ($schema) {
            $campaign_code=['description'=>'Confirmed live Yurtiçi shipment reference for campaign-code mapping.','type'=>'string','readonly'=>true,'context'=>['view','edit']];
            $schema['properties']['cargo_code']=$campaign_code;
            $schema['properties']['kargokodu']=$campaign_code;
            $schema['properties']['shipping_tracking']=['type'=>'object','readonly'=>true,'context'=>['view','edit']];
            $schema['properties']['yurtici_shipment']=['description'=>'Yurtiçi shipment registration and tracking identifiers.','type'=>'object','readonly'=>true,'context'=>['view','edit']];return $schema;
        });
        add_action('woocommerce_email_after_order_table',[$this,'email'],10,4);
        add_action('woocommerce_order_details_after_order_table',[$this,'account']);
        add_filter('woocommerce_account_orders_columns',[$this,'account_columns']);
        add_action('woocommerce_my_account_my_orders_column_wcyk-shipping',[$this,'account_column']);
    }
    public function create($id): void {
        ShipmentJobs::enqueue((int)$id);
    }
    public function rest($response,$order,$request) {
        // Uses WooCommerce's authenticated order controller. No extra public route or GET side effect.
        $order->read_meta_data(true);
        $info=Shipping::info($order);
        $response->data['shipping_tracking']=$info;
        $campaign_code=Service::campaignCode($order);
        $response->data['cargo_code']=$campaign_code;
        $response->data['kargokodu']=$campaign_code;
        $key=(string)Service::meta($order,'cargo_key','live');
        $response->data['yurtici_shipment']=['cargo_key'=>$key,'invoice_key'=>(string)Service::meta($order,'invoice_key','live'),
            'job_id'=>(string)Service::meta($order,'job_id','live'),'barcode_number'=>(string)$order->get_meta('_yurtici_barcode_number',true),
            'tracking_number'=>(string)Service::meta($order,'tracking_number','live'),'state'=>(string)Service::meta($order,'state','live'),
            'tracking_url'=>Service::tracking($order),'ready'=>$info['source']==='yurtici' && $key!=='' && !in_array((string)Service::meta($order,'state','live'),['CNL','ISC','BI'],true)];
        // Compatibility aliases requested for ERP clients; these are not universal WooCommerce core tracking fields.
        $names=['_yurtici_cargo_key','_yurtici_invoice_key','_yurtici_job_id','_yurtici_barcode_number','_shipping_tracking_number','_shipping_provider'];
        $meta=(array)($response->data['meta_data']??[]);
        foreach ($names as $name) {
            $exists=false;foreach ($meta as $m) if ((is_object($m)?($m->key??''):($m['key']??''))===$name) $exists=true;
            $value=$order->get_meta($name,true);
            if (!$exists && $value!=='') $meta[]=['id'=>0,'key'=>$name,'value'=>$value];
        }
        // Prevent internal ownership/error markers being mistaken for successful carrier data.
        $internal=['_yurtici_owner','_yurtici_request_key','_yurtici_error_signature','_yurtici_payload_secret'];
        $response->data['meta_data']=array_values(array_filter($meta,static function ($m) use ($internal) {
            $k=is_object($m)?($m->key??''):($m['key']??'');return !in_array($k,$internal,true) && !str_starts_with($k,'_yurtici_test_');
        }));
        return $response;
    }
    public function email($order,$admin,$plain,$email): void {
        if ($admin || !in_array($email->id??'',['customer_processing_order','customer_completed_order'],true)) return;
        $this->render($order,(bool)$plain);
    }
    public function account($order): void {
        if (!$this->can_view($order)) return;
        Appearance::render($order);
    }
    private function can_view($order): bool {
        return $order && is_user_logged_in() && ((int)$order->get_customer_id()===get_current_user_id() || current_user_can('manage_woocommerce'));
    }
    public function account_columns($columns): array {
        if ((Settings::get()['customer_column']??'yes')!=='yes') return $columns;
        $result=[];
        foreach ($columns as $key=>$title) {
            $result[$key]=$title;
            if ($key==='order-status') $result['wcyk-shipping']=__('Kargo durumu','mystasarim-shipping-labels');
        }
        if (!isset($result['wcyk-shipping'])) $result['wcyk-shipping']=__('Kargo durumu','mystasarim-shipping-labels');
        return $result;
    }
    public function account_column($order): void {
        if (!$this->can_view($order)) return;
        $info=Shipping::info($order);$badge=Shipping::dispatch($order);
        echo '<span class="wcyk-shipping-status">'.esc_html($badge['label']).'</span>';
        if ($info['ready'] && $info['key']!=='') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- carrierLabel escapes the label and image URL.
            echo '<br><small>'.Appearance::carrierLabel($info['carrier'], $info['source']).'</small>';
            if ($info['tracking']!=='') echo '<br><a href="'.esc_url($info['tracking']).'" target="_blank" rel="noopener noreferrer">'.esc_html__('Kargomu takip et','mystasarim-shipping-labels').'</a>';
        }
    }
    private function render($order,bool $plain): void {
        $order->read_meta_data(true);
        $info=Shipping::info($order);
        if ($info['key']==='' || !$info['ready']) return;
        $label=$info['status'];$url=$info['tracking'];$rules=$url!==''?Shipping::rules($order):'';
        $number=$info['number'];
        if ($plain) echo "\n".esc_html($info['carrier'].': '.$label)."\n".($number!==''?esc_html('Takip numarası: '.$number)."\n":'').esc_url($url)."\n".($rules!==''?esc_html($rules)."\n":'');
        else echo '<section class="wcyk-customer-shipping"><h3>'.esc_html($info['carrier']).'</h3><p>'.esc_html($label).'</p>'.($number!==''?'<p><strong>'.esc_html__('Takip numarası','mystasarim-shipping-labels').':</strong> '.esc_html($number).'</p>':'').($url?'<a href="'.esc_url($url).'" target="_blank" rel="noopener noreferrer">'.esc_html__('Kargomu takip et','mystasarim-shipping-labels').'</a>':'<p>'.esc_html__('Takip bağlantısı henüz eklenmedi.','mystasarim-shipping-labels').'</p>').($rules!==''?'<p><strong>'.esc_html__('Teslimatta dikkat edilecekler','mystasarim-shipping-labels').'</strong><br>'.nl2br(esc_html($rules)).'</p>':'').'</section>';
    }
}
