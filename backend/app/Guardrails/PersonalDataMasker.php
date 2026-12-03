<?php

namespace App\Guardrails;

// Müşterinin sohbete yazdığı kişisel veriyi, mesaj kaydedilmeden ve modele gitmeden önce gizler (inceleme,
// 2026-10-21). Genel guardrail katmanının ilk parçası: başka kontroller (ör. küfür, istem sızdırma) ileride aynı
// App\Guardrails ad alanına eklenir.
//
// Gizlenenler: e-posta; Türkiye telefonu (cep 5XX ve 0'lı sabit hat, ayraçlar serbest); algoritması tutan 11 haneli
// T.C. kimlik no; Luhn'u tutan kart numarası; tek başına yazılmış ya da "kod / şifre" sözünden sonra gelen 4-8
// haneli kod. Fiyatlar ("1000 tl altı", "20000 TL") gizlenmez: kod sadece mesajın tamamıysa ya da bir kod sözünden
// hemen sonra geliyorsa sayılır.
final class PersonalDataMasker
{
    public const EMAIL = '[e-posta gizlendi]';
    public const PHONE = '[telefon gizlendi]';
    public const NATIONAL_ID = '[kimlik no gizlendi]';
    public const CARD = '[kart no gizlendi]';
    public const CODE = '[kod gizlendi]';

    // Gün işi G6 (2026-12-01): işaretli adres ve widget'ın gönderdiği bilinen ad soyad yer tutucusu.
    public const ADDRESS = '[adres bilgisi]';
    public const NAME = '[ad]';

    // Gece işi H5 (2026-12-01): maskenin yer tutucuları. Konu tespiti / kapsama / bulma gibi kelimeye bakan kod adımları
    // bunları saymaz (withoutPlaceholders); mesajda kişisel veri yokken sonuç birebir aynı kalır.
    public const PLACEHOLDERS = [self::EMAIL, self::PHONE, self::NATIONAL_ID, self::CARD, self::CODE, self::ADDRESS, self::NAME];

    // G6 — adres işareti (widget personalData.ts ADDRESS_MARKER ile AYNI): mahalle / mah., sokak / sok. / sk., cadde / cad. /
    // cd., bulvar / blv., apartman / apt (kelime olarak). "no:", "kat", "daire" ve 5 haneli posta kodu adresin parçasıdır ama
    // tek başına işaret sayılmaz ("sipariş no: 123", "daire etek", "3 kat"). Tek başına il / ilçe adı maskelenmez.
    private const ADDRESS_MARKER = '/(^|[^\p{L}\p{N}])(mahalle\p{L}*|mah\.|sokak\p{L}*|soka[gğ]\p{L}*|sok\.|sk\.|cadde\p{L}*|cad\.|cd\.|bulvar\p{L}*|blv\.|apartman\p{L}*|apt\b\.?)/iu';

    private const EMAIL_PATTERN = '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)*\.\p{L}{2,}/u';

    // Cep: (+90 / 90 / 0)? 5XX XXX XX XX; sabit hat: (+90 / 90 / 0) zorunlu + [2-4]XX XXX XX XX. Ayraç: boşluk, nokta, tire.
    private const MOBILE_PATTERN = '/(?<![\d+])(?:\+?90[\s.\-]?|0[\s.\-]?)?\(?5\d{2}\)?[\s.\-]?\d{3}[\s.\-]?\d{2}[\s.\-]?\d{2}(?!\d)/u';
    private const LANDLINE_PATTERN = '/(?<![\d+])(?:\+?90[\s.\-]?|0[\s.\-]?)\(?[2-4]\d{2}\)?[\s.\-]?\d{3}[\s.\-]?\d{2}[\s.\-]?\d{2}(?!\d)/u';

    // Kart: 13-19 rakam, dörtlü gruplar arasında boşluk/tire olabilir.
    private const CARD_PATTERN = '/(?<!\d)(?:\d[\s\-]?){12,18}\d(?!\d)/u';

    // "kod 482913", "doğrulama kodum: 4829", "şifre 123456" (normalize edilmemiş Türkçe).
    private const KEYWORD_CODE_PATTERN = '/((?:kod|şifre|sifre|parola|otp|pin)\p{L}*\s*[:=]?\s*)\d{4,8}(?!\d)/iu';

    public function mask(string $text): string
    {
        $masked = preg_replace(self::EMAIL_PATTERN, self::EMAIL, $text) ?? $text;

        $masked = preg_replace_callback('/(?<!\d)\d{11}(?!\d)/', fn (array $m) => self::isNationalId($m[0]) ? self::NATIONAL_ID : $m[0], $masked) ?? $masked;

        $masked = preg_replace_callback(self::CARD_PATTERN, function (array $m): string {
            $digits = preg_replace('/\D/', '', $m[0]);
            return strlen($digits) >= 13 && strlen($digits) <= 19 && self::passesLuhn($digits) ? self::CARD : $m[0];
        }, $masked) ?? $masked;

        $masked = preg_replace(self::MOBILE_PATTERN, self::PHONE, $masked) ?? $masked;
        $masked = preg_replace(self::LANDLINE_PATTERN, self::PHONE, $masked) ?? $masked;
        $masked = preg_replace(self::KEYWORD_CODE_PATTERN, '$1'.self::CODE, $masked) ?? $masked;
        $masked = self::maskAddress($masked);

        // Mesajın tamamı 4-8 haneli bir sayıysa (aralarında boşluk olabilir): doğrulama kodu sayılır.
        if (preg_match('/^\s*[\d\s\-]+\s*$/', $masked) === 1) {
            $digits = preg_replace('/\D/', '', $masked);
            if (strlen($digits) >= 4 && strlen($digits) <= 8) {
                return self::CODE;
            }
        }

        return $masked;
    }

    public static function hasAddressMarker(string $text): bool
    {
        return preg_match(self::ADDRESS_MARKER, $text) === 1;
    }

    // İşaretli adres: işaretin geçtiği cümle parçası (! ? ; ve satır sonuyla ayrılan) bütünüyle "[adres bilgisi]" (kayıt, model,
    // iz). Nokta ayraç değil ("Lale Sok. No: 5" kısaltmaları bölmesin). Widget'ın kaydı için aynı kural (personalData.ts).
    public static function maskAddress(string $text): string
    {
        if (! self::hasAddressMarker($text)) {
            return $text;
        }
        $parts = preg_split('/([!?;\n]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        return implode('', array_map(fn (string $part) => self::hasAddressMarker($part)
            ? (preg_replace('/^(\s*)[\s\S]*?(\s*)$/u', '${1}'.self::ADDRESS.'${2}', $part) ?? self::ADDRESS)
            : $part, $parts));
    }

    public static function withoutPlaceholders(string $text): string
    {
        return str_replace(self::PLACEHOLDERS, ' ', $text);
    }

    // T.C. kimlik no algoritması: 11 hane, ilki 0 değil; 10. hane = ((1+3+5+7+9)*7 − (2+4+6+8)) mod 10;
    // 11. hane = ilk 10 hanenin toplamı mod 10.
    public static function isNationalId(string $digits): bool
    {
        if (preg_match('/^[1-9]\d{10}$/', $digits) !== 1) {
            return false;
        }

        $d = array_map('intval', str_split($digits));
        $odd = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
        $even = $d[1] + $d[3] + $d[5] + $d[7];
        $tenth = (($odd * 7 - $even) % 10 + 10) % 10;
        $eleventh = array_sum(array_slice($d, 0, 10)) % 10;

        return $d[9] === $tenth && $d[10] === $eleventh;
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;

        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($double) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
