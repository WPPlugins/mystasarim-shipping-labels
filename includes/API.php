<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class API {
    private \SoapClient $client;
    public function __construct(private array $settings) {
        if (!class_exists('SoapClient')) throw new \RuntimeException('PHP SOAP uzantısı eksik.');
        Settings::credentials($settings);
        $this->client = self::connect($settings['environment']);
    }

    private static function connect(string $environment): \SoapClient {
        if (!isset(Protocol::ENDPOINTS[$environment])) {
            throw new \InvalidArgumentException('Geçersiz servis ortamı.');
        }
        $url = Protocol::endpoint(Protocol::ENDPOINTS[$environment], $environment);
        $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false],
            'http'=>['timeout'=>15,'follow_location'=>0,'max_redirects'=>0]]);
        $client=new \SoapClient($url.'?wsdl',['trace'=>1,'exceptions'=>true,'connection_timeout'=>15,
            'stream_context'=>$context,'cache_wsdl'=>WSDL_CACHE_MEMORY,'soap_version'=>SOAP_1_1,
            'keep_alive'=>false,'features'=>SOAP_SINGLE_ELEMENT_ARRAYS,'location'=>$url]);
        $client->__setLocation($url);
        return $client;
    }

    public static function probe(string $environment, string $user, string $password): string {
        if ($user === '' || $password === '' || strlen($user) > 128 || strlen($password) > 256) {
            return 'Servis kullanıcı adı ve şifresini girin.';
        }
        if (!class_exists('SoapClient')) {
            return 'Sunucuda PHP SOAP uzantısı eksik.';
        }
        try {
            $client = self::connect($environment);
        } catch (\SoapFault $error) {
            return 'WSDL yüklenemedi. Sunucu erişimi, TLS ve IP yetkisi kontrol edilmeli.';
        }

        $key = 'MFXP'.strtoupper(bin2hex(random_bytes(8)));
        try {
            self::request($client,'queryShipment',[
                'wsUserName' => $user,
                'wsPassword' => $password,
                'wsLanguage' => 'TR',
                'keys' => [$key],
                'keyType' => 0,
                'addHistoricalData' => false,
                'onlyTracking' => false,
            ]);
        } catch (\SoapFault $error) {
            $message = $error->getMessage();
            if (preg_match('/(IP.*(yetki|authoriz|allow|izin))|((yetki|authoriz|allow|izin).*IP)/iu', $message)) {
                return 'WSDL erişilebilir. SOAP isteği IP yetkisi nedeniyle reddedildi.';
            }
            if (preg_match('/şifre|password|credential|kullanıcı adı|authentication/iu', $message)) {
                return 'WSDL erişilebilir. SOAP servisi hesap doğrulama hatası döndürdü.';
            }
            return 'WSDL erişilebilir. SOAP çağrısı hata verdi ve hesap yetkisi doğrulanamadı.';
        }

        try {
            $result = Protocol::parse((string)$client->__getLastResponse(), 'queryShipment', $key);
        } catch (\RuntimeException $error) {
            return 'WSDL erişilebilir. SOAP yanıtı beklenen sorgu biçiminde gelmedi ve hesap yetkisi doğrulanamadı.';
        }
        if ($result['ok'] || $result['error'] === '82519') {
            return 'Bağlantı ve sorgu yetkisi doğrulandı. Tanılama anahtarı için gönderi oluşturulmadı.'
                . ($result['ok'] ? '' : ' Servis kodu 82519: kargo anahtarı bulunamadı.');
        }
        return 'WSDL erişilebilir. Sorgu yetkisi doğrulanamadı. Servis kodu: '.$result['error'];
    }
    public function call(string $method,string $key,array $payload=[]): array {
        if (!in_array($method,['createShipment','queryShipment','cancelShipment'],true)) throw new \InvalidArgumentException('Geçersiz metot.');
        $auth=Settings::credentials($this->settings);
        $args=$auth+[$method==='queryShipment'?'wsLanguage':'userLanguage'=>'TR'];
        if ($method==='createShipment') {
            // The carrier WSDL requires these numeric fields even for regular, non-collection shipments.
            $args['ShippingOrderVO'] = [Protocol::validate($payload, ($this->settings['allow_missing_waybill'] ?? 'no') === 'yes') + [
                'taxOfficeId' => 0,
                'ttDocumentId' => 0,
                'dcSelectedCredit' => 0,
                'dcCreditRule' => 0,
            ]];
        }
        elseif ($method==='queryShipment') $args+=['keys'=>[$key],'keyType'=>0,'addHistoricalData'=>true,'onlyTracking'=>false];
        else $args['cargoKeys']=[$key];
        // Trace is required by the SOAP protocol adapter. Never persist/log requests or raw faults.
        try {
            self::request($this->client,$method,$args);
            return Protocol::parse((string)$this->client->__getLastResponse(),$method,$key);
        } catch (\SoapFault $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception message is fixed; the previous argument is a Throwable.
            throw new \RuntimeException('SOAP bağlantı/servis hatası. Sonuç sorgulanmalı.',0,$e);
        }
    }
    private static function request(\SoapClient $client,string $method,array $args): void {
        // SOAP uses a raw socket for the response, separate from the WSDL HTTP context.
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- SoapClient uses this read timeout for the operation.
        $previous=ini_set('default_socket_timeout','15');
        try {$client->__soapCall($method,[$args]);}
        finally {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Restore the caller's original timeout even on a SOAP fault.
            if ($previous!==false) ini_set('default_socket_timeout',$previous);
        }
    }
}
