<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

/** KargoKit relay protocol adapter. No provider calls run just by opening settings. */
final class Relay {
    private ?array $settings=null;
    public function boot(): void {
        add_action('woocommerce_api_hez_ordermigo_shipment_status',[$this,'webhook']);
        add_action('admin_post_wcyk_relay_label',[$this,'label']);
        add_action('woocommerce_privacy_remove_order_personal_data',static function ($o) {
            $r=$o->get_meta('_wcyk_relay',true);if (is_array($r)) {$r['erased']=true;$o->update_meta_data('_wcyk_relay',$r);$o->save();}
        });
    }
    public function request(string $path,string $method='GET',?array $body=null): array {
        $s=$this->settings??Settings::get();if ($s['relay_enabled']!=='yes' || $s['environment']!=='live' || $s['relay_user']==='' || $s['relay_secret']==='') throw new \RuntimeException('Hepsijet canlı bağlantısı / hesabı eksik.');
        if (!preg_match('#^/(warehouses|domain/register|barcode/create|tracking/[A-Za-z0-9_-]+|shipment/[A-Za-z0-9_-]+|barcode/[A-Za-z0-9_-]+/label)$#D',$path)) throw new \RuntimeException('Geçersiz Hepsijet işlemi.');
        $args=['method'=>$method,'timeout'=>20,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>3*1024*1024,
            'headers'=>['Authorization'=>'Basic '.base64_encode($s['relay_user'].':'.Settings::unseal($s['relay_secret'])),'Content-Type'=>'application/json']];
        if ($body!==null) $args['body']=wp_json_encode($body);
        $r=wp_safe_remote_request('https://kargokit.com/wp-json/hepsijet-relay/v1'.$path,$args);
        if (is_wp_error($r)) throw new \RuntimeException('Hepsijet yanıtı alınamadı; gönderiyi yeniden oluşturmayın.');
        $code=wp_remote_retrieve_response_code($r);if ($code<200 || $code>=300) throw new \RuntimeException('Hepsijet HTTP '.(int)$code.'; hesabı ve gönderiyi kontrol edin.');
        $data=json_decode(wp_remote_retrieve_body($r),true);if (!is_array($data)) throw new \RuntimeException('Hepsijet yanıtı doğrulanamadı.');return $data;
    }
    public function warehouses(): array {
        $s=Settings::get();$cached=get_transient('wcyk_warehouses');
        $owner=hash('sha256',$s['relay_user']);
        if (is_array($cached) && ($cached['owner']??'')===$owner) return $cached['data'];
        $data=$this->request('/warehouses');set_transient('wcyk_warehouses',['owner'=>$owner,'data'=>$data],3*3600);return $data;
    }
    private function connect(): void {
        $s=$this->settings??Settings::get();if ($s['relay_hook_secret']!=='') return;
        $r=$this->request('/domain/register','POST',['domain'=>wp_parse_url(home_url(),PHP_URL_HOST)]);
        if (empty($r['success']) || !is_string($r['webhook_secret']??null) || $r['webhook_secret']==='') throw new \RuntimeException('Hepsijet webhook kaydı doğrulanamadı.');
        $saved=Settings::get();if ($saved['relay_user']!==$s['relay_user']) throw new \RuntimeException('KargoKit hesabı değişti; bağlantıyı tekrar kontrol edin.');
        $saved['relay_hook_secret']=Settings::seal($r['webhook_secret']);update_option('wcyk_settings',$saved,false);
    }
    public function run(int $id,string $op,array $input=[]): array {
        if (!in_array($op,['create','query','cancel'],true)) throw new \RuntimeException('Geçersiz Hepsijet işlemi.');
        $s=Settings::get();if(($s['fulfilment_mode']??'direct')==='manual')throw new \RuntimeException('Manuel kargo modunda taşıyıcı bağlantıları kapalı.');if(($s['fulfilment_mode']??'direct')==='entegra')throw new \RuntimeException('Gönderiler Entegra tarafından yönetiliyor.');if ($s['relay_enabled']!=='yes' || $s['environment']!=='live') throw new \RuntimeException('Hepsijet canlı bağlantısını açın.');
        $this->settings=$s;
        $service=new Service();$token=$service->lock($id,'live');$o=null;
        try {
            $o=wc_get_order($id);if (!$o) throw new \RuntimeException('Sipariş bulunamadı.');$o->read_meta_data(true);
            $r=$o->get_meta('_wcyk_relay',true);$owner=hash('sha256',$s['relay_user']);
            if ($r && ($r['owner']??'')!==$owner) throw new \RuntimeException('Gönderi farklı KargoKit hesabına ait.');
            if (!empty($r['erased'])) throw new \RuntimeException('Kişisel verisi silinmiş gönderi işlenemez.');
            if ($op==='create') {
                if (Carriers::legacy($o)) throw new \RuntimeException('Önceki eklentiden takip kaydı var; ikinci gönderi engellendi.');
                if ($r || Shipping::manual($o) || $o->get_meta('_shipping_tracking_number',true)!=='' || !in_array((string)Service::meta($o,'state','live'),['','CNL','ISC','BI'],true)) throw new \RuntimeException('Mevcut/belirsiz kargo kaydı üzerine ikinci gönderi açılamaz.');
                if (!Service::eligible($o,$s) || $o->get_payment_method()==='cod') throw new \RuntimeException('Sipariş gönderime uygun değil veya kapıda ödemeli.');
                $desi=filter_var($input['desi']??1,FILTER_VALIDATE_FLOAT);if ($desi===false || $desi<=0 || $desi>300) throw new \RuntimeException('Desi 0–300 aralığında olmalıdır.');
                $shipping=trim($o->get_shipping_address_1())!=='';$prefix=$shipping?'shipping':'billing';$get=fn($k)=>(string)$o->{'get_'.$prefix.'_'.$k}();
                if ($get('country')!=='TR') throw new \RuntimeException('Yalnızca Türkiye gönderileri desteklenir.');
                $states=WC()->countries->get_states('TR');$receiver=['firstName'=>$get('first_name'),'lastName'=>$get('last_name'),
                    'phone1'=>'90'.Protocol::phone($o->get_billing_phone()),'email'=>$o->get_billing_email(),
                    'address'=>['city'=>$states[$get('state')]??$get('state'),'town'=>$get('city'),'district'=>(string)$o->get_meta('_wcyk_'.$prefix.'_neighborhood',true),
                        'addressLine1'=>trim($get('address_1').' '.$get('address_2'))]];
                if ($receiver['firstName']==='' || $receiver['lastName']==='' || strlen($receiver['address']['addressLine1'])<10) throw new \RuntimeException('Alıcı adı ve adresini kontrol edin.');
                $this->connect();
                $r=['state'=>'submitting','owner'=>$owner,'created_at'=>time()];$o->update_meta_data('_wcyk_relay',$r);$o->save();
                try {$response=$this->request('/barcode/create','POST',['order_id'=>$id,'packages'=>[['desi'=>$desi]],'type'=>'standard','delivery_slot'=>'',
                    'delivery_date'=>wp_date('Y-m-d'),'receiver'=>$receiver,'domain'=>home_url(),'warehouse_id'=>$s['relay_warehouse']]);}
                catch (\Throwable $e) {$r['state']='unknown';$o->update_meta_data('_wcyk_relay',$r);$o->save();throw $e;}
                $number=$response['delivery_no']??'';
                if (empty($response['success']) || !is_string($number) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$number)) {
                    $r['state']='unknown';$o->update_meta_data('_wcyk_relay',$r);$o->save();throw new \RuntimeException('Hepsijet oluşturma sonucu teyit edilemedi; KargoKit panelinden kontrol edin.');
                }
                $r['number']=$number;$r['id']='REL'.strtoupper(bin2hex(random_bytes(8)));$r['state']='registered';$this->apply($o,$r);
                $o->add_order_note('Hepsijet kaydı oluşturuldu: '.$number.'. Taşıma teyidi henüz yok.');
            } else {
                if (empty($r['number'])) throw new \RuntimeException('Gönderi numarası yok; belirsiz sonucu KargoKit panelinden doğrulayın.');
                if (time()-(int)($r['last_poll']??0)<65) throw new \RuntimeException('Sorgular arasında 65 saniye bekleyin.');
                $r['last_poll']=time();$o->update_meta_data('_wcyk_relay',$r);$o->save();
                $response=$this->request('/tracking/'.rawurlencode($r['number']));
                $status=$response['data'][0]['deliveryStatus']??'';
                if (($response['status']??'')!=='OK' || !is_string($status)) throw new \RuntimeException('Hepsijet takip durumu teyit edilmedi.');
                $r['state']=match($status) {'COLLECTED'=>'dispatched','DELIVERED'=>'delivered',default=>$r['state']};
                $this->apply($o,$r);
                if ($op==='cancel') {
                    if ($r['state']!=='registered' || !in_array($status,['CREATED','REGISTERED','ORDER_CREATED'],true)) throw new \RuntimeException('Güncel takip durumu iptale uygun olarak teyit edilemedi; KargoKit panelini kontrol edin.');
                    $response=$this->request('/shipment/'.rawurlencode($r['number']),'DELETE');
                    if (empty($response['success'])) throw new \RuntimeException('Hepsijet iptali teyit edilmedi.');$r['state']='cancelled';$this->apply($o,$r);
                }
            }
            return ['message'=>'Hepsijet işlemi tamamlandı.','state'=>$o->get_meta('_wcyk_relay',true)['state']??$r['state']];
        } catch (\Throwable $e) {if ($o) $o->add_order_note('Hepsijet: '.$e->getMessage());throw $e;}
        finally {$service->release($id,'live',$token);$this->settings=null;}
    }
    public function apply($o,array $r): void {
        $old=$o->get_meta('_wcyk_relay',true);
        if (is_array($old) && (($old['state']==='delivered' && $r['state']!=='delivered') || ($old['state']==='dispatched' && $r['state']==='registered') || ($old['state']==='cancelled' && $r['state']!=='cancelled'))) return;
        $o->update_meta_data('_wcyk_relay',$r);
        $o->update_meta_data('_wcyk_manual',['id'=>$r['id'],'carrier'=>'Hepsijet','number'=>$r['number'],'url'=>'https://www.hepsijet.com/gonderi-takibi/'.rawurlencode($r['number']),'status'=>$r['state']]);
        if ($r['state']==='cancelled') {
            if ($o->get_meta('_shipping_tracking_number',true)===$r['number'] && $o->get_meta('_shipping_provider',true)==='Hepsijet') {$o->delete_meta_data('_shipping_tracking_number');$o->delete_meta_data('_shipping_provider');}
        }
        else {$o->update_meta_data('_shipping_tracking_number',$r['number']);$o->update_meta_data('_shipping_provider','Hepsijet');}
        $o->save();
        try {do_action('wcyk_shipment_updated',$o->get_id(),'relay');} catch (\Throwable $e) {wc_get_logger()->error('Hepsijet bildirim kuyruğu kontrol edilmeli.',['source'=>'wc-yurtici-kargo']);}
        if ($r['state']==='delivered' && Settings::get()['complete']==='yes' && $o->is_paid() && $o->has_status('processing')) $o->update_status('completed','Hepsijet teslimat bilgisi doğrulandı.');
    }
    public static function verify(string $payload,string $signature,string $client,string $secret): bool {
        $key=base64_decode($secret,true);return $key!==false && $key!=='' && preg_match('/^[a-f0-9]{64}$/D',$signature) && hash_equals(hash_hmac('sha256',$payload,$key.'|'.$client),$signature);
    }
    public static function callbackData($data, string $event, string $client): array {
        if (!is_array($data) || !in_array($event, ['shipment.shipped', 'shipment.delivered'], true)
            || !is_string($data['client_id'] ?? null) || $data['client_id'] !== $client
            || (isset($data['event']) && $data['event'] !== $event)) {
            throw new \InvalidArgumentException('Geçersiz kargo bildirim hesabı veya olayı.');
        }
        $order = $data['order_id'] ?? null;
        if ((!is_int($order) && !is_string($order)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string) $order)
            || (string) (int) $order !== (string) $order) {
            throw new \InvalidArgumentException('Geçersiz sipariş numarası.');
        }
        $number = $data['delivery_no'] ?? null;
        if (!is_string($number) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $number)) {
            throw new \InvalidArgumentException('Geçersiz kargo takip numarası.');
        }
        return [
            'order_id' => absint($order),
            'delivery_no' => sanitize_text_field($number),
        ];
    }

    public function webhook(): void {
        $s=Settings::get();$body=file_get_contents('php://input',false,null,0,131073);
        $sig=sanitize_text_field(wp_unslash($_SERVER['HTTP_X_ORDERMIGO_SIGNATURE']??''));
        $event=sanitize_text_field(wp_unslash($_SERVER['HTTP_X_ORDERMIGO_EVENT']??''));
        try {
            if ($s['relay_enabled']!=='yes' || $s['environment']!=='live' || strlen($body)>131072 || $s['relay_hook_secret']==='' || !self::verify($body,$sig,$s['relay_user'],Settings::unseal($s['relay_hook_secret']))) wp_send_json_error([],403);
            // External callbacks authenticate the original body with HMAC, not a browser nonce.
            try {
                $data = self::callbackData(json_decode($body, true, 32, JSON_THROW_ON_ERROR), $event, $s['relay_user']);
            } catch (\JsonException | \InvalidArgumentException $error) {
                wp_send_json_error([], 400);
                return;
            }
            $id=$data['order_id'];$service=new Service();$token=$service->lock($id,'live');
            try {$o=wc_get_order($id);if (!$o) throw new \RuntimeException('order');$o->read_meta_data(true);$r=$o->get_meta('_wcyk_relay',true);
                if (!$r || !empty($r['erased']) || ($r['owner']??'')!==hash('sha256',$s['relay_user']) || ($r['number']??'')!==($data['delivery_no']??'')) throw new \RuntimeException('shipment');
                $r['state']=$event==='shipment.delivered'?'delivered':'dispatched';$this->apply($o,$r);
            } finally {$service->release($id,'live',$token);}
            wp_send_json_success(['processed'=>true]);
        } catch (\Throwable $e) {wp_send_json_error([],409);}
    }
    public static function box($o): void {
        if (Settings::get()['relay_enabled']!=='yes' && !$o->get_meta('_wcyk_relay',true)) return;
        $r=$o->get_meta('_wcyk_relay',true);echo '<hr><h4>Hepsijet / KargoKit</h4><p>'.esc_html(is_array($r)?($r['state']??''):'Henüz kayıt yok').'</p><p><label>Desi <input class="wcyk-relay-desi" type="number" min="0.1" max="300" step="0.1" value="1"></label></p>';
        foreach (['create'=>'Hepsijet barkodu oluştur','query'=>'Hepsijet durumunu sorgula','cancel'=>'Hepsijet gönderisini iptal et'] as $op=>$title) echo '<p><button type="button" class="button wcyk-action" data-op="relay_'.esc_attr($op).'">'.esc_html($title).'</button></p>';
        if (!empty($r['number'])) echo '<p><a class="button" target="_blank" rel="noopener" href="'.esc_url(wp_nonce_url(add_query_arg(['action'=>'wcyk_relay_label','order_id'=>$o->get_id()],admin_url('admin-post.php')),'wcyk_relay_label_'.$o->get_id())).'">Hepsijet etiketi yazdır</a></p>';
    }
    public function label(): void {
        $id=absint($_GET['order_id']??0);if (!current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order',$id)) wp_die('Yetkisiz işlem.',403);check_admin_referer('wcyk_relay_label_'.$id);
        $o=wc_get_order($id);$r=$o?$o->get_meta('_wcyk_relay',true):[];if (empty($r['number']) || !empty($r['erased']) || ($r['state']??'')==='cancelled') wp_die('Etiket bulunamadı.',404);
        try {$images=$this->request('/barcode/'.rawurlencode($r['number']).'/label');$valid=[];
            array_walk_recursive($images,function ($v) use (&$valid) {if (!is_string($v) || strlen($v)>2*1024*1024) return;$raw=base64_decode(preg_replace('#^data:image/(?:png|jpeg);base64,#','',$v),true);if ($raw!==false && (str_starts_with($raw,"\x89PNG\r\n\x1a\n") || str_starts_with($raw,"\xff\xd8\xff"))) $valid[]='data:image/'.(str_starts_with($raw,"\x89PNG")?'png':'jpeg').';base64,'.base64_encode($raw);});
            if (!$valid) throw new \RuntimeException('Geçerli etiket resmi alınamadı.');
        } catch (\Throwable $e) {wp_die(esc_html($e->getMessage()));}
        nocache_headers();header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'self'");
        $s=Settings::get();$dim=Labels::dimensions($s);echo '<!doctype html><html><meta charset="utf-8"><title>Hepsijet etiketi</title><style>@page{size:'.esc_html($dim['page']).';margin:0}body{margin:0;font:12px Arial}.sheet{padding:3mm;width:'.esc_html($dim['width']).'mm;page-break-after:always}img{max-width:100%}table{width:100%}.no-print{padding:12px}@media print{.no-print{display:none}}</style><p class="no-print">Tarayıcıdan Yazdır → PDF olarak kaydet. Ölçek %100.</p>';
        foreach ($valid as $image) {echo '<div class="sheet"><img alt="Hepsijet etiketi" src="'.esc_attr($image).'">';Labels::details($o,$s,10);echo '</div>';}echo '</html>';exit;
    }
}
