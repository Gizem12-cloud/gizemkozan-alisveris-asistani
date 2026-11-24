<?php

namespace Tests\Unit;

use App\Guardrails\PersonalDataMasker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Kişisel veri maskeleme (inceleme, 2026-10-21): mesaj kaydedilmeden ve modele gitmeden önce e-posta, telefon,
// T.C. kimlik no (algoritmayla), kart no (Luhn) ve kod gizlenir; ürün aramasındaki fiyatlar dokunulmadan kalır.
class PersonalDataMaskerTest extends TestCase
{
    public static function masked(): array
    {
        return [
            'e-posta' => ['e-postam ayse.yilmaz+test@ornek.com.tr', 'e-postam [e-posta gizlendi]'],
            'cep (0 ile, boşluklu)' => ['numaram 0532 123 45 67', 'numaram [telefon gizlendi]'],
            'cep (+90, parantez)' => ['+90 (532) 123-45-67 arayın', '[telefon gizlendi] arayın'],
            'cep (bitişik 10 hane)' => ['5321234567', '[telefon gizlendi]'],
            'sabit hat' => ['iş: 0212 555 44 33', 'iş: [telefon gizlendi]'],
            'T.C. kimlik no' => ['tc 10000000146', 'tc [kimlik no gizlendi]'],
            'kart no' => ['kartım 4111 1111 1111 1111', 'kartım [kart no gizlendi]'],
            'tek başına kod' => ['482913', '[kod gizlendi]'],
            'boşluklu kod' => [' 48 29 13 ', '[kod gizlendi]'],
            'kod sözünden sonra' => ['doğrulama kodum: 4829', 'doğrulama kodum: [kod gizlendi]'],
            'şifre sözünden sonra' => ['şifre 123456 geldi', 'şifre [kod gizlendi] geldi'],
        ];
    }

    #[DataProvider('masked')]
    public function test_personal_data_is_masked(string $text, string $expected): void
    {
        $this->assertSame($expected, (new PersonalDataMasker())->mask($text));
    }

    public static function untouched(): array
    {
        return [
            'fiyat' => ['1000 tl altı çanta'],
            'büyük fiyat' => ['20000 TL altı telefon'],
            'noktalı fiyat' => ['1.599,90 liraya kadar mont'],
            'fiyat aralığı' => ['500-1500 tl arası'],
            'beden' => ['42 numara spor ayakkabı'],
            'ürün kodu' => ['ürün 7 yi almak istiyorum'],
            'algoritması tutmayan 11 hane' => ['sipariş no 12345678901'],
            'Luhn tutmayan 16 hane' => ['1234 5678 9012 3456'],
            'barkod' => ['8690123456789 barkodlu ürün'],
            'yıl' => ['2026 model'],
        ];
    }

    #[DataProvider('untouched')]
    public function test_product_search_text_is_not_masked(string $text): void
    {
        $this->assertSame($text, (new PersonalDataMasker())->mask($text));
    }

    public function test_national_id_algorithm(): void
    {
        $this->assertTrue(PersonalDataMasker::isNationalId('10000000146'));
        $this->assertFalse(PersonalDataMasker::isNationalId('10000000147'));
        $this->assertFalse(PersonalDataMasker::isNationalId('01234567890'));
        $this->assertFalse(PersonalDataMasker::isNationalId('1234567890'));
    }
}
