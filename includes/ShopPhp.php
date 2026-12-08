<?php
namespace WCYurtici;

defined('ABSPATH') || exit;

final class ShopPhp {
    private const ROUTE = '/wcyk/v1/shopphp/orders';
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 10;

    public function boot(): void {
        add_action('rest_api_init', function (): void {
            register_rest_route('wcyk/v1', '/shopphp/orders', [
                'methods' => 'GET',
                'permission_callback' => [$this, 'authorize'],
                'callback' => [$this, 'feed'],
            ]);
        });
        add_filter('rest_pre_serve_request', [$this, 'serveXml'], 10, 3);
    }

    public static function settings(array $settings): void {
        echo '<p>Entegra yalnızca bağlantı açıldıktan sonra oluşturulan, son 7 gün içindeki ve canlı Yurtiçi CargoKey değeri doğrulanmış ödemesi alınmış siparişleri alır. CargoKey, &lt;kargokodu&gt; alanında gider.</p>';
        echo '<p>Bu akışta gönderiyi MYS Tasarım Shipping and Labels oluşturur. Entegra’da bu siparişleri otomatik kargoya göndermeyi kapalı tutun. Aynı siparişleri WooCommerce bağlantısından da içeri almak ikinci bir kayıt oluşturabilir.</p>';
        echo '<p>Pilot seçeneği, örnek siparişi WooCommerce’e kaydetmeden XML adresinde sunar. Pilot için Entegra’da otomatik kargo ve muhasebe aktarımını kapalı tutun.</p>';
        echo '<p>Entegra’da <strong>Ayarlar → E-ticaret → ShopPHP → İsim</strong> alanına mağaza adınızı yazabilirsiniz. Bağlantı adı ve siparişin platform simgesi ayrı alanlardır.</p>';
        if (!in_array($settings['shopphp_enabled'], ['yes', 'pilot'], true) || $settings['shopphp_key'] === '') {
            echo '<p>Bağlantıyı açıp ayarları kaydettiğinizde Entegra için özel bir XML adresi oluşur.</p>';
            return;
        }
        $url = add_query_arg('wcyk_key', $settings['shopphp_key'], rest_url(ltrim(self::ROUTE, '/')));
        echo '<p><label for="wcyk_shopphp_url">Entegra → ShopPHP → Sipariş XML Linki</label><br>';
        echo '<input id="wcyk_shopphp_url" type="text" readonly class="large-text" value="'.esc_attr($url).'"></p>';
        echo '<p>Bu adres sipariş bilgilerine erişim sağlar. Yalnızca Entegra bağlantısında kullanın.</p>';
        echo '<p><label><input type="checkbox" name="wcyk[shopphp_rotate]" value="1"> XML erişim adresini yenile</label></p>';
    }

    public function authorize(\WP_REST_Request $request) {
        $settings = Settings::get();
        $key = $request->get_query_params()['wcyk_key'] ?? null;
        if (!is_ssl() || !in_array($settings['shopphp_enabled'], ['yes', 'pilot'], true) || $settings['shopphp_key'] === ''
            || !is_string($key) || !hash_equals($settings['shopphp_key'], $key)) {
            return new \WP_Error('wcyk_shopphp_unavailable', 'Bağlantı bulunamadı.', ['status' => 404]);
        }
        return true;
    }

