<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Admin {
    private const TAMI_MANUAL_REFUND = "Bu iade yalnızca WooCommerce'e kaydedildi. Tutarı Tami üye işyeri panelinden iade edin.";
    public function __construct(private Service $service) {}
    public function boot(): void {
        add_action('admin_notices',static function () {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only feedback; the queue action verifies its own nonce.
            $queued=absint(sanitize_text_field(wp_unslash($_GET['wcyk_queued']??'')));
            $screen = get_current_screen();
            if ($screen && in_array($screen->id, ['edit-shop_order', 'woocommerce_page_wc-orders'], true) && $queued && current_user_can('manage_woocommerce')) echo '<div class="notice notice-info"><p>'.esc_html(sprintf('Yurtiçi gönderim kuyruğuna %d sipariş alındı. Sonuçlar sipariş notlarında görünür.',$queued)).'</p></div>';
        });
        add_action('add_meta_boxes',[$this,'boxes']);
        foreach (['manage_edit-shop_order_columns','manage_woocommerce_page_wc-orders_columns'] as $filter) add_filter($filter,[$this,'columns']);
        add_action('manage_shop_order_posts_custom_column',function ($column,$id) {$this->column($column,wc_get_order($id));},10,2);
        add_action('manage_woocommerce_page_wc-orders_custom_column',[$this,'column'],10,2);
        foreach (['edit-shop_order','woocommerce_page_wc-orders'] as $screen) {
            add_filter('bulk_actions-'.$screen,static function ($a) {$a['wcyk_create']=__('Yurtiçi Kargo Barkodu Oluştur (Toplu)','mystasarim-shipping-labels');return $a;});
            add_filter('handle_bulk_actions-'.$screen,[$this,'bulk'],10,3);
        }
        add_action('wp_ajax_wcyk_order_action',[$this,'ajax']);
        add_action('admin_post_wcyk_label',[$this,'label']);
        add_action('woocommerce_order_refunded',[$this,'manual_refund_note'],10,2);
        add_action('woocommerce_admin_order_totals_after_refunded',[$this,'manual_refund_warning']);
        add_action('woocommerce_admin_order_data_after_billing_address',[$this,'whatsapp_contact']);
        add_action('admin_enqueue_scripts',function () {
            $screen=get_current_screen();
            if (!$screen || !in_array($screen->id,['shop_order','woocommerce_page_wc-orders'],true)) return;
            wp_enqueue_script('wcyk-admin',plugins_url('assets/admin.js',WCYK_FILE),[],WCYK_VERSION,true);
            wp_enqueue_style('wcyk-order-admin', plugins_url('assets/order-admin.css', WCYK_FILE), [], WCYK_VERSION);
        });
    }
    public function manual_refund_note(int $order_id,int $refund_id): void {
        $order=wc_get_order($order_id);$refund=wc_get_order($refund_id);
        if (!$order || $order->get_payment_method()!=='tami_woocommerce' || !$refund instanceof \WC_Order_Refund
            || $refund->get_refunded_payment() || (float)$refund->get_amount()<=0 || $refund->get_meta('_wcyk_tami_manual_refund_warned',true)==='yes') return;
        $order->add_order_note(self::TAMI_MANUAL_REFUND);
        $refund->update_meta_data('_wcyk_tami_manual_refund_warned','yes');$refund->save_meta_data();
    }
    public function manual_refund_warning(int $id): void {
        $order=wc_get_order($id);
        if (!$order || $order->get_payment_method()!=='tami_woocommerce') return;
        foreach ($order->get_refunds() as $refund) {
            if ($refund->get_refunded_payment() || (float)$refund->get_amount()<=0) continue;
            echo '<tr><td colspan="3"><div class="notice notice-warning inline"><p>'.esc_html(self::TAMI_MANUAL_REFUND).'</p></div></td></tr>';
            break;
        }
    }
    public function columns($columns): array {
        $result=[];
        foreach ($columns as $key=>$title) {
            $result[$key]=$title;
            if ($key==='order_status') $result['wcyk_dispatch']=__('Kargoya verildi mi?','mystasarim-shipping-labels');
        }
        if (!isset($result['wcyk_dispatch'])) $result['wcyk_dispatch']=__('Kargoya verildi mi?','mystasarim-shipping-labels');
        $result['wcyk_whatsapp']='WhatsApp';
        $result['wcyk_tracking']=__('Kargo Barkod / Takip No','mystasarim-shipping-labels');return $result;
    }
    public function column($column,$order): void {
        if (!in_array($column,['wcyk_tracking','wcyk_dispatch','wcyk_whatsapp'],true) || !$order) return;
        if (!$order instanceof \WC_Order) $order=wc_get_order((int)$order);
        if (!$order) return;
        if ($column==='wcyk_whatsapp') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The WhatsApp link renderer escapes the URI, label and text.
            echo $this->whatsapp_link($order) ?: '—';
            return;
        }
        if ($column==='wcyk_dispatch') {
            $badge=Shipping::dispatch($order);
            echo '<span style="display:inline-block;padding:4px 8px;border-radius:4px;font-weight:600;color:'.esc_attr($badge['color']).';background:'.esc_attr($badge['background']).'">'.esc_html($badge['label']).'</span>';
            return;
        }
        $manual=Shipping::manual($order);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- carrierLabel escapes the label and image URL.
        if ($manual) {echo '<b>'.Appearance::carrierLabel($manual['carrier']).'</b><br>'.esc_html(Shipping::STATUSES[$manual['status']]).'<br><code>'.esc_html($manual['number']).'</code>';return;}
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- carrierLabel escapes the label and image URL.
        if (class_exists(Carriers::class) && ($legacy=Carriers::legacy($order))) {echo '<b>'.Appearance::carrierLabel($legacy['carrier']).'</b><br><code>'.esc_html($legacy['number']).'</code><br><small>Önceki kayıt; sevk teyidi yok</small>';return;}
        $info = Shipping::info($order);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- carrierLabel escapes the label and image URL.
        if ($info['key'] !== '' && $info['carrier'] !== '') echo '<b>'.Appearance::carrierLabel($info['carrier'], $info['source']).'</b><br>';
        if (in_array($info['source'], ['entegra', 'relay'], true)) {
            echo esc_html($info['status']).'<br><code>'.esc_html($info['number']).'</code>';
            return;
        }
        $state=(string)Service::meta($order,'state');
        $color=in_array($state,['CNL','ISC','BI'],true)?'#a00':($state===''?'#666':'#2271b1');
        echo '<span style="color:'.esc_attr($color).'">'.esc_html(ShipmentJobs::status($order)?:$this->status($state)).'</span><br><code>'.esc_html((string)(Service::meta($order,'tracking_number')?:Service::meta($order,'cargo_key'))).'</code>';
        if (Settings::environment()==='test') echo '<br><small>TEST</small>';
    }
    public static function whatsapp_number(string $phone,string $country): string {
        $phone=trim($phone);
        if (!preg_match('/^\+?[0-9 ().-]+$/D',$phone)) return '';
        $digits=preg_replace('/\D/','',$phone);
        if (str_starts_with($phone,'+') || str_starts_with($digits,'00')) {
            if (!str_starts_with($phone,'+')) $digits=substr($digits,2);
            if (!preg_match('/^[1-9][0-9]{6,14}$/D',$digits)) return '';
            if (!str_starts_with($digits,'90')) return $digits;
            $phone='+'.$digits;
        } elseif ($country!=='TR') {
            return '';
        }
        try { return '90'.Protocol::phone($phone); }
        catch (\InvalidArgumentException $e) { return ''; }
    }
    private function whatsapp_link(\WC_Order $order,bool $withNumber=false): string {
        if (!current_user_can('edit_shop_order',$order->get_id())) return '';
        $number='';
        foreach (['billing','shipping'] as $part) {
            $number=self::whatsapp_number((string)$order->{'get_'.$part.'_phone'}(), (string)($order->{'get_'.$part.'_country'}() ?: wc_get_base_location()['country']));
            if ($number!=='') break;
        }
        if ($number==='') return '';
        $label=__('WhatsApp sohbetini aç','mystasarim-shipping-labels');
        $icon='<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 17l-1 4 4-1a9 9 0 1 0-3-3Z"/><path d="M9 7.5c-1.5 0-2 1.5-1.5 3 1 3 3 5 6 6 1.5.5 3 0 3-1.5l-2.7-1.4-1 1c-1.8-.7-3-2-3.7-3.7l1-1L9 7.5Z"/></svg>';
        return '<a class="wcyk-whatsapp-link" href="'.esc_url('https://wa.me/'.$number).'" target="_blank" rel="noopener noreferrer" title="'.esc_attr($label).'" aria-label="'.esc_attr($withNumber ? $label.' +'.$number : $label).'">'.$icon.($withNumber?'<span>'.esc_html('+'.$number).'</span>':'').'</a>';
    }
    public function whatsapp_contact($order): void {
        $link=$this->whatsapp_link($order,true);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The WhatsApp link renderer escapes the URI, label and text.
        if ($link) echo '<p><strong>WhatsApp:</strong> '.$link.'</p>';
    }
    private function status(string $state): string {
        if ($state==='') return __('Bekliyor','mystasarim-shipping-labels');
        if ($state==='registered') return __('Oluşturuldu','mystasarim-shipping-labels');
        return Protocol::STATES[$state]??$state;
    }
    public function boxes(): void {
        foreach (['shop_order','woocommerce_page_wc-orders'] as $screen) add_meta_box('wcyk_box',__('Kargo Yönetimi','mystasarim-shipping-labels'),[$this,'box'],$screen,'normal','high');
    }
    public function box($object): void {
        $order=$object instanceof \WC_Order?$object:wc_get_order($object->ID);
        if (!$order || !current_user_can('edit_shop_order',$order->get_id())) return;
        $id=$order->get_id();$state=(string)Service::meta($order,'state');
        $settings=Settings::get();
        $manual=Shipping::manual($order);
        $info=Shipping::info($order);
        $dispatch=Shipping::dispatch($order);
        echo '<div class="wcyk-box" data-order="'.esc_attr($id).'" data-nonce="'.esc_attr(wp_create_nonce('wcyk_order_'.$id)).'" data-url="'.esc_url(admin_url('admin-ajax.php')).'">';
        echo '<header class="wcyk-order-header"><span class="dashicons dashicons-archive" aria-hidden="true"></span><div><h3>MYS Tasarım Shipping and Labels</h3><p>Sipariş #'.esc_html($order->get_order_number()).'</p></div>';
        echo '<span class="wcyk-order-state" style="--wcyk-state-color:'.esc_attr($dispatch['color']).';--wcyk-state-bg:'.esc_attr($dispatch['background']).'">'.esc_html($dispatch['label']).'</span></header>';
        echo '<div class="wcyk-order-layout"><section class="wcyk-order-summary"><h3>Gönderi bilgileri</h3>';
        if ($info['key'] !== '' && $info['carrier'] !== '') echo '<p class="wcyk-order-carrier"><strong>'.wp_kses_post(Appearance::carrierLabel($info['carrier'],$info['source'])).'</strong></p>';
        $trackingNumber=$info['number'] ?: (!$manual ? (string)Service::meta($order,'tracking_number') : '');
        if ($trackingNumber!=='') {
            echo '<div class="wcyk-tracking-value"><div><span>Takip numarası</span><code>'.esc_html($trackingNumber).'</code></div><button type="button" class="button wcyk-copy-tracking" data-tracking="'.esc_attr($trackingNumber).'">Kopyala</button></div>';
        }
        if ($info['tracking']!=='') echo '<p><a class="button" href="'.esc_url($info['tracking']).'" target="_blank" rel="noopener noreferrer">Kargoyu takip et <span aria-hidden="true">↗</span></a></p>';
        if ($info['status'] !== '') echo '<p><strong>Kargo durumu:</strong> '.esc_html($info['status']).'</p>';
        $legacy=class_exists(Carriers::class) && !$manual ? Carriers::legacy($order) : [];
        $campaignCode=Service::campaignCode($order);
        if ($campaignCode!=='') echo '<p><strong>Kampanya Kodu (WooCommerce API):</strong> <code>'.esc_html($campaignCode).'</code></p>';
        if ($legacy) echo '<p><strong>Önceki kargo kaydı:</strong> '.esc_html($legacy['carrier']).' · <code>'.esc_html($legacy['number']).'</code></p>';
        $direct=!$manual && $settings['fulfilment_mode']==='direct';
        if (!$manual && !$legacy) {
            $cargoKey=(string)Service::meta($order,'cargo_key');
            if ($direct || $cargoKey!=='') {
                $label=Settings::environment()==='test'?'CargoKey (test)':'CargoKey';
                echo '<p><strong>'.esc_html($label).':</strong> <code>'.esc_html($cargoKey!==''?$cargoKey:'Henüz oluşturulmadı').'</code></p>';
            }
        }
        if(Bridge::external($order))echo '<p><strong>Entegra / ERP tarafından yönetiliyor.</strong> Takip güncellemeleri bağlantı üzerinden alınır.</p>';
        elseif(Settings::get()['fulfilment_mode']==='entegra')echo '<p>Gönderiyi Entegra panelinden oluşturun. Site ikinci bir gönderi açmaz.</p>';
        if(Settings::get()['fulfilment_mode']==='manual')echo '<p><strong>Manuel kargo modu.</strong> Firma, takip numarası ve durumu manuel giriş formundan kaydedin.</p>';
        echo '</section><div class="wcyk-order-controls">';
        if ($direct) {
        echo '<section class="wcyk-order-card"><h3>Yurtiçi Kargo işlemleri</h3>';
        echo '<p><b>'.esc_html(strtoupper(Settings::environment())).' — '.esc_html(ShipmentJobs::status($order)?:$this->status($state)).'</b></p>';
        foreach (['invoice_key'=>'InvoiceKey','job_id'=>'Job ID'] as $k=>$label)
            echo '<p>'.esc_html($label).': <code>'.esc_html((string)Service::meta($order,$k)).'</code></p>';
        echo '<p><label>'.esc_html__('Gerçek sevk belgesi no','mystasarim-shipping-labels').'<input class="widefat wcyk-waybill" maxlength="20" value="'.esc_attr($order->get_meta('_yurtici_waybill_no',true)).'"></label></p>';
        echo '<div class="wcyk-order-actions">';
        foreach (['create'=>'Manuel Barkod Oluştur','query'=>'Durumu Sorgula','cancel'=>'Kargo Gönderisini İptal Et'] as $op=>$label)
            echo '<button type="button" class="button wcyk-action" data-op="'.esc_attr($op).'">'.esc_html($label).'</button>';
        if (Service::meta($order,'cargo_key')!=='') {
            $print=wp_nonce_url(add_query_arg(['action'=>'wcyk_label','order_id'=>$id],admin_url('admin-post.php')),'wcyk_label_'.$id);
            echo '<p><a class="button" href="'.esc_url($print).'" target="_blank" rel="noopener">'.esc_html__('Kargo Etiketi / Barkod Yazdır (PDF/HTML)','mystasarim-shipping-labels').'</a></p>';
        }
        echo '</div></section>';
        }
        if ((Settings::get()['manual_enabled']??'yes')==='yes' && !$order->get_meta('_wcyk_relay',true) && !Bridge::external($order)) {
        echo '<details class="wcyk-order-card wcyk-manual-card" '.($manual || !$direct?'open':'').'><summary><b>'.esc_html__('Manuel kargo girişi','mystasarim-shipping-labels').'</b></summary><div class="wcyk-manual-fields">';
        if (class_exists(Carriers::class)) {
            $default=Settings::get()['default_carrier']??'';$carriers=Carriers::visible();
            if (!$manual && isset($carriers[$default])) $manual['carrier']=$carriers[$default]['name'];
            echo '<p><label>Hazır kargo firması<select class="widefat wcyk-carrier-preset"><option value="">Özel firma / seçim yapın</option>';
            foreach ($carriers as $code=>$data) echo '<option value="'.esc_attr($data['name']).'" data-template="'.esc_attr($data['url']).'" '.selected($manual['carrier']??'',$data['name'],false).'>'.esc_html($data['name']).'</option>';
            echo '</select></label></p>';
        }
        foreach (['carrier'=>'Kargo firması','number'=>'Takip numarası','url'=>'HTTPS takip bağlantısı'] as $field=>$title) echo '<p><label>'.esc_html($title).'<input class="widefat wcyk-manual-'.esc_attr($field).'" type="'.($field==='url'?'url':'text').'" value="'.esc_attr($manual[$field]??'').'"></label></p>';
        echo '<p><label>'.esc_html__('Kargo durumu','mystasarim-shipping-labels').'<select class="widefat wcyk-manual-status">';
        foreach (Shipping::STATUSES as $value=>$title) echo '<option value="'.esc_attr($value).'" '.selected($manual['status']??'dispatched',$value,false).'>'.esc_html($title).'</option>';
        echo '</select></label></p></div><p><label>'.esc_html__('Bu siparişe özel teslimat notu (boşsa genel ayar kullanılır)','mystasarim-shipping-labels').'<textarea class="widefat wcyk-manual-rules" maxlength="600" rows="3">'.esc_textarea($order->get_meta('_wcyk_delivery_rules',true)).'</textarea></label></p>';
        echo '<p><small>Sevk aşamasını kaydettiğinizde hazırlanan veya beklemede olan sipariş Kargoya Verildi durumuna geçer.</small></p><div class="wcyk-manual-footer"><label><input type="checkbox" class="wcyk-manual-notify"> '.esc_html__('Kaydettikten sonra açık kanallardan müşteriye bildir','mystasarim-shipping-labels').'</label><button type="button" class="button button-primary wcyk-action" data-op="manual_save">'.esc_html__('Manuel Kargoyu Kaydet','mystasarim-shipping-labels').'</button></div></details>';
        }
        if (class_exists(Relay::class)) Relay::box($order);
        echo '</div></div>';
        echo '<p class="wcyk-result" aria-live="polite"></p><p><small>'.esc_html__('Belirsiz sonuçta yeniden oluşturmayın; sorgulayın. İptal, sipariş/ödeme iptali değildir.','mystasarim-shipping-labels').'</small></p>';
        $notices=Notifications::history($id);
        if ($notices) {
            $labels=['pending'=>'Kuyrukta','sending'=>'Gönderiliyor','accepted'=>'Servise kabul edildi','unknown'=>'Sonuç belirsiz','rejected'=>'Reddedildi','skipped'=>'Atlandı','erased'=>'Verisi silindi'];
            echo '<section class="wcyk-order-card wcyk-notice-history"><h3>'.esc_html__('Kargo bildirimleri','mystasarim-shipping-labels').'</h3><ul>';
            foreach ($notices as $notice) {
                echo '<li>'.esc_html(strtoupper($notice['channel']).' · '.$notice['stage'].' · '.($labels[$notice['state']]??$notice['state']));
                if (in_array($notice['state'],['rejected','unknown','skipped'],true)) {
                    echo '<br><small>'.esc_html(Notifications::reason($notice['channel'],$notice['result_code'])).'</small>';
                }
                echo '</li>';
            }
            echo '</ul><small>'.esc_html__('Servise kabul edilmesi, müşteriye teslim edildiği anlamına gelmez.','mystasarim-shipping-labels').'</small></section>';
        }
        echo '</div>';
    }
    public function ajax(): void {
        $id=absint($_POST['order_id']??0);
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order',$id)) wp_send_json_error(['message'=>'Yetkisiz işlem.'],403);
        check_ajax_referer('wcyk_order_'.$id,'nonce');
        $op=sanitize_key(wp_unslash($_POST['op']??''));
        try {
            if (str_starts_with($op,'relay_')) {
                $desi=sanitize_text_field(wp_unslash($_POST['relay_desi']??'1'));
                wp_send_json_success((new Relay())->run($id,substr($op,6),['desi'=>$desi]));return;
            }
            if ($op==='manual_save') {
                $input=[];
                foreach (['carrier','number','url','status','rules'] as $field) {
                    if (!is_string($_POST['manual_'.$field]??'')) throw new \RuntimeException('Geçersiz manuel kargo alanı.');
                    if ($field === 'url') {
                        $url = sanitize_text_field(wp_unslash($_POST['manual_url']??''));
                        $input[$field]=esc_url_raw(Shipping::url($url), ['https']);
                    } else {
                        $input[$field]=sanitize_textarea_field(wp_unslash($_POST['manual_'.$field]??''));
                    }
                }
                Shipping::save($id,$input,!empty($_POST['manual_notify']));
                wp_send_json_success(['message'=>'Manuel kargo kaydedildi. İstenmişse bildirim açık kanallara sıraya alındı.']);
                return;
            }
            if ($op==='create') {
                $order=wc_get_order($id);
                if (!$order) throw new \RuntimeException('Sipariş bulunamadı.');
                $value=sanitize_text_field(wp_unslash($_POST['waybill']??''));
                if (Protocol::length($value)>20) throw new \RuntimeException('Sevk belgesi no en fazla 20 karakter.');
                if (Service::meta($order,'state')==='') {$order->update_meta_data('_yurtici_waybill_no',$value);$order->save();}
            }
            wp_send_json_success($this->service->run($id,$op,true));
        } catch (\Throwable $e) {wp_send_json_error(['message'=>$e->getMessage()],400);}
    }
    public function bulk($redirect,$action,$ids) {
        if ($action!=='wcyk_create') return $redirect;
        if (!current_user_can('manage_woocommerce')) wp_die('Yetkisiz işlem.',403);
        $nonce=sanitize_text_field(wp_unslash($_REQUEST['_wpnonce']??''));
        if (!wp_verify_nonce($nonce,'bulk-posts') && !wp_verify_nonce($nonce,'bulk-orders')) wp_die('Geçersiz toplu işlem doğrulaması.',403);
        $count=0;
        foreach (array_slice(array_map('absint',$ids),0,100) as $id) {
            if (!current_user_can('edit_shop_order',$id)) continue;
            if (!wp_next_scheduled('wcyk_create_job',[$id]) && wp_schedule_single_event(time()+5,'wcyk_create_job',[$id])) $count++;
        }
        return add_query_arg('wcyk_queued',$count,$redirect);
    }
    public function label(): void {
        $id=absint($_GET['order_id']??0);
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order',$id)) wp_die('Yetkisiz işlem.',403);
        check_admin_referer('wcyk_label_'.$id);
        $order=wc_get_order($id);$s=Settings::get();
        if (!$order) wp_die('Sipariş bulunamadı.',404);
        $key=(string)Service::meta($order,'cargo_key');$state=(string)Service::meta($order,'state');
        if ($key==='' || in_array($state,['CNL','ISC','BI','unknown','submitting','rejected'],true)) wp_die('Bu kayıt için etiket basılamaz.');
        try {$secret=(string)Service::meta($order,'payload_secret');if ($secret==='') throw new \RuntimeException('Alıcı verisi silinmiş.');$data=json_decode(Settings::unseal($secret),true,512,JSON_THROW_ON_ERROR);}
        catch (\Throwable $e) {wp_die(esc_html('Etiket için kayıtlı alıcı bilgisi okunamadı.'));}
        $svg=(new \WCYurtici\Vendor\Picqer\Barcode\BarcodeGeneratorSVG())->getBarcode($key,'C128',1,46);
        $dim=Labels::dimensions($s);$size=$dim['page'];$width=$dim['width'].'mm';$small=in_array($s['layout'],['100x100','80x100'],true);
        nocache_headers();header('Content-Type: text/html; charset=utf-8');header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; script-src 'none'; base-uri 'none'; frame-ancestors 'self'");
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Print dimensions come from the fixed label format allowlist.
        echo '<!doctype html><html lang="tr"><meta charset="utf-8"><title>Yurtiçi Etiket #'.esc_html($id).'</title><style>@page{size:'.$size.';margin:0}*{box-sizing:border-box}body{margin:0;font:'.($small?'10':'12').'px Arial;color:#000;background:white}.label{width:'.$width.';padding:5mm}h1{font-size:16px;margin:0 0 3mm}p{margin:2mm 0}.barcode{margin:3mm 0;text-align:center}.barcode svg{max-width:100%;height:15mm}table{width:100%;border-collapse:collapse}td{border-top:1px solid #aaa;padding:1mm 0}small{font-size:9px}.no-print{padding:12px;background:#eee}@media print{.no-print{display:none}}</style><div class="no-print">Tarayıcı menüsünden Yazdır / PDF olarak kaydet. Ölçek %100; kâğıt '.esc_html($s['layout']).'.</div><main class="label"><h1>Yurtiçi Kargo '.($s['environment']==='test'?'— TEST':'').'</h1>';
        echo '<p><b>Gönderici:</b> '.esc_html($s['sender_name']).'<br>'.esc_html($s['sender_address']).'<br>'.esc_html($s['sender_phone']).'</p><hr>';
        echo '<p><b>Alıcı:</b> '.esc_html($data['receiverCustName']).'<br>'.esc_html($data['receiverAddress']).'<br>'.esc_html($data['townName'].' / '.$data['cityName']).'<br>'.esc_html($data['receiverPhone1']).'</p>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Barcode SVG contains only geometry generated by the bundled encoder.
        echo '<p>Sipariş #'.esc_html($order->get_order_number()).' · Sevk belgesi: '.esc_html($data['waybillNo']??'').'</p><div class="barcode">'.$svg.'<br><b>'.esc_html($key).'</b></div><table>';
        echo '</table>';Labels::details($order,$s,$small?4:10);echo '<table>';
        echo '</table>';
        echo '<p><small>İç operasyon etiketi. Resmî Yurtiçi taşıma belgesi değildir; şubede Code128 okuma testi gerekir.</small></p></main></html>';exit;
    }
}
