<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Service {
    public function __construct(private $factory=null) {}
    public static function key(string $name,?string $env=null): string {return '_yurtici_'.(($env??Settings::environment())==='test'?'test_':'').$name;}
    public static function meta($order,string $name,?string $env=null) {return $order->get_meta(self::key($name,$env),true);}
    private function write($order,array $values,string $env): void {
        foreach ($values as $k=>$v) $order->update_meta_data(self::key($k,$env),$v);
        if (!$order->save()) throw new \RuntimeException('Sipariş kaydedilemedi; yeniden gönderim yapmadan kaydı kontrol edin.');
    }
    public function lock(int $id,string $env): string {
        global $wpdb; $table=Plugin::table();$token=bin2hex(random_bytes(16));$now=time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Initialize the row in the plugin-owned lease table with atomic duplicate handling.
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (order_id,environment,token,expires,next_poll) VALUES (%d,%s,'',0,0)",$table,$id,$env));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare and set a live lease atomically so overlapping workers cannot create duplicate shipments.
        $n=$wpdb->query($wpdb->prepare("UPDATE %i SET token=%s,expires=%d WHERE order_id=%d AND environment=%s AND expires<%d",$table,$token,$now+180,$id,$env,$now));
        if ($n!==1) throw new \RuntimeException('Gönderi başka bir işlemde veya işlem tablosuna erişilemiyor.');
        return $token;
    }
    public function release(int $id,string $env,string $token): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only the matching lease token recorded in the plugin-owned table.
        $wpdb->query($wpdb->prepare("UPDATE %i SET expires=0,token='' WHERE order_id=%d AND environment=%s AND token=%s",Plugin::table(),$id,$env,$token));
    }
    public function due(int $id,string $env,int $time): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the next poll time into the plugin-owned schedule.
        if ($wpdb->update(Plugin::table(),['next_poll'=>$time],['order_id'=>$id,'environment'=>$env])===false) throw new \RuntimeException('Sorgulama kuyruğu kaydedilemedi.');
    }
    public static function eligible($order,array $s): bool {
        if (!$order || $order->get_type()!=='shop_order') return false;
        if ($order->has_status(Operations::CODE_WAIT)) return $s['environment']==='live' && $order->is_paid();
        return $order->has_status($s['trigger']) && ($order->is_paid() || $s['allow_unpaid']==='yes');
    }
    public static function newCargoKey($order,array $settings,string $environment): string {
        if (($settings['cargo_key_source']??'random')==='order_number') {
            $number=(string)$order->get_order_number();
            if (!preg_match('/^[0-9]{1,20}$/D',$number)) {
                throw new \RuntimeException('Entegra eşlemesi için sipariş numarası 1–20 rakam olmalıdır.');
            }
            return $number;
        }
        return 'WCY'.($environment==='test'?'T':'L').strtoupper(bin2hex(random_bytes(8)));
    }
    public static function address_part($order): string {
        return trim((string)$order->get_shipping_address_1())!==''?'shipping':'billing';
    }
    public static function order_address($order,string $part): string {
        return Protocol::address((string)$order->{'get_'.$part.'_address_1'}(),(string)$order->{'get_'.$part.'_address_2'}(),
            (string)$order->get_meta('_wcyk_'.$part.'_neighborhood',true));
    }
    public static function payload($order,array $s,string $key,string $invoice): array {
        $part=self::address_part($order);
        $get=static function ($field) use ($order,$part) {return (string)$order->{'get_'.$part.'_'.$field}();};
        $state=$get('state'); $states=WC()->countries->get_states('TR');
        if ($get('country')!=='TR') throw new \InvalidArgumentException('Yalnızca Türkiye gönderileri destekleniyor.');
        $waybill=(string)$order->get_meta('_yurtici_waybill_no',true);
        if ($waybill==='') $waybill=$s['waybill_prefix']!==''?$s['waybill_prefix'].$order->get_id():'';
        $data=['cargoKey'=>$key,'invoiceKey'=>$invoice,
            'receiverCustName'=>sanitize_text_field(trim($get('first_name').' '.$get('last_name'))),
            'receiverAddress'=>self::order_address($order,$part),
            // WooCommerce TR: state is province; city normally contains district.
            'cityName'=>sanitize_text_field($states[$state]??$state),'townName'=>sanitize_text_field($get('city')),
            'receiverPhone1'=>(string)($part==='shipping' && $order->get_shipping_phone()?$order->get_shipping_phone():$order->get_billing_phone()),
            'emailAddress'=>sanitize_email($order->get_billing_email()),'cargoCount'=>'1','waybillNo'=>sanitize_text_field($waybill)];
        if ($s['environment']==='test') $data=array_merge($data,['receiverCustName'=>'TEST ALICI YURTICI','receiverAddress'=>'Test Mahallesi Test Sokak No 1',
            'cityName'=>'İstanbul','townName'=>'Beşiktaş','receiverPhone1'=>'2122167160','emailAddress'=>'','waybillNo'=>$s['test_waybill'].$order->get_id()]);
        $plan=Packaging::plan($order);$data['cargoCount']=(string)$plan['count'];foreach(['kg','desi'] as $measure)if($plan[$measure]>0){$data[$measure]=$plan[$measure];$data[$measure.'Specified']=true;}
        return Protocol::validate($data, ($s['allow_missing_waybill'] ?? 'no') === 'yes', ...Settings::address_limits($s));
    }
    public function run(int $id,string $operation,bool $manual=false): array {
        if (!in_array($operation,['create','query','cancel'],true)) throw new \RuntimeException('Geçersiz işlem.');
        $s=Settings::get();if(($s['fulfilment_mode']??'direct')==='manual')throw new \RuntimeException('Manuel kargo modunda taşıyıcı API işlemleri kapalı.');if(($s['fulfilment_mode']??'direct')==='entegra')throw new \RuntimeException('Gönderiler Entegra tarafından yönetiliyor; doğrudan kargo işlemi kapalı.'); $env=$s['environment'];Settings::credentials($s);
        if (class_exists('MyofixKargo\\Plugin') && \MyofixKargo\Plugin::settings()['mode']!=='disabled') throw new \RuntimeException('Önce eski Myofix Kargo bağlantısını kapatın.');
        $token=$this->lock($id,$env);$order=null;
        try {
            $order=wc_get_order($id);
            if (!$order || $order->get_type()!=='shop_order') throw new \RuntimeException('Sipariş bulunamadı.');
            $order->read_meta_data(true);
            if ($order->get_meta('_wcyk_relay',true)) throw new \RuntimeException('Siparişte Hepsijet bağlantı kaydı var; Yurtiçi oluşturma engellendi.');
            if (Shipping::manual($order)) throw new \RuntimeException('Bu siparişte manuel kargo seçili; Yurtiçi işlemi engellendi.');
            $state=(string)self::meta($order,'state',$env);
            $key=(string)self::meta($order,'request_key',$env);
            $owner=hash('sha256',Settings::credentials($s)['wsUserName'].'|'.$env.'|'.$s['payor']);
            if ($key!=='' && self::meta($order,'owner',$env)!==$owner) throw new \RuntimeException('Gönderi başka hesap/ödeme tipine ait; aynı hesapla sorgulayın.');
            if ($operation==='create') {
                if (self::meta($order,'cargo_key',$env)!=='' || $state!=='') return ['state'=>$state,'message'=>'Mevcut kayıt korunuyor; yeni gönderi oluşturulmadı.'];
                if ($env==='live' && class_exists(Carriers::class) && Carriers::legacy($order)) throw new \RuntimeException('Önceki eklentiden takip kaydı var; ikinci gönderi engellendi.');
                if (!self::eligible($order,$s)) throw new \RuntimeException('Sipariş, seçilen durum veya ödeme kuralına uygun değil.');
                if ($env==='live' && $order->get_meta('_shipping_tracking_number',true)!=='') throw new \RuntimeException('Siparişte mevcut takip numarası var; ikinci gönderim engellendi.');
                $preference=Operations::carrier($order);if($preference!==''&&$preference!=='yurtici')throw new \RuntimeException('Sipariş farklı kargo firmasına eşleştirilmiş; Yurtiçi otomatik gönderimi engellendi.');
                $key=self::newCargoKey($order,$s,$env);
                $invoice=$key;
                $data=self::payload($order,$s,$key,$invoice);
                // Construct WSDL client before changing shipment state: WSDL failure sends no create.
                $api=$this->factory?($this->factory)($s):new API($s);
                $this->write($order,['request_key'=>$key,'invoice_key'=>$invoice,'owner'=>$owner,'payload_secret'=>Settings::seal(wp_json_encode($data)),'state'=>'submitting','last_error'=>''],$env);
                $this->due($id,$env,time()+1800);
                try {$r=$api->call('createShipment',$key,$data);} catch (\Throwable $e) {
                    $this->write($order,['state'=>'unknown','last_error'=>'soap_or_response'],$env);throw $e;
                }
                if (!$r['ok']) {
                    $this->write($order,['state'=>$r['error']==='60020'?'unknown':'rejected','last_error'=>$r['error']],$env);
                    throw new \RuntimeException('Yurtiçi hata kodu: '.$r['error'].'. Yeniden oluşturmayın; sorgulayın.');
                }
            } else {
                if ($key==='' || $state==='') throw new \RuntimeException('Sorgulanacak gönderi yok.');
                if (time()-(int)self::meta($order,'last_poll',$env)<65) throw new \RuntimeException('Sorgular arasında en az 65 saniye bekleyin.');
                if ($operation==='cancel' && !in_array($state,['registered','NOP','ISR'],true)) throw new \RuntimeException('Bu durumdaki gönderi iptal edilemez; şubeyle görüşün.');
                $api=$this->factory?($this->factory)($s):new API($s);
                $this->write($order,['last_poll'=>time()],$env);
                $r=$api->call('queryShipment',$key);
                if (!$r['ok']) throw new \RuntimeException('Yurtiçi sorgu hata kodu: '.$r['error']);
                if ($operation==='cancel') {
                    $this->apply($order,$r,$s);
                    if (!in_array($r['status'],['NOP','ISR'],true)) throw new \RuntimeException('Güncel durum iptale uygun değil; iade talebi gönderilmedi.');
                    $r=$api->call('cancelShipment',$key);
                    if (!$r['ok']) throw new \RuntimeException('Yurtiçi iptal hata kodu: '.$r['error']);
                }
            }
            $this->apply($order,$r,$s);
            if ($operation==='create') $order->add_order_note(($env==='test'?'TEST — ':'').'Yurtiçi Kargo gönderisi otomatik oluşturuldu. Barkod/CargoKey: '.$key);
            return ['state'=>$r['status'],'message'=>'Yurtiçi işlemi tamamlandı.'];
        } catch (\Throwable $e) {
            // Raw SoapFault text can contain credentials or recipient details. Log only safe local messages.
            $safe=$e instanceof \SoapFault?'SOAP hatası; sonucu sorgulayın.':$e->getMessage();
            if ($e->getPrevious() instanceof \SoapFault) $safe='SOAP bağlantı/servis hatası; sonucu sorgulayın.';
            wc_get_logger()->error($safe,['source'=>'wc-yurtici-kargo','order_id'=>$id,'operation'=>$operation,'environment'=>$env]);
            if ($order) {
                $signature=hash('sha256',$safe);
                if (self::meta($order,'error_signature',$env)!==$signature) {
                    $this->write($order,['error_signature'=>$signature],$env);
                    $order->add_order_note('Yurtiçi Kargo: '.$safe);
                }
                if (self::meta($order,'request_key',$env)!=='') {
                    $failures=1+(int)self::meta($order,'failures',$env);
                    $this->write($order,['failures'=>$failures],$env);
                    $this->due($id,$env,$failures>=8?0:time()+min(86400,1800*2**min($failures,5)));
                }
            }
            if ($e instanceof \InvalidArgumentException && $operation==='create' && $order && self::meta($order,'request_key',$env)==='') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The service returns an allowlisted message and preserves the numeric exception code.
                throw new \InvalidArgumentException($safe,$e->getCode());
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The service returns an allowlisted message for rendering or JSON serialization.
            throw new \RuntimeException($safe);
        } finally {$this->release($id,$env,$token);}
    }
    private function apply($order,array $r,array $s): void {
        $env=$s['environment'];$before=(string)self::meta($order,'state',$env);$status=$r['status'];
        // Carrier snapshots can arrive late. A dispatched/returning parcel must not
        // become an unprocessed registration again or emit a second dispatch event.
        if ((in_array($before,['IND','returning'],true) && in_array($status,['registered','NOP','ISR'],true))
            || ($before==='returning' && $status==='IND')) throw new \RuntimeException('Eski servis yanıtı; son durum korundu.');
        if (in_array($before,['DLV','CNL','ISC','returned'],true) && !in_array($status,['DLV','CNL','ISC','returning','returned'],true)) throw new \RuntimeException('Eski servis yanıtı; son durum korundu.');
        $key=(string)self::meta($order,'request_key',$env);
        $values=['cargo_key'=>$key,'state'=>$status,'failures'=>0,'last_error'=>'','error_signature'=>''];
        if (($r['job_id']??'')!=='') $values['job_id']=$r['job_id'];
        if (($r['doc_id']??'')!=='' && $r['doc_id']!=='0') $values['tracking_number']=$r['doc_id'];
        if ($r['tracking']!=='') $values['tracking_url']=$r['tracking'];
        $this->write($order,$values,$env);
        $terminal=in_array($status,['DLV','CNL','ISC','returned','BI'],true);
        $this->due($order->get_id(),$env,$terminal?0:time()+1800);
        if ($env==='live') {
            $number=(string)self::meta($order,'tracking_number','live');
            if ($number==='' && ($s['entegra_code_gate']??'no')!=='yes' && ($s['allow_missing_waybill']??'no')!=='yes') $number=$key;
            $cancelled=in_array($status,['CNL','ISC','BI'],true);
            if ($cancelled) $order->delete_meta_data('_yurtici_barcode_number');
            else $order->update_meta_data('_yurtici_barcode_number',$key);
            if (!$cancelled && $number!=='') {
                $order->update_meta_data('_shipping_tracking_number',$number);
                $order->update_meta_data('_shipping_provider','Yurtici Kargo');
            } elseif (in_array((string)$order->get_meta('_shipping_tracking_number',true),[$key,(string)self::meta($order,'tracking_number','live')],true)
                && $order->get_meta('_shipping_provider',true)==='Yurtici Kargo') {
                $order->delete_meta_data('_shipping_tracking_number');$order->delete_meta_data('_shipping_provider');
            }
            Operations::sync($order,Shipping::info($order)['stage']);
            if ($s['trackora']==='yes') {
                $items=(array)$order->get_meta('_wc_shipment_tracking_items',true);$trackingId='wcyk-'.$key;
                $items=array_values(array_filter($items,static fn($v)=>is_array($v) && ($v['tracking_id']??'')!==$trackingId));
                if (!$cancelled && $number!=='') $items[]=['tracking_id'=>$trackingId,'tracking_provider'=>'','custom_tracking_provider'=>'Yurtici Kargo',
                    'tracking_number'=>$number,'custom_tracking_link'=>self::tracking($order),'date_shipped'=>time()];
                $order->update_meta_data('_wc_shipment_tracking_items',$items);
            }
            $order->save();
            if (!method_exists($order,'get_last_save_error') || $order->get_last_save_error()===null) {
                Operations::release_code_wait($order);
            }
            // Notification failure must never invalidate a confirmed shipment.
            try {do_action('wcyk_shipment_updated',$order->get_id(),'live');} catch (\Throwable $e) {
                wc_get_logger()->error('Kargo kaydı tamamlandı; bildirim kuyruğu kontrol edilmeli.',['source'=>'wc-yurtici-kargo','order_id'=>$order->get_id()]);
            }
            if ($status==='DLV' && $before!=='DLV' && $s['complete']==='yes' && $order->is_paid() && $order->has_status('processing'))
                $order->update_status('completed','Yurtiçi Kargo teslim edildi bilgisini doğruladı.');
        }
    }
    public static function campaignCode($order): string {
        $state=(string)self::meta($order,'state','live');
        if ($state==='' || in_array($state,['submitting','unknown','rejected','CNL','ISC','BI','returned'],true)) return '';
        return (string)self::meta($order,'cargo_key','live');
    }
    public static function tracking($order): string {
        if (in_array((string)self::meta($order,'state','live'),['CNL','ISC','BI'],true)) return '';
        $url=Protocol::tracking((string)self::meta($order,'tracking_url','live'));
        if ($url!=='') return $url;
        $number=(string)self::meta($order,'tracking_number','live');
        return $number!==''?'https://www.yurticikargo.com/tr/online-servisler/kargo-takip?code='.rawurlencode($number):'';
    }
}
