<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

/** Durable per-shipment/channel outbox. Provider acceptance is not delivery confirmation. */
final class Notifications {
    public static function table(): string {global $wpdb;return $wpdb->prefix.'wcyk_notifications';}
    public function boot(): void {
        add_action('wcyk_shipment_updated',[$this,'updated'],10,2);
        add_filter('cron_schedules',static function ($s) {$s['wcyk_notice_five_minutes']=['interval'=>300,'display'=>'Yurtiçi bildirim kuyruğu'];return $s;});
        if (!wp_next_scheduled('wcyk_notifications')) wp_schedule_event(time()+60,'wcyk_notice_five_minutes','wcyk_notifications');
        add_action('wcyk_notifications',[$this,'process']);
        add_action('wcyk_send_order_notifications',[$this,'process']);
        add_action('woocommerce_delete_order',static function ($id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Erase the encrypted payload directly from the plugin-owned outbox.
            global $wpdb;$wpdb->update(self::table(),['payload'=>'','state'=>'erased'],['order_id'=>(int)$id]);
        });
        add_action('woocommerce_init',[$this,'register_consent']);
        add_filter('woocommerce_checkout_fields',[$this,'classic_consent']);
        add_action('woocommerce_checkout_create_order',static function ($order,$data) {
            if (Settings::get()['notify_whatsapp']==='yes') {
                $order->update_meta_data('_yurtici_whatsapp_optin',empty($data['wcyk_whatsapp_optin'])?'no':'yes');
            }
        },10,2);
        add_action('woocommerce_privacy_remove_order_personal_data',static function ($order) {
            global $wpdb;
            $order->delete_meta_data('_yurtici_whatsapp_optin');
            $order->delete_meta_data('_wc_other/wc-yurtici-kargo/whatsapp-optin');$order->save();
            // Retain opaque event identifiers so erased data can never trigger a replay.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Erase the encrypted payload directly from the plugin-owned outbox.
            $wpdb->update(self::table(),['payload'=>'','state'=>'erased'],['order_id'=>$order->get_id()]);
        });
    }
    public static function schedule(int $id): void {
        if (function_exists('as_enqueue_async_action') && did_action('action_scheduler_init')) {
            as_enqueue_async_action('wcyk_send_order_notifications',['order_id'=>$id],'wcyk');
        }
        // The existing recurring job also drains the outbox if scheduling is unavailable.
    }
    public function register_consent(): void {
        if (Settings::get()['notify_whatsapp']!=='yes' || !function_exists('woocommerce_register_additional_checkout_field')) return;
        woocommerce_register_additional_checkout_field(['id'=>'wc-yurtici-kargo/whatsapp-optin',
            'label'=>__('Bu siparişimin kargo bildirimlerini WhatsApp üzerinden almak istiyorum.','mystasarim-shipping-labels'),
            'optionalLabel'=>__('Bu siparişimin kargo bildirimlerini WhatsApp üzerinden almak istiyorum. (İsteğe bağlı)','mystasarim-shipping-labels'),
            'location'=>'order','type'=>'checkbox','required'=>false]);
    }
    public function classic_consent(array $fields): array {
        if (Settings::get()['notify_whatsapp']==='yes') {
            $fields['order']['wcyk_whatsapp_optin']=['type'=>'checkbox','required'=>false,'default'=>0,
                'label'=>__('Bu siparişimin kargo bildirimlerini WhatsApp üzerinden almak istiyorum.','mystasarim-shipping-labels')];
        }
        return $fields;
    }
    public static function opted_in($order): bool {
        $explicit=$order->get_meta('_yurtici_whatsapp_optin',true);
        if (in_array($explicit,['yes','no'],true)) return $explicit==='yes';
        return in_array($order->get_meta('_wc_other/wc-yurtici-kargo/whatsapp-optin',true),[true,1,'1'],true);
    }
    public static function stage($order): string {
        return Shipping::info($order)['stage'];
    }
    public static function snapshot($order): array {
        $info=Shipping::info($order);
        return ['order'=>sanitize_text_field($order->get_order_number()),'store'=>sanitize_text_field(wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES)),
            'carrier'=>$info['carrier'],'status'=>$info['status'],'tracking'=>$info['tracking'],'number'=>$info['number'],
            'stage'=>$info['stage'],'rules'=>Shipping::rules($order),'phone'=>(string)$order->get_billing_phone(),'email'=>sanitize_email($order->get_billing_email())];
    }
    public static function text(array $data,array $settings): string {
        $pairs=[];foreach (['store','order','status','tracking','number','carrier'] as $key) $pairs['{'.$key.'}']=(string)($data[$key]??'');
        $template=$settings['event_text_'.($data['stage']??'')]??'';if(trim($template)==='')$template=$settings['notification_text'];$message=trim(strtr($template,$pairs));
        if (($data['tracking']??'')!=='' && ($data['rules']??'')!=='') $message.=' Teslimat notu: '.preg_replace('/\s+/u',' ',$data['rules']);
        if ($message==='' || Protocol::length($message)>912) throw new \RuntimeException('message_length');
        return $message;
    }
    public static function mobile(string $phone): string {
        $phone=Protocol::phone($phone);
        if ($phone[0]!=='5') throw new \RuntimeException('mobile_required');
        return $phone;
    }
    public static function history(int $id): array {
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb,'get_results')) return [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the latest status from the plugin-owned outbox after background transitions.
        return (array)$wpdb->get_results($wpdb->prepare('SELECT channel,stage,state,result_code,provider_id FROM %i WHERE order_id=%d ORDER BY created_at DESC LIMIT 6',self::table(),$id),ARRAY_A);
    }
    public function updated(int $id,string $environment): void {
        if (!in_array($environment,['live','manual','relay','entegra'],true)) return;
        try {
            global $wpdb;$s=Settings::get();$order=wc_get_order($id);
            if (!$order) return;
            if ($s['environment']!=='live') return;
            $info=Shipping::info($order);
            if ($environment==='live' && ($info['source']!=='yurtici' || $s['environment']!=='live' || $s['enabled']!=='yes')) return;
            if ($environment==='manual' && $info['source']!=='manual') return;
            if ($environment==='relay' && $info['source']!=='relay') return;
            if ($environment==='entegra' && ($info['source']!=='entegra'||$s['external_notifications']!=='yes')) return;
            $order->read_meta_data(true);
            $stage=self::stage($order);$key=$info['key'];
            if ($stage==='' || $key==='' || $s['notify_'.$stage]!=='yes') return;
            $payload=Settings::seal(wp_json_encode(self::snapshot($order)));
            $queued=false;
            foreach (['email','sms','whatsapp'] as $channel) {
                if ($s['notify_'.$channel]!=='yes' || ($channel==='whatsapp' && !self::opted_in($order))) continue;
                $event=hash('sha256',$id.'|'.$key.'|'.$stage.'|'.$channel);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert into the plugin-owned outbox uses its unique event key to prevent duplicates.
                $inserted=$wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (event_key,order_id,cargo_key,stage,channel,state,payload,created_at,source) VALUES (%s,%d,%s,%s,%s,%s,%s,%d,%s)',self::table(),
                    $event,$id,$key,$stage,$channel,'pending',$payload,time(),$info['source']));
                $queued=$queued || $inserted===1;
            }
            if ($queued) self::schedule($id);
        } catch (\Throwable $e) {
            wc_get_logger()->error('Bildirim kuyruğu oluşturulamadı; kargo kaydı korunuyor.',['source'=>'wc-yurtici-kargo','order_id'=>$id]);
        }
    }
    public static function failure_code(\Throwable $error): string {
        if ($error instanceof \JsonException) return 'payload_invalid';
        return match ($error->getMessage()) {
            'message_length', 'Mesaj çok uzun.' => 'message_length',
            'email_invalid', 'mobile_required', 'netgsm_configuration', 'whatsapp_configuration' => $error->getMessage(),
            'Geçerli bir Türkiye telefon numarası girin.', 'Telefon 10 haneli Türkiye numarası olmalı.' => 'phone_invalid',
            'PandaSMS eklentisi aktif değil.' => 'pandasms_inactive',
            'Netgsm eklentisi aktif değil.' => 'netgsm_inactive',
            'Şifre kaydı geçersiz.', 'WordPress şifreleme anahtarı değişmiş; servis şifresini yeniden girin.' => 'secret_unavailable',
            default => 'internal_error',
        };
    }
    public static function reason(string $channel,string $code): string {
        $reasons=[
            'message_length'=>'Bildirim metni boş veya 912 karakter sınırını aşıyor.',
            'email_invalid'=>'Siparişin fatura e-posta adresi eksik veya geçersiz.',
            'phone_invalid'=>'Siparişte geçerli bir Türkiye telefon numarası bulunamadı.',
            'mobile_required'=>'Gönderim için 5 ile başlayan bir Türkiye cep telefonu numarası gerekli.',
            'netgsm_configuration'=>'Netgsm kullanıcı adı, şifre veya gönderici başlığı eksik ya da geçersiz.',
            'whatsapp_configuration'=>'WhatsApp API sürümünü, telefon kimliğini, erişim anahtarını ve şablon ayarlarını kontrol edin.',
            'secret_unavailable'=>'Şifrelenmiş bildirim bilgileri okunamadı. Servis ayarlarını kontrol edin.',
            'payload_invalid'=>'Kuyruktaki bildirim verisi okunamadı.',
            'pandasms_inactive'=>'PandaSMS eklentisi aktif değil.',
            'netgsm_inactive'=>'Netgsm eklentisi aktif değil.',
            'mailer_unconfirmed'=>'WordPress posta sistemi gönderimi onaylamadı.',
            'mail_auth'=>'SMTP sunucusu kimlik doğrulamayı reddetti.',
            'mail_connection'=>'SMTP sunucusuna bağlantı kurulamadı.',
            'mail_rejected'=>'Posta sistemi gönderici veya alıcı adresini ya da mesajı reddetti.',
            'network_unconfirmed'=>'Servise yapılan istek bağlantı hatası nedeniyle doğrulanamadı.',
            'response_unconfirmed'=>'Servis yanıtında gönderim onayı bulunamadı.',
            'worker_interrupted'=>'Gönderim işlemi kesildi. Servisin isteği alıp almadığı doğrulanamadı.',
            'legacy_send_unconfirmed'=>'Netgsm eklentisi gönderim sonucunu bildirmedi.',
            'pandasms_plugin'=>'PandaSMS gönderimi onaylamadı.',
            'recipient_changed'=>'Siparişin alıcı bilgisi değişti.',
            'stale_or_disabled'=>'SMS kuralı artık geçerli değil veya kuyruk kaydının süresi doldu.',
            'stale_disabled_or_no_consent'=>'Bildirim koşulları artık karşılanmıyor veya kuyruk kaydının süresi doldu.',
        ];
        if (isset($reasons[$code])) return $reasons[$code];
        if (preg_match('/^provider_([0-9]{1,12})$/D',$code,$m)) {
            $providerReasons=$channel==='sms'?[
                '20'=>'Mesaj metni veya uzunluğu geçersiz.',
                '30'=>'Kimlik bilgileri veya API/IP erişim yetkisi geçersiz.',
                '40'=>'Gönderici başlığı tanımlı değil.',
                '50'=>'Bu hesapta İYS kontrollü gönderim kullanılamıyor.',
                '51'=>'Hesapta İYS marka bilgisi tanımlı değil.',
                '70'=>'İstek parametreleri geçersiz.',
                '80'=>'Gönderim sınırı aşıldı.',
                '85'=>'Tekrarlanan gönderim sınırı aşıldı.',
            ]:[
                '190'=>'Erişim anahtarı geçersiz veya süresi dolmuş.',
                '131026'=>'Mesaj alıcıya ulaştırılamadı.',
                '132000'=>'Şablon parametrelerinin sayısı uyuşmuyor.',
                '132001'=>'Şablon seçilen dilde bulunamadı.',
            ];
            return sprintf('Servis hata kodu %s. %s',$m[1],$providerReasons[$m[1]]??'Servis bu kod için ayrıntılı bir neden bildirmedi.');
        }
        if (preg_match('/^http_([45][0-9]{2})$/D',$code,$m)) return sprintf('Servis HTTP %s yanıtı verdi.',$m[1]);
        return 'Bildirim işlenirken beklenmeyen bir hata oluştu.';
    }
    public static function record_note($order,array $row,string $state,string $code): void {
        if (!$order || !in_array($state,['accepted','rejected','unknown'],true)) return;
        $channel=['email'=>'E-posta','sms'=>'SMS','whatsapp'=>'WhatsApp mesajı'][$row['channel']]??'Bildirim';
        $message=match ($state) {
            'accepted'=>$channel.' gönderildi. Gönderim servisi isteği kabul etti.',
            'rejected'=>$channel.' gönderilemedi. '.self::reason($row['channel'],$code),
            'unknown'=>$channel.' gönderimi doğrulanamadı. '.self::reason($row['channel'],$code),
        };
        $stage=Shipping::STATUSES[$row['stage']??'']??'';
        if ($row['source']==='rule') {
            $message.=' (SMS kuralı)';
        } elseif ($stage!=='') {
            $message.=' ('.$stage.')';
        }
        try {
            $order->add_order_note('MYS Tasarım Shipping and Labels — '.$message,false,false);
        } catch (\Throwable $error) {
            wc_get_logger()->error('Bildirim sonucu sipariş hareketlerine yazılamadı.',['source'=>'wc-yurtici-kargo','order_id'=>$order->get_id()]);
        }
    }
    public static function finish(array $row,string $state,string $code,$order,string $provider='',?int $interruptedAt=null): void {
        global $wpdb;
        $where=['event_key'=>$row['event_key'],'state'=>'sending'];
        if ($interruptedAt!==null) $where['updated_at']=$interruptedAt;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically completes a matching claim and removes its payload from the outbox.
        if ($wpdb->update(self::table(),['state'=>$state,'result_code'=>$code,'provider_id'=>$provider,'payload'=>'','updated_at'=>time()],$where)===1) {
            self::record_note($order,$row,$state,$code);
        }
    }
    public function process(int $order_id=0): void {
        global $wpdb;$s=Settings::get();
        if ($s['environment']!=='live') return;
        $onlyManual=$s['environment']!=='live' || $s['enabled']!=='yes';
        // An interrupted send cannot be retried automatically: the provider may already have accepted it.
        $order_id = max(0, $order_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live claim ages from the plugin-owned outbox before expiring interrupted sends.
        $interrupted=$wpdb->get_results($wpdb->prepare("SELECT event_key,order_id,channel,source,stage,updated_at FROM %i WHERE state='sending' AND updated_at<%d AND (%d=0 OR order_id=%d) ORDER BY updated_at ASC LIMIT 20",self::table(),time()-600,$order_id,$order_id),ARRAY_A);
        foreach ((array)$interrupted as $row) {
            self::finish($row,'unknown','worker_interrupted',wc_get_order((int)$row['order_id']),'',(int)$row['updated_at']);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current pending batch from the plugin-owned outbox before atomic claims.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE state='pending' AND source<>'rule' AND (%d=0 OR source IN ('manual','relay','entegra')) AND (%d=0 OR order_id=%d) ORDER BY created_at ASC LIMIT 3",self::table(),(int)$onlyManual,$order_id,$order_id),ARRAY_A);
        foreach ($rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the pending row atomically so another worker cannot send it twice.
            $n=$wpdb->query($wpdb->prepare("UPDATE %i SET state='sending',updated_at=%d WHERE event_key=%s AND state='pending'",self::table(),time(),$row['event_key']));
            if ($n!==1) continue;
            $order=wc_get_order((int)$row['order_id']);
            if (!$order || ($row['source']==='entegra'&&$s['external_notifications']!=='yes') || $s['notify_'.$row['channel']]!=='yes' || $s['notify_'.$row['stage']]!=='yes'
                || Shipping::info($order)['key']!==$row['cargo_key'] || Shipping::info($order)['source']!==$row['source'] || self::stage($order)!==$row['stage']
                || ($row['channel']==='whatsapp' && !self::opted_in($order)) || (int)$row['created_at']<time()-86400) {
                self::finish($row,'skipped','stale_disabled_or_no_consent',$order);continue;
            }
            try {
                $data=json_decode(Settings::unseal($row['payload']),true,512,JSON_THROW_ON_ERROR);
                $current=self::snapshot($order);
                $recipient=$row['channel']==='email'?'email':'phone';
                if ($current[$recipient]!==$data[$recipient]) {self::finish($row,'skipped','recipient_changed',$order);continue;}
                $result=$this->send($row['channel'],$data,$s);
            } catch (\Throwable $e) {
                $result=['state'=>'rejected','code'=>self::failure_code($e),'id'=>''];
            }
            self::finish($row,$result['state'],$result['code'],$order,$result['id']);
        }
    }
    /** Never returns provider response text or request secrets. */
    public function send(string $channel,array $data,array $s): array {
        $message=self::text($data,$s);
        if ($channel==='email') {
            if (!is_email($data['email'])) throw new \RuntimeException('email_invalid');
            $subject=sanitize_text_field($data['store'].' — #'.$data['order'].' kargo durumu');
            $html='<p>'.esc_html($message).'</p>';
            if ($data['tracking']!=='') $html.='<p><a href="'.esc_url($data['tracking']).'">'.esc_html__('Kargomu takip et','mystasarim-shipping-labels').'</a></p>';
            $mailer=WC()->mailer();
            $failure='mailer_unconfirmed';
            $onFailure=static function ($error) use (&$failure,$subject,$data): void {
                $details=$error->get_error_data();
                if (($details['subject']??null)!==$subject || !in_array($data['email'],(array)($details['to']??[]),true)) return;
                $message=$error->get_error_message();
                $failure=match (true) {
                    (bool)preg_match('/authenticate|authentication/i',$message) => 'mail_auth',
                    (bool)preg_match('/connect|timed out/i',$message) => 'mail_connection',
                    (bool)preg_match('/recipients? failed|sender.*failed|data not accepted/i',$message) => 'mail_rejected',
                    default => 'mailer_unconfirmed',
                };
            };
            add_action('wp_mail_failed',$onFailure);
            try {
                $ok=$mailer->send($data['email'],$subject,$mailer->wrap_message($subject,$html),['Content-Type: text/html; charset=UTF-8'],[]);
            } finally {
                remove_action('wp_mail_failed',$onFailure);
            }
            return ['state'=>$ok?'accepted':'unknown','code'=>$ok?'mailer_accepted':$failure,'id'=>''];
        }
        $phone=self::mobile($data['phone']);
        if ($channel==='sms') {
            if ($s['netgsm_user']==='' || $s['netgsm_secret']==='' || !preg_match('/^[A-Za-z0-9 ]{3,11}$/D',$s['netgsm_header'])) throw new \RuntimeException('netgsm_configuration');
            $url='https://api.netgsm.com.tr/sms/rest/v2/send';
            $headers=['Authorization'=>'Basic '.base64_encode($s['netgsm_user'].':'.Settings::unseal($s['netgsm_secret']))];
            $body=['msgheader'=>$s['netgsm_header'],'messages'=>[['msg'=>$message,'no'=>$phone]],'encoding'=>'TR','iysfilter'=>in_array($s['sms_iys']??'0',['0','11'],true)?($s['sms_iys']??'0'):'0','appname'=>'wc-yurtici-kargo'];
        } elseif ($channel==='whatsapp') {
            if (!preg_match('/^v[0-9]{1,3}\.[0-9]{1,2}$/D',$s['wa_version']) || !preg_match('/^[0-9]{5,30}$/D',$s['wa_phone_id'])
                || !preg_match('/^[a-z0-9_]{1,512}$/D',$s['wa_template']) || !preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D',$s['wa_language']) || $s['wa_secret']==='') throw new \RuntimeException('whatsapp_configuration');
            $url='https://graph.facebook.com/'.$s['wa_version'].'/'.$s['wa_phone_id'].'/messages';
            $headers=['Authorization'=>'Bearer '.Settings::unseal($s['wa_secret'])];
            $parameters=[];
            foreach ([$data['order'],($data['carrier']??'').' — '.$data['status'],$data['number']?:'Henüz oluşmadı',($data['tracking']?:'Takip bağlantısı henüz oluşmadı').($data['tracking']!=='' && ($data['rules']??'')!==''?' | Teslimat notu: '.$data['rules']:'')] as $text)
                $parameters[]=['type'=>'text','text'=>trim(preg_replace('/\s+/u',' ',(string)$text))];
            $body=['messaging_product'=>'whatsapp','to'=>'90'.$phone,'type'=>'template','template'=>['name'=>$s['wa_template'],
                'language'=>['code'=>$s['wa_language']],'components'=>[['type'=>'body','parameters'=>$parameters]]]];
        } else throw new \RuntimeException('channel_invalid');
        $response=wp_safe_remote_post($url,['timeout'=>15,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>65536,
            'headers'=>array_merge(['Content-Type'=>'application/json; charset=utf-8'],$headers),'body'=>wp_json_encode($body)]);
        if (is_wp_error($response)) return ['state'=>'unknown','code'=>'network_unconfirmed','id'=>''];
        return self::parse($channel,wp_remote_retrieve_response_code($response),wp_remote_retrieve_body($response));
    }
    public static function parse(string $channel,int $http,string $body): array {
        $r=json_decode($body,true);
        $id=$channel==='sms'?($r['jobid']??''):($r['messages'][0]['id']??'');
        $smsAccepted=in_array($r['code']??'',['00','01','02'],true);
        $ok=$http>=200 && $http<300 && is_string($id) && $id!=='' && ($channel!=='sms' || $smsAccepted);
        if ($ok) return ['state'=>'accepted','code'=>'provider_accepted','id'=>substr(sanitize_text_field($id),0,255)];
        $explicit=is_array($r) && ($channel==='sms'?(isset($r['code']) && !$smsAccepted):isset($r['error']['code']));
        $code=$channel==='sms'?($r['code']??''):($r['error']['code']??'');
        $code=$explicit && preg_match('/^[0-9]{1,12}$/D',is_scalar($code)?(string)$code:'')?'provider_'.$code:($http>=400 && $http<600?'http_'.$http:'response_unconfirmed');
        return ['state'=>$explicit && $http<500?'rejected':'unknown','code'=>$code,'id'=>''];
    }
}
