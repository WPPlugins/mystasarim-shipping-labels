<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

/** Updates a WooCommerce order already imported into Entegra. */
final class EntegraPush {
    public const HOOK = 'wcyk_entegra_manual_dispatch';
    private const BASE = 'https://apiv2.entegrabilisim.com';
    private const DELAYS = [60, 300, 900, 1800, 3600, 7200];
    private const SHIPPED = '3';

    public function boot(): void {
        add_action('wcyk_manual_dispatch_saved', [self::class, 'enqueue']);
        add_action(self::HOOK, [$this,'run'], 10, 2);
    }

    private static function enabled(array $settings): bool {
        return $settings['entegra_push_enabled']==='yes' && $settings['environment']==='live'
            && $settings['entegra_api_user']!=='' && $settings['entegra_api_secret']!=='';
    }

    public static function enqueue(int $id): void {
        if (!self::enabled(Settings::get())) return;
        try {
            if (self::schedule($id,0,0)) return;
        } catch (\Throwable $error) {
            // Keep the store order usable if the queue backend is unavailable.
        }
        wc_get_logger()->warning('Entegra manuel sevk görevi kuyruğa alınamadı.', ['source'=>'wc-yurtici-kargo','order_id'=>$id]);
    }

    private static function schedule(int $id, int $attempt, int $delay): bool {
        $args=['order_id'=>$id, 'attempt'=>$attempt];
        if (function_exists('as_has_scheduled_action') && did_action('action_scheduler_init')) {
            if (as_has_scheduled_action(self::HOOK,$args,'wcyk')) return true;
            $action=$delay ? as_schedule_single_action(time()+$delay,self::HOOK,$args,'wcyk',true)
                : as_enqueue_async_action(self::HOOK,$args,'wcyk',true);
            if ($action) return true;
        }
        return (bool)(wp_next_scheduled(self::HOOK,$args) ?: wp_schedule_single_event(time()+$delay,self::HOOK,$args));
    }

    public function run(int $id, int $attempt=0): void {
        $settings=Settings::get();
        if (!self::enabled($settings)) return;
        $service=new Service();
        $order=null;
        $lease='';
        try {
            $lease=$service->lock($id,'live');
            $order=wc_get_order($id);
            if (!$order instanceof \WC_Order || !$order->has_status('kargo-verildi')) return;
            $order->read_meta_data(true);
            $shipment=Shipping::info($order);
            if ($shipment['source']!=='manual' || !in_array($shipment['stage'],Shipping::DISPATCHED_STAGES,true) || $shipment['number']==='') return;
            // No payload contains personal, payment, invoice or campaign-code fields.
            $payload=['status'=>self::SHIPPED,'cargo_code2'=>$shipment['number']];
            if ($shipment['tracking']!=='') $payload['cargo_follow_url']=$shipment['tracking'];
            $signature=hash('sha256',wp_json_encode([$settings['entegra_api_user'],$settings['entegra_api_supplier_id'],$payload]));
            if ($order->get_meta('_wcyk_entegra_dispatch_sent',true)===$signature) return;
            $this->update($order,$payload,$settings);
            $order->update_meta_data('_wcyk_entegra_dispatch_sent',$signature);
            $order->save_meta_data();
            $order->add_order_note('Manuel kargo takip bilgisi ve Kargolandı durumu Entegra’da doğrulandı.');
        } catch (\Throwable $error) {
            if ($attempt>=0 && isset(self::DELAYS[$attempt]) && $error->getCode()!==422
                && self::schedule($id,$attempt+1,self::DELAYS[$attempt])) return;
            wc_get_logger()->warning('Entegra manuel sevk güncellemesi doğrulanamadı.', ['source'=>'wc-yurtici-kargo','order_id'=>$id,'code'=>$error->getCode()]);
            if ($order instanceof \WC_Order) $order->add_order_note('Entegra manuel sevk güncellemesi doğrulanamadı. Bağlantıyı ve Entegra siparişini kontrol edin.');
        } finally {
            if ($lease!=='') $service->release($id,'live',$lease);
        }
    }

