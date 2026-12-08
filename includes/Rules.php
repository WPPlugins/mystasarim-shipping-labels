<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Rules {
    public function boot(): void {
        add_action('woocommerce_order_status_changed',function ($id,$from,$to) {$this->queue((int)$id,$to);},30,3);
        add_action('wcyk_shipment_updated',function ($id,$env) {if (in_array($env,['live','manual','relay'],true) && Shipping::info(wc_get_order($id))['stage']==='dispatched') $this->queue((int)$id,'shipped');},30,2);
        add_action('wcyk_notifications',[$this,'process'],20);
        add_action('wcyk_send_order_notifications',[$this,'process'],20);
        add_filter('pandasms_wc_siparis_bildirim_tetikleyicileri',static function ($t) {
            $t['wcyk_order_event']=['tanim'=>'MYOFİX sipariş / kargo kuralı','kisa_kodlar'=>['mesaj'=>'Kural mesajı','kargoFirmasi'=>'Kargo firması','kargoTakipNo'=>'Takip no','kargoTakipLinki'=>'Takip bağlantısı'],'saglayici'=>'WooCommerce Yurtiçi'];return $t;
        });
    }
    public static function sanitize($rows): array {
        if (!is_array($rows) || count($rows)>20) throw new \RuntimeException('En fazla 20 SMS kuralı eklenebilir.');
        $result=[];$ids=[];$statuses=array_map(fn($k)=>substr($k,3),array_keys(wc_get_order_statuses()));
        foreach ($rows as $r) {
            if (!is_array($r)) throw new \RuntimeException('Geçersiz SMS kuralı.');
            $clean=[];foreach (['id','enabled','trigger','provider','phone','iys','message'] as $k) $clean[$k]=sanitize_text_field(is_scalar($r[$k]??'')?(string)($r[$k]??''):'');
            if ($clean['id']==='') $clean['id']=bin2hex(random_bytes(8));
            if (!preg_match('/^[a-f0-9]{16}$/D',$clean['id']) || isset($ids[$clean['id']])) throw new \RuntimeException('Geçersiz/tekrarlı SMS kural kimliği.');
            if (!in_array($clean['trigger'],array_merge($statuses,['shipped']),true) || !in_array($clean['provider'],['netgsm','netgsm_plugin','pandasms'],true)
                || !in_array($clean['phone'],['billing','shipping','shipping_or_billing'],true) || !in_array($clean['iys'],['0','11'],true)
                || !in_array($clean['enabled'],['yes','no'],true) || $clean['message']==='' || Protocol::length($clean['message'])>500) throw new \RuntimeException('SMS kuralı alanlarını kontrol edin.');
            $ids[$clean['id']]=true;$result[]=$clean;
        }return $result;
    }
    public static function editor(array $rows): void {
        echo '<div class="wcyk-repeater" data-kind="rules"><div class="wcyk-rows">';foreach ($rows as $i=>$r) self::row((string)$i,$r);echo '</div><template>';self::row('__INDEX__',[]);echo '</template><button type="button" class="button wcyk-add-row">SMS kuralı ekle</button></div>';
    }
    private static function row(string $i,array $r): void {
        $base='wcyk[rules]['.$i.']';$statuses=['shipped'=>'Kargoya verildi (taşıma teyidi)'];foreach (wc_get_order_statuses() as $key=>$label) $statuses[substr($key,3)]=$label;
        echo '<fieldset class="wcyk-row" style="border:1px solid #ccd0d4;padding:15px;margin:12px 0"><input type="hidden" name="'.esc_attr($base.'[id]').'" value="'.esc_attr($r['id']??'').'">';
        foreach (['enabled'=>['Durum',['no'=>'Kapalı','yes'=>'Açık']],'trigger'=>['Tetikleyici',$statuses],
            'provider'=>['Gönderim',['netgsm'=>'Netgsm API','netgsm_plugin'=>'Kurulu Netgsm eklentisi','pandasms'=>'Kurulu PandaSMS eklentisi']],
            'phone'=>['Telefon',['billing'=>'Fatura telefonu','shipping'=>'Teslimat telefonu','shipping_or_billing'=>'Teslimat, yoksa fatura']],
            'iys'=>['İYS filtre',['0'=>'Bilgilendirme (0)','11'=>'Ticari (11)']]] as $key=>[$label,$options]) {
            echo '<p><label>'.esc_html($label).' <select name="'.esc_attr($base.'['.$key.']').'">';foreach ($options as $v=>$text) echo '<option value="'.esc_attr($v).'" '.selected($r[$key]??array_key_first($options),$v,false).'>'.esc_html($text).'</option>';echo '</select></label></p>';
        }
        echo '<label>Mesaj <textarea rows="3" cols="70" maxlength="500" name="'.esc_attr($base.'[message]').'">'.esc_textarea($r['message']??'{store}: #{order_number} siparişiniz {order_status}. {tracking}').'</textarea></label><p><small>{store}, {order_number}, {customer_name}, {order_status}, {order_total}, {carrier}, {number}, {tracking}. Eski sağlayıcı eklentileri kendi şablonlarını/telefon seçimlerini kullanabilir; sağlayıcıda da kontrol edin.</small></p><button type="button" class="button wcyk-remove-row">Kuralı kaldır</button></fieldset>';
    }
    private static function phone($o,string $type): string {
        return (string)match($type) {'shipping'=>$o->get_shipping_phone(),'shipping_or_billing'=>$o->get_shipping_phone()?:$o->get_billing_phone(),default=>$o->get_billing_phone()};
    }
    public static function message($o,array $rule): string {
        $text=Variables::replace($rule['message'],$o,false);
        if (Protocol::length($text)>912) throw new \RuntimeException('Mesaj çok uzun.');return $text;
    }
    public function queue(int $id,string $trigger): void {
        try {
            $s=Settings::get();if ($s['environment']!=='live' || $s['sms_automation']!=='yes') return;
            $o=wc_get_order($id);if (!$o) return;
            global $wpdb;
            $queued=false;
            foreach ($s['sms_rules'] as $r) {
                if ($r['enabled']!=='yes' || $r['trigger']!==$trigger) continue;
                $identity=$trigger==='shipped'?Shipping::info($o)['key']:'';
                $key=hash('sha256','rule|'.$id.'|'.$r['id'].'|'.$trigger.'|'.$identity);
                $state='pending';$code='';$payload='';
                try {
                    $phone=self::phone($o,$r['phone']);Notifications::mobile($phone);
                    $payload=Settings::seal(wp_json_encode(['rule'=>$r,'phone'=>$phone,'message'=>self::message($o,$r),'identity'=>$identity]));
                } catch (\Throwable $e) {
                    $state='rejected';$code=Notifications::failure_code($e);
                    // Deduplicate this validation note while allowing a later trigger with corrected data.
                    $key=hash('sha256',$key.'|validation|'.$code);
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert into the plugin-owned outbox uses its unique event key to prevent duplicate SMS.
                $inserted=$wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (event_key,order_id,cargo_key,stage,channel,state,payload,created_at,source,result_code) VALUES (%s,%d,%s,%s,%s,%s,%s,%d,%s,%s)',Notifications::table(),
                    $key,$id,$r['id'],$trigger,'sms',$state,$payload,time(),'rule',$code));
                if ($inserted===1 && $state==='rejected') Notifications::record_note($o,['channel'=>'sms','source'=>'rule'],$state,$code);
                if ($inserted===1 && $state==='pending') $queued=true;
            }
            if ($queued) Notifications::schedule($id);
        } catch (\Throwable $e) {wc_get_logger()->error('SMS kural kuyruğu oluşturulamadı.',['source'=>'wc-yurtici-kargo','order_id'=>$id]);}
    }
    public function process(int $order_id=0): void {
        $s=Settings::get();if ($s['environment']!=='live') return;
        $order_id = max(0, $order_id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current pending rule batch from the plugin-owned outbox.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE state='pending' AND source='rule' AND (%d=0 OR order_id=%d) ORDER BY created_at ASC LIMIT 3",Notifications::table(),$order_id,$order_id),ARRAY_A);
        foreach ($rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the pending rule row atomically before sending SMS.
            if ($wpdb->query($wpdb->prepare("UPDATE %i SET state='sending',updated_at=%d WHERE event_key=%s AND state='pending'",Notifications::table(),time(),$row['event_key']))!==1) continue;
            $state='skipped';$code='stale_or_disabled';$provider='';$o=null;
            try {
                $o=wc_get_order((int)$row['order_id']);$data=json_decode(Settings::unseal($row['payload']),true,512,JSON_THROW_ON_ERROR);$r=$data['rule'];
                $current=null;foreach ($s['sms_rules'] as $v) if ($v['id']===$r['id']) $current=$v;
                $matches=$o && ($row['stage']==='shipped'?(Shipping::info($o)['stage']==='dispatched' && Shipping::info($o)['key']===$data['identity']):$o->has_status($row['stage']));
                if ($s['sms_automation']==='yes' && $current===$r && $r['enabled']==='yes' && $matches && time()-(int)$row['created_at']<86400 && self::phone($o,$r['phone'])===$data['phone']) {
                    $result=self::send($o,$r,$data['message'],$data['phone'],$s);$state=$result['state'];$code=$result['code'];$provider=$result['id'];
                }
            } catch (\Throwable $e) {$state='rejected';$code=Notifications::failure_code($e);}
            Notifications::finish($row,$state,$code,$o,$provider);
        }
    }
    public static function send($o,array $r,string $message,string $phone,array $s): array {
        if ($r['provider']==='netgsm') {
            $s['notification_text']=$message;$s['sms_iys']=$r['iys'];return (new Notifications())->send('sms',['phone'=>$phone,'rules'=>'','tracking'=>''],$s);
        }
        if ($r['provider']==='pandasms') {
            if (!function_exists('pandasms_wc_siparis_bildirimi')) throw new \RuntimeException('PandaSMS eklentisi aktif değil.');
            $i=Shipping::info($o);$ok=pandasms_wc_siparis_bildirimi($o,'wcyk_order_event',['mesaj'=>$message,'kargoFirmasi'=>$i['carrier'],'kargoTakipNo'=>$i['number'],'kargoTakipLinki'=>$i['tracking']]);
            return ['state'=>$ok===true?'accepted':'unknown','code'=>'pandasms_plugin','id'=>''];
        }
        if (!function_exists('netgsm_order_status_changed_sendSMS')) throw new \RuntimeException('Netgsm eklentisi aktif değil.');
        $option='netgsm_order_status_text_wc-wcyk-notification';$override=static fn()=> $message;
        add_filter('pre_option_'.$option,$override);
        try {netgsm_order_status_changed_sendSMS($o->get_id(),$option,'wc-wcyk-notification');} finally {remove_filter('pre_option_'.$option,$override);}
        return ['state'=>'unknown','code'=>'legacy_send_unconfirmed','id'=>''];
    }
    public static function headers(): array {
        $s=Settings::get();if ($s['netgsm_user']==='' || $s['netgsm_secret']==='') throw new \RuntimeException('Netgsm kullanıcı ve şifresini kaydedin.');
        $r=wp_safe_remote_get('https://api.netgsm.com.tr/sms/rest/v2/msgheader',['timeout'=>15,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>65536,
            'headers'=>['Authorization'=>'Basic '.base64_encode($s['netgsm_user'].':'.Settings::unseal($s['netgsm_secret']))]]);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r)!==200) throw new \RuntimeException('Netgsm bağlantısı doğrulanamadı.');
        $data=json_decode(wp_remote_retrieve_body($r),true);if (!is_array($data)) throw new \RuntimeException('Netgsm yanıtı okunamadı.');
        if (($data['code']??'')!=='00' || !is_array($data['msgheaders']??null)) throw new \RuntimeException('Netgsm başlıkları doğrulanamadı.');
        return ['connected'=>true,'headers'=>array_values(array_map('sanitize_text_field',array_filter($data['msgheaders'],'is_string')))];
    }
    public static function test_sms(string $phone): array {
        $s=Settings::get();if ($s['environment']!=='live') throw new \RuntimeException('Test SMS gerçek mesajdır; ortamı canlı seçin.');
        $s['notification_text']='MYOFIX kargo eklentisi Netgsm bağlantı testi.';
        return (new Notifications())->send('sms',['phone'=>$phone,'rules'=>'','tracking'=>''],$s);
    }
}
