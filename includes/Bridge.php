<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
/** Authenticated ERP / AST contract adapter. One active shipment per order. */
final class Bridge {
    private static array $writing=[];
    public const NAMESPACES=['wc/v3','wc/v2','wc/v1','wc-ast/v3','wc-ast-pro/v3','wc-shipment-tracking/v3'];
    public static function external($o): array {$v=$o->get_meta('_wcyk_external',true);return is_array($v)?$v:[];}
    public static function carrier(string $name): string {
        $fold=static fn($v)=>preg_replace('/[^a-z0-9]/','',strtolower(strtr($v,['İ'=>'i','ı'=>'i','Ş'=>'s','ş'=>'s','Ç'=>'c','ç'=>'c','Ü'=>'u','ü'=>'u','Ö'=>'o','ö'=>'o','Ğ'=>'g','ğ'=>'g'])));
        $needle=$fold($name);foreach(Carriers::all() as $key=>$row)if($needle===$fold($key)||$needle===$fold($row['name']))return $row['name'];return $name;
    }
    public static function date($value): string {
        if($value===null||$value==='')return '';
        if(!is_scalar($value))throw new \RuntimeException('Geçersiz gönderim tarihi.');
        $v=(string)$value;
        if(ctype_digit($v)&&strlen($v)>=9&&strlen($v)<=10){$v=gmdate('Y-m-d',(int)$v);}
        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/D', $v, $parts)) {
            $v = $parts[3].'-'.$parts[2].'-'.$parts[1];
        }
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v,new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d')!==$v||$v<'2000-01-01'||$v>'2100-12-31')throw new \RuntimeException('Geçerli bir gönderim tarihi girin (YYYY-MM-DD veya GG-AA-YYYY).');
        return $v;
    }
    public static function normalize(array $input): array {
        foreach(['tracking_number','tracking_provider','custom_tracking_provider','custom_tracking_link','tracking_link','stage','status_shipped','replace_tracking'] as $k)
            if(isset($input[$k])&&!is_scalar($input[$k]))throw new \RuntimeException('Geçersiz takip alanı.');
        if(!empty($input['tracking_id']))throw new \RuntimeException('Yeni kayıt için tracking_id göndermeyin.');
        if(!empty($input['products_list']))throw new \RuntimeException('Ürün bazlı kısmi gönderim bu adaptörde desteklenmiyor.');
        $flag=(string)($input['status_shipped']??'0');
        if(!in_array($flag,['0','1','2','3',''],true))throw new \RuntimeException('Geçersiz status_shipped değeri.');
        if($flag==='2')throw new \RuntimeException('Kısmi gönderim desteklenmiyor; sipariş tamamlandı olarak işaretlenmedi.');
        if(!in_array((string)($input['replace_tracking']??'0'),['0','1',''],true))throw new \RuntimeException('Geçersiz replace_tracking değeri.');
        $number=sanitize_text_field((string)($input['tracking_number']??''));
        $carrier=sanitize_text_field((string)(($input['custom_tracking_provider']??'')?:($input['tracking_provider']??'')));
        if(!preg_match('/^[A-Za-z0-9._\/-]{1,80}$/D',$number)||$carrier===''||Protocol::length($carrier)>80)throw new \RuntimeException('Kargo firması ve geçerli takip numarası gereklidir.');
        $carrier=self::carrier($carrier);
        $stage=(string)($input['stage']??($flag==='1'?'dispatched':'registered'));
        if(!isset(Shipping::STATUSES[$stage]))throw new \RuntimeException('Geçersiz kargo aşaması.');
        if($flag==='1'&&isset($input['stage'])&&!in_array($stage,['dispatched','out_for_delivery','delivery_failed'],true))throw new \RuntimeException('Sevk işareti ile kargo aşaması çelişiyor.');
        $url=Shipping::url(trim((string)($input['custom_tracking_link']??$input['tracking_link']??'')));
        if($url==='')$url=Carriers::url($carrier,$number);
        return ['id'=>md5($carrier.'|'.$number),'carrier'=>$carrier,'number'=>$number,'url'=>$url,'status'=>$stage,'date_shipped'=>self::date($input['date_shipped']??''),'origin'=>isset($input['status_shipped'])?'ast':'erp'];
    }
    public static function apply($o,array $input): array {
        if(Settings::get()['fulfilment_mode']!=='entegra')throw new \RuntimeException('Entegra / harici ERP modunu seçin.');
        $data=self::normalize($input);$id=$o->get_id();$service=new Service();$token=$service->lock($id,'live');$changed=false;
        self::$writing[$id]=true;
        try{
            $o->read_meta_data(true);$old=self::external($o);
            if($o->get_meta('_wcyk_manual',true)||$o->get_meta('_wcyk_relay',true)||Service::meta($o,'state','live')!=='')throw new \RuntimeException('Siparişte başka bir gönderi var; ERP kaydı üzerine yazılamaz.');
            $items=$o->get_meta('_wc_shipment_tracking_items',true);
            if(is_array($items)&&count($items)>1)throw new \RuntimeException('Birden çok takip kaydı var; tek gönderi adaptörü üzerine yazamaz.');
            if(!$old&&is_array($items)&&$items){$first=reset($items);if(($first['tracking_number']??'')!==$data['number'])throw new \RuntimeException('Mevcut AST takip numarası üzerine yazılamaz.');}
            $same=$old&&self::carrier($old['carrier'])===$data['carrier']&&$old['number']===$data['number'];
            if($old&&!$same&&$old['status']!=='cancelled')throw new \RuntimeException('Aktif takip numarası değiştirilemez; replace_tracking mevcut kaydı silmez.');
            if($same){
                if(in_array($old['status'],['delivered','returned','cancelled'],true)&&$data['status']!==$old['status'])throw new \RuntimeException('Tamamlanmış kargo aşaması geriye alınamaz.');
                if(in_array($old['status'],['dispatched','out_for_delivery','delivery_failed','returning'],true)&&$data['status']==='registered')$data['status']=$old['status'];
                if($data['url']===''&&$old['url']!=='')$data['url']=$old['url'];
                if(($old['origin']??'')==='ast')$data['origin']='ast';
            }
            $data['date_shipped']=$data['date_shipped']?:($same?($old['date_shipped']??''):'')?:gmdate('Y-m-d');
            $ast=[['tracking_id'=>$data['id'],'tracking_provider'=>$data['carrier'],'tracking_number'=>$data['number'],'custom_tracking_link'=>$data['url'],
                'date_shipped'=>strtotime($data['date_shipped'].' 00:00:00 UTC'),'status_shipped'=>in_array($data['status'],['registered','cancelled'],true)?0:1,'source'=>'WCYK_ERP']];
            $ast=$data['status']==='cancelled'?[]:$ast;
            $changed=$old!==$data;$metaChanged=$items!==$ast;
            if($changed||$metaChanged){
                $o->update_meta_data('_wcyk_external',$data);$o->update_meta_data('_wcyk_external_updated',time());
                $o->update_meta_data('_wc_shipment_tracking_items',$ast);
                if($data['status']!=='cancelled'){$o->update_meta_data('_shipping_tracking_number',$data['number']);$o->update_meta_data('_shipping_provider',$data['carrier']);}
                elseif($o->get_meta('_shipping_tracking_number',true)===$data['number']){$o->delete_meta_data('_shipping_tracking_number');$o->delete_meta_data('_shipping_provider');}
                if(!$o->save())throw new \RuntimeException('Kargo bilgisi kaydedilemedi.');
                if($changed)$o->add_order_note('Entegra / ERP kargo bilgisi: '.$data['carrier'].' · '.$data['number'].' · '.Shipping::STATUSES[$data['status']]);
            }
        }finally{unset(self::$writing[$id]);$service->release($id,'live',$token);}
        if($data['origin']==='ast'&&$data['status']!=='delivered'&&$o->get_status()==='completed'){self::$writing[$id]=true;try{$o->update_status('kargo-verildi','AST sevk işareti teslim teyidi değildir.');}finally{unset(self::$writing[$id]);}}
        if($changed){Operations::sync($o,$data['status']);if(Settings::get()['external_notifications']==='yes')do_action('wcyk_shipment_updated',$id,'entegra');}
        return $data;
    }
    public static function input($o): array {
        $items=$o->get_meta('_wc_shipment_tracking_items',true);
        if(is_array($items)&&count($items)>1)throw new \RuntimeException('Birden çok takip kaydı otomatik içe aktarılamaz.');
        $item=[];if(is_array($items)&&$items){$last=end($items);if(is_array($last))$item=$last;}
        if(empty($item['tracking_number']))$item=['tracking_number'=>$o->get_meta('_shipping_tracking_number',true),'tracking_provider'=>$o->get_meta('_shipping_provider',true)];
        // Existing IDs are metadata, not a request to create that identifier.
        unset($item['tracking_id']);return $item;
    }
    public function changed($o): void {
        static $busy=[];$id=$o->get_id();if(isset($busy[$id])||isset(self::$writing[$id]))return;
        $busy[$id]=true;try{$this->refresh($o);}finally{unset($busy[$id]);}
    }
    private function refresh($o): void {
        if(Settings::get()['fulfilment_mode']!=='entegra'||$o->get_type()!=='shop_order')return;
        try{
            $input=self::input($o);if(empty($input['tracking_number']))return;$old=self::external($o);
            // completed is not delivery proof: AST can use it to mean shipped.
            $input['stage']=$old['status']??(((string)($input['status_shipped']??'0')==='1'||$o->has_status(['kargo-verildi','shipped']))?'dispatched':'registered');
            if($o->has_status(['kargo-verildi','shipped'])&&$input['stage']==='registered')$input['stage']='dispatched';
            unset($input['status_shipped']); // stage is already resolved; no conflicting legacy flag.
            if(($old['origin']??'')==='ast'||(($input['source']??'')!==''&&$input['source']!=='WCYK_ERP'))$input['status_shipped']=0;
            $d=self::apply($o,$input);
        }catch(\Throwable $e){wc_get_logger()->error('ERP kargo güncellemesi uygulanamadı; sipariş kaydını kontrol edin.',['source'=>'wc-yurtici-kargo','order_id'=>$o->get_id()]);}
    }
    public function register_routes(): void {
        // An installed tracking plugin owns its protocol. Never split ownership across aliases.
        foreach(array_keys(rest_get_server()->get_routes()) as $route)
            if(preg_match('~^/(?:wc/v[123]|wc-ast(?:-pro)?/v3|wc-shipment-tracking/v3)/orders/.*shipment-trackings~',$route))return;
        foreach(self::NAMESPACES as $ns){
            $base='/orders/(?P<id>\d+)/shipment-trackings';
            register_rest_route($ns,$base,[
                ['methods'=>'GET','permission_callback'=>[$this,'read_permission'],'callback'=>[$this,'get_items']],
                ['methods'=>'POST','permission_callback'=>[$this,'write_permission'],'callback'=>[$this,'create_item']]
            ]);
            register_rest_route($ns,$base.'/providers',['methods'=>'GET','permission_callback'=>[$this,'read_permission'],'callback'=>function(){
                $providers=[];foreach(Carriers::visible() as $key=>$c)$providers[$key]=$c['name'];return rest_ensure_response($providers);
            }]);
            register_rest_route($ns,$base.'/(?P<tracking_id>[a-fA-F0-9]{32})',['methods'=>'GET','permission_callback'=>[$this,'read_permission'],'callback'=>[$this,'get_item']]);
        }
    }
    private static function readable_tracking(int $id): array {
        $order=wc_get_order($id);
        if (!$order instanceof \WC_Order || $order->get_type()!=='shop_order') return [];
        $shipment=self::external($order);
        if (!$shipment && !$order->get_meta('_wcyk_relay',true)) {
            $shipment=$order->get_meta('_wcyk_manual',true);
        }
        if (!is_array($shipment) || empty($shipment['carrier']) || empty($shipment['number'])
            || !isset(Shipping::STATUSES[$shipment['status']??'']) || $shipment['status']==='cancelled') return [];
        return self::response($shipment);
    }
    public function get_items($r) {
        $tracking=self::readable_tracking((int)$r['id']);
        return rest_ensure_response($tracking?[$tracking]:[]);
    }
    public function get_item($r) {
        $tracking=self::readable_tracking((int)$r['id']);
        if (!$tracking || !hash_equals($tracking['tracking_id'],strtolower((string)$r['tracking_id']))) {
            return new \WP_Error('wcyk_tracking_missing','Takip bulunamadı.',['status'=>404]);
        }
        return rest_ensure_response($tracking);
    }
    public function create_item($r){
        try{$input=$r->get_json_params();if(!is_array($input))$input=$r->get_body_params();
            if(!is_array($input))throw new \RuntimeException('Geçersiz takip isteği.');
            // Legacy AST calls identify their own semantics even without status_shipped.
            if(!isset($input['stage'])&&!isset($input['status_shipped']))$input['status_shipped']=0;
            $d=self::apply(wc_get_order((int)$r['id']),$input);return new \WP_REST_Response(self::response($d),201);
        }catch(\Throwable $e){return new \WP_Error('wcyk_tracking_update',$e->getMessage(),['status'=>400]);}
    }
    public function boot(): void {
        add_action('woocommerce_after_order_object_save',function($o){$this->changed($o);},30,1);
        add_action('woocommerce_rest_insert_shop_order_object',function($o){$this->changed($o);},20,3);
        add_action('woocommerce_order_status_changed',function($id){$o=wc_get_order($id);if($o)$this->changed($o);},30,4);
        add_action('rest_api_init',[$this,'register_routes'],99);
        add_filter('woocommerce_rest_prepare_shop_order_object',static function($response,$o){$response->data['fulfilment_plan']=['manager'=>Settings::get()['fulfilment_mode'],'order_reference'=>(string)$o->get_order_number(),'packages'=>Packaging::plan($o),'carrier_preference'=>Operations::carrier($o),'cod'=>$o->get_payment_method()==='cod','collection_amount'=>$o->get_payment_method()==='cod'?(string)$o->get_total():'0'];return $response;},22,3);
    }
    public function read_permission($r) {return $this->permission($r,'read');}
    public function write_permission($r) {return $this->permission($r,'edit');}
    private function permission($r,string $action) {
        $id=(int)$r['id'];$o=wc_get_order($id);if(!$o||$o->get_type()!=='shop_order')return new \WP_Error('wcyk_order_missing','Sipariş bulunamadı.',['status'=>404]);
        if(!is_user_logged_in()||!wc_rest_check_post_permissions('shop_order',$action,$id))return new \WP_Error('wcyk_forbidden','Yetkisiz işlem.',['status'=>403]);return true;
    }
    public static function response(array $d): array {
        return ['tracking_id'=>md5(self::carrier($d['carrier']).'|'.$d['number']),'tracking_provider'=>self::carrier($d['carrier']),'tracking_number'=>$d['number'],'tracking_link'=>$d['url'],'date_shipped'=>$d['date_shipped']??'', 'stage'=>$d['status']];
    }
}
