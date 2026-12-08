<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

/** Invoice preferences only: does not issue invoices or validate a person's identity. */
final class Invoice {
    public const TYPES=['individual'=>'Bireysel','corporate'=>'Kurumsal'];
    private const PREFIX='wc-yurtici-kargo/';
    public function boot(): void {
        add_filter('woocommerce_checkout_fields',[$this,'classic_fields']);
        add_action('woocommerce_after_checkout_validation',[$this,'validate_classic'],10,2);
        add_action('woocommerce_checkout_create_order',[$this,'save_classic'],5,2);
        add_action('woocommerce_after_checkout_billing_form',[$this,'limit_marker']);
        add_filter('woocommerce_update_order_review_fragments',[$this,'limit_fragment']);
        add_action('woocommerce_store_api_checkout_update_order_from_request',[$this,'validate_store_request'],100,2);
        add_action('woocommerce_init',[$this,'register_blocks']);
        add_action('woocommerce_blocks_validate_location_other_fields',[$this,'validate_blocks'],10,3);
        add_filter('woocommerce_get_default_value_for_'.self::PREFIX.'invoice-type',static fn()=> 'individual');
        add_action('woocommerce_set_additional_field_value',[$this,'mirror_block'],10,4);
        add_action('woocommerce_store_api_checkout_order_processed',[$this,'sync_blocks'],0);
        add_action('woocommerce_admin_order_data_after_billing_address',[$this,'admin']);
        add_action('woocommerce_order_details_after_customer_details',[$this,'account']);
        add_action('woocommerce_email_customer_details',[$this,'email'],20,4);
        add_filter('woocommerce_rest_prepare_shop_order_object',[$this,'rest'],21,3);
        add_filter('woocommerce_rest_shop_order_schema',static function ($schema) {
            $schema['properties']['invoice_details']=['type'=>'object','readonly'=>true,'context'=>['view','edit'],
                'properties'=>['type'=>['type'=>'string'],'label'=>['type'=>'string'],'tckn'=>['type'=>'string'],'tax_office'=>['type'=>'string'],'tax_number'=>['type'=>'string']]];
            return $schema;
        });
        add_action('woocommerce_privacy_remove_order_personal_data',[$this,'erase']);
    }
    public function classic_fields(array $fields): array {
        if (Settings::get()['invoice_fields']!=='yes') return $fields;
        $fields['billing']['billing_wcyk_invoice_type']=['type'=>'select','label'=>__('Fatura tipi','mystasarim-shipping-labels'),
            'required'=>true,'options'=>self::TYPES,'default'=>'individual','class'=>['form-row-wide'],'priority'=>31];
        $fields['billing']['billing_wcyk_tckn']=['type'=>'text','label'=>__('TC kimlik no','mystasarim-shipping-labels'),
            'required'=>false,'class'=>['form-row-wide'],'priority'=>32,'autocomplete'=>'off',
            'description'=>self::description(),
            'custom_attributes'=>['inputmode'=>'numeric','maxlength'=>'11']];
        if ((Settings::get()['show_tckn']??'yes')!=='yes') unset($fields['billing']['billing_wcyk_tckn']);
        elseif ((Settings::get()['require_tckn']??'no')==='yes') {
            $fields['billing']['billing_wcyk_tckn']['description']=Messages::text('tckn_required');
            $fields['billing']['billing_wcyk_tckn']['custom_attributes']['data-wcyk-required']='yes';
        }
        if ((Settings::get()['corporate_fields']??'yes')==='yes') {
            foreach (['tax_office'=>'Vergi dairesi','tax_number'=>'Vergi no (şahıs işletmesi için TC no)'] as $key=>$label)
                $fields['billing']['billing_wcyk_'.$key]=['type'=>'text','label'=>$label,'required'=>false,'class'=>['form-row-wide'],'priority'=>$key==='tax_office'?33:34,
                    'custom_attributes'=>$key==='tax_office'?['maxlength'=>'100']:['inputmode'=>'numeric','maxlength'=>'11']];
            if (isset($fields['billing']['billing_company'])) $fields['billing']['billing_company']['required']=false;
            if ((Settings::get()['require_corporate']??'no')==='yes') {
                foreach (['billing_wcyk_tax_office','billing_wcyk_tax_number','billing_company'] as $key) {
                    if (isset($fields['billing'][$key])) $fields['billing'][$key]['custom_attributes']['data-wcyk-required']='yes';
                }
            }
        }
        return $fields;
    }
    /** Amount includes discounts, shipping, fees and taxes; never trust a posted total. */
    public static function cart_total(): ?string {
        if (!function_exists('WC') || !WC() || !isset(WC()->cart)) return null;
        return (string)WC()->cart->get_total('edit');
    }
    public static function cents($value): ?int {
        if (!is_scalar($value) || !is_numeric($value) || (float)$value<0 || !is_finite((float)$value)) return null;
        if ((float)$value>PHP_INT_MAX/100) return PHP_INT_MAX;
        return (int)round((float)$value*100);
    }
    public static function limit_exceeded($total,string $currency='TRY'): bool {
        $s=Settings::get();
        if (($s['tckn_limit_enabled']??'no')!=='yes' || $currency!=='TRY') return false;
        $amount=self::cents($total);$limit=self::cents($s['tckn_limit']??'12000.00');
        return $amount!==null && $limit!==null && $amount>=$limit;
    }
    public static function required($total=null,?string $currency=null): bool {
        $s=Settings::get();
        if ($s['invoice_fields']!=='yes' || ($s['show_tckn']??'yes')!=='yes') return false;
        if (($s['require_tckn']??'no')==='yes') return true;
        $currency=$currency??(function_exists('get_woocommerce_currency')?get_woocommerce_currency():'TRY');
        return self::limit_exceeded($total??self::cart_total(),$currency);
    }
    public static function description(): string {
        $s=Settings::get();
        if (($s['require_tckn']??'no')==='yes') return Messages::text('tckn_required');
        if (($s['tckn_limit_enabled']??'no')==='yes') return Messages::text('tckn_hint');
        return Messages::text('tckn_format');
    }
    private function limit_markup(): string {
        return '<span id="wcyk-invoice-limit" data-wcyk-amount-required="'.(self::required()?'yes':'no').'" hidden></span>';
    }
    public function limit_marker(): void {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The marker emits static HTML with one fixed yes/no value.
        echo $this->limit_markup();
    }
    public function limit_fragment(array $fragments): array {
        $fragments['#wcyk-invoice-limit']=$this->limit_markup();
        return $fragments;
    }
    private function ensure_order_identity($order,string $type,string $tc,bool $store=false): void {
        if ($type!=='individual' || !self::required($order->get_total(),$order->get_currency()) || $tc!=='') return;
        $message=Messages::text('tckn_required',['total'=>number_format((float)$order->get_total(),2,',','.')]);
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce serializes the plain-text validation error as JSON.
        if ($store && class_exists('Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException')) throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('wcyk_tckn_required',$message,400);
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception is handled as a plain-text checkout validation error.
        throw new \RuntimeException($message);
    }
    public function validate_store_request($order,$request): void {
        if (Settings::get()['invoice_fields']!=='yes' || $request->get_method()!=='POST') return;
        $fields=$request->get_param('additional_fields');$fields=is_array($fields)?$fields:[];
        $type=self::clean($fields[self::PREFIX.'invoice-type']??$order->get_meta('_wc_other/'.self::PREFIX.'invoice-type',true));
        $tc=self::identity_number($fields[self::PREFIX.'tckn']??$order->get_meta('_wc_other/'.self::PREFIX.'tckn',true));
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce serializes the plain-text validation error as JSON.
        if (($type===''||$type==='individual') && (Settings::get()['show_tckn']??'yes')==='yes' && !self::valid_tckn($tc)) throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('wcyk_tckn',Messages::text('tckn_format'),400);
        $this->ensure_order_identity($order,$type===''?'individual':$type,$tc,true);
    }
    /** WooCommerce 9.9+ evaluates both field choice and final cart totals natively. */
    public static function block_required_schema() {
        $s=Settings::get();
        if (($s['require_tckn']??'no')!=='yes' && (($s['tckn_limit_enabled']??'no')!=='yes' || (function_exists('get_woocommerce_currency') && get_woocommerce_currency()!=='TRY'))) return false;
        $schema=['checkout'=>['properties'=>['additional_fields'=>['properties'=>[self::PREFIX.'invoice-type'=>['const'=>'individual']]]]]];
        if (($s['require_tckn']??'no')!=='yes') {
            $precision=function_exists('wc_get_price_decimals')?wc_get_price_decimals():2;
            $schema['cart']=['properties'=>['totals'=>['properties'=>['total_price'=>['minimum'=>round((float)$s['tckn_limit']*(10**$precision))]]]]];
        }
        return $schema;
    }
    public static function clean($value): string {return is_scalar($value)?trim(sanitize_text_field((string)$value)):'';}
    public static function identity_number($value): string {
        return preg_replace('/[\s\p{Z}.\-]+/u','',self::clean($value)) ?? '';
    }
    public static function valid_tckn($value): bool {
        return is_scalar($value) && ((string)$value==='' || Protocol::tc((string)$value));
    }
    public function validate_classic($data,$errors): void {
        $s=Settings::get();
        if ($s['invoice_fields']!=='yes') return;
        $type=self::clean($data['billing_wcyk_invoice_type']??'');
        if (!isset(self::TYPES[$type])) {
            $errors->add('wcyk_invoice_type',__('Bireysel veya Kurumsal fatura tipini seçin.','mystasarim-shipping-labels'),['id'=>'billing_wcyk_invoice_type']);
            return;
        }
        if ($type==='corporate' && $s['corporate_fields']==='yes' && $s['require_corporate']==='yes'
            && self::clean($data['billing_company']??'')==='') {
            $errors->add('wcyk_company_required',__('Kurumsal fatura için firma adı girin.','mystasarim-shipping-labels'),['id'=>'billing_company']);
        }
        $this->conditional_validate($type,self::identity_number($data['billing_wcyk_tckn']??''),self::clean($data['billing_wcyk_tax_office']??''),self::identity_number($data['billing_wcyk_tax_number']??''),$errors);
    }
    private function conditional_validate(string $type,string $tc,string $office,string $number,$errors): void {
        $s=Settings::get();
        if ($type==='individual' && ($s['show_tckn']??'yes')==='yes') {
            if (self::required() && $tc==='') $errors->add('wcyk_tckn_required',Messages::text('tckn_required'),['id'=>'billing_wcyk_tckn']);
            elseif (!self::valid_tckn($tc)) $errors->add('wcyk_tckn',Messages::text('tckn_format'),['id'=>'billing_wcyk_tckn']);
        }
        if ($type==='corporate' && ($s['corporate_fields']??'yes')==='yes') {
            $required=($s['require_corporate']??'no')==='yes';
            if ($required && $office==='') $errors->add('wcyk_corporate_required',Messages::text('corporate_required'),['id'=>'billing_wcyk_tax_office']);
            if ($required && $number==='') $errors->add('wcyk_tax_number_required',Messages::text('corporate_required'),['id'=>'billing_wcyk_tax_number']);
            if (Protocol::length($office)>100) $errors->add('wcyk_tax_office_format',__('Vergi dairesi en fazla 100 karakter olmalıdır.','mystasarim-shipping-labels'),['id'=>'billing_wcyk_tax_office']);
            if ($number!=='' && !Protocol::vkn($number) && !Protocol::tc($number)) $errors->add('wcyk_tax_format',Messages::text('tax_format'),['id'=>'billing_wcyk_tax_number']);
        }
    }
    public function validate_blocks($errors,$fields,$group): void {
        if (Settings::get()['invoice_fields']!=='yes') return;
        $v=fn($k)=>self::clean($fields[self::PREFIX.$k]??'');
        $this->conditional_validate($v('invoice-type'),self::identity_number($v('tckn')),$v('tax-office'),self::identity_number($v('tax-number')),$errors);
    }
    public function save_classic($order,$data): void {
        if (Settings::get()['invoice_fields']!=='yes' || !isset($data['billing_wcyk_invoice_type'])) return;
        $s=Settings::get();
        $type=self::clean($data['billing_wcyk_invoice_type']);$tc=$type==='individual' && $s['show_tckn']==='yes'?self::identity_number($data['billing_wcyk_tckn']??''):'';
        if (!isset(self::TYPES[$type]) || !self::valid_tckn($tc)) return;
        $this->ensure_order_identity($order,$type,$tc);
        $order->update_meta_data('_wcyk_invoice_type',$type);
        $corporate=$type==='corporate' && $s['corporate_fields']==='yes';
        $values=['tckn'=>$tc,'tax_office'=>$corporate?self::clean($data['billing_wcyk_tax_office']??''):'',
            'tax_number'=>$corporate?self::identity_number($data['billing_wcyk_tax_number']??''):''];
        foreach ($values as $key=>$value) {
            if ($value==='') $order->delete_meta_data('_wcyk_'.$key);
            else $order->update_meta_data('_wcyk_'.$key,$value);
        }
        if ($type==='individual' && $s['corporate_fields']==='yes') $order->set_billing_company('');
        // WooCommerce saves this new order after the checkout_create_order action.
    }
    public function register_blocks(): void {
        if (Settings::get()['invoice_fields']!=='yes' || !function_exists('woocommerce_register_additional_checkout_field')
            || (defined('WC_VERSION') && version_compare(WC_VERSION,'8.9','<'))) return;
        // Order location avoids collecting a second ID for the shipping address.
        woocommerce_register_additional_checkout_field(['id'=>self::PREFIX.'invoice-type','label'=>__('Fatura tipi','mystasarim-shipping-labels'),
            'location'=>'order','type'=>'select','required'=>true,'show_in_order_confirmation'=>false,
            'options'=>[['value'=>'individual','label'=>'Bireysel'],['value'=>'corporate','label'=>'Kurumsal']]]);
        if ((Settings::get()['show_tckn']??'yes')==='yes') woocommerce_register_additional_checkout_field(['id'=>self::PREFIX.'tckn','label'=>__('TC kimlik no','mystasarim-shipping-labels'),
            'optionalLabel'=>__('TC kimlik no — bireysel / şahıs işletmesi (isteğe bağlı)','mystasarim-shipping-labels'),
            'location'=>'order','type'=>'text','required'=>defined('WC_VERSION') && version_compare(WC_VERSION,'9.9','>=')?self::block_required_schema():false,'show_in_order_confirmation'=>false,
            'attributes'=>['autocomplete'=>'off','maxLength'=>11,'pattern'=>'[1-9][0-9]{10}'],
            'sanitize_callback'=>[self::class,'identity_number'],
            'validate_callback'=>static function ($value) {
                if (!self::valid_tckn($value)) return new \WP_Error('wcyk_tckn',Messages::text('tckn_format'));
            }]);
        if ((Settings::get()['corporate_fields']??'yes')==='yes') foreach (['tax-office'=>'Kurumsal fatura: Vergi dairesi','tax-number'=>'Kurumsal fatura: Vergi / TC no'] as $key=>$label)
            woocommerce_register_additional_checkout_field(['id'=>self::PREFIX.$key,'label'=>$label,'location'=>'order','type'=>'text','required'=>false,'show_in_order_confirmation'=>false,'sanitize_callback'=>[self::class,$key==='tax-number'?'identity_number':'clean']]);
    }
    public function mirror_block($key,$value,$group,$object): void {
        if (Settings::get()['invoice_fields']!=='yes' || $group!=='other' || !$object instanceof \WC_Order) return;
        $value=self::clean($value);
        if ($key===self::PREFIX.'invoice-type' && isset(self::TYPES[$value])) $object->update_meta_data('_wcyk_invoice_type',$value);
        if ($key===self::PREFIX.'tckn' && self::valid_tckn($value)) $object->update_meta_data('_wcyk_tckn',$value);
        foreach (['tax-office'=>'tax_office','tax-number'=>'tax_number'] as $field=>$meta) if ($key===self::PREFIX.$field) $object->update_meta_data('_wcyk_'.$meta,$value);
    }
    public function sync_blocks($order): void {
        if (Settings::get()['invoice_fields']!=='yes') return;
        $type=self::clean($order->get_meta('_wc_other/'.self::PREFIX.'invoice-type',true));
        if (!isset(self::TYPES[$type])) return;
        $this->mirror_block(self::PREFIX.'invoice-type',$type,'other',$order);
        $this->mirror_block(self::PREFIX.'tckn',$order->get_meta('_wc_other/'.self::PREFIX.'tckn',true),'other',$order);
        foreach (['tax-office','tax-number'] as $field) $this->mirror_block(self::PREFIX.$field,$order->get_meta('_wc_other/'.self::PREFIX.$field,true),'other',$order);
        if ($type==='corporate') $order->update_meta_data('_wcyk_tckn','');
        else foreach (['tax_office','tax_number'] as $key) $order->update_meta_data('_wcyk_'.$key,'');
        $order->save();
    }
    public static function data($order): array {
        $type=(string)$order->get_meta('_wcyk_invoice_type',true);
        return ['type'=>isset(self::TYPES[$type])?$type:'','label'=>self::TYPES[$type]??'',
            'tckn'=>(string)$order->get_meta('_wcyk_tckn',true),'tax_office'=>(string)$order->get_meta('_wcyk_tax_office',true),'tax_number'=>(string)$order->get_meta('_wcyk_tax_number',true)];
    }
    public function admin($order): void {
        if (!current_user_can('edit_shop_order',$order->get_id())) return;
        $data=self::data($order);if ($data['type']==='') return;
        echo '<p><strong>'.esc_html__('Fatura tipi','mystasarim-shipping-labels').':</strong> '.esc_html($data['label']).'</p>';
        if ($data['tckn']!=='') echo '<p><strong>'.esc_html__('TC kimlik no','mystasarim-shipping-labels').':</strong> '.esc_html($data['tckn']).'</p>';
        foreach (['tax_office'=>'Vergi dairesi','tax_number'=>'Vergi / TC no'] as $key=>$label) if ($data[$key]!=='') echo '<p><strong>'.esc_html($label).':</strong> '.esc_html($data[$key]).'</p>';
    }
    public function account($order): void {
        if (!$order || !is_user_logged_in() || (int)$order->get_customer_id()!==get_current_user_id()) return;
        $this->customer_details($order,false);
    }
    public function email($order,$sent_to_admin,$plain_text,$email): void {
        if ($order instanceof \WC_Order) $this->customer_details($order,(bool)$plain_text,(bool)$sent_to_admin);
    }
    private function customer_details($order,bool $plain,bool $sentToAdmin=false): void {
        $data=self::data($order);
        if ($data['type']==='') return;
        $fields=['Fatura tipi'=>$data['label']];
        $mask=$sentToAdmin || Settings::get()['mask_invoice_numbers']==='yes';
        if ($data['type']==='corporate') {
            $fields+=['Firma'=>(string)$order->get_billing_company(),'Vergi dairesi'=>$data['tax_office'],'Vergi / TC no'=>self::customer_number($data['tax_number'],$mask)];
        } else {
            $fields['TC kimlik no']=self::customer_number($data['tckn'],$mask);
        }
        echo $plain?"\nFatura bilgileri\n":'<section class="wcyk-invoice"><h3>Fatura bilgileri</h3>';
        foreach ($fields as $label=>$value) {
            if ($value==='') continue;
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is a plain-text email, with HTML tags removed.
            if ($plain) echo "\n".wp_strip_all_tags($label.': '.$value);
            else echo '<p><strong>'.esc_html($label).':</strong> '.esc_html($value).'</p>';
        }
        echo $plain?"\n":'</section>';
    }
    private static function customer_number(string $number,bool $mask): string {
        if (!$mask) return $number;
        if (!preg_match('/^[0-9]{10,11}$/D',$number)) return str_repeat('*',strlen($number));
        return substr($number,0,3).str_repeat('*',strlen($number)-5).substr($number,-2);
    }
    public function rest($response,$order,$request) {
        // Only WooCommerce's authenticated order API; no additional public route.
        $response->data['invoice_details']=self::data($order);return $response;
    }
    public function erase($order): void {
        foreach (['_wcyk_invoice_type','_wcyk_tckn','_wc_other/'.self::PREFIX.'invoice-type','_wc_other/'.self::PREFIX.'tckn'] as $key) $order->delete_meta_data($key);
        foreach (['tax-office'=>'tax_office','tax-number'=>'tax_number'] as $field=>$meta) {$order->delete_meta_data('_wcyk_'.$meta);$order->delete_meta_data('_wc_other/'.self::PREFIX.$field);}
        $order->save();
    }
}
