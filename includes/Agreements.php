<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Agreements {
    public static function sanitize($rows): array {
        if (!is_array($rows) || count($rows)>10) throw new \RuntimeException('En fazla 10 sözleşme eklenebilir.');
        $out=[];$ids=[];
        foreach ($rows as $r) {
            if (!is_array($r)) throw new \RuntimeException('Geçersiz sözleşme satırı.');
            $id=is_string($r['id']??null)?$r['id']:'';if ($id==='') $id=bin2hex(random_bytes(8));
            $page=absint($r['page']??0);$p=get_post($page);$enabled=$r['enabled']??'no';$required=$r['required']??'yes';
            if (!preg_match('/^[a-f0-9]{16}$/D',$id) || isset($ids[$id]) || !$p || $p->post_type!=='page' || $p->post_status!=='publish'
                || !in_array($enabled,['yes','no'],true) || !in_array($required,['yes','no'],true)) throw new \RuntimeException('Sözleşme için yayımlanmış bir WordPress sayfası seçin.');
            $ids[$id]=true;$out[]=['id'=>$id,'page'=>$page,'enabled'=>$enabled,'required'=>$required];
        }return $out;
    }
    public static function active(): array {
        $s=Settings::get();if (($s['agreements']??'no')!=='yes') return [];
        return array_values(array_filter($s['contracts'],fn($c)=>$c['enabled']==='yes'));
    }
    public static function editor(array $rows): void {
        echo '<div class="wcyk-repeater" data-kind="contracts"><div class="wcyk-rows">';foreach ($rows as $i=>$r) self::row((string)$i,$r);echo '</div><template>';self::row('__INDEX__',[]);echo '</template><button type="button" class="button wcyk-add-row">Sözleşme ekle</button></div>';
    }
    private static function row(string $i,array $r): void {
        $base='wcyk[contracts]['.$i.']';echo '<fieldset class="wcyk-row" style="border:1px solid #ccd0d4;padding:15px;margin:12px 0"><input type="hidden" name="'.esc_attr($base.'[id]').'" value="'.esc_attr($r['id']??'').'">';
        foreach (['enabled'=>['Durum',['no'=>'Kapalı','yes'=>'Açık']],'required'=>['Onay',['yes'=>'Zorunlu','no'=>'İsteğe bağlı']]] as $key=>[$label,$options]) {
            echo '<label>'.esc_html($label).' <select name="'.esc_attr($base.'['.$key.']').'">';foreach ($options as $v=>$title) echo '<option value="'.esc_attr($v).'" '.selected($r[$key]??array_key_first($options),$v,false).'>'.esc_html($title).'</option>';echo '</select></label> ';
        }
        echo '<label>Şablon sayfası <select name="'.esc_attr($base.'[page]').'"><option value="">Sayfa seçin</option>';
        foreach (get_pages(['post_status'=>'publish']) as $p) echo '<option value="'.esc_attr($p->ID).'" '.selected($r['page']??0,$p->ID,false).'>'.esc_html($p->post_title).'</option>';
        echo '</select></label> <button type="button" class="button wcyk-remove-row">Kaldır</button></fieldset>';
    }
    public function boot(): void {
        add_filter('woocommerce_checkout_fields',[$this,'fields'],40);
        add_action('woocommerce_checkout_before_terms_and_conditions',[$this,'preview']);
        add_action('woocommerce_after_checkout_validation',[$this,'validate'],30,2);
        add_action('woocommerce_checkout_create_order',[$this,'save_consent'],30,2);
        add_action('woocommerce_checkout_order_created',[$this,'capture'],0);
        add_action('woocommerce_init',[$this,'register_blocks']);
        add_action('woocommerce_blocks_validate_location_other_fields',[$this,'validate_blocks'],20,3);
        add_action('woocommerce_store_api_checkout_order_processed',[$this,'capture_blocks'],0);
        add_action('woocommerce_order_status_processing',[$this,'finalize'],0);
        add_action('woocommerce_order_details_after_order_table',[$this,'account'],20);
        add_action('woocommerce_admin_order_data_after_billing_address',[$this,'admin'],20);
        add_action('woocommerce_email_after_order_table',[$this,'email'],30,4);
        add_action('wp_enqueue_scripts',[$this,'block_assets'],30);
        foreach (['admin_post_wcyk_agreement','admin_post_nopriv_wcyk_agreement'] as $hook) add_action($hook,[$this,'download']);
        add_action('woocommerce_privacy_remove_order_personal_data',static function ($o) {foreach (['_wcyk_agreement_consent','_wcyk_agreement_pending','_wcyk_agreements'] as $key) $o->delete_meta_data($key);foreach (self::active() as $r) $o->delete_meta_data('_wc_other/wc-yurtici-kargo/agree-'.$r['id']);$o->save();});
    }
    public function block_assets(): void {
        if (!is_checkout() || !self::active() || !function_exists('has_block') || !has_block('woocommerce/checkout',get_post())) return;
        $rows=[];foreach (self::active() as $c) {$p=get_post($c['page']);if ($p && $p->post_status==='publish') $rows[]=['title'=>sanitize_text_field($p->post_title),'content'=>wp_kses_post($p->post_content),'url'=>get_permalink($p)];}
        wp_enqueue_script('wcyk-agreements-blocks',plugins_url('assets/agreements-blocks.js',WCYK_FILE),['wp-element','wp-plugins','wc-blocks-checkout'],WCYK_VERSION,true);
        wp_localize_script('wcyk-agreements-blocks','wcykAgreements',['rows'=>$rows,'display'=>Settings::get()['agreement_display']]);
    }
    public function fields($fields): array {
        foreach (self::active() as $c) {$p=get_post($c['page']);if (!$p) continue;
            $fields['order']['wcyk_agree_'.$c['id']]=['type'=>'checkbox','label'=>sanitize_text_field($p->post_title).' — okudum ve kabul ediyorum','required'=>$c['required']==='yes','default'=>0,'priority'=>100];
        }return $fields;
    }
    public function validate($data,$errors): void {
        foreach (self::active() as $c) if ($c['required']==='yes' && empty($data['wcyk_agree_'.$c['id']])) $errors->add('wcyk_agree_'.$c['id'],'Gerekli sözleşme onayını işaretleyin.');
    }
    public function register_blocks(): void {
        if (!function_exists('woocommerce_register_additional_checkout_field') || (defined('WC_VERSION') && version_compare(WC_VERSION,'8.9','<'))) return;
        foreach (self::active() as $c) {$p=get_post($c['page']);if (!$p) continue;
            $label=sanitize_text_field($p->post_title).' — okudum ve kabul ediyorum'.($c['required']==='yes'?' (onay zorunlu)':'');
            woocommerce_register_additional_checkout_field(['id'=>'wc-yurtici-kargo/agree-'.$c['id'],'location'=>'order','type'=>'checkbox','label'=>$label,'optionalLabel'=>$label,'required'=>false,'show_in_order_confirmation'=>false]);
        }
    }
    public function validate_blocks($errors,$fields,$group): void {
        foreach (self::active() as $c) if ($c['required']==='yes' && !in_array($fields['wc-yurtici-kargo/agree-'.$c['id']]??false,[true,1,'1'],true)) $errors->add('wcyk_agree_'.$c['id'],'Gerekli sözleşme onayını işaretleyin.');
    }
    public function preview(): void {
        foreach (self::active() as $c) {$p=get_post($c['page']);if (!$p || $p->post_status!=='publish') continue;
            $body=wp_kses_post($p->post_content);$title=esc_html($p->post_title);
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The title is escaped and agreement HTML is filtered with wp_kses_post.
            if (Settings::get()['agreement_display']==='modal') echo '<p><button type="button" class="button" onclick="document.getElementById(\'wcyk-agreement-'.esc_attr($c['id']).'\').showModal()">'.$title.'</button></p><dialog id="wcyk-agreement-'.esc_attr($c['id']).'" style="max-width:800px;max-height:80vh"><h3>'.$title.'</h3>'.$body.'<button type="button" onclick="this.closest(\'dialog\').close()">Kapat</button></dialog>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The title is escaped and agreement HTML is filtered with wp_kses_post.
            else echo '<details class="wcyk-agreement-preview"><summary>'.$title.'</summary>'.$body.'</details>';
        }
    }
    public function save_consent($order,$data): void {
        $consent=[];foreach (self::active() as $c) $consent[$c['id']]=!empty($data['wcyk_agree_'.$c['id']]);
        if ($consent) $order->update_meta_data('_wcyk_agreement_consent',$consent);
    }
    public function capture_blocks($order): void {
        $consent=[];foreach (self::active() as $c) $consent[$c['id']]=in_array($order->get_meta('_wc_other/wc-yurtici-kargo/agree-'.$c['id'],true),[true,1,'1'],true);
        if ($consent) {$order->update_meta_data('_wcyk_agreement_consent',$consent);$order->save();}$this->capture($order);
    }
    public static function render_template(string $template,$o): string {
        return wp_kses_post(Variables::replace(wp_kses_post($template),$o,true));
    }

    public function capture($order): void {
        if (!$order instanceof \WC_Order) $order=wc_get_order((int)$order);
        if (!$order || $order->get_meta('_wcyk_agreements',true)!=='' || $order->get_meta('_wcyk_agreement_pending',true)!=='') return;
        $consent=$order->get_meta('_wcyk_agreement_consent',true);if (!is_array($consent)) return;
        $rows=[];foreach (self::active() as $c) {
            $p=get_post($c['page']);if (!$p || $p->post_status!=='publish' || empty($consent[$c['id']])) continue;
            $body=self::render_template($p->post_content,$order);
            $rows[]=['id'=>$c['id'],'title'=>sanitize_text_field($p->post_title),'content'=>$body,'hash'=>hash('sha256',$body),'accepted'=>true,'captured_at'=>time()];
        }
        if (!$rows) return;
        $key=Settings::get()['agreement_timing']==='new_order' || $order->has_status('processing')?'_wcyk_agreements':'_wcyk_agreement_pending';
        $order->update_meta_data($key,Settings::seal(wp_json_encode($rows)));$order->save();
    }
    public function finalize($id): void {
        $o=wc_get_order((int)$id);if (!$o || $o->get_meta('_wcyk_agreements',true)!=='') return;
        $pending=$o->get_meta('_wcyk_agreement_pending',true);
        if ($pending!=='') {$o->update_meta_data('_wcyk_agreements',$pending);$o->delete_meta_data('_wcyk_agreement_pending');$o->save();}
    }
    public static function rows($o): array {
        $raw=(string)$o->get_meta('_wcyk_agreements',true);if ($raw==='') return [];
        try {return json_decode(Settings::unseal($raw),true,512,JSON_THROW_ON_ERROR);} catch (\Throwable $e) {return [];}
    }
    public static function link($o,string $doc): string {
        $expires=time()+7*86400;$id=$o->get_id();$sig=hash_hmac('sha256',$id.'|'.$doc.'|'.$expires,wp_salt('auth'));
        return add_query_arg(['action'=>'wcyk_agreement','order_id'=>$id,'doc'=>$doc,'expires'=>$expires,'signature'=>$sig],admin_url('admin-post.php'));
    }
    private function links($o,bool $plain=false): void {
        $rows=self::rows($o);if (!$rows) return;
        if (!$plain) echo '<section><h3>Sipariş sözleşmeleri</h3><ul>';
        foreach ($rows as $r) {if ($plain) echo "\n".esc_html($r['title']).': '.esc_url(self::link($o,$r['id']))."\n";else echo '<li><a href="'.esc_url(self::link($o,$r['id'])).'" target="_blank" rel="noopener">'.esc_html($r['title']).' — görüntüle / yazdır</a></li>';}
        if (!$plain) echo '</ul></section>';
    }
    public function account($o): void {if ($o && is_user_logged_in() && (int)$o->get_customer_id()===get_current_user_id()) $this->links($o);}
    public function admin($o): void {if (current_user_can('edit_shop_order',$o->get_id())) $this->links($o);}
    public function email($o,$admin,$plain,$email): void {if (!$admin && in_array($email->id??'',['customer_processing_order','customer_completed_order'],true)) $this->links($o,(bool)$plain);}
    public static function authorized($o,string $doc,int $expires,string $signature): bool {
        if (is_user_logged_in() && ((int)$o->get_customer_id()===get_current_user_id() || current_user_can('edit_shop_order',$o->get_id()))) return true;
        return $expires>=time() && $expires<=time()+8*86400 && hash_equals(hash_hmac('sha256',$o->get_id().'|'.$doc.'|'.$expires,wp_salt('auth')),$signature);
    }
    public function download(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only download; authorized() verifies order access or the expiring HMAC on the email link.
        $id=absint(sanitize_text_field(wp_unslash($_GET['order_id']??'')));
        $doc=sanitize_key(wp_unslash($_GET['doc']??''));
        $expires=absint(sanitize_text_field(wp_unslash($_GET['expires']??'')));
        $signature=sanitize_text_field(wp_unslash($_GET['signature']??''));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $o=wc_get_order($id);
        if (!$o instanceof \WC_Order || !self::authorized($o,$doc,$expires,$signature)) wp_die('Yetkisiz veya süresi dolmuş bağlantı.','',['response'=>403]);
        $found=null;foreach (self::rows($o) as $r) if ($r['id']===$doc) $found=$r;if (!$found) wp_die('Sözleşme bulunamadı.',404);
        nocache_headers();header('Content-Type: text/html; charset=utf-8');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
        echo '<!doctype html><html lang="tr"><meta charset="utf-8"><title>'.esc_html($found['title']).'</title><style>body{font:14px/1.6 Arial;max-width:850px;margin:25px auto;padding:20px}@page{size:A4;margin:15mm}small{overflow-wrap:anywhere}@media print{.no-print{display:none}}</style><p class="no-print">Tarayıcı menüsünden Yazdır → PDF olarak kaydet.</p><h1>'.esc_html($found['title']).'</h1>'.wp_kses_post($found['content']).'<hr><small>Sipariş #'.esc_html($o->get_order_number()).' · Onay kaydı: '.esc_html(wp_date('d.m.Y H:i',$found['captured_at'])).'<br>SHA256: '.esc_html($found['hash']).'</small></html>';exit;
    }
}
