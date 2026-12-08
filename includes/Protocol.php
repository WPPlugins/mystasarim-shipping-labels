<?php
namespace WCYurtici;

/** Standalone protocol layer; no WordPress or remote calls. */
final class Protocol {
    public const ENDPOINTS = [
        'test'=>'https://testws.yurticikargo.com/KOPSWebServices/ShippingOrderDispatcherServices',
        'live'=>'https://ws.yurticikargo.com/KOPSWebServices/ShippingOrderDispatcherServices',
    ];
    public const NS = 'http://yurticikargo.com.tr/ShippingOrderDispatcherServices';
    public const STATES = [
        'prepared'=>'Hazır', 'submitting'=>'Gönderiliyor', 'unknown'=>'Sonuç belirsiz — sorgulayın',
        'registered'=>'Yurtiçi kaydı oluşturuldu', 'NOP'=>'Şubede işlem görmedi',
        'ISR'=>'Şube işlemi başladı', 'IND'=>'Taşımada', 'DLV'=>'Teslim edildi',
        'CNL'=>'Çıkışı engellendi', 'ISC'=>'Önceden iptal edilmiş', 'BI'=>'Şube faturası iptal',
        'returning'=>'İade sürecinde', 'returned'=>'Göndericiye iade edildi', 'rejected'=>'Servis reddetti',
    ];
    public static function phone(string $raw): string {
        if (!preg_match('/^\+?[0-9 ().-]+$/D',trim($raw))) throw new \InvalidArgumentException('Geçerli bir Türkiye telefon numarası girin.');
        $p = preg_replace('/\D/', '', $raw);
        if (str_starts_with($p, '0090')) $p = substr($p, 4);
        elseif (strlen($p) === 12 && str_starts_with($p, '90')) $p = substr($p, 2);
        elseif (strlen($p) === 11 && $p[0] === '0') $p = substr($p, 1);
        if (!preg_match('/^[2-5][0-9]{9}$/D', $p)) throw new \InvalidArgumentException('Telefon 10 haneli Türkiye numarası olmalı.');
        return $p;
    }
    public static function length(string $v): int { return function_exists('mb_strlen')?mb_strlen($v,'UTF-8'):(int)preg_match_all('/./us', $v); }
    public const ADDRESS_ERROR = 'Adres 10–200 karakter olmalı; kısaltarak kontrol edin.';
    public static function address_warning_text(int $min,int $max): string {
        return sprintf('Teslimat adresi %d–%d karakter olmalı. Sokak ve kapı numarasını kontrol edin.',$min,$max);
    }
    public const ADDRESS_LENGTH_ERROR = 1;
    public static function address(string $line1,string $line2,string $neighborhood=''): string {
        $address=sanitize_text_field(trim($line1.' '.$line2));
        $neighborhood=sanitize_text_field($neighborhood);
        if ($neighborhood!=='' && !str_contains($address,$neighborhood)) $address=trim($neighborhood.' '.$address);
        return $address;
    }
    public static function address_warning(string $address,int $min=10,int $max=200): string {
        $length=self::length(trim($address));
        return $length<$min || $length>$max ? self::address_warning_text($min,$max) : '';
    }
    public static function validate(array $d, bool $allowMissingWaybill = false,int $min=10,int $max=200): array {
        foreach (['cargoKey','invoiceKey'] as $k) {
            if (!preg_match('/^[A-Z0-9]{1,20}$/D', $d[$k] ?? '')) throw new \InvalidArgumentException('Gönderi anahtarı 1–20 büyük harf/rakam olmalı.');
        }
        $name = trim($d['receiverCustName'] ?? '');
        if (self::length($name) < 5 || self::length($name) > 200 || preg_match_all('/\pL/u', $name) < 4) {
            throw new \InvalidArgumentException('Alıcı adı en az 5 karakter ve 4 harf içermeli.');
        }
        $address = trim($d['receiverAddress'] ?? '');
        // Attached docs disagree (200/500). Use the stricter limit until carrier approval.
        $warning=self::address_warning($address,$min,$max);
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The validation message is plain text and output handlers escape or serialize it.
        if ($warning!=='') throw new \InvalidArgumentException($warning,self::ADDRESS_LENGTH_ERROR);
        foreach (['cityName','townName'] as $k) {
            if (empty($d[$k]) || self::length($d[$k]) > 40) throw new \InvalidArgumentException('İl ve ilçe zorunlu; en fazla 40 karakter.');
        }
        $d['receiverPhone1'] = self::phone($d['receiverPhone1'] ?? '');
        if (!filter_var($d['cargoCount'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>9999]])) throw new \InvalidArgumentException('Koli adedi 1–9999 olmalı.');
        foreach (['desi','kg'] as $k) {
            if (isset($d[$k]) && (!is_numeric($d[$k]) || (float)$d[$k] <= 0 || (float)$d[$k] > 999999)) throw new \InvalidArgumentException('Desi ve kg pozitif sayılar olmalı.');
        }
        $waybill = trim((string)($d['waybillNo'] ?? ''));
        if ($waybill === '' && $allowMissingWaybill) {
            unset($d['waybillNo']);
        } elseif ($waybill === '' || self::length($waybill) > 20) {
            throw new \InvalidArgumentException('Sevk belgesi numarası zorunlu; en fazla 20 karakter.');
        }
        if (!empty($d['emailAddress']) && !filter_var($d['emailAddress'], FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Geçersiz e-posta.');
        return $d;
    }
    public static function endpoint(string $url, ?string $environment = null): string {
        $p = wp_parse_url($url);
        $hosts = ['webservices.yurticikargo.com','testwebservices.yurticikargo.com','testws.yurticikargo.com','ws.yurticikargo.com'];
        if (!$p || ($p['scheme'] ?? '') !== 'https' || !in_array(strtolower($p['host'] ?? ''), $hosts, true)
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || (isset($p['port']) && $p['port'] !== 443) || isset($p['query'])
            || !preg_match('#^/[A-Za-z0-9/_-]+$#D', $p['path'] ?? '')) {
            throw new \InvalidArgumentException('Yurtiçi tarafından teyit edilmiş HTTPS SOAP işlem adresi gerekli; WSDL (?wsdl) adresi değil.');
        }
        if ($environment !== null) {
            if (!in_array($environment, ['test','live'], true)) throw new \InvalidArgumentException('Geçersiz servis ortamı.');
            $isTest = in_array(strtolower($p['host']), ['testws.yurticikargo.com','testwebservices.yurticikargo.com'], true);
            if ($isTest !== ($environment === 'test')) throw new \InvalidArgumentException('Test ve canlı servis adresleri karıştırılamaz.');
        }
        return $url;
    }
    public static function envelope(string $method, array $auth, array $payload): string {
        if (!in_array($method, ['createShipment','queryShipment','cancelShipment'], true)) throw new \InvalidArgumentException('Desteklenmeyen metot.');
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $env = $doc->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'soapenv:Envelope');
        $doc->appendChild($env);
        $body = $doc->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'soapenv:Body');
        $env->appendChild($body);
        $op = $doc->createElementNS(self::NS, 'ship:'.$method);
        $body->appendChild($op);
        $add = static function ($parent, $key, $value) use ($doc) {
            $el = $doc->createElement($key);
            $el->appendChild($doc->createTextNode(is_bool($value) ? ($value ? 'true':'false') : (string)$value));
            $parent->appendChild($el);
            return $el;
        };
        foreach (['wsUserName','wsPassword'] as $k) {
            if (empty($auth[$k])) throw new \InvalidArgumentException('Servis kullanıcı bilgileri eksik.');
            $add($op, $k, $auth[$k]);
        }
        $add($op, $method === 'queryShipment' ? 'wsLanguage' : 'userLanguage', 'TR');
        if ($method === 'createShipment') {
            $payload = self::validate($payload);
            $row = $doc->createElement('ShippingOrderVO'); $op->appendChild($row);
            foreach (['cargoKey','invoiceKey','receiverCustName','receiverAddress','receiverPhone1','cityName','townName','desi','desiSpecified','kg','kgSpecified','cargoCount','waybillNo','emailAddress'] as $k) {
                if (isset($payload[$k]) && $payload[$k] !== '') $add($row, $k, $payload[$k]);
            }
        } else {
            $keys = $payload['keys'] ?? [];
            if (!$keys || count($keys) > 20) throw new \InvalidArgumentException('Sorgu 1–20 anahtar içermeli.');
            foreach ($keys as $key) {
                if (!preg_match('/^[A-Z0-9]{1,20}$/D', $key)) throw new \InvalidArgumentException('Geçersiz anahtar.');
                $add($op, $method === 'queryShipment' ? 'keys':'cargoKeys', $key);
            }
            if ($method === 'queryShipment') {
                $add($op, 'keyType', 0);
                $add($op, 'addHistoricalData', true);
                $add($op, 'onlyTracking', false);
            }
        }
        return $doc->saveXML();
    }
    public static function parse(string $xml, string $method, string $key): array {
        if (strlen($xml) > 2*1024*1024 || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) throw new \RuntimeException('Güvenli olmayan servis yanıtı.');
        $old = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            if (!$doc->loadXML($xml, LIBXML_NONET)) throw new \RuntimeException('Geçersiz XML yanıtı.');
            $xp = new \DOMXPath($doc);
            $body = $xp->query('/*[local-name()="Envelope"]/*[local-name()="Body"]')->item(0);
            if (!$body || $xp->query('./*[local-name()="Fault"]', $body)->length) throw new \RuntimeException('SOAP servis hatası; sonuç sorgulanmalı.');
            $resultName = $method === 'queryShipment' ? 'ShippingDeliveryVO':'ShippingOrderResultVO';
            $result = $xp->query('.//*[local-name()="'.$resultName.'"]', $body)->item(0);
            if (!$result) throw new \RuntimeException('Beklenen servis sonuç alanı bulunamadı.');
            $text = static function ($ctx, $name) use ($xp) {
                return trim($xp->evaluate('string(./*[local-name()="'.$name.'"])', $ctx));
            };
            $flag = $text($result, 'outFlag');
            if (!in_array($flag, ['0','1','2'], true)) throw new \RuntimeException('Servis başarı kodu eksik.');
            $detailName = ['createShipment'=>'shippingOrderDetailVO','queryShipment'=>'shippingDeliveryDetailVO','cancelShipment'=>'shippingCancelDetailVO'][$method];
            $detail = null;
            foreach ($xp->query('./*', $result) as $child) {
                if (strcasecmp($child->localName, $detailName) === 0 && $text($child, 'cargoKey') === $key) $detail = $child;
            }
            if (!$detail) throw new \RuntimeException('Gönderiyle eşleşen detay yok; sonuç belirsiz.');
            $error = $text($detail, 'errCode');
            if ($flag !== '0' || ($error !== '' && $error !== '0')) {
                return ['ok'=>false, 'error'=>preg_replace('/[^0-9]/','',$error) ?: 'service_rejected'];
            }
            $status = $text($detail, 'operationStatus');
            if ($method === 'createShipment') $status = 'registered';
            if (!isset(self::STATES[$status])) throw new \RuntimeException('Tanımlanmayan kargo durumu; otomatik değişiklik yapılmadı.');
            $items = $xp->query('./*[translate(local-name(),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="shippingdeliveryitemdetailvo"]', $detail);
            $item = $items->item(0);
            $history = []; $tracking = ''; $docId = $text($detail, 'docId'); $returnStatus = ''; $rejectStatus = '';
            if ($item) {
                $tracking = $text($item, 'trackingUrl');
                $docId = $text($item, 'docId') ?: $docId;
                $returnStatus = $text($item, 'returnStatus'); $rejectStatus = $text($item, 'rejectStatus');
                if ($returnStatus === '3') $status = 'returned';
                elseif (in_array($rejectStatus, ['0','1','2','3','9','10'], true)) $status = 'returning';
                foreach ($xp->query('./*[local-name()="invDocCargoVOArray"]', $item) as $event) {
                    $history[] = ['date'=>$text($event,'eventDate'),'time'=>$text($event,'eventTime'),
                        'event'=>$text($event,'eventName'),'reason'=>$text($event,'reasonName'),'unit'=>$text($event,'unitName')];
                }
            }
            return ['ok'=>true,'status'=>$status,'doc_id'=>$docId,'tracking'=>self::tracking($tracking),
                'job_id'=>$text($detail,'jobId') ?: $text($result,'jobId'),'history'=>array_slice($history, -100),'return_status'=>$returnStatus,'reject_status'=>$rejectStatus];
        } finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
    }
    public static function tracking(string $url): string {
        if ($url === '') return '';
        $p = wp_parse_url($url);
        if (!$p || !in_array($p['scheme'] ?? '', ['http','https'], true) || isset($p['user']) || isset($p['pass'])
            || isset($p['port']) || !in_array(strtolower($p['host'] ?? ''), ['selfservis.yurticikargo.com','www.yurticikargo.com','yurticikargo.com'], true)) return '';
        return $url;
    }
    public static function tc(string $v): bool {
        if (!preg_match('/^[1-9][0-9]{10}$/D', $v)) return false;
        $a = array_map('intval', str_split($v));
        return ((($a[0]+$a[2]+$a[4]+$a[6]+$a[8])*7-($a[1]+$a[3]+$a[5]+$a[7]))%10+10)%10 === $a[9]
            && array_sum(array_slice($a,0,10))%10 === $a[10];
    }
    public static function vkn(string $value): bool {
        if (!preg_match('/^[0-9]{10}$/D',$value) || $value==='0000000000') return false;
        $sum=0;
        for ($index=0;$index<9;$index++) {
            $position=9-$index;
            $digit=((int)$value[$index]+$position)%10;
            if ($digit===0) continue;
            $remainder=($digit*(2**$position))%9;
            $sum+=$remainder===0?9:$remainder;
        }
        return (10-$sum%10)%10===(int)$value[9];
    }
    public static function csv(string $v): string { return preg_match('/^[\s]*[=+\-@\t\r]/u', $v) ? "'".$v : $v; }
}