    private function update(\WC_Order $order, array $payload, array $settings): void {
        $number=(string)$order->get_order_number();
        if (!ctype_digit($number)) throw new \RuntimeException('Entegra sipariş numarası eşleştirilemedi.',422);
        $auth=$this->request('POST','/api/user/token/obtain/',[
            'email'=>$settings['entegra_api_user'],
            'password'=>Settings::unseal($settings['entegra_api_secret']),
        ]);
        $token=$auth['access']??'';
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9._-]{10,4096}$/D',$token)) throw new \RuntimeException('Entegra erişim belirteci alınamadı.');
        $query=['order_number'=>$number,'limit'=>10];
        if ($settings['entegra_api_supplier_id']!=='') $query['supplier_id']=$settings['entegra_api_supplier_id'];
        $remote=$this->find($query,$number,$token,(string)$settings['entegra_api_supplier_id']);
        if (self::matches($remote,$payload)) return;
        if (!in_array((string)($remote['status']??''),['1','2','3','7','8'],true)) throw new \RuntimeException('Entegra siparişinin durumu sevk güncellemesine uygun değil.',422);
        $remoteId=(int)$remote['id'];
        $this->request('PUT','/order/',['list'=>[['id'=>$remoteId]+$payload]],$token);
        $verified=$this->find(['id'=>$remoteId,'limit'=>10],$number,$token,(string)$settings['entegra_api_supplier_id']);
        if ((int)$verified['id']!==$remoteId || !self::matches($verified,$payload)) throw new \RuntimeException('Entegra alanları geri okumada doğrulanamadı.');
    }

    private function find(array $query, string $number, string $token, string $supplier): array {
        $data=$this->request('GET','/order/page=1/?'.http_build_query($query),null,$token);
        if (!is_array($data['orders']??null)) throw new \RuntimeException('Entegra sipariş yanıtı doğrulanamadı.');
        $rows=array_values(array_filter($data['orders'],static function ($row) use ($number,$supplier): bool {
            if (!is_array($row) || (int)($row['id']??0)<=0 || ($supplier!=='' && (string)($row['supplier_id']??'')!==$supplier)) return false;
            $sources=[strtolower((string)($row['entegration']??'')),strtolower((string)($row['supplier']??''))];
            return in_array('woocommerce',$sources,true)
                && in_array($number,[(string)($row['order_number']??''),(string)($row['platform_reference_no']??'')],true);
        }));
        if (count($rows)>1 || (int)($data['totalOrder']??0)>10) throw new \RuntimeException('Birden fazla Entegra kaydı eşleşti.',422);
        if (!$rows) throw new \RuntimeException('WooCommerce siparişi henüz Entegra’da eşleşmedi.');
        return $rows[0];
    }

    private static function matches(array $row, array $payload): bool {
        foreach ($payload as $key=>$value) if ((string)($row[$key]??'')!==$value) return false;
        return true;
    }

    private function request(string $method, string $path, ?array $payload=null, string $token=''): array {
        $headers=['Accept'=>'application/json','Content-Type'=>'application/json'];
        if ($token!=='') $headers['Authorization']='JWT '.$token;
        $args=['method'=>$method,'headers'=>$headers,'timeout'=>12,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>1024*1024];
        if ($payload!==null) $args['body']=wp_json_encode($payload);
        $response=wp_safe_remote_request(self::BASE.$path,$args);
        if (is_wp_error($response)) throw new \RuntimeException('Entegra ağına erişilemedi.');
        $code=absint(wp_remote_retrieve_response_code($response));
        if ($code<200 || $code>=300) throw new \RuntimeException('Entegra API isteği başarısız.',in_array($code,[401,403],true)?422:absint($code));
        if ($method==='PUT') return [];
        $decoded=json_decode(wp_remote_retrieve_body($response),true);
        if (!is_array($decoded)) throw new \RuntimeException('Entegra JSON yanıtı geçersiz.');
        return $decoded;
    }
}
