<?php
namespace WCYurtici;
defined('ABSPATH') || exit;

final class ShipmentJobs {
    private const HOOK = 'wcyk_create_shipment';
    private const DELAYS = [60, 300, 900];

    public function __construct(private Service $service) {}

    public function boot(): void {
        add_action(self::HOOK, [$this, 'run'], 10, 3);
        // Jobs queued by older releases or the existing bulk action.
        add_action('wcyk_create_job', fn($id) => $this->run((int)$id, Settings::environment()));
        add_action('woocommerce_process_shop_order_meta', [$this,'address_saved'], 90);
    }

    public function address_saved(int $id): void {
        if (!current_user_can('edit_shop_order',$id)) return;
        $s=Settings::get();$env=$s['environment'];$o=wc_get_order($id);
        if (!self::address_can_resume($o,$s)) return;
        try {$token=$this->service->lock($id,'job-'.$env);} catch (\RuntimeException $e) {
            // A worker already owns the order and will read the saved address.
            return;
        }
        try {
            $o->read_meta_data(true);
            if (!self::address_can_resume($o,$s)) return;
            $job=Service::meta($o,'create_job',$env);
            if (!self::schedule($id,$env,0,1)) return;
            $o->delete_meta_data(Service::key('create_job',$env));
            $o->delete_meta_data(Service::key('error_signature',$env));
            $o->delete_meta_data(Service::key('address_invalid',$env));
            $o->save_meta_data();
            if ($job!=='failed') {
                $old=self::args($id,$env,(int)$job);
                if (function_exists('as_unschedule_all_actions') && did_action('action_scheduler_init')) as_unschedule_all_actions(self::HOOK,$old,'wcyk');
                wp_clear_scheduled_hook(self::HOOK,$old);
            }
            $o->add_order_note('Teslimat adresi düzeltildi. Yurtiçi gönderi görevi yeniden kuyruğa alındı.');
        } catch (\Throwable $e) {
            wc_get_logger()->error('Adres kaydından sonra gönderi kuyruğu güncellenemedi.',['source'=>'wc-yurtici-kargo','order_id'=>$id]);
        } finally {$this->service->release($id,'job-'.$env,$token);}
    }

    private static function address_can_resume($o,array $s): bool {
        $env=$s['environment'];
        return self::eligible($o,$s)
            && Service::meta($o,'create_job',$env)!==''
            && (Service::meta($o,'address_invalid',$env)==='yes' || Service::meta($o,'error_signature',$env)===hash('sha256',Protocol::ADDRESS_ERROR))
            && Service::meta($o,'state',$env)==='' && Service::meta($o,'request_key',$env)==='' && Service::meta($o,'cargo_key',$env)===''
            && Protocol::address_warning(Service::order_address($o,Service::address_part($o)), ...Settings::address_limits($s))==='';
    }

    private static function args(int $id, string $env, int $attempt): array {
        return ['order_id'=>$id, 'environment'=>$env, 'attempt'=>$attempt];
    }

    private static function eligible($order, array $s): bool {
        if ($s['enabled']!=='yes' || !Service::eligible($order,$s) || Shipping::manual($order)) return false;
        if ($s['environment']==='live' && Carriers::legacy($order)) return false;
        if ($order->has_status(Operations::CODE_WAIT) && !Operations::waits_for_code($order,$s)) return false;
        return (($s['entegra_code_gate']??'no')!=='yes' && ($s['allow_missing_waybill']??'no')!=='yes')
            || Operations::uses_yurtici_shipping($order);
    }

    public static function enqueue(int $id): void {
        try {
            $s=Settings::get();$o=wc_get_order($id);$env=$s['environment'];
            if (!self::eligible($o,$s) || Service::meta($o,'state',$env)!=='' || Service::meta($o,'cargo_key',$env)!==''
                || Service::meta($o,'create_job',$env)!=='') return;
            if (!self::schedule($id,$env,0,0)) throw new \RuntimeException('Gönderi görevi kuyruğa alınamadı.');
        } catch (\Throwable $e) {
            wc_get_logger()->error('Gönderi görevi kuyruğa alınamadı.',['source'=>'wc-yurtici-kargo','order_id'=>$id]);
        }
    }

    private static function schedule(int $id, string $env, int $attempt, int $delay): bool {
        $args=self::args($id,$env,$attempt);
        if (function_exists('as_has_scheduled_action') && did_action('action_scheduler_init')) {
            if (as_has_scheduled_action(self::HOOK,$args,'wcyk')) return true;
            // The worker lock also covers races between concurrent enqueue requests.
            $action=$delay ? as_schedule_single_action(time()+$delay,self::HOOK,$args,'wcyk')
                : as_enqueue_async_action(self::HOOK,$args,'wcyk');
            if ($action) return true;
        }
        return (bool)(wp_next_scheduled(self::HOOK,$args) ?: wp_schedule_single_event(time()+$delay,self::HOOK,$args));
    }

