<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Reports {
    public const PAGE = 'wcyk-operations';

    public static function filters(array $input): array {
        $out=['from'=>'','to'=>'','status'=>'','carrier'=>''];
        foreach (['from','to'] as $key) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || ($value !== '' && (
                !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            ))) throw new \RuntimeException('Geçerli tarih girin.');
            $out[$key] = $value;
        }
        if($out['from']!==''&&$out['to']!==''&&$out['from']>$out['to'])throw new \RuntimeException('Başlangıç tarihi bitişten sonra olamaz.');
        $status=$input['status']??'';$carrier=$input['carrier']??'';if(!is_string($status)||($status!==''&&!array_key_exists('wc-'.$status,wc_get_order_statuses())))throw new \RuntimeException('Geçersiz sipariş durumu.');if(!is_string($carrier)||Protocol::length($carrier)>80)throw new \RuntimeException('Geçersiz kargo firması.');$out['status']=$status;$out['carrier']=sanitize_text_field($carrier);return $out;
    }
    public static function rows(array $f): array {
        $args = ['type'=>'shop_order', 'limit'=>500, 'orderby'=>'date', 'order'=>'DESC'];
        if ($f['status'] !== '') $args['status'] = $f['status'];
        if ($f['from'] && $f['to']) $args['date_created'] = $f['from'].'...'.$f['to'];
        elseif ($f['from']) $args['date_created'] = '>='.$f['from'];
        elseif ($f['to']) $args['date_created'] = '<='.$f['to'];

        $rows = [];
        foreach (wc_get_orders($args) as $order) {
            if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order'
                || !current_user_can('edit_shop_order', $order->get_id())) continue;
            $info = Shipping::info($order);
            if ($f['carrier'] !== '' && $info['carrier'] !== $f['carrier']) continue;
            $plan = Packaging::plan($order);
            $rows[] = [
                'id'=>$order->get_id(), 'order'=>(string)$order->get_order_number(),
                'date'=>$order->get_date_created() ? $order->get_date_created()->date('Y-m-d H:i') : '',
                'order_status'=>$order->get_status(), 'carrier'=>$info['carrier'], 'number'=>$info['number'],
                'stage'=>$info['stage'], 'label'=>$info['status'] ?: 'Hazırlanıyor',
                'count'=>$plan['count'], 'kg'=>$plan['kg'], 'desi'=>$plan['desi'],
                'cod'=>$order->get_payment_method() === 'cod' ? (string)$order->get_total() : '0',
            ];
        }
        return $rows;
    }
    public function boot(): void {
        add_action('admin_menu',function(){
            $screen = add_menu_page('Kargo Operasyonları', 'MYS Tasarım Shipping and Labels', 'manage_woocommerce', self::PAGE, [$this,'page'], 'none', 57);
            add_submenu_page(self::PAGE, 'Kargo Operasyonları', 'Kargo Operasyonları', 'manage_woocommerce', self::PAGE);
            if ($screen) {
                add_action('load-'.$screen, static function (): void {
                    wp_enqueue_style('wcyk-settings', plugins_url('assets/settings.css', WCYK_FILE), [], WCYK_VERSION);
                });
            }
        });
        add_action('admin_enqueue_scripts', static function (): void {
            if (current_user_can('manage_woocommerce')) {
                wp_enqueue_style('wcyk-admin-menu', plugins_url('assets/admin-menu.css', WCYK_FILE), [], WCYK_VERSION);
            }
        });
        add_action('admin_post_wcyk_report_csv',[$this,'csv']);
        foreach(['edit-shop_order','woocommerce_page_wc-orders'] as $screen){add_filter('bulk_actions-'.$screen,static function($a){$a['wcyk_packing']='Koli hazırlık fişlerini yazdır (toplu)';return $a;});add_filter('handle_bulk_actions-'.$screen,function($redirect,$action,$ids){if($action!=='wcyk_packing')return $redirect;if(!current_user_can('manage_woocommerce'))wp_die('Yetkisiz işlem.',403);check_admin_referer(str_contains($redirect,'wc-orders')?'bulk-orders':'bulk-posts');$ids=array_slice(array_filter(array_map('absint',$ids),fn($id)=>current_user_can('edit_shop_order',$id)),0,50);return wp_nonce_url(add_query_arg(['action'=>'wcyk_packing_slip','order_ids'=>implode(',',$ids)],admin_url('admin-post.php')),'wcyk_packing_slip');},11,3);}
    }
    public function page(): void {
        if(!current_user_can('manage_woocommerce'))wp_die('Yetkisiz işlem.','',['response'=>403]);try{$f=self::requestFilters();$rows=self::rows($f);}catch(\Throwable $e){echo '<div class="notice notice-error"><p>'.esc_html($e->getMessage()).'</p></div>';return;}
        echo '<div class="wrap"><header class="wcyk-operations-heading"><span class="wcyk-brand-icon" aria-hidden="true"></span><div><span class="wcyk-operations-brand">MYS CARGOMATIK</span><h1>Kargo Operasyonları</h1></div></header>';
        echo '<p>Gönderi kaydı, taşıma ve teslim aşamalarını ayrı izleyin. En fazla son 500 sipariş incelenir; geniş tarih aralıklarını daraltın. Özet yalnızca gösterilen satırları kapsar.</p><form method="get"><input type="hidden" name="page" value="wcyk-operations"><label>Başlangıç <input type="date" name="from" value="'.esc_attr($f['from']).'"></label> <label>Bitiş <input type="date" name="to" value="'.esc_attr($f['to']).'"></label> <label>Sipariş durumu <select name="status"><option value="">Tümü</option>';
        foreach(wc_get_order_statuses() as $code=>$label){$code=substr($code,3);echo '<option value="'.esc_attr($code).'" '.selected($f['status'],$code,false).'>'.esc_html($label).'</option>';}echo '</select></label> <label>Kargo <input name="carrier" value="'.esc_attr($f['carrier']).'" placeholder="Örn. Aras Kargo"></label> <button class="button">Filtrele</button></form>';
        $counts=[];foreach($rows as $row)$counts[$row['label']]=($counts[$row['label']]??0)+1;echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:20px 0">';foreach($counts as $label=>$count)echo '<div style="background:white;border:1px solid #dce5ee;border-radius:12px;padding:18px"><strong>'.esc_html($count).'</strong><br>'.esc_html($label).'</div>';echo '</div>';
        $csv=wp_nonce_url(add_query_arg($f+['action'=>'wcyk_report_csv'],admin_url('admin-post.php')),'wcyk_report_csv');echo '<p><a class="button" href="'.esc_url($csv).'">CSV / Excel indir</a> <span>PDF için tarayıcıdan Yazdır → PDF olarak kaydet.</span></p><table class="widefat striped"><thead><tr><th>Sipariş</th><th>Tarih</th><th>Kargo</th><th>Takip</th><th>Kargo aşaması</th><th>Koli / kg / desi</th><th>Tahsilat</th><th>İşlemler</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $order = wc_get_order($r['id']);
            if (!$order instanceof \WC_Order) continue;
            $edit = $order->get_edit_order_url();
            $print = wp_nonce_url(add_query_arg(['action'=>'wcyk_packing_slip','order_ids'=>$r['id']],admin_url('admin-post.php')),'wcyk_packing_slip');
            echo '<tr><td><a href="'.esc_url($edit).'">#'.esc_html($r['order']).'</a></td><td>'.esc_html($r['date']).'</td><td>'
                .wp_kses_post(Appearance::carrierLabel($r['carrier'])).'</td><td><code>'.esc_html($r['number']).'</code></td><td>'.esc_html($r['label']).'</td><td>'
                .esc_html($r['count'].' / '.$r['kg'].' / '.$r['desi']).'</td><td>'.esc_html($r['cod']).'</td><td><a href="'.esc_url($print).'" target="_blank" rel="noopener">Hazırlık fişi</a></td></tr>';
        }
        if(!$rows)echo '<tr><td colspan="8">Bu filtrelerde sipariş bulunamadı.</td></tr>';echo '</tbody></table></div>';
    }
    private static function requestFilters(): array {
        $input=[];
        foreach (['from','to','status','carrier'] as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only filters; filters() validates the dates and status and sanitizes the carrier.
            $input[$field]=wp_unslash($_GET[$field]??'');
        }
        return self::filters($input);
    }
    public function csv(): void {
        if(!current_user_can('manage_woocommerce'))wp_die('Yetkisiz işlem.','',['response'=>403]);check_admin_referer('wcyk_report_csv');try{$rows=self::rows(self::requestFilters());}catch(\Throwable $e){wp_die(esc_html($e->getMessage()));}
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="kargo-raporu.csv"');
        header('X-Content-Type-Options: nosniff');
        $stream = fopen('php://output', 'w');
        if ($stream === false) exit;
        echo "\xEF\xBB\xBF";
        fputcsv($stream, ['Sipariş ID','Sipariş no','Tarih','Sipariş durumu','Firma','Takip','Aşama','Durum','Koli','Kg','Desi','Tahsilat'], ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn($value)=>Protocol::csv((string)$value), array_values($row)), ';', '"', '');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- HTTP response stream, not a filesystem file.
        fclose($stream);
        exit;
    }
}