    public function feed() {
        try {
            $settings = Settings::get();
            $since = max((int) $settings['shopphp_since'], time() - 7 * DAY_IN_SECONDS);
            $xml = new \DOMDocument('1.0', 'UTF-8');
            $root = $xml->appendChild($xml->createElement('SIPARISLER'));
            if ($settings['shopphp_enabled'] === 'pilot') {
                $this->appendPilot($root, (int) $settings['shopphp_since']);
            }
            for ($page = 1; $settings['shopphp_enabled'] === 'yes' && $page <= self::MAX_PAGES; $page++) {
                $result = wc_get_orders([
                    'type' => 'shop_order',
                    'status' => ['wc-processing', 'wc-completed'],
                    'date_created' => '>=' . $since,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'limit' => self::PAGE_SIZE,
                    'page' => $page,
                    'paginate' => true,
                ]);
                if ($result->max_num_pages > self::MAX_PAGES) {
                    throw new \RuntimeException('ShopPHP sipariş sorgusu kapasite sınırını aştı.');
                }
                foreach ($result->orders as $order) {
                    $key = Service::campaignCode($order);
                    if ($key !== '' && $order->is_paid()) {
                        $this->appendOrder($root, $order, $key);
                    }
                }
                if ($page >= $result->max_num_pages) break;
            }
            $payload = $xml->saveXML();
            if ($payload === false) throw new \RuntimeException('XML hazırlanamadı.');
            return new \WP_REST_Response($payload, 200, [
                'Content-Type' => 'application/xml; charset=UTF-8',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Robots-Tag' => 'noindex, nofollow',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $error) {
            wc_get_logger()->error('ShopPHP sipariş akışı oluşturulamadı.', ['source' => 'wc-yurtici-kargo']);
            return new \WP_Error('wcyk_shopphp_feed_failed', 'ShopPHP sipariş akışı hazırlanamadı.', ['status' => 503]);
        }
    }

    public function serveXml(bool $served, $response, \WP_REST_Request $request): bool {
        if ($served || $request->get_route() !== self::ROUTE || $response->get_status() !== 200) return $served;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML is built with DOM text nodes and served only as application/xml.
        if ($request->get_method() !== 'HEAD') echo $response->get_data();
        return true;
    }

    private function appendPilot(\DOMElement $root, int $started): void {
        $order = new \WC_Order();
        $order->set_date_created($started);
        $order->set_currency('TRY');
        $order->set_total(1);
        $address = ['first_name' => 'SHOPPHP', 'last_name' => 'TEST', 'address_1' => 'TEST - GÖNDERMEYİN', 'city' => 'Kadıköy', 'state' => 'TR34', 'country' => 'TR'];
        $order->set_address($address, 'shipping');
        $order->set_address($address, 'billing');
        $item = new \WC_Order_Item_Product();
        $item->set_name('SHOPPHP TEST - BELGE OLUŞTURMAYIN');
        $item->set_quantity(1);
        $item->set_total(1);
        $order->add_item($item);
        $this->appendOrder($root, $order, 'YKPILOT'.$started, 'MYS-SHOPPHP-PILOT-'.$started);
    }

    private function appendOrder(\DOMElement $root, \WC_Order $order, string $key, string $pilotNumber = ''): void {
        $pilot = $pilotNumber !== '';
        $shipping = $order->get_address('shipping');
        $billing = $order->get_address('billing');
        if (trim($shipping['address_1'] ?? '') === '') $shipping = $billing;
        $date = $order->get_date_created();
        $address = static fn(array $a): string => trim(($a['address_1'] ?? '').' '.($a['address_2'] ?? ''));
        $name = static fn(array $a): string => trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? ''));
        $province = static function (array $a): string {
            $states = WC()->countries->get_states($a['country'] ?? '');
            return $states[$a['state'] ?? ''] ?? ($a['state'] ?? '');
        };
        $node = $root->appendChild($root->ownerDocument->createElement('SIPARIS'));
        $this->fields($node, [
            'SIPARIS_NO' => $pilot ? $pilotNumber : $order->get_order_number(),
            'CariHesapKodu' => $order->get_customer_id() ? 'WC-'.$order->get_customer_id() : '',
            'CariHesapOzelKodu' => $pilot ? '' : 'WooCommerce',
            'tcno' => '',
            'POSTA' => $order->get_billing_email(),
            'TARIH' => $date ? $date->date('Y-m-d') : '',
            'sipariszaman' => $date ? $date->date('H:i:s') : '',
            'NET_TOPLAM' => $order->get_total(),
            'TeslimAlici' => $name($shipping),
            'TeslimAdresi' => $address($shipping),
            'TeslimTelefon' => ($shipping['phone'] ?? '') ?: $order->get_billing_phone(),
            'teslimsekli' => 'KR',
            'teslimUlke' => $shipping['country'] ?? '',
            'teslimPostaKodu' => $shipping['postcode'] ?? '',
            'teslimil' => $province($shipping),
            'teslimilce' => $shipping['city'] ?? '',
            'faturaalici' => ($billing['company'] ?? '') ?: $name($billing),
            'faturaAdresi' => $address($billing),
            'faturaTelefon' => $order->get_billing_phone(),
            'faturavergino' => '',
            'faturavergidairesi' => '',
            'faturaUlke' => $billing['country'] ?? '',
            'faturaPostaKodu' => $billing['postcode'] ?? '',
            'faturail' => $province($billing),
            'faturailce' => $billing['city'] ?? '',
            'status' => 1,
            'status_tanim' => 'Yeni Sipariş',
            'tasiyicifirma_tanim' => $pilot ? '' : 'Yurtiçi Kargo',
            'tasiyicifirma' => $pilot ? '' : 'yurtici',
            'kargo_odemesi_tanim' => '',
            'kargo_odemesi' => '',
            'kargokodu' => $key,
            'banka' => '',
            'ODEME_SEKLI_TANIM' => $order->get_payment_method_title(),
            'ODEME_SEKLI' => '',
            'not' => $pilot ? 'SENTETİK TEST. Gönderi ve belge oluşturmayın.' : '',
            'mikro' => 0,
        ]);
        $lines = $node->appendChild($root->ownerDocument->createElement('SATIRLAR'));
        foreach ($order->get_items() as $item) {
            $quantity = $item->get_quantity();
            if ($quantity <= 0) continue;
            $product = $item->get_product();
            $parent = $item->get_variation_id() ? wc_get_product($item->get_product_id()) : $product;
            $line = $lines->appendChild($root->ownerDocument->createElement('SATIR'));
            $net = (float) $item->get_total();
            $tax = (float) $item->get_total_tax();
            $currency = $order->get_currency();
            $this->fields($line, [
                'KOD' => $parent ? $parent->get_sku() : '',
                'VARKOD' => $item->get_variation_id() && $product ? $product->get_sku() : '',
                'SECENEK_DEGERI' => '',
                'BARCODE' => '',
                'URUNADI' => $item->get_name(),
                'FATURA_ADI' => $item->get_name(),
                'FIYAT' => wc_format_decimal(($net + $tax) / $quantity, 4),
                'DOVIZ' => $currency === 'TRY' ? 'TRL' : $currency,
                'MIKTAR' => $quantity,
                'BIRIM' => 'Ad.',
                'KDV' => $net > 0 ? wc_format_decimal(100 * $tax / $net, 2) : '0',
            ]);
        }
    }

    private function fields(\DOMElement $parent, array $values): void {
        foreach ($values as $tag => $value) {
            $doc = $parent->ownerDocument;
            $element = $parent->appendChild($doc->createElement($tag));
            $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value);
            $element->appendChild($doc->createTextNode($text ?? ''));
        }
    }
}
