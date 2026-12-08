<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Checkout {
    private const TR_ADDRESS_PLACEHOLDER='Mahalle, sokak, bina ve kapı no';
    private array $account_address_errors=[];
    public function boot(): void {
        add_filter('woocommerce_checkout_fields',[$this,'fields'],9999);
        add_filter('woocommerce_ship_to_different_address_checked',static fn($checked)=>Settings::get()['ship_different_default']==='yes'?1:0,9999);
        add_filter('woocommerce_billing_fields',fn($f)=>$this->address_fields($f,'billing'),30);
        add_filter('woocommerce_shipping_fields',fn($f)=>$this->address_fields($f,'shipping'),30);
        add_filter('woocommerce_get_country_locale',static function ($locale) {
            $s=Settings::get();$key=function_exists('is_checkout') && is_checkout()?'checkout_hide_postcode':'account_hide_postcode';
            if (function_exists('is_checkout') && is_checkout()) {
                [, $max]=Settings::address_limits($s);
                $locale['TR']['address_1']['placeholder']=self::TR_ADDRESS_PLACEHOLDER;
                $locale['TR']['address_1']['custom_attributes']['maxlength']=$max;
            }
            if ($s[$key]==='yes') $locale['TR']['postcode']=['required'=>false,'hidden'=>true];return $locale;
        },30);
        add_action('wp_enqueue_scripts',[$this,'assets']);
        foreach (['wp_ajax_wcyk_places','wp_ajax_nopriv_wcyk_places'] as $hook) add_action($hook,[$this,'ajax']);
        add_action('woocommerce_after_checkout_validation',[$this,'validate'],20,2);
        add_action('woocommerce_checkout_create_order',[$this,'save'],10,2);
        add_action('woocommerce_after_checkout_validation',[$this,'validate_phones'],21,2);
        add_action('woocommerce_after_checkout_validation',[$this,'validate_delivery_address'],22,2);
        add_action('woocommerce_store_api_checkout_update_order_from_request',[$this,'validate_store_phones'],101,2);
        add_action('woocommerce_store_api_checkout_update_order_from_request',[$this,'validate_store_address'],102,2);
        add_action('woocommerce_customer_save_address',[$this,'save_address'],20,2);
        add_action('woocommerce_after_save_address_validation',[$this,'validate_account_address'],20,4);
        add_filter('woocommerce_form_field',[$this,'account_address_error'],20,2);
        add_filter('woocommerce_my_account_edit_address_field_value',static function ($value,$key,$type) {
            if ($key===$type.'_wcyk_neighborhood' && is_user_logged_in()) {$c=new \WC_Customer(get_current_user_id());return $c->get_meta('_wcyk_'.$type.'_neighborhood',true);}
            return $value;
        },20,3);
        add_filter('woocommerce_checkout_get_value',static function ($value,$key) {
            if ($value===null && is_user_logged_in() && preg_match('/^(billing|shipping)_wcyk_neighborhood$/D',$key,$m)) {$c=new \WC_Customer(get_current_user_id());return $c->get_meta('_wcyk_'.$m[1].'_neighborhood',true);}
            return $value;
        },20,2);
        add_action('woocommerce_privacy_remove_order_personal_data',static function ($o) {foreach (['billing','shipping'] as $p) $o->delete_meta_data('_wcyk_'.$p.'_neighborhood');$o->save();});
    }
    public static function valid_phone($value): bool {
        if (!is_scalar($value)) return false;
        if (trim((string)$value)==='') return true; // Requiredness remains WooCommerce's field setting.
        try { Protocol::phone((string)$value); return true; } catch (\InvalidArgumentException $e) {return false;}
    }
    public function validate_phones($data,$errors): void {
        foreach (['billing','shipping'] as $part) {
            if ($part==='shipping' && empty($data['ship_to_different_address'])) continue;
            if (($data[$part.'_country']??'')!=='TR') continue;
            if (!self::valid_phone($data[$part.'_phone']??'')) $errors->add('wcyk_'.$part.'_phone',Messages::text('phone_format'));
        }
    }
    public function validate_store_phones($order,$request): void {
        if ($request->get_method()!=='POST') return;
        foreach (['billing','shipping'] as $part) {
            $address=$request->get_param($part.'_address');$address=is_array($address)?$address:[];
            $country=$address['country']??$order->{'get_'.$part.'_country'}();
            $phone=$address['phone']??$order->{'get_'.$part.'_phone'}();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field identifier is an internal constant and WooCommerce serializes the plain-text error as JSON.
            if ($country==='TR' && !self::valid_phone($phone)) throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('wcyk_'.$part.'_phone',Messages::text('phone_format'),400);
        }
    }
    private static function needs_delivery(): bool {
        $cart=WC()->cart;
        if (!$cart || !$cart->needs_shipping()) return false;
        $methods=(array)WC()->session?->get('chosen_shipping_methods',[]);
        return !$methods || (bool)array_filter($methods,static fn($method)=>!in_array(explode(':',(string)$method,2)[0],['local_pickup','pickup_location'],true));
    }
    public function validate_delivery_address($data,$errors): void {
        if (!self::needs_delivery()) return;
        $s=Settings::get();$limits=Settings::address_limits($s);
        foreach (empty($data['ship_to_different_address'])?['billing']:['billing','shipping'] as $part) {
            $field=$part.'_address_1';
            if (($data[$part.'_country']??'')!=='TR' || trim((string)($data[$field]??''))==='') continue;
            $neighborhood=$s['places']==='yes'?(string)($data[$part.'_wcyk_neighborhood']??''):'';
            $warning=Protocol::address_warning(Protocol::address((string)$data[$field],(string)($data[$part.'_address_2']??''),$neighborhood),...$limits);
            if ($warning!=='') $errors->add('wcyk_'.$part.'_delivery_address',$warning,['id'=>$field]);
        }
    }
    public function validate_store_address($order,$request): void {
        if ($request->get_method()!=='POST' || !self::needs_delivery()) return;
        foreach (array_unique(['billing',Service::address_part($order)]) as $part) {
            if ($order->{'get_'.$part.'_country'}()!=='TR') continue;
            $warning=Protocol::address_warning(Service::order_address($order,$part),...Settings::address_limits());
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce serializes the plain-text validation error as JSON.
            if ($warning!=='') throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('wcyk_delivery_address',$warning,400);
        }
    }
    public function validate_account_address($id,string $part,$fields,$customer): void {
        if (!in_array($part,['billing','shipping'],true) || $customer->{'get_'.$part.'_country'}()!=='TR') return;
        $s=Settings::get();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies its address form nonce before invoking this hook.
        $neighborhood=$s['places']==='yes' ? sanitize_text_field(wp_unslash($_POST[$part.'_wcyk_neighborhood']??'')) : '';
        $address=Protocol::address((string)$customer->{'get_'.$part.'_address_1'}(),(string)$customer->{'get_'.$part.'_address_2'}(),$neighborhood);
        $warning=Protocol::address_warning($address,...Settings::address_limits($s));
        if ($warning==='') return;
        $field=$part.'_address_1';
        $this->account_address_errors[$field]=$warning;
        wc_add_notice($warning,'error',['id'=>$field]);
    }
    public function account_address_error(string $html,string $key): string {
        if (!isset($this->account_address_errors[$key])) return $html;
        return $html.'<p class="checkout-inline-error-message wcyk-address-error" role="alert">'.esc_html($this->account_address_errors[$key]).'</p>';
    }
    public static function places(string $state,string $district=''): array {
        if (!preg_match('/^TR(?:0[1-9]|[1-7][0-9]|8[01])$/D',$state)) return [];
        $file=__DIR__.'/../data/places/'.($district===''?'districts':$state).'.json';
        $data=json_decode(file_get_contents($file),true);
        return $district===''?($data[$state]??[]):array_values($data[$district]??[]);
    }
    public function ajax(): void {
        // Public, bounded, read-only geographical data; no customer data or remote request.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only geographical lookup.
        $state=sanitize_text_field(wp_unslash($_GET['state']??''));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only geographical lookup.
        $district=sanitize_text_field(wp_unslash($_GET['district']??''));
        if (strlen($district)>150) wp_send_json_error([],400);
        wp_send_json_success(self::places($state,$district));
    }
    public function address_fields(array $fields,string $p): array {
        $s=Settings::get();$checkout=function_exists('is_checkout') && is_checkout();
        if ($s[$checkout?'checkout_sort':'account_sort']==='yes') {
            foreach (['country'=>40,'state'=>50,'city'=>60,'wcyk_neighborhood'=>65,'address_1'=>70,'address_2'=>80,'postcode'=>90] as $name=>$priority)
                if (isset($fields[$p.'_'.$name])) $fields[$p.'_'.$name]['priority']=$priority;
        }
        if ($s['places']==='yes') $fields[$p.'_wcyk_neighborhood']=['type'=>'text','label'=>'Mahalle / köy','required'=>false,'priority'=>65,'class'=>['form-row-wide'],'maxlength'=>150];
        if ($s[$checkout?'checkout_sort':'account_sort']==='yes') $fields=self::prioritize($fields,$p,$s['field_priorities']??[]);
        return $fields;
    }
    public function fields(array $fields): array {
        foreach (['billing','shipping'] as $p) if (isset($fields[$p])) { $fields[$p]=$this->address_fields($fields[$p],$p); if(Settings::get()['checkout_sort']==='yes')$fields[$p]=self::prioritize($fields[$p],$p,Settings::get()['field_priorities']??[]); }
        return $fields;
    }
    public static function validate_priorities($input): array {
        if(!is_array($input)||count($input)>300)throw new \RuntimeException('Alan sıralama kaydı geçersiz.');
        $out=[];foreach($input as $key=>$value){
            if(!is_string($key)||!preg_match('/^(billing|shipping)_[A-Za-z0-9_-]{1,100}$/D',$key)||!is_scalar($value))throw new \RuntimeException('Alan sıralama anahtarı geçersiz.');
            if($value==='')continue;
            if(!preg_match('/^[0-9]{1,4}$/D',(string)$value)||(int)$value<1)throw new \RuntimeException('Alan sırası 1–9999 arasında tam sayı olmalıdır.');
            $out[$key]=(int)$value;
        }return $out;
    }
    public static function prioritize(array $fields,string $part,array $priorities): array {
        foreach($fields as $key=>&$field)if(str_starts_with((string)$key,$part.'_')&&isset($priorities[$key]))$field['priority']=(int)$priorities[$key];unset($field);
        uasort($fields,static fn($a,$b)=>(int)($a['priority']??0)<=>(int)($b['priority']??0));return $fields;
    }
    public static function editor(array $s): void {
        echo '<h3>Fatura ve teslimat alanlarını sırala</h3><p>Alanları tutamaçlarından sürükleyip istediğiniz yere bırakın. Fatura ve teslimat listeleri ayrı düzenlenir. Klavyede tutamaç üzerindeyken yukarı / aşağı oklarını kullanabilirsiniz. Ödemede uygulamak için “Ödeme adres alanlarını sırala” ayarını açın. Bu düzen klasik WooCommerce ödeme formu içindir; blok ödeme alanlarının sırasını değiştirmez. Başka eklentilerin eklediği mevcut adres alanları da listelenir. Alanları gizlemez veya zorunluluklarını değiştirmez.</p>';
        $groups=WC()->checkout()->get_checkout_fields();
        foreach(['billing'=>'Fatura bilgileri','shipping'=>'Teslimat bilgileri'] as $part=>$title){
            $fields=$groups[$part]??[];
            if($part==='billing')foreach(['invoice_type'=>'Fatura tipi (Bireysel / Kurumsal)','tckn'=>'TC kimlik no','tax_office'=>'Vergi dairesi','tax_number'=>'Vergi numarası'] as $key=>$label)if(!isset($fields['billing_wcyk_'.$key]))$fields['billing_wcyk_'.$key]=['label'=>$label.' — şu anda kapalı','priority'=>['invoice_type'=>31,'tckn'=>32,'tax_office'=>33,'tax_number'=>34][$key]];
            $fields=self::prioritize($fields,$part,$s['field_priorities']??[]);
            echo '<h4>'.esc_html($title).'</h4><ul class="wcyk-field-sort" data-field-group="'.esc_attr($part).'" aria-label="'.esc_attr($title.' alan sırası').'">';
            foreach($fields as $key=>$field){if(($field['type']??'')==='hidden')continue;$label=wp_strip_all_tags($field['label']??$key);
                echo '<li class="wcyk-field-item" draggable="true"><button type="button" class="wcyk-field-handle" aria-label="'.esc_attr('Taşı: '.$title.' — '.$label).'" title="Sürükleyin veya yukarı / aşağı oklarını kullanın"><span aria-hidden="true">⠿</span></button><span class="wcyk-field-name">'.esc_html($label).'</span><input type="hidden" name="wcyk[field_priorities]['.esc_attr($key).']" value="'.esc_attr($s['field_priorities'][$key]??max(1,(int)($field['priority']??100))).'"><button type="button" class="wcyk-field-up" aria-label="'.esc_attr($title.' — '.$label.' yukarı taşı').'">↑</button><button type="button" class="wcyk-field-down" aria-label="'.esc_attr($title.' — '.$label.' aşağı taşı').'">↓</button></li>';
            }
            echo '</ul><p class="wcyk-field-sort-status screen-reader-text" role="status" aria-live="polite"></p>';
        }
    }
    public function validate($data,$errors): void {
        if (Settings::get()['places']!=='yes') return;
        foreach (['billing','shipping'] as $p) {
            if ($p==='shipping' && empty($data['ship_to_different_address'])) continue;
            if (($data[$p.'_country']??'')!=='TR') continue;
            $districts=self::places((string)($data[$p.'_state']??''));
            if ($districts && !in_array($data[$p.'_city']??'',$districts,true)) $errors->add('wcyk_'.$p.'_district',Messages::text('district_format'));
            $n=sanitize_text_field((string)($data[$p.'_wcyk_neighborhood']??''));
            if (Protocol::length($n)>150) $errors->add('wcyk_'.$p.'_neighborhood',Messages::text('neighborhood_format'));
        }
    }
    public function save($order,$data): void {
        if (Settings::get()['places']!=='yes') return;
        foreach (['billing','shipping'] as $p) {
            $value=sanitize_text_field((string)($data[$p.'_wcyk_neighborhood']??''));
            if ($value!=='' && ($data[$p.'_country']??'')==='TR') $order->update_meta_data('_wcyk_'.$p.'_neighborhood',$value);
        }
        if (empty($data['ship_to_different_address']) && $order->get_meta('_wcyk_billing_neighborhood',true)!=='') $order->update_meta_data('_wcyk_shipping_neighborhood',$order->get_meta('_wcyk_billing_neighborhood',true));
    }
    public function save_address($id,$type): void {
        if (!in_array($type,['billing','shipping'],true) || Settings::get()['places']!=='yes') return;
        $key=$type.'_wcyk_neighborhood';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies its address form nonce before invoking this hook.
        if (!is_string($_POST[$key]??'')) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies its address form nonce before invoking this hook.
        $value=sanitize_text_field(wp_unslash($_POST[$key]??''));
        $customer=new \WC_Customer($id);
        $customer->update_meta_data('_wcyk_'.$type.'_neighborhood',$value);
        $customer->save();
    }
    public function assets(): void {
        if (!is_checkout() && !is_account_page()) return;
        $places=Settings::get()['places']==='yes';
        [$min,$max]=Settings::address_limits();
        if ($places) {wp_enqueue_script('selectWoo');wp_enqueue_style('select2');}
        wp_enqueue_script('wcyk-checkout',plugins_url('assets/checkout.js',WCYK_FILE),$places?['jquery','selectWoo']:['jquery'],WCYK_VERSION.'-address-2',true);
        $placeholders=[];
        if (is_checkout()) {
            $countries=WC()->countries;
            $placeholders['default']=$countries->get_default_address_fields()['address_1']['placeholder']??'';
            foreach ($countries->get_country_locale() as $country=>$fields) {
                if (isset($fields['address_1']['placeholder'])) $placeholders[$country]=$fields['address_1']['placeholder'];
            }
            $placeholders['TR']=self::TR_ADDRESS_PLACEHOLDER;
        }
        wp_localize_script('wcyk-checkout','wcykCheckout',['url'=>admin_url('admin-ajax.php'),'places'=>Settings::get()['places']==='yes',
            'invoiceRequired'=>is_checkout() && Invoice::required(),'deliveryAddress'=>is_checkout() && WC()->cart && WC()->cart->needs_shipping(),
            'addressMin'=>$min,'addressMax'=>$max,'addressWarning'=>Protocol::address_warning_text($min,$max),
            'addressPlaceholders'=>$placeholders]);
    }
}
