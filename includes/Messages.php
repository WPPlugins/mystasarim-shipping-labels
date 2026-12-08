<?php
namespace WCYurtici;
defined('ABSPATH') || exit;
final class Messages {
    public static function defaults(): array {
        return ['message_district_format'=>'Lütfen seçtiğiniz ile bağlı bir ilçe seçin.',
            'message_neighborhood_format'=>'Mahalle / köy bilgisi en fazla 150 karakter olabilir.',
            'message_tckn_required'=>'Bireysel fatura için TC kimlik numarası zorunludur.',
            'message_tckn_format'=>'Geçerli bir TC kimlik numarası girin; 11 hane ve kontrol basamakları doğru olmalıdır.',
            'message_phone_format'=>'Geçerli bir Türkiye telefon numarası girin (10 hane; başına 0 veya +90 yazabilirsiniz).',
            'message_tckn_hint'=>'KDV ve kargo dahil, indirim sonrası toplam {limit} TL ve üzerindeki bireysel siparişlerde TC kimlik numarası zorunludur.',
            'message_corporate_required'=>'Kurumsal fatura için vergi dairesi ve vergi numarası girin.',
            'message_tax_format'=>'Geçerli bir 10 haneli vergi numarası veya şahıs işletmesi için 11 haneli TC kimlik numarası girin.',
            'message_tracking_pending'=>'Siparişiniz hazırlanıyor. Kargo kaydı oluştuğunda bilgiler burada görünecek.',
            'message_tracking_unavailable'=>'Takip bağlantısı henüz eklenmedi.',
            'message_delivery_title'=>'Teslimatta dikkat edilecekler',
            'message_tracking_hint'=>'Durum mağaza kayıtlarından güncellenir. Taşıyıcı hareketleri sisteme işlendiğinde burada görünür.'];
    }
    public static function fields(): array {
        $labels=['district_format'=>'İl / ilçe uyumsuzluğu uyarısı','neighborhood_format'=>'Mahalle alanı uzunluk uyarısı','tckn_required'=>'TC zorunluluk uyarısı','tckn_format'=>'TC biçim / kontrol basamağı hatası','phone_format'=>'Türkiye telefon numarası hatası','tckn_hint'=>'TC alanı açıklaması / tutar uyarısı',
            'corporate_required'=>'Kurumsal fatura eksik bilgi uyarısı','tax_format'=>'Vergi no / vergi dairesi biçim hatası',
            'tracking_pending'=>'Kargo bekleme açıklaması','tracking_unavailable'=>'Takip bağlantısı bulunamadı mesajı','delivery_title'=>'Teslimat uyarısı başlığı','tracking_hint'=>'Kargo durumu güncelleme açıklaması'];
        $out=[];foreach($labels as $key=>$label)$out['message_'.$key]=[$label,null];return $out;
    }
    public static function validate(array $s): array {
        foreach(self::defaults() as $key=>$fallback){$v=$s[$key]??$fallback;if(!is_string($v)||trim($v)===''||Protocol::length($v)>600)throw new \RuntimeException('Uyarı metinleri boş bırakılamaz ve en fazla 600 karakter olabilir.');$s[$key]=sanitize_textarea_field($v);}return $s;
    }
    public static function text(string $key,array $values=[]): string {
        $name='message_'.$key;$defaults=self::defaults();$s=Settings::get();
        $text=(string)($s[$name]??$defaults[$name]??'');
        $total=$values['total']??(class_exists(Invoice::class)?Invoice::cart_total():null);$values+=['total'=>is_numeric($total)?number_format((float)$total,2,',','.'):'—','limit'=>number_format((float)($s['tckn_limit']??12000),2,',','.'),'currency'=>'TL'];
        $map=[];foreach($values as $token=>$value)$map['{'.$token.'}']=(string)$value;
        return strtr($text,$map);
    }
}
