<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Cron {
    public function __construct(private Service $service) {}
    public function boot(): void {
        add_filter('cron_schedules',static function ($s) {$s['wcyk_half_hour']=['interval'=>1800,'display'=>'Yurtiçi 30 dakika'];return $s;});
        if (!wp_next_scheduled('wcyk_poll')) wp_schedule_event(time()+1800,'wcyk_half_hour','wcyk_poll');
        add_action('wcyk_poll',[$this,'poll']); add_action('wcyk_poll_batch',[$this,'poll']);
        add_action('woocommerce_delete_order',[$this,'deleted']);
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete the corresponding row from the plugin-owned schedule on order deletion.
    public function deleted($id): void {global $wpdb;$wpdb->delete(Plugin::table(),['order_id'=>(int)$id]);}
    public function poll(): void {
        global $wpdb; $s=Settings::get();if ($s['enabled']!=='yes') return;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The scheduler reads current due times and leases from the plugin-owned queue.
        $rows=$wpdb->get_col($wpdb->prepare('SELECT order_id FROM %i WHERE environment=%s AND next_poll>0 AND next_poll<=%d AND expires<%d ORDER BY next_poll ASC LIMIT 5',Plugin::table(),$s['environment'],time(),time()));
        foreach ($rows as $id) {
            $o=wc_get_order((int)$id);
            if (!$o) {$this->deleted($id);continue;}
            try {$this->service->run((int)$id,'query');} catch (\Throwable $e) {
                // Also postpone preflight/credential failures that happen before Service acquires the lock.
                if ((int)Service::meta($o,'failures',$s['environment'])<8) $this->service->due((int)$id,$s['environment'],time()+3600);
                wc_get_logger()->error('Periyodik sorgu başarısız.',['source'=>'wc-yurtici-kargo','order_id'=>$id]);
            }
        }
        if (count($rows)===5 && !wp_next_scheduled('wcyk_poll_batch')) wp_schedule_single_event(time()+60,'wcyk_poll_batch');
    }
}