    public static function status($o): string {
        $env=Settings::environment();
        if (Service::meta($o,'cargo_key',$env)!=='' || Shipping::manual($o)) return '';
        $job=Service::meta($o,'create_job',$env);
        if ($job==='failed') return 'Gönderi oluşturulamadı';
        $args=self::args($o->get_id(),$env,(int)$job);
        if ((function_exists('as_has_scheduled_action') && did_action('action_scheduler_init') && as_has_scheduled_action(self::HOOK,$args,'wcyk'))
            || wp_next_scheduled(self::HOOK,$args)) return 'Gönderi oluşturuluyor';
        return '';
    }

    public function run(int $order_id, string $environment, int $attempt=0): void {
        $id=$order_id;$env=$environment;
        $s=Settings::get();
        if ($env!==$s['environment'] || $attempt<0 || $attempt>count(self::DELAYS)) return;
        try {$token=$this->service->lock($id,'job-'.$env);} catch (\RuntimeException $e) {
            // A duplicate job cannot race the current worker.
            wc_get_logger()->warning('Gönderi görevi kilidi alınamadı.',['source'=>'wc-yurtici-kargo','order_id'=>$id]);
            return;
        }
        try {
            $o=wc_get_order($id);
            if (!$o) return;
            $o->read_meta_data(true);
            if (Service::meta($o,'cargo_key',$env)!=='') {Operations::release_code_wait($o);return;}
            $job=Service::meta($o,'create_job',$env);
            if (!self::eligible($o,$s)) {
                if ($job!=='' && $job!=='failed') {$o->delete_meta_data(Service::key('create_job',$env));$o->save_meta_data();}
                return;
            }
            if ($job==='failed' || $attempt!==(int)$job) return;
            $state=Service::meta($o,'state',$env);
            try {
                // A timeout may have happened after the carrier accepted the first create.
                if ($state==='') $this->service->run($id,'create');
                elseif (in_array($state,['submitting','unknown'],true)) $this->service->run($id,'query');
                $o->read_meta_data(true);
                if (Service::meta($o,'cargo_key',$env)==='') throw new \RuntimeException('Gönderi henüz doğrulanamadı.');
                return;
            } catch (\Throwable $error) {
                $o->read_meta_data(true);
                if (Service::meta($o,'cargo_key',$env)!=='') {Operations::release_code_wait($o);return;}
                $state=Service::meta($o,'state',$env);
                $permanent=$error instanceof \InvalidArgumentException && $state==='' && Service::meta($o,'request_key',$env)==='';
                if ($permanent && $error->getCode()===Protocol::ADDRESS_LENGTH_ERROR) $o->update_meta_data(Service::key('address_invalid',$env),'yes');
                $retry=!$permanent && isset(self::DELAYS[$attempt]) && $state!=='rejected'
                    && self::schedule($id,$env,$attempt+1,self::DELAYS[$attempt]);
                $o->update_meta_data(Service::key('create_job',$env),$retry?(string)($attempt+1):'failed');
                $o->save_meta_data();
                $detail=$permanent?$error->getMessage().' Sipariş bilgilerini düzeltin.':($state==='rejected'?'Yurtiçi isteği reddetti.':(in_array($state,['unknown','submitting'],true)
                    ?'Yurtiçi sonucu belirsiz. Aynı anahtar sorgulanır, ikinci gönderi açılmaz.'
                    :'Gönderi başlatılamadı. Sipariş notlarını, servis ve gönderi ayarlarını kontrol edin.'));
                $o->add_order_note('MYS Kargo Takip ve Etiket arka plan görevi, deneme '.($attempt+1).': '.$detail.' '.($retry?'Tekrar deneme planlandı.':'Otomatik denemeler durduruldu.'));
                if (!$retry && !wp_mail(get_option('admin_email'),'MYS Kargo Takip ve Etiket — gönderi oluşturulamadı #'.$id,
                    $detail."\n".admin_url('admin.php?page=wc-orders&action=edit&id='.$id))) {
                    $o->add_order_note('MYS Kargo Takip ve Etiket: Yönetici uyarısı posta sistemine teslim edilemedi.');
                }
            }
        } finally {$this->service->release($id,'job-'.$env,$token);}
    }
}
